<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

/**
 * Where `IntegrityNonces` keeps its nonces. Every worker (and every server) that spends a nonce
 * must see the store that issued it: `SharedTableIntegrityNonceStore` for the workers of one PAM
 * server, `CacheIntegrityNonceStore` over a shared cache (Redis) for several servers.
 *
 * Keys are the SHA-256 of a nonce (64 hex characters); purposes and bindings arrive hashed too,
 * so a store never holds a usable nonce.
 */
interface IntegrityNonceStore
{
    /**
     * Keeps a new nonce for `$ttlSeconds`, until `$expiresAt` (Unix seconds); `$binding` is null
     * for an unbound nonce. False when the store has no room for it.
     */
    public function put(string $key, string $purpose, ?string $binding, int $expiresAt, int $ttlSeconds): bool;

    /**
     * The nonce as `put()` stored it, or null when it is unknown or already spent.
     *
     * @return array{purpose: string, binding: ?string, expires: int}|null
     */
    public function find(string $key): ?array;

    /**
     * Spends the nonce: true for exactly one caller, also when several workers race with the
     * same key; false once it was spent. `$ttlSeconds` is what remains of its life.
     */
    public function spend(string $key, int $ttlSeconds): bool;
}
