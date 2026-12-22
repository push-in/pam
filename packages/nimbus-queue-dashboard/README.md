# pushinbr/nimbus-queue-dashboard

Queue dashboard for [Nimbus](https://github.com/push-in/pam/tree/main/packages/nimbus): job counts
by state, throughput and time per job over the last hour, job lists without payloads, failed-job
retry and forget, and Prometheus gauges. It works with any `Nimbus\Jobs\InspectableQueue`
(`DatabaseJobQueue` in the core, `RedisJobQueue` in `pushinbr/nimbus-redis`).

Nothing runs in the background: counts are read when the API or a Prometheus scrape asks for them,
every read is bounded, and throughput is written by the workers in small batches.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then add the package to a
Nimbus application:

```bash
pam composer require pushinbr/nimbus-queue-dashboard
```

Requires PHP 8.4 and the `pushinbr/nimbus` release that adds `Nimbus\Jobs\InspectableQueue`.

## Quick start

```php
use Nimbus\Auth\Gate;
use Nimbus\Auth\Principal;
use Nimbus\Jobs\DatabaseJobQueue;
use Nimbus\Jobs\InvokableJobHandler;
use Nimbus\Jobs\JobWorker;
use Nimbus\Middleware\StartSessionMiddleware;
use Nimbus\Middleware\VerifyCsrfTokenMiddleware;
use Nimbus\QueueDashboard\QueueDashboard;

$queue = new DatabaseJobQueue($databases, $codec, queue: 'default');

// 1. Abilities. Both are denied until you define them.
$gate = $app->container()->get(Gate::class);
$gate->define('viewQueues', static fn (Principal $user): bool => $user->identifier() === '1');
$gate->define('manageQueues', static fn (Principal $user): bool => $user->identifier() === '1');

// 2. The dashboard. Pass a cache store shared by the workers (RedisCacheStore) to get throughput.
$dashboard = QueueDashboard::fromApp($app, $cacheStore)->queue($queue);

// 3. The HTTP API under a prefix: session and CSRF middleware first, then authentication.
$dashboard->mount($app, '/ops/queues', StartSessionMiddleware::class, VerifyCsrfTokenMiddleware::class);

// 4. Throughput: wrap the handler of each worker with its queue name.
$worker = new JobWorker($queue, $dashboard->recording(new InvokableJobHandler($app->container()), 'default'));

// 5. Prometheus gauges, read at scrape time.
$dashboard->metrics($metricsRegistry);
```

`mount()` runs the middleware you pass, then authentication through the container's
`Authenticator`. With cookie sessions, pass your session and CSRF middleware; with bearer tokens no
CSRF middleware is needed. `routes(RouteRegistrar $routes)` registers the same handlers on a group
you build yourself.

As a second line of defence, the write endpoints refuse a request that a browser sent from another
origin, even when the CSRF middleware is missing: `Sec-Fetch-Site` must be `same-origin` (or
`none`), and without it `Origin` must name the request's `Host`. Requests without either header
(scripts, `curl`) and requests with a `Bearer` token pass; other `Authorization` schemes (Basic,
Digest, Negotiate) do not, because the browser sends those credentials by itself. Serve the dashboard from the
same origin as the page that calls it.

## Abilities

| Ability | Grants |
| --- | --- |
| `viewQueues` | the overview and the job lists |
| `manageQueues` | retry and forget failed jobs (`canManage` in the overview) |

Both are checked by every handler. They are denied while the
application has not defined them and has no `Gate::before()` hook: a principal whose `can()` returns
true for everything, or a token with the `*` scope, is not enough. This matches Laravel Horizon's
gate, which is closed outside the local environment until you define it.

## HTTP API

Paths are relative to the mount point.
Responses carry `cache-control: no-store, private`. Errors are `application/problem+json`: 401
without a principal, 403 without the ability or for a cross-origin write, 404 for an unknown queue or failed job, 422 for
invalid parameters.

| Method and path | Body | Response |
| --- | --- | --- |
| `GET /` | | `{"queues": [...], "generatedAt": 1733150460, "canManage": true}` |
| `GET /{queue}/jobs?state=pending&limit=50` | | `{"data": [...]}` |
| `POST /{queue}/failed/{id}/retry` | | `{"retried": 1}` |
| `POST /{queue}/failed/retry` | `{"ids": ["..."]}` or `{"all": true}` | `{"retried": N}` |
| `DELETE /{queue}/failed/{id}` | | `{"forgotten": 1}` |
| `POST /{queue}/failed/forget` | `{"ids": ["..."]}` or `{"all": true}` | `{"forgotten": N}` |

Each queue of the overview:

```json
{
  "name": "default",
  "driver": "database",
  "counts": {"pending": 0, "delayed": 0, "running": 0, "failed": 0},
  "throughput": {
    "window": 3600, "processed": 0, "failed": 0, "perMinute": 0.0, "avgMs": null,
    "series": [{"t": 1733146920, "processed": 0, "failed": 0, "avgMs": null}]
  }
}
```

- `driver` is `database`, `redis` or `other` (or the value given to `queue($queue, driver: ...)`).
- `series` has 60 entries, one per minute, oldest first; `t` is the minute start in Unix seconds.
- `processed` counts job runs (attempts) that finished; `failed` counts the runs that threw or
  returned `Retry` or `DeadLetter`; `avgMs` is the mean run time, null when nothing ran.

Job rows: `id`, `name` (the `jobName()` of the job, or null), `attempts`, `maxAttempts`,
`availableAt`, `leaseUntil`, `failure` (exception class) and `failedAt`. `state` is `pending`,
`delayed`, `running` or `failed`; `limit` goes from 1 to 200. Payloads are never returned: they may
hold personal data. For failed jobs the name is read from the start of the `JobCodec` envelope, and
`maxAttempts`, `availableAt` and `leaseUntil` are null.

Bulk calls handle at most 1,000 failed jobs: `ids` takes 1 to 1,000 ids, and `all` takes up to the
1,000 most recent failed jobs of the queue, read 100 at a time (a failed job keeps its whole payload,
up to 64 KiB). Ids that are no longer failed are skipped and not counted. With more than 1,000 failed
jobs, call `all` again.

## Throughput

`QueueStats` keeps, per queue and minute, the runs, the failed runs and the total time in
milliseconds, in any `Nimbus\Cache\Store`. Use `RedisCacheStore` (`pushinbr/nimbus-redis`) so every
worker adds to the same counters; with `MemoryStore` the API only sees runs of its own process, so
workers running in other processes show zero throughput.

Workers sum runs in memory and write them with a few `increment()` calls at most every 5 seconds,
when the minute changes and when the handler is destroyed. Call `$dashboard->stats()?->flush()` if a
long-lived worker should write before its next job. Keys expire after 2 hours. A store failure drops
the pending batch and never fails the job. Reading one queue costs one `get()` per minute, plus two
for minutes with runs.

## Prometheus

`metrics(MetricsRegistry $registry)` registers callback gauges, labelled by `queue`:

- `nimbus_queue_pending`
- `nimbus_queue_delayed`
- `nimbus_queue_running`
- `nimbus_queue_failed`

The queues are counted once per scrape for the four gauges. Job counters and durations by job class
(`nimbus_jobs_total`, `nimbus_job_duration_seconds`) come from `pushinbr/nimbus-otel`.

## Evaluated packages

Checked on Packagist on 2026-12-02 before writing this package, and again on 2026-12-22
(`https://packagist.org/search.json?q=queue+dashboard`, 110 results).

| Package | Downloads | License | Last release | Why not used |
| --- | ---: | --- | --- | --- |
| `laravel/horizon` | 128.6M | MIT | v5.52.0, 2026-11-16 | Requires `illuminate/queue`, `illuminate/support` and Carbon; Redis queues only. |
| `romanzipp/laravel-queue-monitor` | 2.1M | MIT | 5.5.0, 2026-10-11 | Laravel queue events and Eloquent tables. |
| `spatie/laravel-failed-job-monitor` | 3.3M | MIT | 4.5.0, 2026-04-28 | Laravel only; notifies about failures, no dashboard. |
| `dereuromark/cakephp-queue` | 1.2M | MIT | 8.18.0, 2026-11-03 | A CakePHP queue with its own admin; tied to CakePHP. |
| `zhuravljov/yii2-queue-monitor` | 228K | BSD-3-Clause | 0.3.4, 2020-08-04 | Yii2 only; no release since 2020. |
| `ptrofimov/beanstalk_console` | 129K | MIT | 1.9.2, 2026-07-12 | Standalone web app for Beanstalkd servers, not a library. |
| `anousss007/vigilance`, `devifyo/watchtower`, `sandermuller/laravel-queue-insights` | 11K-60K | MIT | 2026-09 to 2026-12 | Laravel queue monitors (`illuminate/queue`, `illuminate/console`). |
| `se7enxweb/expqueue` | 60K | GPL-2.0-or-later | v0.1.13, 2026-12-04 | GPL; cannot be a dependency of an Apache-2.0 package. |
| `symfony/messenger` | 163.7M | MIT | v8.2.0, 2026-11-27 | A queue component with CLI failed-message commands; no dashboard and not the Nimbus queue. |

No framework-agnostic PHP library reads queue state through an interface a Nimbus queue could
implement. This package is the thin layer over `InspectableQueue`, `Cache\Store`, `Gate` and
`MetricsRegistry` from the core, with no dependency beyond `pushinbr/nimbus`.

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam) monorepo
(`packages/nimbus-queue-dashboard`); `push-in/nimbus-queue-dashboard` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests` (and the Redis test
connection of `packages/nimbus-redis/tests`):

```bash
scripts/nimbus-package-test.sh nimbus-queue-dashboard
```

The tests run the dashboard over a real `DatabaseJobQueue` on SQLite, and over a real
`RedisJobQueue` when `NIMBUS_TEST_REDIS=host:port` is set.

## License

Apache-2.0. See [LICENSE](LICENSE).
