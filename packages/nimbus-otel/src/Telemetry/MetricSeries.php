<?php

declare(strict_types=1);

namespace Nimbus\Telemetry;

/**
 * The Prometheus series a Nimbus application can expose, by the code that writes them, and
 * the type of each. The dashboards in `resources/grafana/` query only these.
 */
final class MetricSeries
{
    /**
     * Written to the application's registry (`/metrics/app`) by the Nimbus core and this
     * package: requests and workers (`Telemetry::install()`), queries (`install()`, once a
     * database provider is bound), jobs (`job()`), queue depth (`queueDepth()`) and cache
     * reads (`cacheStore()`).
     */
    public const array APPLICATION = [
        'http_server_request_duration_seconds' => 'histogram',
        'nimbus_worker_resident_memory_bytes' => 'gauge',
        'nimbus_workers' => 'gauge',
        'db_client_operation_duration_seconds' => 'histogram',
        'nimbus_jobs_total' => 'counter',
        'nimbus_job_duration_seconds' => 'histogram',
        'nimbus_queue_depth' => 'gauge',
        'nimbus_cache_lookups_total' => 'counter',
    ];

    /** Written to the application's registry by `QueueDashboard::metrics()` of pushinbr/nimbus-queue-dashboard. */
    public const array QUEUE_DASHBOARD = [
        'nimbus_queue_pending' => 'gauge',
        'nimbus_queue_delayed' => 'gauge',
        'nimbus_queue_running' => 'gauge',
        'nimbus_queue_failed' => 'gauge',
    ];

    /**
     * Served by the PAM runtime itself at `/metrics` (on the control plane, `--admin-address`),
     * a scrape target of its own.
     */
    public const array RUNTIME = [
        'pam_cluster_workers' => 'gauge',
        'pam_cluster_worker_info' => 'gauge',
    ];

    /** @return array<string, string> Every series above, by name. */
    public static function all(): array
    {
        return self::APPLICATION + self::QUEUE_DASHBOARD + self::RUNTIME;
    }
}
