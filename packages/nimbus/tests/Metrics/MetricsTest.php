<?php

declare(strict_types=1);

namespace Nimbus\Tests\Metrics;

use Nimbus\App;
use Nimbus\Metrics\MemoryMetricStore;
use Nimbus\Metrics\MetricsEndpoint;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\Metrics\SharedTableMetricStore;
use Nimbus\Runtime\SharedTables;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(MetricsRegistry::class)]
#[CoversClass(MemoryMetricStore::class)]
#[CoversClass(SharedTableMetricStore::class)]
#[CoversClass(MetricsEndpoint::class)]
final class MetricsTest extends TestCase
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

    public function testRendersCountersGaugesAndCumulativeHistograms(): void
    {
        $metrics = new MetricsRegistry(new MemoryMetricStore());
        $orders = $metrics->counter('orders_total', 'Orders created.', ['channel']);
        $latency = $metrics->histogram('work_seconds', 'Work.', [], [0.1, 1.0]);
        $metrics->gauge('temperature', 'Temperature.')->set(21.5);
        $metrics->callbackGauge('nimbus_queue_depth', 'Depth.', static fn (): array => ['mail' => 3, 'default' => 0], 'queue');

        $orders->inc(['channel' => 'web']);
        $orders->inc(['channel' => 'web'], 2);
        $orders->inc(['channel' => "a\"b\\c\nd"]);
        $latency->observe(0.05);
        $latency->observe(0.5);
        $latency->observe(3.0);

        $text = $metrics->render();

        self::assertStringContainsString("# TYPE orders_total counter\n", $text);
        self::assertStringContainsString("orders_total{channel=\"web\"} 3\n", $text);
        self::assertStringContainsString('orders_total{channel="a\"b\\\\c\nd"} 1', $text);
        self::assertStringContainsString("work_seconds_bucket{le=\"0.1\"} 1\nwork_seconds_bucket{le=\"1\"} 2\nwork_seconds_bucket{le=\"+Inf\"} 3\nwork_seconds_sum 3.55\nwork_seconds_count 3\n", $text);
        self::assertStringContainsString("temperature 21.5\n", $text);
        self::assertStringContainsString("nimbus_queue_depth{queue=\"default\"} 0\nnimbus_queue_depth{queue=\"mail\"} 3\n", $text);
    }

    public function testWorkersSharingATableRenderClusterTotals(): void
    {
        $store = new SharedTableMetricStore();
        $first = new MetricsRegistry($store);
        $second = new MetricsRegistry($store);
        foreach ([$first, $second] as $worker) {
            $worker->counter('orders_total', 'Orders.', ['channel'])->inc(['channel' => 'web']);
            $worker->histogram('work_seconds', 'Work.', [], [1.0])->observe(0.5);
        }

        $text = $first->render();

        self::assertStringContainsString("orders_total{channel=\"web\"} 2\n", $text);
        self::assertStringContainsString("work_seconds_bucket{le=\"1\"} 2\n", $text);
        self::assertStringContainsString("work_seconds_sum 1\n", $text);
    }

    public function testSharedRegistryFallsBackToProcessMemoryOutsidePam(): void
    {
        SharedTables::assume(false);
        try {
            self::assertFalse(SharedTableMetricStore::available());
            $metrics = MetricsRegistry::shared();
            $metrics->counter('boots_total', 'Boots.')->inc();
            self::assertStringContainsString("boots_total 1\n", $metrics->render());
        } finally {
            SharedTables::assume(null);
        }
    }

    public function testRejectsInvalidDefinitions(): void
    {
        $metrics = new MetricsRegistry();
        $metrics->counter('jobs_total', 'Jobs.');
        $this->expectException(\InvalidArgumentException::class);
        $metrics->counter('jobs_total', 'Again.');
    }

    public function testRejectsUnsortedBuckets(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new MetricsRegistry())->histogram('latency_seconds', 'Latency.', [], [1.0, 0.5]);
    }

    public function testCapsTheNumberOfSeries(): void
    {
        $metrics = new MetricsRegistry(new MemoryMetricStore(2));
        $counter = $metrics->counter('hits_total', 'Hits.', ['path']);
        foreach (['/a', '/b', '/c'] as $path) {
            $counter->inc(['path' => $path]);
        }
        self::assertSame(2, substr_count($metrics->render(), 'hits_total{'));
    }

    public function testTokenProtectsTheEndpoint(): void
    {
        $endpoint = new MetricsEndpoint(new MetricsRegistry(), 'a-long-metrics-token');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $anonymous = $endpoint->handle(new Request('GET', '/metrics/app', [], [], ''), new Response());
        $wrong = $endpoint->handle(new Request('GET', '/metrics/app', [], ['authorization' => ['Bearer nope']], ''), new Response());
        $right = $endpoint->handle(
            new Request('GET', '/metrics/app', [], ['authorization' => ['Bearer a-long-metrics-token']], ''),
            new Response(),
        );

        self::assertSame(404, $anonymous->export()['status']);
        self::assertSame(404, $wrong->export()['status']);
        self::assertSame(200, $right->export()['status']);
    }

    /** @return iterable<string, array{string}> */
    public static function tokensWithWhitespace(): iterable
    {
        yield 'inner space' => ['my metrics token 2026'];
        yield 'trailing newline' => ["a-long-metrics-token\n"];
        yield 'leading tab' => ["\ta-long-metrics-token"];
    }

    #[DataProvider('tokensWithWhitespace')]
    public function testRefusesTokensWithWhitespace(string $token): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The metrics token cannot contain whitespace.');

        new MetricsEndpoint(new MetricsRegistry(), $token);
    }

    /** @return iterable<string, array{string, int}> */
    public static function authorizationHeaders(): iterable
    {
        yield 'lower-case scheme' => ['bearer a-long-metrics-token', 200];
        yield 'upper-case scheme' => ['BEARER a-long-metrics-token', 200];
        yield 'two spaces' => ['Bearer  a-long-metrics-token', 200];
        yield 'trailing space' => ['Bearer a-long-metrics-token ', 200];
        yield 'basic scheme' => ['Basic a-long-metrics-token', 404];
        yield 'empty token' => ['Bearer ', 404];
        yield 'no space' => ['Bearera-long-metrics-token', 404];
        yield 'token prefix' => ['Bearer a-long-metrics-tok', 404];
        yield 'token and more' => ['Bearer a-long-metrics-token x', 404];
    }

    #[DataProvider('authorizationHeaders')]
    public function testTokenSchemeIsCaseInsensitive(string $authorization, int $status): void
    {
        $endpoint = new MetricsEndpoint(new MetricsRegistry(), 'a-long-metrics-token');
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $response = $endpoint->handle(
            new Request('GET', '/metrics/app', [], ['authorization' => [$authorization]], ''),
            new Response(),
        );

        self::assertSame($status, $response->export()['status']);
    }
}
