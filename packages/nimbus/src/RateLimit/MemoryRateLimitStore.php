<?php

declare(strict_types=1);

namespace Nimbus\RateLimit;

/**
 * Token buckets in the memory of one process, at most `$maxBuckets` of them.
 *
 * The buckets are kept in least-recently-used order. When the store is full, a new key drops
 * the idle buckets (unused for `$idleTtlSeconds`) and, when there are not enough of them, the
 * least recently used ones, so a new client always gets a bucket. Each pass frees at least 1/64
 * of the store, which keeps a flood of new keys at a constant cost per request.
 */
final class MemoryRateLimitStore implements RateLimitStore
{
    /** @var array<string, array{tokens: float, updatedAt: float}> least recently used first */
    private array $buckets = [];

    private float $warnedAt = -INF;

    public function __construct(
        private readonly int $maxBuckets = 65_536,
        private readonly float $idleTtlSeconds = 300.0,
    ) {
        if ($maxBuckets < 1 || $idleTtlSeconds <= 0) {
            throw new \InvalidArgumentException('Memory rate-limit store configuration is invalid.');
        }
    }

    public function consume(
        string $key,
        int $requestsPerSecond,
        int $capacity,
        float $now,
    ): RateLimitDecision {
        $bucket = $this->buckets[$key] ?? null;
        if ($bucket !== null) {
            // Written back below, at the end: the most recently used bucket is always the last.
            unset($this->buckets[$key]);
        } else {
            if (count($this->buckets) >= $this->maxBuckets) {
                $this->evict($now);
            }
            $bucket = ['tokens' => (float) $capacity, 'updatedAt' => $now];
        }

        $elapsed = max(0.0, $now - $bucket['updatedAt']);
        $tokens = min((float) $capacity, $bucket['tokens'] + ($elapsed * $requestsPerSecond));
        if ($tokens < 1.0) {
            $this->buckets[$key] = ['tokens' => $tokens, 'updatedAt' => $now];
            $retry = max(1, (int) ceil((1.0 - $tokens) / $requestsPerSecond));
            return new RateLimitDecision(false, $capacity, 0, $retry);
        }

        $remaining = $tokens - 1.0;
        $this->buckets[$key] = ['tokens' => $remaining, 'updatedAt' => $now];
        return new RateLimitDecision(true, $capacity, (int) floor($remaining));
    }

    /** Frees room at the least recently used end: every idle bucket there, and at least a batch. */
    private function evict(float $now): void
    {
        $threshold = $now - $this->idleTtlSeconds;
        $batch = max(1, intdiv($this->maxBuckets, 64));
        $evicted = [];
        $inUse = 0;
        foreach ($this->buckets as $key => $bucket) {
            $idle = $bucket['updatedAt'] < $threshold;
            if (!$idle && count($evicted) >= $batch) {
                break;
            }
            $evicted[] = $key;
            $inUse += $idle ? 0 : 1;
        }
        foreach ($evicted as $key) {
            unset($this->buckets[$key]);
        }
        if ($inUse > 0 && $now - $this->warnedAt >= 60.0) {
            $this->warnedAt = $now;
            error_log(sprintf(
                'Nimbus MemoryRateLimitStore: the store is full (%d buckets), so %d buckets still in use were '
                    . 'dropped to admit new keys. Raise maxBuckets if this is regular traffic.',
                $this->maxBuckets,
                $inUse,
            ));
        }
    }
}
