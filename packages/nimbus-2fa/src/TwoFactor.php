<?php

declare(strict_types=1);

namespace Nimbus\TwoFactor;

use Arcano\Database\Injection\Expression;
use Arcano\Database\Query\UpdateQuery;
use Nimbus\Security\Crypt;
use OTPHP\TOTP;

/**
 * TOTP (RFC 6238, the codes of authenticator apps) and recovery codes per subject.
 *
 * - The TOTP secret is stored encrypted with the application key (`Crypt`) and only becomes
 *   active after `confirm()` with a first valid code.
 * - A code is accepted once: the time step it matched is stored, and a code of the same or an
 *   earlier step is rejected (the update is conditional, so two workers cannot both accept it).
 * - Codes are compared in constant time; `$window` steps of clock drift are accepted each way.
 * - Recovery codes have 80 random bits; only their SHA-256 is stored and each works once.
 * - `$maxFailures` consecutive wrong codes lock the subject for `$lockSeconds`, across workers.
 *   Each attempt is counted with a conditional update before its code is checked, so concurrent
 *   requests cannot check more than `$maxFailures` codes between two locks.
 */
final readonly class TwoFactor
{
    private const int PERIOD = 30;

    private const string ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private TwoFactorStore $store,
        private Crypt $crypt,
        private string $issuer,
        private int $window = 1,
        private int $recoveryCodeCount = 8,
        private int $maxFailures = 10,
        private int $lockSeconds = 900,
    ) {
        if ($issuer === '' || str_contains($issuer, ':')) {
            throw new \InvalidArgumentException('The TOTP issuer must be a non-empty name without ":".');
        }
        if ($window < 0 || $window > 2 || $recoveryCodeCount < 1 || $recoveryCodeCount > 32 || $maxFailures < 1 || $lockSeconds < 1) {
            throw new \InvalidArgumentException('Invalid two-factor settings.');
        }
    }

    public function store(): TwoFactorStore
    {
        return $this->store;
    }

    /**
     * Starts (or restarts) a TOTP enrollment for a subject whose TOTP is not confirmed yet.
     *
     * @param string $label The account name the authenticator app shows (an e-mail address).
     */
    public function enable(string $subject, string $label): TotpEnrollment
    {
        TwoFactorStore::assertSubject($subject);
        if ($this->enabled($subject)) {
            throw new \LogicException('Two-factor authentication is already enabled; disable it first.');
        }
        $totp = TOTP::generate(new UnixClock($this->store), 20);
        // otpauth labels are `issuer:account`; a colon in the account name is not allowed.
        $label = str_replace(':', ' ', trim($label) === '' ? $subject : trim($label));
        $totp->setLabel($label === '' ? 'account' : $label);
        $totp->setIssuer($this->issuer === '' ? 'Nimbus' : $this->issuer);
        $now = $this->store->now();
        $values = [
            'totp_secret' => $this->crypt->encrypt($totp->getSecret()),
            'totp_confirmed_at' => null,
            'totp_last_step' => 0,
            'recovery_codes' => null,
            'failed_attempts' => 0,
            'locked_until' => null,
            'updated_at' => $now,
        ];
        $db = $this->store->db();
        $db->transaction(static function () use ($db, $subject, $values, $now): void {
            if ($db->update('two_factor_credentials', $values, ['subject' => $subject])->run() === 0) {
                $db->insert('two_factor_credentials')->values(['subject' => $subject, 'created_at' => $now] + $values)->run();
            }
        });
        return new TotpEnrollment($totp->getSecret(), $totp->getProvisioningUri());
    }

    /**
     * Activates the pending enrollment with a valid code and returns the recovery codes
     * (shown once); null when the code is wrong or nothing is pending.
     *
     * @return list<string>|null
     */
    public function confirm(string $subject, #[\SensitiveParameter] string $code): ?array
    {
        $row = $this->row($subject);
        if ($row === null || $row['confirmed'] || $row['secret'] === null) {
            return null;
        }
        if (!$this->acceptCode($subject, $row, $code)) {
            return null;
        }
        $codes = $this->newRecoveryCodes();
        $this->store->db()->update('two_factor_credentials', [
            'totp_confirmed_at' => $this->store->now(),
            'recovery_codes' => self::encodeHashes($codes),
            'updated_at' => $this->store->now(),
        ], ['subject' => $subject])->run();
        return $codes;
    }

    /** Whether the subject has a confirmed TOTP. */
    public function enabled(string $subject): bool
    {
        return $this->row($subject)['confirmed'] ?? false;
    }

    /** Until when (Unix seconds) wrong codes locked the subject, or null. */
    public function lockedUntil(string $subject): ?int
    {
        $locked = $this->row($subject)['locked_until'] ?? null;
        return $locked !== null && $locked > $this->store->now() ? $locked : null;
    }

    /** Checks a TOTP code of a confirmed subject (once per time step). */
    public function verify(string $subject, #[\SensitiveParameter] string $code): bool
    {
        $row = $this->row($subject);
        if ($row === null || !$row['confirmed'] || !$this->reserveAttempt($subject)) {
            return false;
        }
        if ($this->acceptCode($subject, $row, $code)) {
            return true;
        }
        $this->lockIfExhausted($subject);
        return false;
    }

    /** Spends a recovery code of a confirmed subject. */
    public function useRecoveryCode(string $subject, #[\SensitiveParameter] string $code): bool
    {
        $row = $this->row($subject);
        if ($row === null || !$row['confirmed'] || !$this->reserveAttempt($subject)) {
            return false;
        }
        $hash = hash('sha256', self::normalizeRecoveryCode($code));
        $remaining = [];
        $found = false;
        foreach ($row['recovery_codes'] as $stored) {
            // Every stored hash is compared, in constant time.
            if (hash_equals($stored, $hash) && !$found) {
                $found = true;
                continue;
            }
            $remaining[] = $stored;
        }
        if (!$found) {
            $this->lockIfExhausted($subject);
            return false;
        }
        // Compare-and-swap: a concurrent use of the same code updates nothing.
        return $this->store->db()->update('two_factor_credentials', [
            'recovery_codes' => json_encode($remaining, JSON_THROW_ON_ERROR),
            'failed_attempts' => 0,
            'updated_at' => $this->store->now(),
        ], ['subject' => $subject, 'recovery_codes' => $row['recovery_codes_raw']])->run() === 1;
    }

    /**
     * Replaces the recovery codes of a confirmed subject and returns the new ones.
     *
     * @return list<string>
     */
    public function regenerateRecoveryCodes(string $subject): array
    {
        if (!$this->enabled($subject)) {
            throw new \LogicException('Two-factor authentication is not enabled.');
        }
        $codes = $this->newRecoveryCodes();
        $this->store->db()->update('two_factor_credentials', [
            'recovery_codes' => self::encodeHashes($codes),
            'updated_at' => $this->store->now(),
        ], ['subject' => $subject])->run();
        return $codes;
    }

    public function remainingRecoveryCodes(string $subject): int
    {
        return count($this->row($subject)['recovery_codes'] ?? []);
    }

    /** Removes the TOTP secret and the recovery codes. */
    public function disable(string $subject): void
    {
        $this->store->db()->delete('two_factor_credentials', ['subject' => $subject])->run();
    }

    /**
     * @param array{secret: ?string, confirmed: bool, last_step: int, recovery_codes: list<string>, recovery_codes_raw: string, failed_attempts: int, locked_until: ?int} $row
     */
    private function acceptCode(string $subject, array $row, #[\SensitiveParameter] string $code): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if ($row['secret'] === null || preg_match('/^\d{6}$/D', $code) !== 1) {
            return false;
        }
        try {
            $secret = $this->crypt->decrypt($row['secret']);
        } catch (\Throwable) {
            return false;
        }
        if ($secret === '') {
            return false;
        }
        $totp = TOTP::createFromSecret($secret, new UnixClock($this->store));
        $current = intdiv($this->store->now(), self::PERIOD);
        $matched = null;
        for ($offset = -$this->window; $offset <= $this->window; $offset++) {
            $step = $current + $offset;
            if ($step < 1) {
                continue;
            }
            if (hash_equals($totp->at($step * self::PERIOD), $code) && $matched === null) {
                $matched = $step;
            }
        }
        if ($matched === null || $matched <= $row['last_step']) {
            return false;
        }
        return $this->store->db()->update('two_factor_credentials', [
            'totp_last_step' => $matched,
            'failed_attempts' => 0,
            'updated_at' => $this->store->now(),
        ])->where('subject', $subject)->where('totp_last_step', '<', $matched)->run() === 1;
    }

    /**
     * Counts an attempt before its code is checked: the conditional update only succeeds while the
     * subject is not locked and has attempts left, so concurrent requests cannot check more codes
     * than `$maxFailures` (a right code resets the count).
     */
    private function reserveAttempt(string $subject): bool
    {
        $now = $this->store->now();
        $reserved = $this->store->db()->update('two_factor_credentials', [
            'failed_attempts' => new Expression('failed_attempts + 1'),
            'updated_at' => $now,
        ])
            ->where('subject', $subject)
            ->where('failed_attempts', '<', $this->maxFailures)
            ->where(static function (UpdateQuery $query) use ($now): void {
                $query->where('locked_until', null)->orWhere('locked_until', '<=', $now);
            })
            ->run() === 1;
        if (!$reserved) {
            $this->lockIfExhausted($subject);
        }
        return $reserved;
    }

    /** Locks the subject for `$lockSeconds` once its attempts are spent without a right code. */
    private function lockIfExhausted(string $subject): void
    {
        $now = $this->store->now();
        $this->store->db()->update('two_factor_credentials', [
            'failed_attempts' => 0,
            'locked_until' => $now + $this->lockSeconds,
            'updated_at' => $now,
        ])->where('subject', $subject)->where('failed_attempts', '>=', $this->maxFailures)->run();
    }

    /**
     * @return array{secret: ?string, confirmed: bool, last_step: int, recovery_codes: list<string>, recovery_codes_raw: string, failed_attempts: int, locked_until: ?int}|null
     */
    private function row(string $subject): ?array
    {
        if ($subject === '' || strlen($subject) > 191) {
            return null;
        }
        $row = $this->store->db()->select(['totp_secret', 'totp_confirmed_at', 'totp_last_step', 'recovery_codes', 'failed_attempts', 'locked_until'])
            ->from('two_factor_credentials')->where('subject', $subject)->limit(1)->fetchAll()[0] ?? null;
        if (!is_array($row)) {
            return null;
        }
        $raw = is_string($row['recovery_codes'] ?? null) ? $row['recovery_codes'] : '';
        $decoded = $raw === '' ? [] : json_decode($raw, true, 4);
        return [
            'secret' => is_string($row['totp_secret'] ?? null) && $row['totp_secret'] !== '' ? $row['totp_secret'] : null,
            'confirmed' => ($row['totp_confirmed_at'] ?? null) !== null,
            'last_step' => TwoFactorStore::int($row['totp_last_step'] ?? null),
            'recovery_codes' => is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [],
            'recovery_codes_raw' => $raw,
            'failed_attempts' => TwoFactorStore::int($row['failed_attempts'] ?? null),
            'locked_until' => ($row['locked_until'] ?? null) === null ? null : TwoFactorStore::int($row['locked_until']),
        ];
    }

    /** @return list<string> */
    private function newRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < $this->recoveryCodeCount; $i++) {
            $code = '';
            for ($c = 0; $c < 16; $c++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $codes[] = implode('-', str_split($code, 4));
        }
        return $codes;
    }

    /** @param list<string> $codes */
    private static function encodeHashes(array $codes): string
    {
        return json_encode(
            array_map(static fn (string $code): string => hash('sha256', self::normalizeRecoveryCode($code)), $codes),
            JSON_THROW_ON_ERROR,
        );
    }

    private static function normalizeRecoveryCode(#[\SensitiveParameter] string $code): string
    {
        return strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');
    }
}
