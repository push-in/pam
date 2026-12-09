<?php

declare(strict_types=1);

namespace Nimbus\Idempotency;

/**
 * A store that can reserve a key while the first request with it runs, so a
 * repeat that arrives meanwhile is refused instead of running the handler
 * again. `IdempotencyMiddleware` uses it when its store implements it.
 */
interface IdempotencyLock
{
    /**
     * Reserves `$key` atomically for at most `$leaseSeconds`, so a worker that
     * dies mid-request does not hold the key forever. Returns the token that
     * releases the reservation, or null when another request holds the key.
     */
    public function acquire(string $key, int $leaseSeconds): ?string;

    /** Releases the reservation of `$key` if `$token` still holds it. */
    public function release(string $key, string $token): void;
}
