<?php

declare(strict_types=1);

namespace Nimbus\Tests\TwoFactor;

use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Http\HttpException;
use Nimbus\Security\Crypt;
use Nimbus\TwoFactor\TotpEnrollment;
use Nimbus\TwoFactor\TwoFactor;
use Nimbus\TwoFactor\TwoFactorLockedException;
use Nimbus\TwoFactor\TwoFactorLogin;
use Nimbus\TwoFactor\TwoFactorStore;
use Nimbus\TwoFactor\UnixClock;
use Nimbus\Validation\ValidationException;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Concurrent second-factor attempts must not get more guesses than the limits allow.
 *
 * Under PAM every request runs in its own Fiber and database calls suspend it, so two requests
 * for the same subject interleave between the read of a counter and its write; several workers
 * interleave the same way. The store's clock is read right after those reads, so a clock that
 * suspends the calling Fiber reproduces that interleaving deterministically: every attempt reads
 * the counters before any attempt writes them.
 */
#[CoversClass(TwoFactor::class)]
#[CoversClass(TwoFactorLogin::class)]
#[CoversClass(TwoFactorStore::class)]
final class TwoFactorConcurrencyTest extends TestCase
{
    private const int ATTEMPTS = 40;

    private TwoFactorTestDatabase $database;

    private int $now = 1_800_000_000;

    private bool $interleave = false;

    /** Runs once, inside the clock read number `$readsBeforeInterrupt` counted from interruptAt(). */
    private ?\Closure $interrupt = null;

    private int $readsBeforeInterrupt = 0;

    private TwoFactorStore $store;

    private TwoFactor $twoFactor;

    protected function setUp(): void
    {
        $this->database = TwoFactorTestDatabase::create();
        $this->store = new TwoFactorStore($this->database->databases, clock: function (): int {
            if ($this->interrupt !== null && --$this->readsBeforeInterrupt === 0) {
                $interrupt = $this->interrupt;
                $this->interrupt = null;
                $interrupt();
            }
            if ($this->interleave && \Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            }
            return $this->now;
        });
        $this->twoFactor = new TwoFactor($this->store, new Crypt(random_bytes(32)), 'Acme', maxFailures: 10);
    }

    protected function tearDown(): void
    {
        $this->database->drop();
    }

    public function testConcurrentCodesCannotExceedTheSubjectLockout(): void
    {
        $enrollment = $this->enroll('user:1');
        // A batch of guesses sent at once; the last one is right.
        $guesses = $this->wrongCodes($enrollment, self::ATTEMPTS - 1);
        $guesses[] = $this->code($enrollment);

        $results = $this->concurrently(array_map(
            fn (string $code): \Closure => fn (): bool => $this->twoFactor->verify('user:1', $code),
            $guesses,
        ));

        self::assertSame(
            array_fill(0, self::ATTEMPTS, false),
            $results,
            sprintf('A subject that locks after 10 wrong codes accepted guess #%d of %d.', (int) array_search(true, $results, true) + 1, self::ATTEMPTS),
        );
        self::assertSame($this->now + 900, $this->twoFactor->lockedUntil('user:1'), 'The spent attempts lock the subject.');
        $this->now += 901;
        self::assertTrue($this->twoFactor->verify('user:1', $this->code($enrollment)), 'The lock ends and the count starts over.');
    }

    public function testConcurrentRecoveryCodesCannotExceedTheSubjectLockout(): void
    {
        $enrollment = $this->twoFactor->enable('user:3', 'user:3');
        $codes = $this->twoFactor->confirm('user:3', $this->code($enrollment));
        self::assertIsArray($codes);
        // A batch of recovery code guesses sent at once; the last one is a real recovery code.
        $guesses = array_map(static fn (int $guess): string => sprintf('QAQA-QAQA-QAQA-%04d', $guess), range(1, self::ATTEMPTS - 1));
        $guesses[] = $codes[0];

        $results = $this->concurrently(array_map(
            fn (string $code): \Closure => fn (): bool => $this->twoFactor->useRecoveryCode('user:3', $code),
            $guesses,
        ));

        self::assertSame(
            array_fill(0, self::ATTEMPTS, false),
            $results,
            sprintf('A subject that locks after 10 wrong codes accepted recovery code guess #%d of %d.', (int) array_search(true, $results, true) + 1, self::ATTEMPTS),
        );
        self::assertSame($this->now + 900, $this->twoFactor->lockedUntil('user:3'), 'The spent attempts lock the subject.');
        self::assertSame(count($codes), $this->twoFactor->remainingRecoveryCodes('user:3'), 'No recovery code was spent.');
        $this->now += 901;
        self::assertTrue($this->twoFactor->useRecoveryCode('user:3', $codes[0]), 'The lock ends and the recovery code works.');
        self::assertSame(count($codes) - 1, $this->twoFactor->remainingRecoveryCodes('user:3'));
    }

