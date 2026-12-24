<?php

declare(strict_types=1);

namespace Nimbus\Scheduling;

use Nimbus\Redis\Connection;
use Nimbus\Redis\RedisLock;

/**
 * A lock shared by every server through Redis (`RedisLock`: `SET NX EX`, released by owner only).
 *
 * The Scheduler never releases its minute claims, so the lock of a key is kept only until
 * it expires: acquire() forgets the expired ones, and a long-lived task worker holds about
 * an hour of claims per task instead of every claim it ever made.
 */
final class RedisSchedulerLock implements SchedulerLock
{
    /** @var array<string, array{RedisLock, int}> The lock of each key this instance holds, with its expiry. */
    private array $locks = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock Seconds since the epoch; defaults to time(). */
    public function __construct(
        private readonly Connection $redis,
        private readonly string $prefix = 'nimbus:lock:',
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function acquire(string $key, int $seconds): bool
    {
        $now = ($this->clock)();
        foreach ($this->locks as $heldKey => [, $expiresAt]) {
            if ($expiresAt <= $now) {
                unset($this->locks[$heldKey]);
            }
        }
        $seconds = max(1, $seconds);
        $lock = new RedisLock($this->redis, $key, $seconds, null, $this->prefix);
        if (!$lock->acquire()) {
            return false;
        }
        $this->locks[$key] = [$lock, $now + $seconds];
        return true;
    }

    public function release(string $key): void
    {
        $lock = $this->locks[$key][0] ?? null;
        if ($lock === null) {
            return;
        }
        unset($this->locks[$key]);
        $lock->release();
    }
}
