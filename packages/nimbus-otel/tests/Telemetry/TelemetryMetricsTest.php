<?php

declare(strict_types=1);

namespace Nimbus\Tests\Telemetry;

use Nimbus\App;
use Nimbus\Cache\CacheLock;
use Nimbus\Cache\Lock;
use Nimbus\Cache\LockProvider;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Cache\Store;
use Nimbus\Cache\WindowCounter;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Database\DatabaseConfig;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\Telemetry\CacheMetricsStore;
use Nimbus\Telemetry\OtelHistogramRecorder;
use Nimbus\Telemetry\QueryMetrics;
use Nimbus\Telemetry\Telemetry;
use OpenTelemetry\SDK\Metrics\Data\Histogram;
use OpenTelemetry\SDK\Metrics\Data\HistogramDataPoint;
use OpenTelemetry\SDK\Metrics\MeterProvider;
use OpenTelemetry\SDK\Metrics\MetricExporter\InMemoryExporter;
use OpenTelemetry\SDK\Metrics\MetricReader\ExportingReader;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Telemetry::class)]
#[CoversClass(CacheMetricsStore::class)]
#[CoversClass(QueryMetrics::class)]
#[CoversClass(OtelHistogramRecorder::class)]
final class TelemetryMetricsTest extends TestCase
{
    private mixed $remoteAddress;

    protected function setUp(): void
    {
        $this->remoteAddress = $_SERVER['REMOTE_ADDR'] ?? null;
    }

    protected function tearDown(): void
    {
        $_SERVER['REMOTE_ADDR'] = $this->remoteAddress;
    }

    public function testRequestHistogramUsesRouteTemplatesAndTheMetricsEndpointIsPrivate(): void
    {
        $metrics = new MetricsRegistry();
        $app = new App(discoverPackages: false);
        Telemetry::create($metrics, metricsToken: null)->install($app);
        $app->get('/orders/{id}', static fn (Request $request, Response $response): Response => $response->json(['ok' => true]));

        $_SERVER['REMOTE_ADDR'] = '10.1.2.3';
        $app->handle(new Request('GET', '/orders/42', [], [], ''), new Response());
        $app->handle(new Request('GET', '/missing', [], [], ''), new Response());
        $scrape = $app->handle(new Request('GET', '/metrics/app', [], [], ''), new Response())->export();

        self::assertSame(200, $scrape['status']);
        self::assertSame(['text/plain; version=0.0.4; charset=utf-8'], $scrape['headers']['content-type']);
        self::assertStringContainsString(
            'http_server_request_duration_seconds_count{http_request_method="GET",http_route="/orders/{id}",http_response_status_code="200"} 1',
            $scrape['body'],
        );
        self::assertStringContainsString('http_route="unmatched",http_response_status_code="404"', $scrape['body']);
        self::assertStringNotContainsString('/orders/42', $scrape['body']);
        self::assertMatchesRegularExpression('/nimbus_worker_resident_memory_bytes\{worker="[^"]+"\} [1-9]/', $scrape['body']);
        self::assertStringContainsString("nimbus_workers 1\n", $scrape['body']);

        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
        self::assertSame(404, $app->handle(new Request('GET', '/metrics/app', [], [], ''), new Response())->export()['status']);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $proxied = new Request('GET', '/metrics/app', [], ['x-forwarded-for' => ['203.0.113.9']], '');
        self::assertSame(404, $app->handle($proxied, new Response())->export()['status']);
    }

    public function testDisabledTelemetryInstallsNothing(): void
    {
        $telemetry = Telemetry::disabled();
        $app = new App(discoverPackages: false);
        $telemetry->install($app);
        $handler = static fn (object $job): \Nimbus\Jobs\JobOutcome => \Nimbus\Jobs\JobOutcome::Complete;

        self::assertFalse($telemetry->enabled());
        self::assertSame($handler, $telemetry->job($handler));
        self::assertSame(404, $app->handle(new Request('GET', '/metrics/app', [], [], ''), new Response())->export()['status']);
        $observers = (new \ReflectionProperty(App::class, 'observers'))->getValue($app);
        self::assertSame([], $observers);
    }

    public function testCacheStoreCountsHitsAndMissesButNotTagVersionsOrLocks(): void
    {
        $metrics = new MetricsRegistry();
        $telemetry = Telemetry::create($metrics);
        $store = $telemetry->cacheStore(new MemoryStore(), 'memory');
        $cache = new Repository($store);

        self::assertInstanceOf(CacheMetricsStore::class, $store);
        self::assertSame($store, $telemetry->cacheStore($store));
        self::assertNull($cache->get('user:1'));
        $cache->put('user:1', 'Ada', 60);
        self::assertSame('Ada', $cache->get('user:1'));
        self::assertSame('Ada', $cache->remember('user:1', 60, static fn (): string => 'other'));
        $cache->tags(['users'])->put('list', [1], 60);
        self::assertSame([1], $cache->tags(['users'])->get('list'));
        self::assertTrue($cache->lock('report', 10)->get());

        $body = $metrics->render();
        self::assertStringContainsString('nimbus_cache_lookups_total{store="memory",result="hit"} 3', $body);
        self::assertStringContainsString('nimbus_cache_lookups_total{store="memory",result="miss"} 1', $body);
        self::assertStringNotContainsString('user:1', $body);
    }