    public function testConcurrentCodesCannotExceedTheChallengeAttempts(): void
    {
        $enrollment = $this->enroll('user:2');
        $tokens = new class () implements LoginTokenIssuer {
            public function issueLoginToken(string $subject, array $abilities = ['*']): array
            {
                return ['access_token' => 'token:' . $subject];
            }
        };
        $login = new TwoFactorLogin($tokens, $this->twoFactor, maxAttempts: 5);
        $challenge = $login->issueLoginToken('user:2')['challenge_token'];
        self::assertIsString($challenge);

        // An attacker who knows the password sends a batch of guesses at once; the last one is right.
        $guesses = $this->wrongCodes($enrollment, self::ATTEMPTS - 1);
        $guesses[] = $this->code($enrollment);
        $results = $this->concurrently(array_map(
            fn (string $code): \Closure => fn (): array => $login->complete($challenge, $code),
            $guesses,
        ));

        $issued = array_filter($results, is_array(...));
        self::assertSame(
            [],
            $issued,
            sprintf('A challenge that allows 5 attempts issued tokens to guess #%d of %d.', (int) array_key_first($issued) + 1, self::ATTEMPTS),
        );
        foreach ($results as $result) {
            self::assertTrue($result instanceof ValidationException || $result instanceof HttpException);
        }
        try {
            $login->complete($challenge, $this->code($enrollment));
            self::fail('A spent challenge must be rejected.');
        } catch (HttpException $spent) {
            self::assertSame(401, $spent->status);
        }
        self::assertNull($this->twoFactor->lockedUntil('user:2'), 'Five checked codes do not lock a subject that locks after 10.');
        $again = $login->issueLoginToken('user:2')['challenge_token'];
        self::assertIsString($again);
        self::assertSame(['access_token' => 'token:user:2'], $login->complete($again, $this->code($enrollment)));
    }

    /**
     * The right code can take the last attempt while a concurrent wrong one finds none left and
     * locks the subject; the right code still signs the user in, and that sign-in ends the lock
     * (#84, note 1). Nine wrong codes, then the right one and a wrong one in lockstep.
     */
    public function testARightCodeThatRacesTheLockingWrongCodeLeavesTheSubjectUnlocked(): void
    {
        $enrollment = $this->enroll('user:4');
        foreach ($this->wrongCodes($enrollment, 9) as $wrong) {
            self::assertFalse($this->twoFactor->verify('user:4', $wrong));
        }

        $results = $this->concurrently([
            fn (): bool => $this->twoFactor->verify('user:4', $this->code($enrollment)),
            fn (): bool => $this->twoFactor->verify('user:4', $this->wrongCodes($enrollment, 10)[9]),
        ]);

        self::assertSame([true, false], $results, 'The right code took the last attempt.');
        self::assertNull($this->twoFactor->lockedUntil('user:4'), 'A subject that just signed in is not locked.');
        $this->assertFailedAttempts('user:4', 0);
    }

    /** The same race for a recovery code: the lock lands after it took the last attempt and before it is spent. */
    public function testARecoveryCodeThatRacesTheLockingWrongCodeLeavesTheSubjectUnlocked(): void
    {
        $enrollment = $this->twoFactor->enable('user:6', 'user:6');
        $codes = $this->twoFactor->confirm('user:6', $this->code($enrollment));
        self::assertIsArray($codes);
        foreach (range(1, 9) as $guess) {
            self::assertFalse($this->twoFactor->useRecoveryCode('user:6', sprintf('QAQA-QAQA-QAQA-%04d', $guess)));
        }
        // Clock reads of useRecoveryCode(): the reservation, then the write that spends the code.
        $this->interruptAt(2, fn () => self::assertFalse($this->twoFactor->useRecoveryCode('user:6', 'QAQA-QAQA-QAQA-0010')));

        self::assertTrue($this->twoFactor->useRecoveryCode('user:6', $codes[0]));

        self::assertNull($this->interrupt, 'The wrong code ran between the reservation and the write.');
        self::assertNull($this->twoFactor->lockedUntil('user:6'), 'A subject that just signed in is not locked.');
        $this->assertFailedAttempts('user:6', 0);
        self::assertSame(count($codes) - 1, $this->twoFactor->remainingRecoveryCodes('user:6'));
    }

