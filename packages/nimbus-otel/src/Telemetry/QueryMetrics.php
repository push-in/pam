<?php

declare(strict_types=1);

namespace Nimbus\Telemetry;

use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Lifecycle\RequestLifecycleObserver;
use Nimbus\Metrics\DurationRecorder;
use Nimbus\Metrics\Histogram;
use Nimbus\Metrics\MetricsRegistry;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * Database query durations, as the OpenTelemetry semantic conventions name them:
 * `db_client_operation_duration_seconds{db_operation_name}` in Prometheus and
 * `db.client.operation.duration` (attribute `db.operation.name`) through the
 * OpenTelemetry SDK. The duration is the one the driver already measured; the
 * operation is the first keyword of the statement after any leading comment
 * (`SELECT`, `INSERT`, ...; anything else is `OTHER`). The SQL text never
 * becomes a label.
 *
 * The query listener is attached when the first request starts, once the
 * application has bound its database provider; from then on every query of the
 * worker is recorded, including those of jobs it runs.
 *
 * @internal Installed by {@see Telemetry::install()} when Prometheus or OpenTelemetry metrics are on.
 */
final class QueryMetrics implements RequestLifecycleObserver
{
    /** The bucket boundaries the semantic conventions advise for `db.client.operation.duration`. */
    public const array BUCKETS = [0.001, 0.005, 0.01, 0.05, 0.1, 0.5, 1.0, 5.0, 10.0];

    private const array OPERATIONS = [
        'SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => true, 'WITH' => true,
        'BEGIN' => true, 'START' => true, 'COMMIT' => true, 'ROLLBACK' => true, 'SAVEPOINT' => true,
        'RELEASE' => true, 'SET' => true, 'SHOW' => true, 'CREATE' => true, 'ALTER' => true,
        'DROP' => true, 'TRUNCATE' => true, 'COPY' => true, 'CALL' => true, 'EXPLAIN' => true,
        'LOCK' => true, 'MERGE' => true, 'VALUES' => true, 'REPLACE' => true, 'PRAGMA' => true,
    ];

    private readonly ?Histogram $duration;

    private bool $attached = false;

    public function __construct(
        ?MetricsRegistry $metrics,
        private readonly ?Container $container = null,
        private readonly ?DurationRecorder $recorder = null,
    ) {
        $this->duration = $metrics?->histogram(
            'db_client_operation_duration_seconds',
            'Duration of database client operations, by operation name.',
            ['db_operation_name'],
            self::BUCKETS,
        );
    }

    public function starting(Request $request): void
    {
        if ($this->attached) {
            return;
        }
        $this->attached = true;
        if ($this->container !== null && $this->container->has(ArcanoDatabaseProvider::class)) {
            $databases = $this->container->get(ArcanoDatabaseProvider::class);
            if ($databases instanceof ArcanoDatabaseProvider) {
                $databases->onQuery($this->record(...));
            }
        }
    }

    public function finished(Request $request, Response $response, ?\Throwable $failure): void
    {
    }

    public function record(string $sql, float $elapsedMilliseconds): void
    {
        $operation = self::operation($sql);
        $seconds = $elapsedMilliseconds / 1000;
        $this->duration?->observe($seconds, ['db_operation_name' => $operation]);
        $this->recorder?->record($seconds, ['db.operation.name' => $operation]);
    }

    /** The first keyword of a statement, past whitespace, comments and opening parentheses. */
    public static function operation(string $sql): string
    {
        $offset = 0;
        $length = strlen($sql);
        while ($offset < $length) {
            $offset += strspn($sql, " \t\r\n\f(", $offset);
            if (substr($sql, $offset, 2) === '/*') {
                $end = strpos($sql, '*/', $offset + 2);
                if ($end === false) {
                    return 'OTHER';
                }
                $offset = $end + 2;
            } elseif (substr($sql, $offset, 2) === '--') {
                $end = strpos($sql, "\n", $offset + 2);
                if ($end === false) {
                    return 'OTHER';
                }
                $offset = $end + 1;
            } else {
                break;
            }
        }
        $word = strtoupper(substr($sql, $offset, strspn($sql, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $offset)));
        return isset(self::OPERATIONS[$word]) ? $word : 'OTHER';
    }
}
