<?php

declare(strict_types=1);

namespace Nimbus\Telemetry;

use Nimbus\Container\Container;
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Lifecycle\RequestLifecycleObserver;
use Nimbus\Metrics\Histogram;
use Nimbus\Metrics\MetricsRegistry;
use Pam\Http\Request;
use Pam\Http\Response;

/**
 * `nimbus_db_query_duration_seconds{operation}`: the duration the driver
 * already measured for each query, labelled by its first keyword
 * (`SELECT`, `INSERT`, ...; anything else is `OTHER`). The SQL text never
 * becomes a label. The query listener is attached before the first request,
 * once the database provider is bound; after that the observer does nothing.
 *
 * @internal Installed by {@see Telemetry::install()} when Prometheus metrics are on.
 */
final class QueryMetrics implements RequestLifecycleObserver
{
    public const array BUCKETS = [0.0005, 0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    private const array OPERATIONS = [
        'SELECT' => true, 'INSERT' => true, 'UPDATE' => true, 'DELETE' => true, 'WITH' => true,
        'BEGIN' => true, 'COMMIT' => true, 'ROLLBACK' => true, 'SAVEPOINT' => true, 'RELEASE' => true,
        'SET' => true, 'SHOW' => true, 'CREATE' => true, 'ALTER' => true, 'DROP' => true,
        'TRUNCATE' => true, 'COPY' => true, 'CALL' => true, 'EXPLAIN' => true, 'LOCK' => true,
        'MERGE' => true, 'VALUES' => true,
    ];

    private readonly Histogram $duration;

    private bool $attached = false;

    public function __construct(MetricsRegistry $metrics, private readonly ?Container $container = null)
    {
        $this->duration = $metrics->histogram(
            'nimbus_db_query_duration_seconds',
            'Duration of database queries, by operation.',
            ['operation'],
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
        $operation = strtoupper((string) strtok(ltrim($sql), " \t\r\n("));
        $this->duration->observe($elapsedMilliseconds / 1000, [
            'operation' => isset(self::OPERATIONS[$operation]) ? $operation : 'OTHER',
        ]);
    }
}
