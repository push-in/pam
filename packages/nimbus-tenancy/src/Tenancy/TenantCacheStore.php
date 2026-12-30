<?php

declare(strict_types=1);

namespace Nimbus\Tenancy;

use Nimbus\Cache\CacheLock;
use Nimbus\Cache\Lock;
use Nimbus\Cache\LockProvider;
use Nimbus\Cache\Store;
use Nimbus\Cache\WindowCounter;
use Nimbus\Container\Container;

/**
 * A cache store of the current tenant over a shared store: every key, tag version and
 * lock is namespaced by the tenant of the TenantContext in the container scope, so two
 * tenants never read each other's keys. Without a TenantContext every operation throws;
 * give code that runs outside a tenant its own Repository over the undecorated store.
 *
 * `flush()` clears only the current tenant: it gives the tenant a new key version (as tag
 * flushes do), so the old keys are never read again and expire on their own. Locks are
 * kept outside that version, so a flush never frees a held lock. The version is read once
 * per TenantContext (once per request or tenant run); a flush made by another worker is
 * seen from its next request.
 */
final class TenantCacheStore implements Store, LockProvider, WindowCounter
{
    /** @var \WeakMap<TenantContext, string> */
    private \WeakMap $versions;

    public function __construct(private readonly Store $store, private readonly Container $container)
    {
        $this->versions = new \WeakMap();
    }

    public function get(string $key): mixed
    {
        return $this->store->get($this->key($key));
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->store->put($this->key($key), $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        return $this->store->add($this->key($key), $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        return $this->store->increment($this->key($key), $by);
    }

    public function forget(string $key): void
    {
        $this->store->forget($this->key($key));
    }

    /** Clears the keys of the current tenant only. */
    public function flush(): void
    {
        $context = $this->context();
        $version = bin2hex(random_bytes(10));
        $this->store->put(self::prefix($context) . 'version', $version);
        $this->versions[$context] = $version;
    }

    public function incrementWindow(string $key, int $by, int $seconds): int
    {
        $key = $this->key($key);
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
        $name = $this->lockName($name);
        return $this->store instanceof LockProvider
            ? $this->store->lock($name, $seconds, $owner)
            : new CacheLock($this->store, $name, $seconds, $owner);
    }

    public function restoreLock(string $name, string $owner): Lock
    {
        $name = $this->lockName($name);
        return $this->store instanceof LockProvider
            ? $this->store->restoreLock($name, $owner)
            : new CacheLock($this->store, $name, 0, $owner);
    }

    private function key(string $key): string
    {
        $context = $this->context();
        return self::prefix($context) . $this->version($context) . ':' . $key;
    }

    private function lockName(string $name): string
    {
        if ($name === '') {
            throw new \InvalidArgumentException('A cache lock needs a name.');
        }
        return self::prefix($this->context()) . 'lock:' . $name;
    }

    private function version(TenantContext $context): string
    {
        if (isset($this->versions[$context])) {
            return $this->versions[$context];
        }
        $key = self::prefix($context) . 'version';
        $version = $this->store->get($key);
        if (!is_string($version)) {
            $version = bin2hex(random_bytes(10));
            if (!$this->store->add($key, $version)) {
                // Another worker created it first: use theirs.
                $current = $this->store->get($key);
                $version = is_string($current) ? $current : $version;
            }
        }
        return $this->versions[$context] = $version;
    }

    private function context(): TenantContext
    {
        $context = $this->container->scopedValue(TenantContext::class);
        if (!$context instanceof TenantContext) {
            throw new \LogicException('The tenant cache store requires an active TenantContext.');
        }
        return $context;
    }

    private static function prefix(TenantContext $context): string
    {
        return 'tenant:' . rawurlencode($context->tenant->identifier()) . ':';
    }
}
