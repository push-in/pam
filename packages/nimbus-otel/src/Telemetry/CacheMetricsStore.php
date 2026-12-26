<?php

declare(strict_types=1);

namespace Nimbus\Telemetry;

use Nimbus\Cache\CacheLock;
use Nimbus\Cache\Lock;
use Nimbus\Cache\LockProvider;
use Nimbus\Cache\Store;
use Nimbus\Cache\WindowCounter;
use Nimbus\Metrics\Counter;

/**
 * Counts every `get()` of a cache store as a hit or a miss in
 * `nimbus_cache_lookups_total{store, result}`. Everything else goes to the
 * wrapped store untouched. Tag version reads (`tag:*:version`) and lock
 * operations are not counted, so the ratio reflects the application's own
 * reads. Locks and window counters keep the wrapped store's own atomic
 * implementation when it has one.
 *
 * @internal Created by {@see Telemetry::cacheStore()}.
 */
final readonly class CacheMetricsStore implements Store, LockProvider, WindowCounter
{
    /** @var array{store: string, result: string} */
    private array $hit;

    /** @var array{store: string, result: string} */
    private array $miss;

    public function __construct(private Store $store, private Counter $lookups, string $name)
    {
        $this->hit = ['store' => $name, 'result' => 'hit'];
        $this->miss = ['store' => $name, 'result' => 'miss'];
    }

    public function inner(): Store
    {
        return $this->store;
    }

    public function get(string $key): mixed
    {
        $value = $this->store->get($key);
        if (!str_starts_with($key, 'tag:') || !str_ends_with($key, ':version')) {
            $this->lookups->inc($value === null ? $this->miss : $this->hit);
        }
        return $value;
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->store->put($key, $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        return $this->store->add($key, $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        return $this->store->increment($key, $by);
    }

    public function forget(string $key): void
    {
        $this->store->forget($key);
    }

    public function flush(): void
    {
        $this->store->flush();
    }

    /** Same steps as `Repository::incrementWindow()` when the wrapped store has no atomic counter. */
    public function incrementWindow(string $key, int $by, int $seconds): int
    {
        if ($this->store instanceof WindowCounter) {
            return $this->store->incrementWindow($key, $by, $seconds);
        }
        $this->store->add($key, 0, $seconds);
        $hits = $this->store->increment($key, $by);
        if ($hits === $by) {
            $this->store->put($key, $hits, $seconds);
        }
        return $hits;
    }

    public function lock(string $name, int $seconds = 0, ?string $owner = null): Lock
    {
        return $this->store instanceof LockProvider
            ? $this->store->lock($name, $seconds, $owner)
            : new CacheLock($this->store, $name, $seconds, $owner);
    }

    public function restoreLock(string $name, string $owner): Lock
    {
        return $this->store instanceof LockProvider
            ? $this->store->restoreLock($name, $owner)
            : new CacheLock($this->store, $name, 0, $owner);
    }
}
