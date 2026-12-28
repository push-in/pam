<?php

declare(strict_types=1);

namespace Nimbus\Mcp\Support;

use DateInterval;
use DateTimeImmutable;
use Nimbus\Cache\Repository;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

/**
 * PSR-16 view of a Nimbus cache repository, under its own key prefix, for the SDK's session
 * store and discovery cache. With `RedisCacheStore` as the store, sessions are shared by every
 * worker and server; with the default `MemoryStore`, by the requests of one worker.
 *
 * Nimbus stores treat null as a miss, so setting null deletes the key. clear() only reports
 * false: flushing the store would drop the application's own cache entries too.
 *
 * @internal
 */
final readonly class CacheAdapter implements CacheInterface
{
    public function __construct(private Repository $cache, private string $prefix = 'nimbus-mcp:')
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($this->key($key)) ?? $default;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $seconds = self::seconds($ttl);
        if ($value === null || ($seconds !== null && $seconds <= 0)) {
            return $this->delete($key);
        }
        $this->cache->put($this->key($key), $value, $seconds);

        return true;
    }

    public function delete(string $key): bool
    {
        $this->cache->forget($this->key($key));

        return true;
    }

    public function clear(): bool
    {
        return false;
    }

    /**
     * @param iterable<string> $keys
     * @return array<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = $this->get($key, $default);
        }

        return $values;
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $stored = true;
        foreach ($values as $key => $value) {
            $stored = $this->set((string) $key, $value, $ttl) && $stored;
        }

        return $stored;
    }

    /** @param iterable<string> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return $this->cache->has($this->key($key));
    }

    private function key(string $key): string
    {
        if ($key === '' || strpbrk($key, '{}()/\\@:') !== false) {
            throw new class ("Invalid PSR-16 cache key \"{$key}\".") extends \InvalidArgumentException implements InvalidArgumentException {
            };
        }

        return $this->prefix . $key;
    }

    private static function seconds(null|int|DateInterval $ttl): ?int
    {
        if ($ttl instanceof DateInterval) {
            $now = new DateTimeImmutable();

            return $now->add($ttl)->getTimestamp() - $now->getTimestamp();
        }

        return $ttl;
    }
}
