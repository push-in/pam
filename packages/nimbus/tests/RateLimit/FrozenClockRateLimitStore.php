<?php

declare(strict_types=1);

namespace Nimbus\Tests\RateLimit;

use Nimbus\RateLimit\MemoryRateLimitStore;
use Nimbus\RateLimit\RateLimitDecision;
use Nimbus\RateLimit\RateLimitStore;

/**
 * A MemoryRateLimitStore that sees every request at the same instant, so a test sending many
 * requests counts exactly the burst, and that records the keys it was asked for.
 */
final class FrozenClockRateLimitStore implements RateLimitStore
{
    /** @var array<string, int> requests per key, in order of first use */
    public array $keys = [];

    private readonly MemoryRateLimitStore $store;

    public function __construct(private readonly float $now = 1_000.0)
    {
        $this->store = new MemoryRateLimitStore();
    }

    public function consume(string $key, int $requestsPerSecond, int $capacity, float $now): RateLimitDecision
    {
        $this->keys[$key] = ($this->keys[$key] ?? 0) + 1;
        return $this->store->consume($key, $requestsPerSecond, $capacity, $this->now);
    }
}