    public function testCacheStoreIsUntouchedWithoutMetrics(): void
    {
        $store = new MemoryStore();

        self::assertSame($store, Telemetry::disabled()->cacheStore($store));
    }

    public function testCacheStoreKeepsTheAtomicWindowCounterAndLocksOfTheWrappedStore(): void
    {
        $inner = new AtomicStore();
        $cache = new Repository(Telemetry::create(new MetricsRegistry())->cacheStore($inner, 'redis'));

        self::assertSame(1, $cache->incrementWindow('hits', 1, 60));
        self::assertSame(3, $cache->incrementWindow('hits', 2, 60));
        self::assertSame([['hits', 1, 60], ['hits', 2, 60]], $inner->windows);
        $lock = $cache->lock('report', 10, 'owner-1');
        self::assertSame($inner->locks[0], $lock);
        $restored = $cache->restoreLock('report', 'owner-1');
        self::assertSame($inner->locks[1], $restored);
    }

    public function testCacheStoreWithoutAtomicCounterStartsTheWindowOnce(): void
    {
        $inner = new PlainStore();
        $cache = new Repository(Telemetry::create(new MetricsRegistry())->cacheStore($inner, 'plain'));

        self::assertSame(1, $cache->incrementWindow('hits', 1, 60));
        self::assertSame(2, $cache->incrementWindow('hits', 1, 30));
        self::assertSame(['hits' => 60], $inner->lifetimes);
        self::assertInstanceOf(CacheLock::class, $cache->lock('report', 10));
        self::assertTrue($cache->lock('report', 10)->get());
    }

