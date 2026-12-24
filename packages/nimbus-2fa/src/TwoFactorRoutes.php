<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Nimbus\App;
use Nimbus\Auth\AuthRouteExtension;
use Nimbus\Auth\Principal;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Validation\ValidationException;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * The two-factor routes, registered under the account routes with
 * `new AuthRoutes(..., extensions: [new TwoFactorRoutes($login)])` (or `routes($app, '/auth')`).
 * All of them get the account throttle; under `{path}/two-factor`:
 *
 * Login (no authentication, the challenge token of the first step):
 * - `POST /challenge` (`challenge_token`, `code` or `recovery_code`) returns the tokens;
 * - `POST /passkey/options` (`challenge_token`) and `POST /passkey` (`challenge_token`,
 *   `passkey_token`, `credential`) for a passkey.
 * These answer `Cache-Control: no-store` with `Pragma: no-cache`, like the management
 * routes that return secrets.
 *
 * Management (authenticated):
 * - `POST /totp` starts the enrollment (`secret`, `otpauth_uri`, and `qr_svg` with
 *   bacon/bacon-qr-code), `POST /totp/confirm` (`code`) returns the recovery codes,
 *   `POST /totp/disable` (`code`) and `POST /recovery-codes` (`code`) need a current code;
 * - `GET /passkeys`, `POST /passkeys/options`, `POST /passkeys` (`token`, `credential`,
 *   `name`) and `DELETE /passkeys/{id}`;
 * - `POST /step-up/options` (`action`) and `POST /step-up` (`action`, `token`,
 *   `credential`): a passkey assertion that returns a `step_up_token`.
 *
 * Changing the factors of a subject that already has one needs a current factor:
 * `POST /totp` (`totp.enroll`), `POST /passkeys/options` (`passkey.add`) and
 * `DELETE /passkeys/{id}` (`passkey.remove`) take `code` (TOTP), `recovery_code` or a
 * `step_up_token` of that action, single use and valid for 5 minutes. Without that, a
 * stolen access token could remove the last factor or add the attacker's own. The first
 * factor of a subject is free.
 */