    /**
     * A lock taken by another request between complete()'s lock check and its code check
     * answers 429, like a lock seen up front, and leaves the challenge its attempt (#84, note 2).
     */
    public function testALockTakenAfterTheLockCheckAnswers429AndKeepsTheChallengeAttempt(): void
    {
        $enrollment = $this->enroll('user:5');
        $login = new TwoFactorLogin(new class () implements LoginTokenIssuer {
            public function issueLoginToken(string $subject, array $abilities = ['*']): array
            {
                return ['access_token' => 'token:' . $subject];
            }
        }, $this->twoFactor, maxAttempts: 5);
        foreach ($this->wrongCodes($enrollment, 9) as $wrong) {
            self::assertFalse($this->twoFactor->verify('user:5', $wrong));
        }
        $first = $login->issueLoginToken('user:5')['challenge_token'];
        $second = $login->issueLoginToken('user:5')['challenge_token'];
        self::assertIsString($first);
        self::assertIsString($second);
        $wrong = $this->wrongCodes($enrollment, 11);

        // Both pass the lock check; the first takes the last attempt and locks, the second finds none.
        $results = $this->concurrently([
            fn (): array => $login->complete($first, $wrong[9]),
            fn (): array => $login->complete($second, $wrong[10]),
        ]);

        self::assertInstanceOf(ValidationException::class, $results[0], 'The code that was checked is wrong: 422.');
        self::assertInstanceOf(TwoFactorLockedException::class, $results[1]);
        self::assertSame(429, $results[1]->status);
        self::assertSame(900, $results[1]->retryAfter);
        self::assertSame($this->now + 900, $this->twoFactor->lockedUntil('user:5'));
        self::assertSame([1, 0], [$this->challengeAttempts($first), $this->challengeAttempts($second)], 'Only the checked code spends a challenge attempt.');
    }

    /**
     * Runs the calls in lockstep: each one runs until its next clock read, then the next one does.
     *
     * @param list<\Closure(): mixed> $calls
     * @return list<mixed> what each call returned or threw
     */
    private function concurrently(array $calls): array
    {
        $databases = $this->database->databases;
        $fibers = array_map(static fn (\Closure $call): \Fiber => new \Fiber(static function () use ($call, $databases): mixed {
            try {
                return $call();
            } finally {
                $databases->releaseCurrent();
            }
        }), $calls);
        $results = [];
        $this->interleave = true;
        try {
            foreach ($fibers as $index => $fiber) {
                $this->step($fiber, $index, $results, start: true);
            }
            do {
                $running = false;
                foreach ($fibers as $index => $fiber) {
                    if ($fiber->isSuspended()) {
                        $this->step($fiber, $index, $results, start: false);
                        $running = true;
                    }
                }
            } while ($running);
        } finally {
            $this->interleave = false;
        }
        ksort($results);
        return array_values($results);
    }

    /** @param array<int, mixed> $results */
    private function step(\Fiber $fiber, int $index, array &$results, bool $start): void
    {
        try {
            $start ? $fiber->start() : $fiber->resume();
            if ($fiber->isTerminated()) {
                $results[$index] = $fiber->getReturn();
            }
        } catch (\Throwable $thrown) {
            $results[$index] = $thrown;
        }
    }

    private function enroll(string $subject): TotpEnrollment
    {
        $enrollment = $this->twoFactor->enable($subject, $subject);
        self::assertIsArray($this->twoFactor->confirm($subject, $this->code($enrollment)));
        $this->now += 30;
        return $enrollment;
    }

    /** @return list<string> distinct codes that no step of the verification window accepts */
    private function wrongCodes(TotpEnrollment $enrollment, int $count): array
    {
        $valid = [$this->code($enrollment, -30), $this->code($enrollment), $this->code($enrollment, 30)];
        $codes = [];
        for ($candidate = 100_000; count($codes) < $count; $candidate += 7_919) {
            $code = sprintf('%06d', $candidate % 1_000_000);
            if (!in_array($code, $valid, true) && !in_array($code, $codes, true)) {
                $codes[] = $code;
            }
        }
        return $codes;
    }

    private function code(TotpEnrollment $enrollment, int $offset = 0): string
    {
        return TOTP::createFromSecret($enrollment->secret, new UnixClock($this->store))->at($this->now + $offset);
    }

    /** Runs `$interrupt` inside the `$read`-th clock read from now: another request at that point. */
    private function interruptAt(int $read, \Closure $interrupt): void
    {
        $this->readsBeforeInterrupt = $read;
        $this->interrupt = $interrupt;
    }

    private function assertFailedAttempts(string $subject, int $expected): void
    {
        $rows = $this->store->db()->select(['failed_attempts'])->from('two_factor_credentials')->where('subject', $subject)->fetchAll();
        self::assertSame($expected, TwoFactorStore::int($rows[0]['failed_attempts'] ?? null));
    }

    private function challengeAttempts(string $token): int
    {
        $challenge = $this->store->challenge('login', $token);
        self::assertNotNull($challenge, 'The challenge is still usable.');
        return $challenge['attempts'];
    }
}
