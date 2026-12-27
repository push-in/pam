<?php

declare(strict_types=1);

namespace Nimbus\Tests\Metrics;

use Nimbus\Metrics\MetricsRegistry;
use Nimbus\Metrics\RequestMetrics;
use Pam\Http\Request;
use Pam\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RequestMetrics::class)]
final class RequestMetricsTest extends TestCase
{
    private const array ENVIRONMENT = ['PAM_WORKER_ID', 'PAM_TASK_WORKER'];

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (self::ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    public function testTheWorkerIdIsReadByTheFirstRequestNotAtBoot(): void
    {
        // PAM boots the application once and forks the workers afterwards: the boot sees no
        // PAM_WORKER_ID and the pid of the process that booted, not of a worker.
        $metrics = new MetricsRegistry();
        $observer = new RequestMetrics($metrics, memoryIntervalSeconds: 0);
        putenv('PAM_WORKER_ID=7');

        self::serve($observer, new Request('GET', '/', [], [], ''));
        putenv('PAM_WORKER_ID=8');
        self::serve($observer, new Request('GET', '/', [], [], ''));

        $text = $metrics->render();
        self::assertMatchesRegularExpression('/^nimbus_worker_resident_memory_bytes\{worker="7"\} \d+$/m', $text);
        self::assertStringNotContainsString('worker="8"', $text, 'A process keeps its worker id.');
        self::assertStringNotContainsString('worker="' . getmypid() . '"', $text);
        self::assertStringContainsString("nimbus_workers 1\n", $text);
    }

    public function testOutsideAClusterTheWorkerIsThePid(): void
    {
        $metrics = new MetricsRegistry();
        self::serve(new RequestMetrics($metrics, memoryIntervalSeconds: 0), new Request('GET', '/', [], [], ''));

        self::assertStringContainsString('nimbus_worker_resident_memory_bytes{worker="' . getmypid() . '"}', $metrics->render());
    }

    public function testATaskWorkerTickReportsMemoryButNoRequestDuration(): void
    {
        // Constructed at boot, before PAM sets PAM_TASK_WORKER in the forked task worker.
        $metrics = new MetricsRegistry();
        $observer = new RequestMetrics($metrics, memoryIntervalSeconds: 0);
        putenv('PAM_TASK_WORKER=1');
        putenv('PAM_WORKER_ID=3');

        self::serve($observer, self::tick());

        $text = $metrics->render();
        self::assertStringNotContainsString('http_server_request_duration_seconds_count{', $text);
        self::assertMatchesRegularExpression('/^nimbus_worker_resident_memory_bytes\{worker="3"\} \d+$/m', $text);
        self::assertStringContainsString("nimbus_workers 1\n", $text);

        self::serve($observer, new Request('GET', '/', [], [], ''));
        self::assertStringContainsString(
            'http_server_request_duration_seconds_count{http_request_method="GET",http_route="unmatched",http_response_status_code="200"} 1',
            $metrics->render(),
        );
    }

    public function testTheTaskHeaderOutsideATaskWorkerIsAnOrdinaryRequest(): void
    {
        $metrics = new MetricsRegistry();
        self::serve(new RequestMetrics($metrics, memoryIntervalSeconds: 0), self::tick());

        self::assertStringContainsString(
            'http_server_request_duration_seconds_count{http_request_method="POST",http_route="unmatched",http_response_status_code="200"} 1',
            $metrics->render(),
        );
    }

    private static function serve(RequestMetrics $observer, Request $request): void
    {
        $observer->starting($request);
        $observer->finished($request, new Response(), null);
    }

    private static function tick(): Request
    {
        return new Request('POST', '/', [], ['x-pam-task' => ['tick']], '');
    }
}
