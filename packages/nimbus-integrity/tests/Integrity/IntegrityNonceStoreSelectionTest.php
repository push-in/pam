<?php

declare(strict_types=1);

namespace Nimbus\Tests\Integrity;

use Nimbus\Cache\Cache;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Cache\Store;
use Nimbus\Integrity\CacheIntegrityNonceStore;
use Nimbus\Integrity\IntegrityNonces;
use Nimbus\Integrity\IntegrityServiceProvider;
use Nimbus\Integrity\SharedTableIntegrityNonceStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * `pam start` runs one worker per CPU: the nonces must live where every worker sees them, or a
 * nonce issued by one worker is refused (`invalid_nonce`) by the others.
 */
#[CoversClass(IntegrityServiceProvider::class)]
#[CoversClass(CacheIntegrityNonceStore::class)]
final class IntegrityNonceStoreSelectionTest extends TestCase
{
    private const array ENVIRONMENT = ['APP_ENV', 'PAM_ENV', 'INTEGRITY_NONCE_TABLE_ROWS'];

    /** @var array<string, string|false> */
    private array $saved = [];

    private string $log = '';

    private string|false $previousLog = false;

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT as $name) {
            $this->saved[$name] = getenv($name);
            putenv($name);
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nimbus-integrity-log');
        $this->previousLog = ini_set('error_log', $this->log);
        Cache::useRepository(null);
    }

    protected function tearDown(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        @unlink($this->log);
        Cache::useRepository(null);
    }

    public function testTheContainersRepositoryComesFirst(): void
    {
        $repository = new Repository(new MemoryStore());

        $store = IntegrityServiceProvider::defaultNonceStore($repository, sharedTables: true);

        self::assertInstanceOf(CacheIntegrityNonceStore::class, $store);
        $nonce = (new IntegrityNonces($repository))->issue('payment');
        self::assertTrue((new IntegrityNonces($store))->consume($nonce, 'payment'), 'the same repository');
    }

    public function testASharedStaticCacheComesBeforeTheSharedTable(): void
    {
        $shared = new Repository(new SharedStoreDouble());
        Cache::useRepository($shared);

        $store = IntegrityServiceProvider::defaultNonceStore(sharedTables: true);

        self::assertInstanceOf(CacheIntegrityNonceStore::class, $store);
        $nonce = (new IntegrityNonces($store))->issue('payment');
        self::assertTrue((new IntegrityNonces($shared))->consume($nonce, 'payment'));
    }

    public function testUnderPamTheWorkersShareATable(): void
    {
        putenv('APP_ENV=production');

        $store = IntegrityServiceProvider::defaultNonceStore(sharedTables: true);

        self::assertInstanceOf(SharedTableIntegrityNonceStore::class, $store);
        self::assertSame('', $this->logged());
    }

    public function testThePerProcessFallbackWarnsInProduction(): void
    {
        putenv('APP_ENV=production');

        $store = IntegrityServiceProvider::defaultNonceStore(sharedTables: false);

        self::assertInstanceOf(CacheIntegrityNonceStore::class, $store);
        self::assertStringContainsString('the nonces are kept per process', $this->logged());
        self::assertStringContainsString('RedisCacheStore', $this->logged());
    }

    public function testThePerProcessFallbackIsQuietOutsideProduction(): void
    {
        putenv('PAM_ENV=testing');

        IntegrityServiceProvider::defaultNonceStore(sharedTables: false);

        self::assertSame('', $this->logged());
    }

    private function logged(): string
    {
        clearstatcache(true, $this->log);
        return (string) file_get_contents($this->log);
    }
}

/** A store that is not the per-worker MemoryStore, as RedisCacheStore is. */
final class SharedStoreDouble implements Store
{
    private MemoryStore $memory;

    public function __construct()
    {
        $this->memory = new MemoryStore();
    }

    public function get(string $key): mixed
    {
        return $this->memory->get($key);
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->memory->put($key, $value, $seconds);
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        return $this->memory->add($key, $value, $seconds);
    }

    public function increment(string $key, int $by = 1): int
    {
        return $this->memory->increment($key, $by);
    }

    public function forget(string $key): void
    {
        $this->memory->forget($key);
    }

    public function flush(): void
    {
        $this->memory->flush();
    }
}
