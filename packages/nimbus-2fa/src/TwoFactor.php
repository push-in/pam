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
 * - `$maxFailures` consecutive wrong codes lock the subject, across workers. Each attempt is
 *   counted with a conditional update before its code is checked, so concurrent requests cannot
 *   check more than `$maxFailures` codes between two locks.
 * - The first lock lasts `$lockSeconds` and each further one in a row twice as long, up to
 *   `$maxLockSeconds` (with `TwoFactorLockCountMigration`; without it every lock lasts
 *   `$lockSeconds`). Only a right code ends the series. With the defaults, at most 70 codes are
 *   checked in the first day and 10 a day after that, instead of 960 a day.
 * - `$onLocked(string $subject, int $lockedUntil, int $lockCount)` runs once per lock, after it
 *   is stored, so the application can tell the owner that someone who knows the password is
 *   guessing codes. Its exceptions are not caught.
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
        private int $maxLockSeconds = 86_400,
        /** @var (\Closure(string, int, int): void)|null */
        private ?\Closure $onLocked = null,
    ) {
        if ($issuer === '' || str_contains($issuer, ':')) {
            throw new \InvalidArgumentException('The TOTP issuer must be a non-empty name without ":".');
        }
        if ($window < 0 || $window > 2 || $recoveryCodeCount < 1 || $recoveryCodeCount > 32 || $maxFailures < 1 || $lockSeconds < 1 || $maxLockSeconds < $lockSeconds) {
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
            ...$this->lockCountReset(),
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

    /** @throws TwoFactorLockedException 429, with the seconds until the lock ends, while the subject is locked. */
    public function assertNotLocked(string $subject): void
    {
        if ($this->lockedUntil($subject) !== null) {
            throw $this->lockedError($subject);
        }
    }

    /**
     * The 429 for a `CodeCheck::Locked` result: `retryAfter` is the time left on the lock, or 1
     * second if it ended in between.
     */
    public function lockedError(string $subject): TwoFactorLockedException
    {
        $lockedUntil = $this->lockedUntil($subject);
        return new TwoFactorLockedException($lockedUntil === null ? 1 : $lockedUntil - $this->store->now());
    }

    /** Checks a TOTP code of a confirmed subject (once per time step). */
    public function verify(string $subject, #[\SensitiveParameter] string $code): bool
    {
        return $this->check($subject, $code) === CodeCheck::Accepted;
    }

    /**
     * Checks a TOTP code of a confirmed subject (once per time step) and tells a wrong code
     * (`Rejected`) from one that was not checked because the subject is locked (`Locked`).
     */
    public function check(string $subject, #[\SensitiveParameter] string $code): CodeCheck
    {
        $row = $this->row($subject);
        if ($row === null || !$row['confirmed']) {
            return CodeCheck::Rejected;
        }
        if (!$this->reserveAttempt($subject)) {
            return CodeCheck::Locked;
        }
        if ($this->acceptCode($subject, $row, $code)) {
            return CodeCheck::Accepted;
        }
        $this->lockIfExhausted($subject);
        return CodeCheck::Rejected;
    }

    /** Spends a recovery code of a confirmed subject. */
    public function useRecoveryCode(string $subject, #[\SensitiveParameter] string $code): bool
    {
        return $this->checkRecoveryCode($subject, $code) === CodeCheck::Accepted;
    }

    /** Spends a recovery code of a confirmed subject; like `check()`, `Locked` means it was not checked. */
    public function checkRecoveryCode(string $subject, #[\SensitiveParameter] string $code): CodeCheck
    {
        $row = $this->row($subject);
        if ($row === null || !$row['confirmed']) {
            return CodeCheck::Rejected;
        }
        if (!$this->reserveAttempt($subject)) {
            return CodeCheck::Locked;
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
            return CodeCheck::Rejected;
        }
        // Compare-and-swap: a concurrent use of the same code updates nothing.
        $spent = $this->store->db()->update('two_factor_credentials', [
            'recovery_codes' => json_encode($remaining, JSON_THROW_ON_ERROR),
            ...$this->signedIn(),
        ], ['subject' => $subject, 'recovery_codes' => $row['recovery_codes_raw']])->run() === 1;
        return $spent ? CodeCheck::Accepted : CodeCheck::Rejected;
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
     * @param array{secret: ?string, confirmed: bool, last_step: int, recovery_codes: list<string>, recovery_codes_raw: string, failed_attempts: int, locked_until: ?int, lock_count: int} $row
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
            ...$this->signedIn(),
        ])->where('subject', $subject)->where('totp_last_step', '<', $matched)->run() === 1;
    }

    /**
     * The columns a right code resets: the failure count, the lock and the series of locks. The lock is cleared too
     * because a right code can take the last attempt while a concurrent wrong one, finding none
     * left, locks the subject; without this the user who just signed in would be locked out.
     * A lock seen before the right code was reserved cannot be cleared this way: while locked,
     * no attempt is reserved and no code is checked.
     *
     * @return array<string, int|null>
     */
    private function signedIn(): array
    {
        return ['failed_attempts' => 0, 'locked_until' => null, 'updated_at' => $this->store->now(), ...$this->lockCountReset()];
    }

    /** @return array<string, int> `lock_count` back to 0, when the column exists. */
    private function lockCountReset(): array
    {
        return $this->store->hasLockCount() ? ['lock_count' => 0] : [];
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

    /**
     * Locks the subject once its attempts are spent without a right code: the next lock of the
     * series (see `lockSeconds()`). The update is conditional on the spent attempts and on the
     * series read before it, so of concurrent callers only one stores the lock and calls
     * `$onLocked`.
     */
    private function lockIfExhausted(string $subject): void
    {
        $escalates = $this->store->hasLockCount();
        for ($try = 0; $try < 3; $try++) {
            $row = $this->row($subject);
            if ($row === null || $row['failed_attempts'] < $this->maxFailures) {
                return;
            }
            $now = $this->store->now();
            $lockCount = $escalates ? $row['lock_count'] + 1 : 1;
            $lockedUntil = $now + $this->lockSeconds($lockCount);
            $query = $this->store->db()->update('two_factor_credentials', [
                'failed_attempts' => 0,
                'locked_until' => $lockedUntil,
                'updated_at' => $now,
                ...($escalates ? ['lock_count' => $lockCount] : []),
            ])->where('subject', $subject)->where('failed_attempts', '>=', $this->maxFailures);
            if ($escalates) {
                $query->where('lock_count', $row['lock_count']);
            }
            if ($query->run() === 1) {
                if ($this->onLocked !== null) {
                    ($this->onLocked)($subject, $lockedUntil, $lockCount);
                }
                return;
            }
        }
    }

    /** `$lockSeconds` doubled for each earlier lock of the series, up to `$maxLockSeconds`. */
    private function lockSeconds(int $lockCount): int
    {
        $seconds = $this->lockSeconds;
        for ($lock = 1; $lock < $lockCount && $seconds < $this->maxLockSeconds; $lock++) {
            $seconds *= 2;
        }
        return min($seconds, $this->maxLockSeconds);
    }

    /**
     * @return array{secret: ?string, confirmed: bool, last_step: int, recovery_codes: list<string>, recovery_codes_raw: string, failed_attempts: int, locked_until: ?int, lock_count: int}|null
     */
    private function row(string $subject): ?array
    {
        if ($subject === '' || strlen($subject) > 191) {
            return null;
        }
        $columns = ['totp_secret', 'totp_confirmed_at', 'totp_last_step', 'recovery_codes', 'failed_attempts', 'locked_until'];
        if ($this->store->hasLockCount()) {
            $columns[] = 'lock_count';
        }
        $row = $this->store->db()->select($columns)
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
            'lock_count' => TwoFactorStore::int($row['lock_count'] ?? null),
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
