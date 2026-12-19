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
 * SHA-256 is used as a cache key, so a cache dump holds no usable nonce. `$purpose` (for example
 * `login`, `payment`) keeps a nonce issued for one action from being spent on another, and the
 * optional `$binding` (a session or user id) keeps it to the caller it was issued to.
 *
 * A nonce is spent with the cache's atomic `add()`: with a shared store (Redis), two requests that
 * race with the same nonce cannot both get it, also on different workers.
 */
final readonly class IntegrityNonces
{
    private const string PREFIX = 'nimbus-integrity:nonce:';

    /** @var \Closure(): int */
    private \Closure $clock;

    /** @param (\Closure(): int)|null $clock Unix seconds; `time()` by default. */
    public function __construct(
        private Repository $cache,
        private int $ttlSeconds = 300,
        ?\Closure $clock = null,
    ) {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException('The nonce TTL must be at least one second.');
        }
        $this->clock = $clock ?? time(...);
    }

    /** A new nonce for `$purpose`, valid once for `$ttlSeconds`. */
    public function issue(string $purpose, #[\SensitiveParameter] ?string $binding = null): string
    {
        $nonce = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $this->cache->put(self::PREFIX . hash('sha256', $nonce), [
            'purpose' => $purpose,
            'binding' => $binding === null ? null : hash('sha256', $binding),
            'expires' => ($this->clock)() + $this->ttlSeconds,
        ], $this->ttlSeconds);
        return $nonce;
    }

    /**
     * Spends a nonce: true once for a nonce issued for `$purpose` (and `$binding`, when it was
     * issued with one) that has not expired; false for an unknown, expired, reused or foreign one.
     */
    public function consume(
        #[\SensitiveParameter] string $nonce,
        string $purpose,
        #[\SensitiveParameter] ?string $binding = null,
    ): bool {
        if (preg_match('/^[A-Za-z0-9_-]{43}$/D', $nonce) !== 1) {
            return false;
        }
        $key = self::PREFIX . hash('sha256', $nonce);
        $record = $this->cache->get($key);
        if (!is_array($record) || !is_int($record['expires'] ?? null) || ($record['purpose'] ?? null) !== $purpose) {
            return false;
        }
        $remaining = $record['expires'] - ($this->clock)();
        if ($remaining <= 0) {
            return false;
        }
        $expected = $record['binding'] ?? null;
        if ($expected !== null && (!is_string($expected) || $binding === null || !hash_equals($expected, hash('sha256', $binding)))) {
            return false;
        }
        // The record stays until it expires: the used marker is what refuses a second use, so a
        // request that races this one fails here, not on a read that came before the delete.
        return $this->cache->add($key . ':used', true, $remaining);
    }
}
