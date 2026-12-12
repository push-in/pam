<?php

declare(strict_types=1);

namespace Nimbus\Tests\Telemetry;

use Nimbus\Telemetry\Telemetry;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProvider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** An OTLP endpoint without a working SDK sent nothing and said nothing (board #666). */
#[CoversClass(Telemetry::class)]
final class TelemetryEnvironmentTest extends TestCase
{
    private const array VARIABLES = ['OTEL_EXPORTER_OTLP_ENDPOINT', 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT', 'NIMBUS_TRACING', 'OTEL_SDK_DISABLED', 'OTEL_PHP_AUTOLOAD_ENABLED'];

    /** @var array<string, string|false> */
    private array $environment = [];

    private string $log;

    private string|false $previousLog;

    protected function setUp(): void
    {
        foreach (self::VARIABLES as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nimbus-otel-log-');
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        @unlink($this->log);
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }

    public function testAnEndpointWithoutAStartedSdkIsReported(): void
    {
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318');

        $telemetry = Telemetry::fromEnvironment();

        self::assertNull($telemetry->tracer());
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('an OTLP endpoint is set but the OpenTelemetry SDK did not start, so no Nimbus span is sent', $log);
        self::assertStringContainsString('OTEL_PHP_AUTOLOAD_ENABLED=true', $log);
        self::assertStringContainsString('pam composer require guzzlehttp/guzzle', $log);
        self::assertSame(1, substr_count($log, 'Nimbus telemetry:'));
    }

    public function testTheTracesEndpointAloneCounts(): void
    {
        putenv('OTEL_EXPORTER_OTLP_TRACES_ENDPOINT=http://127.0.0.1:4318/v1/traces');

        Telemetry::fromEnvironment();

        self::assertStringContainsString('Nimbus telemetry:', (string) file_get_contents($this->log));
    }

    public function testNothingIsReportedWithoutAnEndpointOrWhenTracingIsTurnedOff(): void
    {
        Telemetry::fromEnvironment();
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318');
        putenv('NIMBUS_TRACING=0');
        Telemetry::fromEnvironment();
        putenv('NIMBUS_TRACING');
        putenv('OTEL_SDK_DISABLED=true');
        Telemetry::fromEnvironment();

        self::assertSame('', (string) file_get_contents($this->log));
    }

    public function testNothingIsReportedWhenTheSdkGivesATracer(): void
    {
        putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318');
        $scope = Sdk::builder()
            ->setTracerProvider(new TracerProvider(new SimpleSpanProcessor(new InMemoryExporter())))
            ->buildAndRegisterGlobal();
        try {
            $telemetry = Telemetry::fromEnvironment();
        } finally {
            $scope->detach();
        }

        self::assertNotNull($telemetry->tracer());
        self::assertSame('', (string) file_get_contents($this->log));
    }

    public function testAMissingSdkNamesThePackagesToInstall(): void
    {
        // A process whose autoloader cannot find the SDK, as in an app that never installed it.
        $script = <<<'PHP'
            <?php
            $loader = require $argv[1];
            $loader->unregister();
            spl_autoload_register(static function (string $class) use ($loader): void {
                if (!str_starts_with($class, 'OpenTelemetry\\SDK\\')) {
                    $loader->loadClass($class);
                }
            });
            ini_set('error_log', $argv[2]);
            putenv('OTEL_EXPORTER_OTLP_ENDPOINT=http://127.0.0.1:4318');
            echo Nimbus\Telemetry\Telemetry::fromEnvironment()->tracer() === null ? 'no tracer' : 'tracer';
            PHP;
        $file = (string) tempnam(sys_get_temp_dir(), 'nimbus-otel-nosdk-');
        file_put_contents($file, $script);
        try {
            $output = (string) shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, $file, dirname(__DIR__, 2) . '/vendor/autoload.php', $this->log])));
        } finally {
            unlink($file);
        }

        self::assertSame('no tracer', $output);
        $log = (string) file_get_contents($this->log);
        self::assertStringContainsString('the OpenTelemetry SDK is not installed', $log);
        self::assertStringContainsString('pam composer require open-telemetry/sdk open-telemetry/exporter-otlp guzzlehttp/guzzle', $log);
    }
}
