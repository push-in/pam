<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Nimbus\Cache\Repository;

/**
 * One-time challenges for integrity checks. The app puts the nonce in the request it protects,
 * hashes that request into the Play Integrity `requestHash` or the App Attest `clientDataHash`,
 * and the server consumes the nonce once when the request arrives.
 *
 * A nonce is 32 bytes from `random_bytes()`, base64url without padding (43 characters). Only its
 * SHA-256 reaches the store, with the SHA-256 of its purpose and binding, so a dump of the store
 * holds no usable nonce. `$purpose` (for example `login`, `payment`) keeps a nonce issued for one
 * action from being spent on another, and the optional `$binding` (a session or user id) keeps it
 * to the caller it was issued to.
 *
 * The store must be one that every worker sees (`IntegrityNonceStore`): a `Repository` is used
 * through `CacheIntegrityNonceStore`.
 */
final readonly class IntegrityNonces
{
    private IntegrityNonceStore $store;

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param (\Closure(): int)|null $clock Unix seconds; `time()` by default. */
    public function __construct(
        IntegrityNonceStore|Repository $store,
        private int $ttlSeconds = 300,
        ?\Closure $clock = null,
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('The nonce TTL must be at least one second.');
        }
        $this->store = $store instanceof Repository ? new CacheIntegrityNonceStore($store) : $store;
        $this->clock = $clock ?? time(...);
    }

    /**
     * A new nonce for `$purpose`, valid once for `$ttlSeconds`.
     *
     * @throws \RuntimeException When the store has no room for it (a shared table full of live
     *                           nonces): rate-limit the route that issues them.
     */
    public function issue(string $purpose, #[\SensitiveParameter] ?string $binding = null): string
    {
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $stored = $this->store->put(
            hash('sha256', $nonce),
            hash('sha256', $purpose),
            $binding === null ? null : hash('sha256', $binding),
            ($this->clock)() + $this->ttlSeconds,
            $this->ttlSeconds,
        );
        if (!$stored) {
            throw new \RuntimeException('The integrity nonce store is full of unexpired nonces; no nonce was issued.');
        }
        return $nonce;
    }

    /**
     * Spends a nonce: true once for a nonce issued for `$purpose` (and `$binding`, when it was
     * issued with one) that has not expired; false for an unknown, expired, reused or foreign one.
     * A nonce refused for its purpose or binding is not spent.
     */
    public function consume(
        #[\SensitiveParameter] string $nonce,
        string $purpose,
        #[\SensitiveParameter] ?string $binding = null,
    ): bool {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $nonce) !== 1) {
            return false;
        }
        $key = hash('sha256', $nonce);
        $record = $this->store->find($key);
        if ($record === null || !hash_equals($record['purpose'], hash('sha256', $purpose))) {
            return false;
        }
        $remaining = $record['expires'] - ($this->clock)();
        if ($remaining <= 0) {
            return false;
        }
        $expected = $record['binding'];
        if ($expected !== null && ($binding === null || !hash_equals($expected, hash('sha256', $binding)))) {
            return false;
        }
        return $this->store->spend($key, $remaining);
    }
}
