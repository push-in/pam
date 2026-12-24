<?php

declare(strict_types=1);

namespace Nimbus\Scheduling;

/**
 * A lock inside one PHP process: enough for tests and for a single scheduler
 * worker (`--task-workers 1`). Use RedisSchedulerLock or DatabaseSchedulerLock
 * when more than one worker or server ticks.
 */
final class MemorySchedulerLock implements SchedulerLock
{
    /** @var array<string, int> Expiry of each held key. */
    private array $held = [];

    /** @var \Closure(): int */
    private readonly \Closure $clock;

    private ?int $prunedAt = null;

    /** @param (\Closure(): int)|null $clock Seconds since the epoch; defaults to time(). */
    public function __construct(?\Closure $clock = null)
    {
        $this->clock = $clock ?? time(...);
    }

    public function acquire(string $key, int $seconds): bool
    {
        $now = ($this->clock)();
        $this->forgetExpired($now);
        if (($this->held[$key] ?? $now) > $now) {
            return false;
        }
        $this->held[$key] = $now + max(1, $seconds);
        return true;
    }

    public function release(string $key): void
    {
        unset($this->held[$key]);
    }

    /**
     * Once a minute at most: the Scheduler claims every due task in the same second, and a
     * sweep per claim would cost tasks × held claims each minute. A key that expired since
     * the last sweep is free all the same; acquire() compares its expiry.
     */
    private function forgetExpired(int $now): void
    {
        if ($this->prunedAt !== null && $now >= $this->prunedAt && $now - $this->prunedAt < 60) {
            return;
        }
        $this->prunedAt = $now;
        foreach ($this->held as $heldKey => $expiresAt) {
            if ($expiresAt <= $now) {
                unset($this->held[$heldKey]);
            }
        }
    }
}