final readonly class TwoFactorRoutes implements AuthRouteExtension
{
    public const string ACTION_TOTP_ENROLL = 'totp.enroll';
    public const string ACTION_PASSKEY_ADD = 'passkey.add';
    public const string ACTION_PASSKEY_REMOVE = 'passkey.remove';

    /** How long a step-up token is valid, in seconds. */
    public const int STEP_UP_SECONDS = 300;

    private const string STEP_UP = 'step-up:';

    private const array ACTIONS = [self::ACTION_TOTP_ENROLL, self::ACTION_PASSKEY_ADD, self::ACTION_PASSKEY_REMOVE];

    /** @param (\Closure(string): string)|null $label The account name of a subject in authenticator apps. */
    public function __construct(
        private TwoFactorLogin $login,
        private ?\Closure $label = null,
        private bool $factorChangesWithoutCurrentFactor = false,
    ) {
    }

    /**
     * The routes as before 0.8.2: adding or removing a passkey and starting a TOTP enrollment
     * need only the access token. **Unsafe**: whoever holds a subject's access token can then
     * remove its last second factor or register their own. Only for applications that check a
     * current factor themselves, in a middleware of these routes.
     */
    public function allowFactorChangesWithoutCurrentFactor(): self
    {
        return new self($this->login, $this->label, true);
    }

    public function routes(App $app, string $path, array $middleware = []): void
    {
        $base = rtrim($path, '/') . '/two-factor';
        $login = [
            ['/challenge', $this->challenge(...), 'Finish a login with a TOTP or recovery code'],
            ['/passkey/options', $this->loginPasskeyOptions(...), 'Passkey options for a login challenge'],
            ['/passkey', $this->loginPasskey(...), 'Finish a login with a passkey'],
        ];
        foreach ($login as [$route, $handler, $summary]) {
            $this->finish($app->post($base . $route, $handler), $middleware, $summary);
        }
        $this->finish($app->post($base . '/totp', $this->enroll(...))->auth(), $middleware, 'Start the TOTP enrollment');
        $this->finish($app->post($base . '/totp/confirm', $this->confirm(...))->auth(), $middleware, 'Confirm the TOTP enrollment');
        $this->finish($app->post($base . '/totp/disable', $this->disable(...))->auth(), $middleware, 'Disable TOTP');
        $this->finish($app->post($base . '/recovery-codes', $this->regenerate(...))->auth(), $middleware, 'Replace the recovery codes');
        $this->finish($app->get($base . '/passkeys', $this->listPasskeys(...))->auth(), $middleware, 'List the passkeys');
        $this->finish($app->post($base . '/passkeys/options', $this->passkeyOptions(...))->auth(), $middleware, 'Passkey registration options');
        $this->finish($app->post($base . '/passkeys', $this->registerPasskey(...))->auth(), $middleware, 'Register a passkey');
        $this->finish($app->delete($base . '/passkeys/{id}', $this->deletePasskey(...))->auth(), $middleware, 'Delete a passkey');
        $this->finish($app->post($base . '/step-up/options', $this->stepUpOptions(...))->auth(), $middleware, 'Passkey options to confirm a factor change');
        $this->finish($app->post($base . '/step-up', $this->stepUp(...))->auth(), $middleware, 'Confirm a factor change with a passkey');
    }

    /** @param list<\Pam\Contracts\Http\MiddlewareInterface|callable> $middleware */
    private function finish(\Nimbus\PendingRoute $route, array $middleware, string $summary): void
    {
        foreach ($middleware as $layer) {
            $route->middleware($layer);
        }
        $route->middleware(new LockedRetryAfter());
        $route->summary($summary)->tags(['auth']);
    }

    public function challenge(Request $request, Response $response): Response
    {
        $payload = self::payload($request);
        return self::noStore($response)->json($this->login->complete(
            self::string($payload, 'challenge_token', 64),
            self::optional($payload, 'code', 16),
            self::optional($payload, 'recovery_code', 32),
        ));
    }

    public function loginPasskeyOptions(Request $request, Response $response): Response
    {
        return self::noStore($response)
            ->json($this->login->passkeyOptions(self::string(self::payload($request), 'challenge_token', 64)));
    }

    public function loginPasskey(Request $request, Response $response): Response
    {
        $payload = self::payload($request);
        return self::noStore($response)->json($this->login->completeWithPasskey(
            self::string($payload, 'challenge_token', 64),
            self::string($payload, 'passkey_token', 64),
            self::credential($payload),
        ));
    }

    public function enroll(Request $request, Response $response, Principal $principal): Response
    {
        $subject = $principal->identifier();
        if ($this->login->twoFactor()->enabled($subject)) {
            throw new HttpException(409, ProblemCode::Conflict, 'Two-factor authentication is already enabled; disable it first.');
        }
        $this->requireCurrentFactor($request, $principal, self::ACTION_TOTP_ENROLL);
        $enrollment = $this->login->twoFactor()->enable($subject, $this->label !== null ? ($this->label)($subject) : $subject);
        $body = $enrollment->toArray();
        if (class_exists(\BaconQrCode\Writer::class)) {
            $body['qr_svg'] = $enrollment->qrSvg();
        }
        return $response->header('cache-control', 'no-store')->json($body, 201);
    }

    public function confirm(Request $request, Response $response, Principal $principal): Response
    {
        $codes = $this->login->twoFactor()->confirm($principal->identifier(), self::string(self::payload($request), 'code', 16));
        if ($codes === null) {
            throw new ValidationException(['code' => ['The code is not valid.']]);
        }
        return $response->header('cache-control', 'no-store')->json(['recovery_codes' => $codes]);
    }

    public function disable(Request $request, Response $response, Principal $principal): Response
    {
        $this->requireCurrentCode($request, $principal);
        $this->login->twoFactor()->disable($principal->identifier());
        return $response->status(204);
    }

    public function regenerate(Request $request, Response $response, Principal $principal): Response
    {
        $this->requireCurrentCode($request, $principal);
        return $response->header('cache-control', 'no-store')
            ->json(['recovery_codes' => $this->login->twoFactor()->regenerateRecoveryCodes($principal->identifier())]);
    }

    public function listPasskeys(Request $request, Response $response, Principal $principal): Response
    {
        return $response->json(['data' => array_map(
            static fn (Passkey $passkey): array => $passkey->toArray(),
            $this->passkeys()->list($principal->identifier()),
        )]);
    }

    public function passkeyOptions(Request $request, Response $response, Principal $principal): Response
    {
        $subject = $principal->identifier();
        $passkeys = $this->passkeys();
        $this->requireCurrentFactor($request, $principal, self::ACTION_PASSKEY_ADD);
        $name = $this->label !== null ? ($this->label)($subject) : $subject;
        return $response->json($passkeys->registrationOptions($subject, $name));
    }

    public function registerPasskey(Request $request, Response $response, Principal $principal): Response
    {
        $payload = self::payload($request);
        try {
            $passkey = $this->passkeys()->register(
                $principal->identifier(),
                self::string($payload, 'token', 64),
                self::credential($payload),
                self::optional($payload, 'name', 100) ?? 'Passkey',
            );
        } catch (\InvalidArgumentException $invalid) {
            throw new ValidationException(['credential' => [$invalid->getMessage()]]);
        }
        return $response->json($passkey->toArray(), 201);
    }

    public function deletePasskey(Request $request, Response $response, Principal $principal, string $id): Response
    {
        $passkeys = $this->passkeys();
        $this->requireCurrentFactor($request, $principal, self::ACTION_PASSKEY_REMOVE);
        if (!$passkeys->delete($principal->identifier(), $id)) {
            throw new HttpException(404, ProblemCode::NotFound, 'Passkey not found.');
        }
        return $response->status(204);
    }

    /**
     * Passkey options for a step-up of `action`: sign them with `navigator.credentials.get()`
     * and send the result to `POST /step-up`.
     */
    public function stepUpOptions(Request $request, Response $response, Principal $principal): Response
    {
        self::action(self::payload($request));
        $passkeys = $this->passkeys();
        $subject = $principal->identifier();
        if (!$passkeys->has($subject)) {
            throw new HttpException(404, ProblemCode::NotFound, 'No passkey to confirm with; send a code or a recovery code instead.');
        }
        return $response->header('cache-control', 'no-store')->json($passkeys->authenticationOptions($subject));
    }

    /**
     * Verifies a passkey assertion of the principal and returns a `step_up_token` for one
     * factor change of `action`, single use and valid for STEP_UP_SECONDS.
     */
    public function stepUp(Request $request, Response $response, Principal $principal): Response
    {
        $payload = self::payload($request);
        $action = self::action($payload);
        $subject = $principal->identifier();
        $owner = $this->passkeys()->authenticate(self::string($payload, 'token', 64), self::credential($payload), $subject);
        if ($owner === null) {
            throw new ValidationException(['credential' => ['The passkey could not be verified.']]);
        }
        $token = $this->login->twoFactor()->store()->createChallenge(self::STEP_UP . $action, $subject, [], self::STEP_UP_SECONDS);
        return $response->header('cache-control', 'no-store')->json([
            'step_up_token' => $token,
            'action' => $action,
            'expires_in' => self::STEP_UP_SECONDS,
        ]);
    }

    /**
     * A subject with a second factor proves one before changing its factors: a TOTP code, a
     * recovery code (spent) or a `step_up_token` of this action (spent). A subject without any
     * factor passes: it is the first enrollment.
     */
    private function requireCurrentFactor(Request $request, Principal $principal, string $action): void
    {
        $subject = $principal->identifier();
        if ($this->factorChangesWithoutCurrentFactor || $this->login->methods($subject) === []) {
            return;
        }
        $payload = self::payload($request);
        $stepUp = self::optional($payload, 'step_up_token', 64);
        if ($stepUp !== null) {
            $store = $this->login->twoFactor()->store();
            $challenge = $store->challenge(self::STEP_UP . $action, $stepUp);
            // Deleting it is the single use: of two concurrent requests, one gets it.
            if ($challenge !== null && hash_equals($challenge['subject'], $subject) && $store->deleteChallenge($challenge['id'])) {
                return;
            }
            throw new HttpException(403, ProblemCode::Forbidden, 'The step-up token is not valid for this change; confirm again.');
        }
        $code = self::optional($payload, 'code', 16);
        $recoveryCode = self::optional($payload, 'recovery_code', 32);
        if ($code === null && $recoveryCode === null) {
            throw new HttpException(403, ProblemCode::Forbidden, 'Changing a second factor needs a current one: send code, recovery_code or step_up_token.');
        }
        $twoFactor = $this->login->twoFactor();
        $twoFactor->assertNotLocked($subject);
        $result = $code !== null ? $twoFactor->check($subject, $code) : $twoFactor->checkRecoveryCode($subject, (string) $recoveryCode);
        self::requireAccepted($twoFactor, $subject, $result, $code !== null ? 'code' : 'recovery_code');
    }

    /** @param array<array-key, mixed> $payload */
    private static function action(array $payload): string
    {
        $action = $payload['action'] ?? null;
        if (!is_string($action) || !in_array($action, self::ACTIONS, true)) {
            throw new ValidationException(['action' => ['The action must be one of: ' . implode(', ', self::ACTIONS) . '.']]);
        }
        return $action;
    }

    private function requireCurrentCode(Request $request, Principal $principal): void
    {
        $twoFactor = $this->login->twoFactor();
        $subject = $principal->identifier();
        $twoFactor->assertNotLocked($subject);
        $result = $twoFactor->check($subject, self::string(self::payload($request), 'code', 16));
        self::requireAccepted($twoFactor, $subject, $result, 'code');
    }

    /**
     * @throws TwoFactorLockedException 429 when a concurrent request locked the subject after the
     *         lock check (no code was checked).
     * @throws ValidationException 422 for a wrong code.
     */
    private static function requireAccepted(TwoFactor $twoFactor, string $subject, CodeCheck $result, string $field): void
    {
        if ($result === CodeCheck::Locked) {
            throw $twoFactor->lockedError($subject);
        }
        if ($result !== CodeCheck::Accepted) {
            throw new ValidationException([$field => ['The code is not valid.']]);
        }
    }

    private function passkeys(): Passkeys
    {
        return $this->login->passkeys() ?? throw new HttpException(404, ProblemCode::NotFound, 'Passkeys are not enabled.');
    }

    /** Login answers carry a token or a challenge: never cacheable (RFC 6749 section 5.1). */
    private static function noStore(Response $response): Response
    {
        return $response->header('cache-control', 'no-store')->header('pragma', 'no-cache');
    }

    /** @return array<array-key, mixed> */
    private static function payload(Request $request): array
    {
        if ($request->body() === '') {
            return [];
        }
        try {
            $decoded = $request->json();
        } catch (\JsonException) {
            $decoded = null;
        }
        if (!is_array($decoded)) {
            throw new ValidationException(['body' => ['The request body must be a JSON object.']]);
        }
        return $decoded;
    }

    /** @param array<array-key, mixed> $payload */
    private static function string(array $payload, string $field, int $maximumLength): string
    {
        return self::optional($payload, $field, $maximumLength)
            ?? throw new ValidationException([$field => ["The {$field} field is required."]]);
    }

    /** @param array<array-key, mixed> $payload */
    private static function optional(array $payload, string $field, int $maximumLength): ?string
    {
        $value = $payload[$field] ?? null;
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) || strlen($value) > $maximumLength) {
            throw new ValidationException([$field => ["The {$field} field is not valid."]]);
        }
        return $value;
    }

    /**
     * The WebAuthn credential, sent as a JSON object or a JSON string.
     *
     * @param array<array-key, mixed> $payload
     */
    private static function credential(array $payload): string
    {
        $credential = $payload['credential'] ?? null;
        if (is_array($credential)) {
            $credential = json_encode($credential, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        if (!is_string($credential) || $credential === '' || strlen($credential) > 65_536) {
            throw new ValidationException(['credential' => ['The credential field is required.']]);
        }
        return $credential;
    }
}
