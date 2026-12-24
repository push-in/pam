<?php

declare(strict_types=1);

namespace Nimbus\Scheduling;

use Nimbus\Cache\Lock;
use Nimbus\Cache\Repository;

/**
 * The scheduler lock over the application cache (`Repository::lock()`): the Redis store
 * shares it across servers, as `Cache::lock()` does for application code.
 *
 * The Scheduler never releases its minute claims, so the lock of a key is kept only until
 * it expires: acquire() forgets the expired ones, and a long-lived task worker holds about
 * an hour of claims per task instead of every claim it ever made.
 */
final class CacheSchedulerLock implements SchedulerLock
{
    /** @var array<string, array{Lock, int}> The lock of each key this instance holds, with its expiry. */
    private array $locks = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param (\Closure(): int)|null $clock Seconds since the epoch; defaults to time(). */
    public function __construct(
        private readonly Repository $cache,
        private readonly string $prefix = 'schedule:',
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
        $lock = $this->cache->lock($this->prefix . $key, $seconds);
        if (!$lock->acquire()) {
            return false;
        }
        $this->locks[$key] = [$lock, $now + $seconds];
        return true;
    }

    public function release(string $key): void
    {
        $lock = $this->locks[$key][0] ?? null;
        unset($this->locks[$key]);
        $lock?->release();
    }
}
