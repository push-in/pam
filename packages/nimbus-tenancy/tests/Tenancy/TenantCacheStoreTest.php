<?php

declare(strict_types=1);

namespace Nimbus\Tests\Tenancy;

use Nimbus\Cache\CacheLock;
use Nimbus\Cache\Lock;
use Nimbus\Cache\LockProvider;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Cache\Store;
use Nimbus\App;
use Nimbus\Container\Container;
use Nimbus\RateLimit\RateLimiter;
use Nimbus\Tenancy\Tenant;
use Nimbus\Tenancy\TenantCache;
use Nimbus\Tenancy\TenantCacheStore;
use Nimbus\Tenancy\TenantContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(TenantCacheStore::class)]
#[CoversClass(TenantCache::class)]
final class TenantCacheStoreTest extends TestCase
{
    private Container $container;

    protected function setUp(): void
    {
        $this->container = new Container();
    }

    /** @return iterable<string, array{\Closure(): Store}> */
    public static function stores(): iterable
    {
        yield 'memory store (window counter)' => [static fn (): Store => new MemoryStore()];
        yield 'plain store' => [static fn (): Store => new PlainStore()];
        yield 'store with its own locks' => [static fn (): Store => new LockingStore()];
    }

    #[DataProvider('stores')]
    public function testKeysOfOneTenantAreNotReadByAnother(\Closure $store): void
    {
        $cache = new Repository(new TenantCacheStore($store(), $this->container));

        $this->in('a', static fn () => $cache->put('settings', ['theme' => 'dark'], 60));
        $this->in('a', static fn () => $cache->forever('plan', 'pro'));

        self::assertNull($this->in('b', static fn (): mixed => $cache->get('settings')));
        self::assertFalse($this->in('b', static fn (): bool => $cache->has('plan')));
        self::assertTrue($this->in('b', static fn (): bool => $cache->add('plan', 'free')));
        self::assertSame(['theme' => 'dark'], $this->in('a', static fn (): mixed => $cache->get('settings')));
        self::assertSame('pro', $this->in('a', static fn (): mixed => $cache->get('plan')));
        self::assertSame('free', $this->in('b', static fn (): mixed => $cache->get('plan')));

        $this->in('b', static fn () => $cache->forget('plan'));
        self::assertSame('pro', $this->in('a', static fn (): mixed => $cache->get('plan')));
    }

    #[DataProvider('stores')]
    public function testCountersAndWindowsAreIsolated(\Closure $store): void
    {
        $cache = new Repository(new TenantCacheStore($store(), $this->container));

        self::assertSame(3, $this->in('a', static fn (): int => $cache->increment('hits', 3)));
        self::assertSame(1, $this->in('b', static fn (): int => $cache->increment('hits')));
        self::assertSame(2, $this->in('a', static fn (): int => $cache->decrement('hits')));
        self::assertSame(5, $this->in('a', static fn (): int => $cache->incrementWindow('login', 5, 60)));
        self::assertSame(1, $this->in('b', static fn (): int => $cache->incrementWindow('login', 1, 60)));
        self::assertSame(6, $this->in('a', static fn (): int => $cache->incrementWindow('login', 1, 60)));
    }

    #[DataProvider('stores')]
    public function testTagsAreIsolated(\Closure $store): void
    {
        $cache = new Repository(new TenantCacheStore($store(), $this->container));

        $this->in('a', static fn () => $cache->tags(['products'])->put('page:1', 'A', 60));
        $this->in('b', static fn () => $cache->tags(['products'])->put('page:1', 'B', 60));

        $this->in('b', static fn () => $cache->tags('products')->flush());

        self::assertNull($this->in('b', static fn (): mixed => $cache->tags('products')->get('page:1')));
        self::assertSame('A', $this->in('a', static fn (): mixed => $cache->tags('products')->get('page:1')));
    }

    #[DataProvider('stores')]
    public function testFlushClearsOnlyTheCurrentTenant(\Closure $store): void
    {
        $cache = new Repository(new TenantCacheStore($store(), $this->container));
        $this->in('a', static fn () => $cache->put('k', 'A'));
        $this->in('a', static fn () => $cache->tags('t')->put('k', 'A tagged'));
        $this->in('b', static fn () => $cache->put('k', 'B'));
        $this->in('b', static fn () => $cache->tags('t')->put('k', 'B tagged'));

        $this->in('a', static function () use ($cache): void {
            $cache->flush();
            // Seen in the same context: what the request writes after the flush is kept.
            self::assertNull($cache->get('k'));
            $cache->put('after', 'A2');
        });

        self::assertNull($this->in('a', static fn (): mixed => $cache->get('k')));
        self::assertNull($this->in('a', static fn (): mixed => $cache->tags('t')->get('k')));
        self::assertSame('A2', $this->in('a', static fn (): mixed => $cache->get('after')));
        self::assertSame('B', $this->in('b', static fn (): mixed => $cache->get('k')));
        self::assertSame('B tagged', $this->in('b', static fn (): mixed => $cache->tags('t')->get('k')));
    }

