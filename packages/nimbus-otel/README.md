# pushinbr/nimbus-otel

[Documentation](https://pamphp.com/basics/routing/)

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
Telemetry::fromEnvironment()->install($app);
```

Documentation: [docs/nimbus/observabilidade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/observabilidade.md).

## Metrics

With `NIMBUS_METRICS=1`, `/metrics/app` serves request latency by route, worker
memory, database query durations by operation, job counters and queue sizes. Cache
reads are counted for the stores you wrap:

```php
$cache = new Repository($telemetry->cacheStore($redisStore, 'redis')); // nimbus_cache_lookups_total
```

## Grafana dashboards

`resources/grafana/` ships three dashboards (Grafana 10.4 or newer):

| File | UID | Shows |
| --- | --- | --- |
| `nimbus-http.json` | `nimbus-http` | Rate, 5xx ratio and p50/p95/p99 by route, slowest routes, status codes, workers, RSS per worker, draining workers |
| `nimbus-jobs.json` | `nimbus-jobs` | Runs by job and outcome, failure ratio, p95 duration by job, queue depth and pending/delayed/running/failed per queue |
| `nimbus-cache-db.json` | `nimbus-cache-db` | Cache hit ratio by store, queries and p95 by operation, slowest database and HTTP spans (Tempo) |

Import them in *Dashboards > New > Import* and pick the Prometheus (and Tempo)
datasource, or mount the directory in a file provider:

```yaml
# /etc/grafana/provisioning/dashboards/nimbus.yaml
apiVersion: 1
providers:
  - name: nimbus
    folder: Nimbus
    type: file
    options: { path: /var/lib/grafana/dashboards/nimbus }
```

Prometheus renames the `job` label of the job metrics to `exported_job`, because it
clashes with the scrape `job`; the dashboards read `exported_job`. Recipe with
Prometheus, Tempo and the collector:
[docs/nimbus/grafana.md](https://github.com/push-in/pam/blob/main/docs/nimbus/grafana.md).

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-otel`); `push-in/nimbus-otel` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
cd packages/nimbus-otel
composer config repositories.monorepo '{"type": "path", "url": "../*", "options": {"symlink": true}}'
composer update && composer test
```

## License

Apache-2.0. See [LICENSE](LICENSE).
