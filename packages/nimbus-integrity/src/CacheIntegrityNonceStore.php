<?php

declare(strict_types=1);

namespace Nimbus\Integrity;

use Nimbus\Cache\Repository;

/**
 * Nonces in a cache repository. A nonce is spent with the cache's atomic `add()` of a "used"
 * marker, so over a shared store (`RedisCacheStore`) two requests that race with the same nonce
 * cannot both get it, also on different servers. Over the default `MemoryStore`, the nonces only
 * exist in the worker that issued them.
 */
final readonly class CacheIntegrityNonceStore implements IntegrityNonceStore
{
    private const string PREFIX = 'nimbus-integrity:nonce:';

    public function __construct(private Repository $cache)
    {
    }

    public function put(string $key, string $purpose, ?string $binding, int $expiresAt, int $ttlSeconds): bool
    {
        $this->cache->put(self::PREFIX . $key, [
            'purpose' => $purpose,
            'binding' => $binding,
            'expires' => $expiresAt,
        ], $ttlSeconds);
        return true;
    }

    public function find(string $key): ?array
    {
        $record = $this->cache->get(self::PREFIX . $key);
        if (!is_array($record) || !is_string($record['purpose'] ?? null) || !is_int($record['expires'] ?? null)) {
            return null;
        }
        $binding = $record['binding'] ?? null;
        return ['purpose' => $record['purpose'], 'binding' => is_string($binding) ? $binding : null, 'expires' => $record['expires']];
    }

    public function spend(string $key, int $ttlSeconds): bool
    {
        // The record stays until it expires: the used marker is what refuses a second use, so a
        // request that races this one fails here, not on a read that came before a delete.
        return $this->cache->add(self::PREFIX . $key . ':used', true, max(1, $ttlSeconds));
    }
}
