# Changelog

All notable changes to `pushinbr/nimbus-otel` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.2 - 2026-12-02

### Added

- `Telemetry::cacheStore($store, 'redis')` wraps a cache `Store` and counts each
  read in `nimbus_cache_lookups_total{store, result="hit|miss"}`. Tag version keys
  and locks are not counted. Without `NIMBUS_METRICS=1` it returns the store itself.
- `nimbus_db_query_duration_seconds{operation}` histogram, fed by the duration the
  database driver already measures for each query. `operation` is the first SQL
  keyword (`SELECT`, `INSERT`, ..., else `OTHER`); the SQL text is never a label.
  Installed by `Telemetry::install()` only when Prometheus metrics are on.
- Grafana dashboards in `resources/grafana/`: `nimbus-http` (rate, 5xx ratio and
  latency quantiles by route, slowest routes, status codes, workers, RSS, draining),
  `nimbus-jobs` (runs by job and outcome, failure ratio, p95 duration, queue depth and
  pending/delayed/running/failed per queue) and `nimbus-cache-db` (cache hit ratio,
  query rate and p95 by operation, slowest database and HTTP spans from Tempo).
  Datasources are `${DS_PROMETHEUS}` / `${DS_TEMPO}`, so they import through the UI
  or file provisioning.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Telemetry` from `pushinbr/nimbus`.
