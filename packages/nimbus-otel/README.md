# pushinbr/nimbus-otel

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md)

OpenTelemetry traces and metrics for Nimbus requests, queries, jobs and HTTP calls.

Up to Nimbus 0.7 this code was part of `pushinbr/nimbus`. From 0.8 the core keeps
only the base framework and the extension points; the OpenTelemetry support lives
here, with the same namespaces, so an application only adds the package.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application:

```bash
pam composer require pushinbr/nimbus-otel
```

```php
use Nimbus\Telemetry\Telemetry;

Telemetry::fromEnvironment()->install($app);
```

Everything is off by default. `NIMBUS_METRICS=1` turns on the Prometheus route
(`/metrics/app`), which only answers peers on loopback or a private network
unless you set `NIMBUS_METRICS_TOKEN` (16+ characters, no whitespace, sent as
`Authorization: Bearer <token>`); other clients get 404. Spans need the OpenTelemetry SDK, which the package only
suggests, its OTLP exporter and a PSR-18 HTTP client with PSR-17 factories (Guzzle provides both),
configured from the environment:

```bash
pam composer require open-telemetry/sdk open-telemetry/exporter-otlp guzzlehttp/guzzle
OTEL_PHP_AUTOLOAD_ENABLED=true OTEL_SERVICE_NAME=orders-api \
OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example OTEL_EXPORTER_OTLP_PROTOCOL=http/json \
pam index.php
```

Without the SDK, or without `OTEL_PHP_AUTOLOAD_ENABLED=true`, Nimbus creates no
span, and `fromEnvironment()` logs a warning when an OTLP endpoint is set; the PAM runtime still
exports one HTTP server span per request to the same endpoint (see `docs/production.md`), and with
the SDK the Nimbus span is its child. The PAM runtime samples with `OTEL_TRACES_SAMPLER` and
`OTEL_TRACES_SAMPLER_ARG` (PAM 2.2.38 and later): use a `parentbased_*` sampler, such as
`parentbased_traceidratio` with a ratio, so the SDK follows the runtime's decision and Nimbus spans
stay with the server span.

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Metrics and Grafana dashboards

With `NIMBUS_METRICS=1`, `/metrics/app` serves request latency by route, worker memory and
database query durations by operation (`db_client_operation_duration_seconds`, named after the
OpenTelemetry semantic conventions; the SQL text is never a label). Jobs, queues and cache stores
are counted when you pass them through the telemetry:

```php
use Nimbus\Cache\Repository;

$worker = new JobWorker($queue, $telemetry->job(new SendInvoiceHandler()));  // nimbus_jobs_total
$telemetry->queueDepth('default', $queue->size(...));                          // nimbus_queue_depth
$cache = new Repository($telemetry->cacheStore($redisStore, 'redis'));         // nimbus_cache_lookups_total
```

`resources/grafana/` ships three dashboards for these series (Grafana 10.4 or newer, checked
on 13.4.1), with the Prometheus datasource as the `${DS_PROMETHEUS}` input:

| File | UID | Shows |
| --- | --- | --- |
| `nimbus-http.json` | `nimbus-http` | Rate, 5xx ratio and p50/p95/p99 by route, slowest routes, status codes, workers, RSS per worker, draining workers |
| `nimbus-jobs.json` | `nimbus-jobs` | Runs by job and outcome, failure ratio, p95 duration by job, queue depth and pending/delayed/running/failed per queue |
| `nimbus-cache-db.json` | `nimbus-cache-db` | Cache hit ratio and reads by store, queries and p95 by operation |

Import them in *Dashboards > New > Import*, or mount the directory in a Grafana file provider.
`Nimbus\Telemetry\MetricSeries` lists every series they query. Prometheus and Grafana setup
(Compose, plain binaries, Kubernetes) and alert rules:
[docs/nimbus/grafana.md](https://github.com/push-in/pam/blob/main/docs/nimbus/grafana.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-otel`); `push-in/nimbus-otel` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-otel
```

## License

Apache-2.0. See [LICENSE](LICENSE).
