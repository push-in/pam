<?php

declare(strict_types=1);

namespace Nimbus\QueueDashboard;

use Nimbus\Cache\Store;

/**
 * Per-minute job statistics of each queue (runs, failed runs, total duration), kept in a
 * cache store so every worker sharing the cache adds to the same counters.
 *
 * Recording is cheap: runs are summed in memory per (queue, minute) and written with a
 * few `increment()` calls at most every {@see FLUSH_SECONDS} seconds, when the minute
 * changes, on {@see flush()} and on destruct. Nothing runs in the background, so a worker
 * that stops receiving jobs keeps its last few seconds in memory until one of those.
 * Keys expire after {@see TTL_SECONDS}; reads cover the last {@see WINDOW_MINUTES} minutes.
 *
 * Statistics are best effort: a store failure drops the pending batch and never reaches
 * the job.
 */
final class QueueStats
{
    public const int WINDOW_MINUTES = 60;
    public const int FLUSH_SECONDS = 5;
    public const int TTL_SECONDS = 7_200;

    /** @var array<string, array<int, array{processed: int, failed: int, ms: float}>> By queue, then minute start. */
    private array $pending = [];
    private ?int $pendingMinute = null;
    private ?int $lastFlush = null;
    /** @var \Closure(): int */
    private readonly \Closure $clock;

    /** @param ?\Closure(): int $clock Seconds since the epoch; defaults to time(). */
    public function __construct(
        private readonly Store $store,
        private readonly string $prefix = 'nimbus:queue-stats',
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? time(...);
    }

    public function __destruct()
    {
        $this->flush();
    }

    /** Adds one job run. `$failed` is true when the run did not complete (exception, retry or dead letter). */
    public function record(string $queue, bool $failed, float $milliseconds): void
    {
        $now = ($this->clock)();
        $minute = $now - $now % 60;
        $this->lastFlush ??= $now;
        // Everything pending belongs to one minute: a new minute writes the previous one first.
        if ($this->pendingMinute !== null && $this->pendingMinute !== $minute) {
            $this->flush();
        }
        $this->pendingMinute = $minute;
        $entry = $this->pending[$queue][$minute] ?? ['processed' => 0, 'failed' => 0, 'ms' => 0.0];
        $entry['processed']++;
        $entry['failed'] += $failed ? 1 : 0;
        $entry['ms'] += max(0.0, $milliseconds);
        $this->pending[$queue][$minute] = $entry;
        if ($now - $this->lastFlush >= self::FLUSH_SECONDS) {
            $this->flush();
        }
    }

    /** Writes the runs summed in memory to the store. */
    public function flush(): void
    {
        $pending = $this->pending;
        $this->pending = [];
        $this->pendingMinute = null;
        $this->lastFlush = ($this->clock)();
        try {
            foreach ($pending as $queue => $minutes) {
                foreach ($minutes as $minute => $entry) {
                    $this->add($this->key((string) $queue, $minute, 'p'), $entry['processed']);
                    $this->add($this->key((string) $queue, $minute, 'f'), $entry['failed']);
                    $this->add($this->key((string) $queue, $minute, 'ms'), (int) round($entry['ms']));
                }
            }
        } catch (\Throwable) {
            // Best effort: the batch is dropped rather than retried, which could count it twice.
        }
    }

    /**
     * The last {@see WINDOW_MINUTES} minutes up to `$now`, oldest first. Minutes without
     * runs cost one read; `failed` and `ms` are read only for minutes with runs.
     *
     * @return list<array{t: int, processed: int, failed: int, ms: int}>
     */
    public function series(string $queue, int $now): array
    {
        $current = $now - $now % 60;
        $series = [];
        for ($minute = $current - (self::WINDOW_MINUTES - 1) * 60; $minute <= $current; $minute += 60) {
            $processed = self::int($this->store->get($this->key($queue, $minute, 'p')));
            $failed = 0;
            $ms = 0;
            if ($processed > 0) {
                $failed = min($processed, self::int($this->store->get($this->key($queue, $minute, 'f'))));
                $ms = self::int($this->store->get($this->key($queue, $minute, 'ms')));
            }
            $series[] = ['t' => $minute, 'processed' => $processed, 'failed' => $failed, 'ms' => $ms];
        }
        return $series;
    }

    private function add(string $key, int $amount): void
    {
        if ($amount <= 0) {
            return;
        }
        $this->store->add($key, 0, self::TTL_SECONDS);
        $this->store->increment($key, $amount);
    }

    private function key(string $queue, int $minute, string $field): string
    {
        return "{$this->prefix}:{$queue}:{$minute}:{$field}";
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? max(0, $value) : (is_numeric($value) ? max(0, (int) $value) : 0);
    }
}
