# Changelog

All notable changes to `pushinbr/nimbus-otel` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.3 - 2026-12-30

### Added

- Grafana dashboards in `resources/grafana/`: `nimbus-http` (rate,
  5xx ratio and latency quantiles by route, slowest routes, status codes, workers, RSS,
  draining workers), `nimbus-jobs` (runs by job and outcome, failure ratio, p95 duration,
  queue depth and the pending/delayed/running/failed series of nimbus-queue-dashboard) and
  `nimbus-cache-db` (cache hit ratio by store, query rate and p95 by operation). The
  Prometheus datasource is the `${DS_PROMETHEUS}` input, so they import through the UI, the
  API or file provisioning. `MetricSeries` lists every series they query, and the tests
  fail when a dashboard queries a series that nothing writes.
- `db_client_operation_duration_seconds{db_operation_name}`, the duration the database
  driver already measures for each query of the container's `ArcanoDatabaseProvider`,
  named and bucketed after the OpenTelemetry semantic conventions. The operation is the
  first SQL keyword after comments and parentheses (`SELECT`, `INSERT`, ..., else
  `OTHER`); the SQL text is never a label. With the OpenTelemetry SDK, the same durations
  go to the `db.client.operation.duration` histogram (attribute `db.operation.name`).
- `Telemetry::cacheStore($store, 'redis')` wraps a cache `Store` and counts each read in
  `nimbus_cache_lookups_total{store, result="hit|miss"}`. Tag version keys and locks are not
  counted, and the wrapped store keeps its own locks and atomic window counter (rate
  limiting). Without `NIMBUS_METRICS=1` it returns the store itself.

### Fixed

- `RequestTracer` checks `PAM_TASK_WORKER` when a request arrives, not when `Telemetry::install()`
  runs. PAM 2.2.43 forks the task worker from a process that already
  booted the application without that variable, so every tick of `pam start --task-workers`
  became a `POST` request span. The worker id and task-worker fix of `nimbus_worker_resident_memory_bytes`
  comes with pushinbr/nimbus.

## 0.8.2 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`Telemetry`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.1 - 2026-12-13

### Security

- `TracingHttpClient` (`Telemetry::httpClient()`) passes the request on with every field and only
  adds the trace headers, through `HttpRequest::withHeader()`. It rebuilt the request and dropped
  `resolve`, so a `WebhookChannel` given a traced `CurlHttpClient` lost its DNS pin and resolved the
  host again after checking it (a DNS rebinding window around the SSRF guard). A `Traceparent`
  header in another case is replaced instead of sent twice. The package now requires
  `pushinbr/nimbus` ^0.8.15, the first release with that method.

### Fixed

- `Telemetry::fromEnvironment()` writes a warning to the PHP error log when an OTLP endpoint
  (`OTEL_EXPORTER_OTLP_ENDPOINT` or `OTEL_EXPORTER_OTLP_TRACES_ENDPOINT`) is set but the
  OpenTelemetry SDK gives no tracer: not installed, autoload off, or failed to start (for example
  without a PSR-18 client and PSR-17 factories). It named nothing, and no Nimbus span was sent. The
  warning names the packages to install; `NIMBUS_TRACING=0` or `OTEL_SDK_DISABLED=true` silence it.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Telemetry` from `pushinbr/nimbus`.
