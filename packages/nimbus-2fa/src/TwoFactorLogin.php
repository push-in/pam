<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Http\HttpException;
use Nimbus\Http\ProblemCode;
use Nimbus\Validation\ValidationException;

/**
 * The second step of a login. Wraps the application's `LoginTokenIssuer` (a `TokenPairIssuer`,
 * or what `SocialLogin` receives): a subject with a confirmed TOTP or a passkey gets a
 * challenge instead of tokens,
 *
 *     {"two_factor_required": true, "challenge_token": "...", "methods": ["totp", "recovery_code"], "expires_in": 300}
 *
 * and the tokens are issued (with the abilities of the first step) only by `complete()` or
 * `completeWithPasskey()`. A challenge is single use, expires after `$challengeSeconds` and
 * is dropped after `$maxAttempts` wrong codes; wrong codes also count towards the subject's
 * lockout in `TwoFactor`. Each attempt is counted before its code is checked, so concurrent
 * requests cannot check more codes than `$maxAttempts`. Subjects without a second factor get
 * their tokens directly.
 */
final readonly class TwoFactorLogin implements LoginTokenIssuer
{
    private const string PURPOSE = 'login';

    public function __construct(
        private LoginTokenIssuer $tokens,
        private TwoFactor $twoFactor,
        private ?Passkeys $passkeys = null,
        private int $challengeSeconds = 300,
        private int $maxAttempts = 5,
    ) {
        if ($challengeSeconds < 30 || $challengeSeconds > 1_800 || $maxAttempts < 1) {
            throw new \InvalidArgumentException('The challenge lasts 30 to 1,800 seconds and allows at least one attempt.');
        }
        if ($passkeys !== null && $passkeys->kind() !== Passkeys::KIND_PASSKEY) {
            // a restore key (no user verification, kept in the cloud backup) is not a second factor
            throw new \InvalidArgumentException('Two-factor logins take passkeys, not restore keys.');
        }
    }

    public function twoFactor(): TwoFactor
    {
        return $this->twoFactor;
    }

    public function passkeys(): ?Passkeys
    {
        return $this->passkeys;
    }

    /** @param list<string> $abilities */
    public function issueLoginToken(string $subject, array $abilities = ['*']): array
    {
        $methods = $this->methods($subject);
        if ($methods === []) {
            return $this->tokens->issueLoginToken($subject, $abilities);
        }
        $token = $this->twoFactor->store()->createChallenge(self::PURPOSE, $subject, ['abilities' => $abilities], $this->challengeSeconds);
        return [
            'two_factor_required' => true,
            'challenge_token' => $token,
            'methods' => $methods,
            'expires_in' => $this->challengeSeconds,
        ];
    }

    /**
     * The second factors of a subject: `totp` and `recovery_code` once TOTP is confirmed,
     * `passkey` with a registered passkey.
     *
     * @return list<string>
     */
    public function methods(string $subject): array
    {
        $methods = [];
        if ($this->twoFactor->enabled($subject)) {
            $methods[] = 'totp';
            $methods[] = 'recovery_code';
        }
        if ($this->passkeys?->has($subject) === true) {
            $methods[] = 'passkey';
        }
        return $methods;
    }

    /**
     * Finishes the login with a TOTP code or a recovery code and returns the token response.
     *
     * @return array<string, mixed>
     * @throws HttpException 401 for an unknown, expired or exhausted challenge.
     * @throws TwoFactorLockedException 429 while wrong codes keep the subject locked; the
     *         challenge keeps its attempts.
     * @throws ValidationException 422 for a wrong code.
     */
    public function complete(#[\SensitiveParameter] string $challengeToken, #[\SensitiveParameter] ?string $code = null, #[\SensitiveParameter] ?string $recoveryCode = null): array
    {
        $challenge = $this->challenge($challengeToken);
        $subject = $challenge['subject'];
        $this->twoFactor->assertNotLocked($subject);
        $field = match (true) {
            $code !== null && $code !== '' => 'code',
            $recoveryCode !== null && $recoveryCode !== '' => 'recovery_code',
            default => throw new ValidationException(['code' => ['A code or a recovery code is required.']]),
        };
        $this->reserveAttempt($challenge);
        $result = $field === 'code'
            ? $this->twoFactor->check($subject, (string) $code)
            : $this->twoFactor->checkRecoveryCode($subject, (string) $recoveryCode);
        if ($result === CodeCheck::Locked) {
            // Locked by another request after the check above: no code was checked.
            $this->twoFactor->store()->releaseChallengeAttempt($challenge['id']);
            throw $this->twoFactor->lockedError($subject);
        }
        if ($result !== CodeCheck::Accepted) {
            $this->failAttempt($challenge);
            throw new ValidationException([$field => ['The code is not valid.']]);
        }
        return $this->issue($challenge);
    }

    /**
     * Passkey options for the challenge's subject, to sign with `navigator.credentials.get()`.
     *
     * @return array{token: string, options: array<string, mixed>}
     */
    public function passkeyOptions(#[\SensitiveParameter] string $challengeToken): array
    {
        $challenge = $this->challenge($challengeToken);
        $passkeys = $this->passkeys ?? throw new HttpException(404, ProblemCode::NotFound, 'Passkeys are not enabled.');
        return $passkeys->authenticationOptions($challenge['subject']);
    }

    /**
     * Finishes the login with a passkey assertion of the challenge's subject.
     *
     * @return array<string, mixed>
     */
    public function completeWithPasskey(#[\SensitiveParameter] string $challengeToken, #[\SensitiveParameter] string $passkeyToken, string $credentialJson): array
    {
        $challenge = $this->challenge($challengeToken);
        $passkeys = $this->passkeys ?? throw new HttpException(404, ProblemCode::NotFound, 'Passkeys are not enabled.');
        $this->reserveAttempt($challenge);
        if ($passkeys->authenticate($passkeyToken, $credentialJson, $challenge['subject']) === null) {
            $this->failAttempt($challenge);
            throw new ValidationException(['credential' => ['The passkey could not be verified.']]);
        }
        return $this->issue($challenge);
    }

    /**
     * Counts the attempt before its code is checked.
     *
     * @param array{id: string, subject: string, payload: array<string, mixed>, attempts: int} $challenge
     * @throws HttpException 401 when the challenge has no attempt left.
     */
    private function reserveAttempt(array $challenge): void
    {
        if (!$this->twoFactor->store()->reserveChallengeAttempt($challenge['id'], $this->maxAttempts)) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'The login challenge expired; sign in again.');
        }
    }

    /**
     * After a wrong code: drops the challenge when that was its last attempt.
     *
     * @param array{id: string, subject: string, payload: array<string, mixed>, attempts: int} $challenge
     * @throws HttpException 401 when the challenge is gone.
     */
    private function failAttempt(array $challenge): void
    {
        if (!$this->twoFactor->store()->challengeHasAttemptsLeft($challenge['id'], $this->maxAttempts)) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'The login challenge expired; sign in again.');
        }
    }

    /** @return array{id: string, subject: string, payload: array<string, mixed>, attempts: int} */
    private function challenge(#[\SensitiveParameter] string $token): array
    {
        return $this->twoFactor->store()->challenge(self::PURPOSE, $token)
            ?? throw new HttpException(401, ProblemCode::Unauthenticated, 'The login challenge expired; sign in again.');
    }

    /**
     * @param array{id: string, subject: string, payload: array<string, mixed>, attempts: int} $challenge
     * @return array<string, mixed>
     */
    private function issue(array $challenge): array
    {
        // Single use: of two concurrent completions only the one that deletes the challenge issues tokens.
        if (!$this->twoFactor->store()->deleteChallenge($challenge['id'])) {
            throw new HttpException(401, ProblemCode::Unauthenticated, 'The login challenge expired; sign in again.');
        }
        $abilities = $challenge['payload']['abilities'] ?? ['*'];
        $abilities = is_array($abilities) ? array_values(array_filter($abilities, is_string(...))) : ['*'];
        return $this->tokens->issueLoginToken($challenge['subject'], $abilities);
    }
}