    #[DataProvider('stores')]
    public function testLocksAreIsolatedAndSurviveAFlush(\Closure $store): void
    {
        $cache = new Repository(new TenantCacheStore($store(), $this->container));
        $held = $this->in('a', static fn (): Lock => $cache->lock('report', 60));

        self::assertTrue($this->in('a', static fn (): bool => $held->get()));
        self::assertFalse($this->in('a', static fn (): bool => $cache->lock('report', 60)->get()));
        self::assertTrue($this->in('b', static fn (): bool => $cache->lock('report', 60)->get()));

        $this->in('a', static fn () => $cache->flush());

        self::assertFalse($this->in('a', static fn (): bool => $cache->lock('report', 60)->get()));
        self::assertTrue($this->in('a', static fn (): bool => $cache->restoreLock('report', $held->owner())->release()));
        self::assertTrue($this->in('a', static fn (): bool => $cache->lock('report', 60)->get()));
    }

    public function testAStoreWithItsOwnLocksGetsTheTenantLockName(): void
    {
        $inner = new LockingStore();
        $cache = new Repository(new TenantCacheStore($inner, $this->container));

        $this->in('a:b', static fn (): Lock => $cache->lock('report'));
        $this->in('a', static fn (): Lock => $cache->restoreLock('b:report', 'owner'));

        self::assertSame(['tenant:a%3Ab:lock:report', 'tenant:a:lock:b:report'], $inner->lockNames);
    }

    /** The identifier is encoded, so a tenant named "a:1" never shares the keys of tenant "a". */
    public function testKeysAreNamespacedByTheEncodedTenant(): void
    {
        $inner = new PlainStore();
        $cache = new Repository(new TenantCacheStore($inner, $this->container));

        $this->in('a:1', static fn () => $cache->put('k', 'x'));

        $keys = array_keys($inner->values);
        self::assertCount(2, $keys);
        self::assertSame('x', $inner->values[$keys[1]]);
        self::assertSame('tenant:a%3A1:version', $keys[0]);
        self::assertMatchesRegularExpression('/^tenant:a%3A1:[0-9a-f]{20}:k$/D', $keys[1]);
        self::assertNull($this->in('a', static fn (): mixed => $cache->get('1:k')));
    }

    /** The version is read once per tenant context; a flush by another worker is seen by the next one. */
    public function testAFlushByAnotherWorkerIsSeenFromTheNextContext(): void
    {
        $shared = new PlainStore();
        $first = new Repository(new TenantCacheStore($shared, $this->container));
        $second = new Repository(new TenantCacheStore($shared, $this->container));
        $this->in('a', static fn () => $first->put('k', 'A'));

        $this->in('a', static function () use ($first, $second): void {
            self::assertSame('A', $first->get('k'));
            $second->flush();
            self::assertSame('A', $first->get('k'));
        });

        self::assertNull($this->in('a', static fn (): mixed => $first->get('k') ?? $first->get('k')));
        // One read per context of the store that read (three), however many operations ran.
        self::assertSame(3, $shared->versionReads);
    }

    /** @return iterable<string, array{\Closure(Repository): mixed}> */
    public static function operations(): iterable
    {
        yield 'get' => [static fn (Repository $cache): mixed => $cache->get('k')];
        yield 'put' => [static fn (Repository $cache): mixed => $cache->put('k', 1)];
        yield 'add' => [static fn (Repository $cache): mixed => $cache->add('k', 1)];
        yield 'increment' => [static fn (Repository $cache): mixed => $cache->increment('k')];
        yield 'window' => [static fn (Repository $cache): mixed => $cache->incrementWindow('k', 1, 60)];
        yield 'forget' => [static fn (Repository $cache): mixed => $cache->forget('k')];
        yield 'flush' => [static fn (Repository $cache): mixed => $cache->flush()];
        yield 'tags' => [static fn (Repository $cache): mixed => $cache->tags('t')->get('k')];
        yield 'lock' => [static fn (Repository $cache): mixed => $cache->lock('k')];
        yield 'restore lock' => [static fn (Repository $cache): mixed => $cache->restoreLock('k', 'owner')];
    }

