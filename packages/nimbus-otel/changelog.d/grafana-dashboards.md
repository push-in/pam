### Added

- Grafana dashboards in `resources/grafana/` (push-in/pam-team#1278): `nimbus-http` (rate,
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
