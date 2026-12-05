<?php

declare(strict_types=1);

namespace Nimbus\Tests\Telemetry;

use Nimbus\App;
use Nimbus\Metrics\MetricsRegistry;
use Nimbus\Telemetry\Telemetry;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Telemetry::class)]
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
}