    public function testQueriesOfTheBoundDatabaseAreTimedByOperationOnly(): void
    {
        $metrics = new MetricsRegistry();
        $app = new App(discoverPackages: false);
        $databases = new ArcanoDatabaseProvider(new DatabaseConfig('default', [
            'default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]));
        $app->container()->instance(ArcanoDatabaseProvider::class, $databases);
        Telemetry::create($metrics)->install($app);
        $app->get('/orders', static function (Request $request, Response $response) use ($databases): Response {
            $database = $databases->database();
            $database->execute('CREATE TABLE secret_orders (id INTEGER PRIMARY KEY)');
            $database->execute('INSERT INTO secret_orders (id) VALUES (?)', [7]);
            $database->execute('/* report */ SELECT id FROM secret_orders WHERE id = ?', [7]);
            return $response->json(['ok' => true]);
        });

        $app->handle(new Request('GET', '/orders', [], [], ''), new Response());

        $body = $metrics->render();
        self::assertStringContainsString('db_client_operation_duration_seconds_count{db_operation_name="CREATE"} 1', $body);
        self::assertStringContainsString('db_client_operation_duration_seconds_count{db_operation_name="INSERT"} 1', $body);
        self::assertStringContainsString('db_client_operation_duration_seconds_count{db_operation_name="SELECT"} 1', $body);
        self::assertStringContainsString('db_client_operation_duration_seconds_bucket{db_operation_name="SELECT",le="10"} 1', $body);
        self::assertStringNotContainsString('secret_orders', $body);
        self::assertStringNotContainsString('report', $body);
    }

    public function testQueryDurationsUseTheAdvisedBuckets(): void
    {
        $metrics = new MetricsRegistry();
        $queries = new QueryMetrics($metrics);
        $queries->record('select * from orders where id = ?', 2.0);
        $queries->record('  INSERT INTO orders (id) VALUES (?)', 40.0);
        $queries->record('(SELECT 1) UNION (SELECT 2)', 1.0);
        $queries->record('VACUUM', 1.0);

        $body = $metrics->render();
        self::assertStringContainsString('db_client_operation_duration_seconds_count{db_operation_name="SELECT"} 2', $body);
        self::assertStringContainsString('db_client_operation_duration_seconds_bucket{db_operation_name="INSERT",le="0.05"} 1', $body);
        self::assertStringContainsString('db_client_operation_duration_seconds_bucket{db_operation_name="INSERT",le="0.01"} 0', $body);
        self::assertStringContainsString('db_client_operation_duration_seconds_count{db_operation_name="OTHER"} 1', $body);
        self::assertStringNotContainsString('orders', $body);
    }

    /** @return iterable<string, array{string, string}> */
    public static function statements(): iterable
    {
        yield 'lower case' => ['select 1', 'SELECT'];
        yield 'parenthesised' => ["(\n  SELECT 1) UNION (SELECT 2)", 'SELECT'];
        yield 'block comment' => ['/* app: orders */ UPDATE orders SET paid = 1', 'UPDATE'];
        yield 'line comments' => ["-- report\n-- more\n  DELETE FROM orders", 'DELETE'];
        yield 'comment then parenthesis' => ['/* x */ (WITH t AS (SELECT 1) SELECT * FROM t)', 'WITH'];
        yield 'keyword glued to a parenthesis' => ['VALUES(1)', 'VALUES'];
        yield 'unknown keyword' => ['VACUUM', 'OTHER'];
        yield 'identifier that starts like a keyword' => ['SELECTED', 'OTHER'];
        yield 'unterminated comment' => ['/* SELECT 1', 'OTHER'];
        yield 'only a line comment' => ['-- SELECT 1', 'OTHER'];
        yield 'empty' => ['', 'OTHER'];
    }

    #[DataProvider('statements')]
    public function testOperationIsTheFirstKeywordAfterCommentsAndParentheses(string $sql, string $operation): void
    {
        self::assertSame($operation, QueryMetrics::operation($sql));
    }

    public function testOpenTelemetryMetersReceiveQueryDurationsWithoutPrometheus(): void
    {
        $exporter = new InMemoryExporter();
        $reader = new ExportingReader($exporter);
        $app = new App(discoverPackages: false);
        $databases = new ArcanoDatabaseProvider(new DatabaseConfig('default', [
            'default' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]));
        $app->container()->instance(ArcanoDatabaseProvider::class, $databases);
        Telemetry::create(meterProvider: MeterProvider::builder()->addReader($reader)->build())->install($app);
        $app->get('/ping', static function (Request $request, Response $response) use ($databases): Response {
            $databases->database()->execute('SELECT 1');
            return $response->json(['ok' => true]);
        });

        $app->handle(new Request('GET', '/ping', [], [], ''), new Response());
        $reader->collect();

        $points = [];
        foreach ($exporter->collect() as $metric) {
            if ($metric->name === 'db.client.operation.duration') {
                self::assertSame('s', $metric->unit);
                self::assertInstanceOf(Histogram::class, $metric->data);
                foreach ($metric->data->dataPoints as $point) {
                    self::assertInstanceOf(HistogramDataPoint::class, $point);
                    $points[] = [$point->attributes->toArray(), $point->count, $point->explicitBounds];
                }
            }
        }
        self::assertSame([[['db.operation.name' => 'SELECT'], 1, QueryMetrics::BUCKETS]], $points);
    }
}

/** A store with its own atomic window counter and locks, like the Redis store. */
final class AtomicStore implements Store, LockProvider, WindowCounter
{
    /** @var list<array{string, int, int}> */
    public array $windows = [];

    /** @var list<Lock> */
    public array $locks = [];

    private int $count = 0;

    public function get(string $key): mixed
    {
        return null;
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        throw new \LogicException('The atomic paths must not fall back to put().');
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        throw new \LogicException('The atomic paths must not fall back to add().');
    }

    public function increment(string $key, int $by = 1): int
    {
        throw new \LogicException('The atomic paths must not fall back to increment().');
    }

    public function forget(string $key): void
    {
    }

    public function flush(): void
    {
    }

    public function incrementWindow(string $key, int $by, int $seconds): int
    {
        $this->windows[] = [$key, $by, $seconds];
        return $this->count += $by;
    }

    public function lock(string $name, int $seconds = 0, ?string $owner = null): Lock
    {
        return $this->locks[] = new CacheLock(new MemoryStore(), $name, $seconds, $owner);
    }

    public function restoreLock(string $name, string $owner): Lock
    {
        return $this->locks[] = new CacheLock(new MemoryStore(), $name, 0, $owner);
    }
}

/** A store with only the base operations, recording the lifetime each key was written with. */
final class PlainStore implements Store
{
    /** @var array<string, mixed> */
    private array $values = [];

    /** @var array<string, int|null> */
    public array $lifetimes = [];

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function put(string $key, mixed $value, ?int $seconds = null): void
    {
        $this->values[$key] = $value;
        $this->lifetimes[$key] = $seconds;
    }

    public function add(string $key, mixed $value, ?int $seconds = null): bool
    {
        if (array_key_exists($key, $this->values)) {
            return false;
        }
        $this->put($key, $value, $seconds);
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
        unset($this->values[$key], $this->lifetimes[$key]);
    }

    public function flush(): void
    {
        $this->values = [];
        $this->lifetimes = [];
    }
}
