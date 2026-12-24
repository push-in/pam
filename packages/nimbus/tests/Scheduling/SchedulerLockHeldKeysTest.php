<?php

declare(strict_types=1);

namespace Nimbus\Tests\Scheduling;

use Arcano\ORM\ORM;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Scheduling\CacheSchedulerLock;
use Nimbus\Scheduling\DatabaseSchedulerLock;
use Nimbus\Scheduling\MemorySchedulerLock;
use Nimbus\Scheduling\Schedule;
use Nimbus\Scheduling\Scheduler;
use Nimbus\Scheduling\SchedulerLock;
use Nimbus\Tests\Jobs\QueueDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Board #1108: the Scheduler never releases its minute claims, so a lock that remembered every
 * key it took grew for the whole life of a task worker (~16 MiB a day with 20 tasks). What a
 * lock keeps for release() now ends when the claim expires, and it is swept at most once a
 * minute: runDue() claims every due task in the same second, so a sweep per claim cost
 * tasks × held claims (~0.8 s a minute with 500 tasks).
 */
#[CoversClass(CacheSchedulerLock::class)]
#[CoversClass(DatabaseSchedulerLock::class)]
#[CoversClass(MemorySchedulerLock::class)]
final class SchedulerLockHeldKeysTest extends TestCase
{
    private const int TASKS = 20;

    /** 2027-01-15 03:00:00 UTC. */
    private int $now = 1_800_000_000 - (1_800_000_000 % 86_400) + 3 * 3_600;

    private ?QueueDatabase $database = null;

    protected function tearDown(): void
    {
        $this->database?->drop();
    }

    public function testTheCacheLockKeepsAboutAnHourOfClaimsPerTask(): void
    {
        $lock = new CacheSchedulerLock(new Repository(new MemoryStore(clock: $this->clock())), clock: $this->clock());

        $this->assertHeldKeysStayBounded($lock, 'locks');
    }

    public function testTheDatabaseLockKeepsAboutAnHourOfClaimsPerTask(): void
    {
        $lock = new DatabaseSchedulerLock($this->database()->databases, clock: $this->clock());

        $this->assertHeldKeysStayBounded($lock, 'tokens');
    }

    public function testTheMemoryLockKeepsAboutAnHourOfClaimsPerTask(): void
    {
        $this->assertHeldKeysStayBounded(new MemorySchedulerLock($this->clock()), 'held');
    }

    public function testTheCacheLockSweepsExpiredClaimsAtMostOnceAMinute(): void
    {
        $lock = new CacheSchedulerLock(new Repository(new MemoryStore(clock: $this->clock())), clock: $this->clock());

        $this->assertSweepsAtMostOnceAMinute($lock, 'locks');
    }

    public function testTheDatabaseLockSweepsExpiredClaimsAtMostOnceAMinute(): void
    {
        $lock = new DatabaseSchedulerLock($this->database()->databases, clock: $this->clock());

        $this->assertSweepsAtMostOnceAMinute($lock, 'tokens');
    }

    public function testTheMemoryLockSweepsExpiredClaimsAtMostOnceAMinute(): void
    {
        $this->assertSweepsAtMostOnceAMinute(new MemorySchedulerLock($this->clock()), 'held');
    }

    public function testTheMemoryLockFreesAKeyThatExpiredBetweenSweeps(): void
    {
        $lock = new MemorySchedulerLock($this->clock());
        self::assertTrue($lock->acquire('sync:running', 10));
        self::assertFalse($lock->acquire('sync:running', 10));

        $this->now += 30;

        self::assertTrue($lock->acquire('sync:running', 10), 'An expired key is free before the next sweep.');
        self::assertFalse($lock->acquire('sync:running', 10));
    }

    public function testTheCacheLockDoesNotReleaseAnExpiredLockTakenOverByAnotherOwner(): void
    {
        $cache = new Repository(new MemoryStore(clock: $this->clock()));
        $first = new CacheSchedulerLock($cache, clock: $this->clock());
        $second = new CacheSchedulerLock($cache, clock: $this->clock());

        $this->assertReleaseOnlyFreesItsOwnLock($first, $second, new CacheSchedulerLock($cache, clock: $this->clock()));
    }

    public function testTheDatabaseLockDoesNotReleaseAnExpiredLockTakenOverByAnotherOwner(): void
    {
        $databases = $this->database()->databases;
        $first = new DatabaseSchedulerLock($databases, clock: $this->clock());
        $second = new DatabaseSchedulerLock($databases, clock: $this->clock());

        $this->assertReleaseOnlyFreesItsOwnLock($first, $second, new DatabaseSchedulerLock($databases, clock: $this->clock()));
    }

    /** Two hours and ten minutes of 20 tasks due every minute, ticked as a task worker does. */
    private function assertHeldKeysStayBounded(SchedulerLock $lock, string $property): void
    {
        $runs = 0;
        $schedule = new Schedule();
        for ($task = 0; $task < self::TASKS; $task++) {
            $schedule->call(static function () use (&$runs): void {
                ++$runs;
            })->everyMinute()->name('task-' . $task);
        }
        $scheduler = new Scheduler($schedule, $lock, $this->clock());

        $minutes = 2 * 60 + 10;
        $peak = 0;
        for ($minute = 0; $minute < $minutes; $minute++) {
            $scheduler->runDue();
            $peak = max($peak, self::held($lock, $property));
            $this->now += 60;
        }

        self::assertSame(self::TASKS * $minutes, $runs, 'Every task still runs once per minute.');
        // A claim lasts an hour: 60 minutes of claims per task, plus the minute being claimed.
        self::assertLessThanOrEqual(self::TASKS * 61, $peak);
        self::assertGreaterThanOrEqual(self::TASKS * 60, $peak, 'Live claims are kept.');
    }

    /** An expired claim stays until the next sweep, a minute after the previous one. */
    private function assertSweepsAtMostOnceAMinute(SchedulerLock $lock, string $property): void
    {
        self::assertTrue($lock->acquire('short', 1));
        $this->now += 30;
        self::assertTrue($lock->acquire('second', 3_600));
        self::assertSame(2, self::held($lock, $property), 'No sweep 30 s after the last one.');

        $this->now += 30;
        self::assertTrue($lock->acquire('third', 3_600));
        self::assertSame(2, self::held($lock, $property), 'A minute later the expired claim is swept.');
    }

    /** As `withoutOverlapping()` after a run that outlived its lock. */
    private function assertReleaseOnlyFreesItsOwnLock(
        SchedulerLock $first,
        SchedulerLock $second,
        SchedulerLock $third,
    ): void {
        self::assertTrue($first->acquire('sync:running', 60));
        $this->now += 120;
        self::assertTrue($second->acquire('sync:running', 600), 'An expired lock is taken over.');
        self::assertTrue($first->acquire('other', 60), 'The first holder forgets its expired lock.');

        $first->release('sync:running');

        self::assertFalse($third->acquire('sync:running', 60), 'The new owner still holds the lock.');
        $second->release('sync:running');
        self::assertTrue($third->acquire('sync:running', 60));
    }

    private static function held(SchedulerLock $lock, string $property): int
    {
        $held = (fn (): mixed => $this->{$property})->call($lock);
        self::assertIsArray($held);
        return count($held);
    }

    private function database(): QueueDatabase
    {
        if (!class_exists(ORM::class)) {
            self::markTestSkipped('pushinbr/arcano is not installed.');
        }
        return $this->database = QueueDatabase::create();
    }

    private function clock(): \Closure
    {
        return fn (): int => $this->now;
    }
}
