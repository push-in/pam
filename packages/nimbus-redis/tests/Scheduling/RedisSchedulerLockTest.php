<?php

declare(strict_types=1);

namespace Nimbus\Tests\Scheduling;

use Nimbus\Scheduling\RedisSchedulerLock;
use Nimbus\Tests\Cache\FakeRedis;
use Nimbus\Tests\Redis\SocketConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RedisSchedulerLock::class)]
final class RedisSchedulerLockTest extends TestCase
{
    /** 2027-01-15 03:00:00 UTC. */
    private int $now = 1_800_000_000 - (1_800_000_000 % 86_400) + 3 * 3_600;

    /**
     * Board #1108: the Scheduler never releases its minute claims; the lock keeps the RedisLock
     * of a claim only until it expires, not for the whole life of the task worker.
     */
    public function testTheLockKeepsAboutAnHourOfClaimsPerTask(): void
    {
        $tasks = 20;
        $lock = new RedisSchedulerLock(new FakeRedis(), clock: fn (): int => $this->now);

        $peak = 0;
        // As Scheduler::runDue() claims each minute of each task: a key per minute, an hour long.
        for ($minute = 0; $minute < 2 * 60 + 10; $minute++) {
            for ($task = 0; $task < $tasks; $task++) {
                self::assertTrue($lock->acquire('nimbus:schedule:task-' . $task . ':' . intdiv($this->now, 60), 3_600));
            }
            $held = (fn (): mixed => $this->locks)->call($lock);
            self::assertIsArray($held);
            $peak = max($peak, count($held));
            $this->now += 60;
        }

        self::assertLessThanOrEqual($tasks * 61, $peak);
        self::assertGreaterThanOrEqual($tasks * 60, $peak, 'Live claims are kept.');
    }

    public function testExpiredLocksAreSweptAtMostOnceAMinute(): void
    {
        $lock = new RedisSchedulerLock(new FakeRedis(), 'p:', fn (): int => $this->now);
        $held = fn (): int => count((fn (): array => $this->locks)->call($lock));

        self::assertTrue($lock->acquire('short', 1));
        $this->now += 30;
        self::assertTrue($lock->acquire('second', 3_600));
        self::assertSame(2, $held(), 'No sweep 30 s after the last one.');

        $this->now += 30;
        self::assertTrue($lock->acquire('third', 3_600));
        self::assertSame(2, $held(), 'A minute later the expired lock is swept.');
    }

    public function testReleasingAnExpiredLockBeforeTheSweepDoesNothing(): void
    {
        $redis = new FakeRedis();
        $lock = new RedisSchedulerLock($redis, 'p:', fn (): int => $this->now);

        self::assertTrue($lock->acquire('sync:running', 10));
        $this->now += 30;
        // The fake has no expiry: the key is still there, as if another owner had taken it over.
        $lock->release('sync:running');

        self::assertSame(1, $redis->command(['DEL', 'p:sync:running']), 'An expired lock is not released.');
    }

    public function testReleasingAForgottenExpiredLockDoesNothing(): void
    {
        $redis = new FakeRedis();
        $lock = new RedisSchedulerLock($redis, 'p:', fn (): int => $this->now);

        self::assertTrue($lock->acquire('sync:running', 60));
        $this->now += 120;
        self::assertTrue($lock->acquire('other', 60), 'acquire() forgets the expired lock.');
        // The fake has no expiry: the key is still there, as if another owner had taken it over.
        $lock->release('sync:running');

        self::assertSame(1, $redis->command(['DEL', 'p:sync:running']), 'A forgotten lock is not released.');
    }

    public function testTheRedisLockIsSharedAndOwned(): void
    {
        $host = getenv('NIMBUS_TEST_REDIS');
        if (!is_string($host) || $host === '') {
            self::markTestSkipped('Set NIMBUS_TEST_REDIS=host:port to run against Redis.');
        }
        $prefix = 'nimbus:test:' . bin2hex(random_bytes(6)) . ':';
        $first = new RedisSchedulerLock(new SocketConnection($host), $prefix);
        $second = new RedisSchedulerLock(new SocketConnection($host), $prefix);

        self::assertTrue($first->acquire('report', 60));
        self::assertFalse($second->acquire('report', 60));
        $second->release('report');
        self::assertFalse($second->acquire('report', 60));
        $first->release('report');
        self::assertTrue($second->acquire('report', 60));
        $second->release('report');
    }
}
