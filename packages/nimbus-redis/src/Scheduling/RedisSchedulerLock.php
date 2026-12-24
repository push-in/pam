<?php

declare(strict_types=1);

namespace Nimbus\Scheduling;

use Nimbus\Redis\Connection;
use Nimbus\Redis\RedisLock;

/**
 * A lock shared by every server through Redis (`RedisLock`: `SET NX EX`, released by owner only).
 *
 * The Scheduler never releases its minute claims, so the lock of a key is kept only until
 * it expires: at most once a minute, acquire() forgets the expired ones, and a long-lived
 * task worker holds about an hour of claims per task instead of every claim it ever made.
 */
final class RedisSchedulerLock implements SchedulerLock
{
    /** @var array<string, array{RedisLock, int}> The lock of each key this instance holds, with its expiry. */
    private array $locks = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    private ?int $prunedAt = null;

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
        $this->forgetExpired($now);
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
        [$lock, $expiresAt] = $this->locks[$key] ?? [null, 0];
        if ($lock === null) {
            return;
        }
        unset($this->locks[$key]);
        if ($expiresAt > ($this->clock)()) {
            $lock->release();
        }
    }

    /**
     * Once a minute at most: the Scheduler claims every due task in the same second, and a
     * sweep per claim would cost tasks × held claims each minute.
     */
    private function forgetExpired(int $now): void
    {
        if ($this->prunedAt !== null && $now >= $this->prunedAt && $now - $this->prunedAt < 60) {
            return;
        }
        $this->prunedAt = $now;
        foreach ($this->locks as $heldKey => [, $expiresAt]) {
            if ($expiresAt <= $now) {
                unset($this->locks[$heldKey]);
            }
        }
    }
}
