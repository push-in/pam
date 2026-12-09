<?php

declare(strict_types=1);

namespace Nimbus\Cache;

/**
 * A store that counts fixed windows atomically, so concurrent requests cannot read the
 * same count before any of them adds to it. `RateLimiter` uses it when the cache store
 * implements it.
 */
interface WindowCounter
{
    /**
     * Adds `$by` to the counter at `$key` in one step and returns the new value. The first
     * increment creates the counter with a lifetime of `$seconds`; later ones never extend it.
     */
    public function incrementWindow(string $key, int $by, int $seconds): int;
}