    /** @param \Closure(Repository): mixed $operation */
    #[DataProvider('operations')]
    public function testEveryOperationFailsWithoutATenant(\Closure $operation): void
    {
        $inner = new PlainStore();
        $cache = new Repository(new TenantCacheStore($inner, $this->container));

        try {
            $operation($cache);
            self::fail('The operation must need a TenantContext.');
        } catch (\LogicException $error) {
            self::assertStringContainsString('active TenantContext', $error->getMessage());
        }
        self::assertSame([], $inner->values);
    }

    /**
     * The documented wiring: TenantCache next to the central Repository over the same store.
     * The rate limiter keeps the central cache, so a throttle outside a tenant still works.
     */
    public function testTenantCacheSitsNextToTheCentralRepository(): void
    {
        $app = new App(discoverPackages: false);
        $this->container = $app->container();
        $store = new MemoryStore();
        $this->container->instance(Repository::class, new Repository($store));
        $this->container->instance(TenantCache::class, new TenantCache($store, $this->container));
        $central = $this->container->get(Repository::class);
        $tenant = $this->container->get(TenantCache::class);
        self::assertInstanceOf(Repository::class, $central);
        self::assertInstanceOf(TenantCache::class, $tenant);
        self::assertInstanceOf(TenantCacheStore::class, $tenant->store());

        $limiter = $this->container->get(RateLimiter::class);
        self::assertInstanceOf(RateLimiter::class, $limiter);
        self::assertSame(1, $limiter->hit('login:203.0.113.7'));
        $central->put('k', 'central');

        $this->in('a', static fn () => $tenant->put('k', 'A'));
        self::assertNull($this->in('b', static fn (): mixed => $tenant->get('k')));
        self::assertSame('A', $this->in('a', static fn (): mixed => $tenant->get('k')));
        self::assertSame('central', $central->get('k'));
        $this->in('a', static fn () => $tenant->flush());
        self::assertSame('central', $central->get('k'));
        self::assertSame(1, $limiter->attempts('login:203.0.113.7'));
    }

    public function testAnEmptyLockNameIsRefused(): void
    {
        $cache = new Repository(new TenantCacheStore(new PlainStore(), $this->container));

        $this->expectException(\InvalidArgumentException::class);
        $this->in('a', static fn (): Lock => $cache->lock(''));
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function in(string $tenant, \Closure $operation): mixed
    {
        $this->container->beginScope();
        $this->container->scopedInstance(TenantContext::class, new TenantContext(new CacheTenant($tenant)));
        try {
            return $operation();
        } finally {
            $this->container->endScope();
        }
    }
}

/** A store with only the Store contract: no window counter and no lock provider. */
class PlainStore implements Store
{
    /** @var array<string, mixed> */
    public array $values = [];

    public int $versionReads = 0;

    public function get(string $key): mixed
    {
        if (str_ends_with($key, ':version')) {
            ++$this->versionReads;
        }
        return $this->values[$key] ?? null;
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->values[$key] = $value;
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        if (array_key_exists($key, $this->values)) {
            return false;
        }
        $this->values[$key] = $value;
        return true;
    }

    public function increment(string $key, int $by = 1): int
    {
        $value = $this->values[$key] ?? 0;
        $this->values[$key] = (is_int($value) ? $value : 0) + $by;
        return $this->values[$key];
    }

    public function forget(string $key): void
    {
        unset($this->values[$key]);
    }

    public function flush(): void
    {
        $this->values = [];
    }
}

/** A store with its own locks, as the Redis store: records the names it is asked for. */
final class LockingStore extends PlainStore implements LockProvider
{
    /** @var list<string> */
    public array $lockNames = [];

    public function lock(string $name, int $seconds = 0, ?string $owner = null): Lock
    {
        $this->lockNames[] = $name;
        return new CacheLock($this, 'own:' . $name, $seconds, $owner);
    }

    public function restoreLock(string $name, string $owner): Lock
    {
        $this->lockNames[] = $name;
        return new CacheLock($this, 'own:' . $name, 0, $owner);
    }
}

final readonly class CacheTenant implements Tenant
{
    public function __construct(private string $id)
    {
    }

    public function identifier(): string
    {
        return $this->id;
    }
}
