<?php

declare(strict_types=1);

namespace Nimbus\Tests\Telemetry;

use Nimbus\App;
use Nimbus\Cache\MemoryStore;
use Nimbus\Cache\Repository;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\Telemetry\CacheMetricsStore;
use Nimbus\Telemetry\QueryMetrics;
use Nimbus\Telemetry\Telemetry;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Telemetry::class)]
#[CoversClass(CacheMetricsStore::class)]
#[CoversClass(QueryMetrics::class)]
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
    }

    public function testCacheStoreIsUntouchedWithoutMetrics(): void
    {
        $store = new MemoryStore();

        self::assertSame($store, Telemetry::disabled()->cacheStore($store));
    }

    public function testQueryDurationsAreLabelledByOperationOnly(): void
    {
        $metrics = new MetricsRegistry();
        $queries = new QueryMetrics($metrics);
        $queries->record('select * from orders where id = ?', 2.0);
        $queries->record("  INSERT INTO orders (id) VALUES (?)", 40.0);
        $queries->record('(SELECT 1) UNION (SELECT 2)', 1.0);
        $queries->record('/* app */ SELECT 1', 1.0);

        $body = $metrics->render();
        self::assertStringContainsString('nimbus_db_query_duration_seconds_count{operation="SELECT"} 2', $body);
        self::assertStringContainsString('nimbus_db_query_duration_seconds_bucket{operation="INSERT",le="0.05"} 1', $body);
        self::assertStringContainsString('nimbus_db_query_duration_seconds_bucket{operation="INSERT",le="0.025"} 0', $body);
        self::assertStringContainsString('nimbus_db_query_duration_seconds_count{operation="OTHER"} 1', $body);
        self::assertStringNotContainsString('orders', $body);
    }
}
