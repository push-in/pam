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
 *
 * Management (authenticated):
 * - `POST /totp` starts the enrollment (`secret`, `otpauth_uri`, and `qr_svg` with
 *   bacon/bacon-qr-code), `POST /totp/confirm` (`code`) returns the recovery codes,
 *   `POST /totp/disable` (`code`) and `POST /recovery-codes` (`code`) need a current code;
 * - `GET /passkeys`, `POST /passkeys/options`, `POST /passkeys` (`token`, `credential`,
 *   `name`) and `DELETE /passkeys/{id}`.
 */
final readonly class TwoFactorRoutes implements AuthRouteExtension
{
    /** @param (\Closure(string): string)|null $label The account name of a subject in authenticator apps. */
    public function __construct(private TwoFactorLogin $login, private ?\Closure $label = null)
    {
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
    }

    /** @param list<\Pam\Contracts\Http\MiddlewareInterface|callable> $middleware */
    private function finish(\Nimbus\PendingRoute $route, array $middleware, string $summary): void
    {
        foreach ($middleware as $layer) {
            $route->middleware($layer);
        }
        $route->summary($summary)->tags(['auth']);
    }

    public function challenge(Request $request, Response $response): Response
    {
        $payload = self::payload($request);
        return $response->json($this->login->complete(
            self::string($payload, 'challenge_token', 64),
            self::optional($payload, 'code', 16),
            self::optional($payload, 'recovery_code', 32),
        ));
    }

    public function loginPasskeyOptions(Request $request, Response $response): Response
    {
        return $response->json($this->login->passkeyOptions(self::string(self::payload($request), 'challenge_token', 64)));
    }

    public function loginPasskey(Request $request, Response $response): Response
    {
        $payload = self::payload($request);
        return $response->json($this->login->completeWithPasskey(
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
        $name = $this->label !== null ? ($this->label)($subject) : $subject;
        return $response->json($this->passkeys()->registrationOptions($subject, $name));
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
        if (!$this->passkeys()->delete($principal->identifier(), $id)) {
            throw new HttpException(404, ProblemCode::NotFound, 'Passkey not found.');
        }
        return $response->status(204);
    }

    private function requireCurrentCode(Request $request, Principal $principal): void
    {
        $twoFactor = $this->login->twoFactor();
        if ($twoFactor->lockedUntil($principal->identifier()) !== null) {
            throw new HttpException(429, ProblemCode::RateLimited, 'Too many wrong codes; try again later.');
        }
        if (!$twoFactor->verify($principal->identifier(), self::string(self::payload($request), 'code', 16))) {
            throw new ValidationException(['code' => ['The code is not valid.']]);
        }
    }

    private function passkeys(): Passkeys
    {
        return $this->login->passkeys() ?? throw new HttpException(404, ProblemCode::NotFound, 'Passkeys are not enabled.');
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
