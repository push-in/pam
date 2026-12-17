<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\Security\Crypt;
use Nimbus\TwoFactor\CodeCheck;
use Nimbus\TwoFactor\TotpEnrollment;
use Nimbus\TwoFactor\TwoFactor;
use Nimbus\TwoFactor\TwoFactorLockCountMigration;
use Nimbus\TwoFactor\TwoFactorStore;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Locks in a row last longer each time, so the lock is not a fresh set of guesses every
 * `$lockSeconds` (CWE-307, push-in/pam-team#840).
 */
#[CoversClass(TwoFactor::class)]
#[CoversClass(TwoFactorStore::class)]
#[CoversClass(TwoFactorLockCountMigration::class)]
final class TwoFactorLockEscalationTest extends TestCase
{
    private ?TwoFactorTestDatabase $database = null;

    private int $now = 1_800_000_000;

    private TwoFactorStore $store;

    /** @var list<array{string, int, int}> */
    private array $locks = [];

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    public function testEachLockInARowLastsTwiceAsLongAndTheOwnerIsToldOncePerLock(): void
    {
        $twoFactor = $this->twoFactor();
        $enrollment = $this->enroll($twoFactor, 'user:1');

        foreach ([900, 1800, 3600] as $lock => $seconds) {
            $this->spendAttempts($twoFactor, 'user:1', $enrollment);
            self::assertSame($this->now + $seconds, $twoFactor->lockedUntil('user:1'), 'Lock ' . ($lock + 1));
            self::assertSame(['user:1', $this->now + $seconds, $lock + 1], $this->locks[$lock] ?? null);
            // Attempts while locked are not checked and do not lock again.
            self::assertFalse($twoFactor->verify('user:1', $this->code($enrollment)));
            $this->now += $seconds;
        }
        self::assertCount(3, $this->locks);
        self::assertSame(3, $this->lockCount('user:1'));
    }

    public function testARightCodeEndsTheSeries(): void
    {
        $twoFactor = $this->twoFactor();
        $enrollment = $this->enroll($twoFactor, 'user:2');
        $this->spendAttempts($twoFactor, 'user:2', $enrollment);
        $this->now += 900;
        $this->spendAttempts($twoFactor, 'user:2', $enrollment);
        $this->now += 1800;

        self::assertTrue($twoFactor->verify('user:2', $this->code($enrollment)));
        self::assertSame(0, $this->lockCount('user:2'));
        $this->now += 30;
        $this->spendAttempts($twoFactor, 'user:2', $enrollment);
        self::assertSame($this->now + 900, $twoFactor->lockedUntil('user:2'));
        self::assertSame(1, $this->locks[2][2] ?? null);
    }

    public function testRecoveryCodesCountAndARightOneEndsTheSeries(): void
    {
        $twoFactor = $this->twoFactor();
        $this->enroll($twoFactor, 'user:3', $recovery);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertFalse($twoFactor->useRecoveryCode('user:3', 'AAAA-BBBB-CCCC-DDDD'));
        }
        self::assertSame($this->now + 900, $twoFactor->lockedUntil('user:3'));
        $this->now += 900;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertFalse($twoFactor->useRecoveryCode('user:3', 'AAAA-BBBB-CCCC-DDDD'));
        }
        self::assertSame($this->now + 1800, $twoFactor->lockedUntil('user:3'));
        $this->now += 1800;

        self::assertTrue($twoFactor->useRecoveryCode('user:3', $recovery[0]));
        self::assertSame(0, $this->lockCount('user:3'));
    }

    public function testTheLockStopsGrowingAtMaxLockSeconds(): void
    {
        $twoFactor = $this->twoFactor(maxLockSeconds: 2000);
        $enrollment = $this->enroll($twoFactor, 'user:4');
        foreach ([900, 1800, 2000, 2000] as $seconds) {
            $this->spendAttempts($twoFactor, 'user:4', $enrollment);
            self::assertSame($this->now + $seconds, $twoFactor->lockedUntil('user:4'));
            $this->now += $seconds;
        }
    }

    public function testTheDefaultsCheckAtMostSeventyCodesInTheFirstDayAndTenADayAfterIt(): void
    {
        $twoFactor = $this->twoFactor();
        $enrollment = $this->enroll($twoFactor, 'user:5');
        $start = $this->now;
        $checked = [];
        $lockedAt = $start;
        // An attacker who sends 10 wrong codes as soon as each lock ends.
        while ($this->now < $start + 4 * 86_400) {
            $lockedAt = $this->now;
            $this->spendAttempts($twoFactor, 'user:5', $enrollment);
            $day = intdiv($this->now - $start, 86_400);
            $checked[$day] = ($checked[$day] ?? 0) + 10;
            $this->now = $twoFactor->lockedUntil('user:5') ?? $this->now;
        }
        self::assertSame(70, $checked[0]);
        foreach ([1, 2, 3] as $day) {
            self::assertLessThanOrEqual(10, $checked[$day] ?? 0, 'Day ' . $day);
        }
        self::assertSame($lockedAt + 86_400, $this->locks[array_key_last($this->locks)][1], 'The last lock lasts maxLockSeconds.');
    }

    public function testWithoutTheMigrationEveryLockLastsLockSecondsUntilItRuns(): void
    {
        $twoFactor = $this->twoFactor(lockCount: false);
        $enrollment = $this->enroll($twoFactor, 'user:6');
        foreach ([1, 2] as $lock) {
            $this->spendAttempts($twoFactor, 'user:6', $enrollment);
            self::assertSame($this->now + 900, $twoFactor->lockedUntil('user:6'), 'Lock ' . $lock . ' on the 0.8.7 schema');
            self::assertSame(1, $this->locks[$lock - 1][2] ?? null);
            $this->now += 900;
        }
        self::assertTrue($twoFactor->verify('user:6', $this->code($enrollment)), 'A right code signs in on the 0.8.7 schema.');

        // The same worker sees the migration once it ran.
        $this->database?->migrateLockCount();
        $this->now += 30;
        $this->spendAttempts($twoFactor, 'user:6', $enrollment);
        self::assertSame($this->now + 900, $twoFactor->lockedUntil('user:6'));
        $this->now += 900;
        $this->spendAttempts($twoFactor, 'user:6', $enrollment);
        self::assertSame($this->now + 1800, $twoFactor->lockedUntil('user:6'));
    }

    public function testMaxLockSecondsCannotBeShorterThanLockSeconds(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->twoFactor(maxLockSeconds: 899);
    }

    private function twoFactor(int $maxLockSeconds = 86_400, bool $lockCount = true): TwoFactor
    {
        $this->database = TwoFactorTestDatabase::create(lockCount: $lockCount);
        $this->store = new TwoFactorStore($this->database->databases, clock: fn (): int => $this->now);
        return new TwoFactor(
            $this->store,
            new Crypt(random_bytes(32)),
            'Acme',
            maxLockSeconds: $maxLockSeconds,
            onLocked: function (string $subject, int $lockedUntil, int $lockCount): void {
                $this->locks[] = [$subject, $lockedUntil, $lockCount];
            },
        );
    }

    /** @param-out list<string> $recovery The recovery codes. */
    private function enroll(TwoFactor $twoFactor, string $subject, ?array &$recovery = null): TotpEnrollment
    {
        $enrollment = $twoFactor->enable($subject, $subject);
        $recovery = $twoFactor->confirm($subject, $this->code($enrollment));
        self::assertIsArray($recovery);
        $this->now += 30;
        return $enrollment;
    }

    /** Ten wrong codes: the default `$maxFailures`. */
    private function spendAttempts(TwoFactor $twoFactor, string $subject, TotpEnrollment $enrollment): void
    {
        $wrong = $this->code($enrollment) === '123456' ? '654321' : '123456';
        for ($attempt = 0; $attempt < 10; $attempt++) {
            self::assertSame(CodeCheck::Rejected, $twoFactor->check($subject, $wrong));
        }
    }

    private function lockCount(string $subject): int
    {
        $row = $this->store->db()->select(['lock_count'])->from('two_factor_credentials')->where('subject', $subject)->fetchAll()[0] ?? [];
        return TwoFactorStore::int(is_array($row) ? ($row['lock_count'] ?? null) : null);
    }

    private function code(TotpEnrollment $enrollment): string
    {
        return TOTP::createFromSecret($enrollment->secret, new \Nimbus\TwoFactor\UnixClock($this->store))->at($this->now);
    }
}
