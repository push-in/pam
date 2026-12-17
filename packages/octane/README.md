<div align="center">

# PAM Octane

### Laravel Octane, powered by PAM's C core.

Boot Laravel once. Keep Octane's trusted lifecycle. Let PAM own the runtime.

[Documentation](https://pamphp.com/laravel/octane/)

</div>

PAM Octane connects PAM's native HTTP transport directly to Laravel Octane's
worker. Octane continues to own application isolation, lifecycle events and
request cleanup; PAM owns PHP Embed, networking, streaming, supervision and
C-core infrastructure.

```text
HTTP → PAM / C core → PamClient → Octane Worker → Laravel
HTTP ← PAM / C core ← PamClient ← Octane Worker ← Laravel
```

## Start here

With stock `laravel/octane` (2.27+), Octane's own commands run on PAM:

```bash
composer require laravel/octane pushinbr/pam-octane
php artisan octane:install --server=pam   # finds pam or offers PAM's install script
php artisan octane:start                  # OCTANE_SERVER=pam; also --server=pam
php artisan octane:reload                 # zero downtime
php artisan octane:status
php artisan octane:stop
```

`Octane::table()`, the shared `octane` cache store, `Octane::concurrently()`
and task dispatch (`--task-workers=N`) and `Octane::tick()` work as on Swoole.
Every command also runs as `pam artisan ...`. The PAM-managed commands below
(`pam octane:start` and so on) keep working and run a detached application
under PAM's supervisor.

PAM Octane is a Composer product that connects a Laravel application to the
PAM Runtime; it is not a standalone server. Install PAM first, then add Octane
and the bridge from inside the Laravel application:

```bash
curl --proto '=https' --proto-redir '=https' --tlsv1.2 \
    --connect-timeout 15 --max-time 60 --max-filesize 1048576 -fsSL \
    https://pamphp.com/install | sh

pam doctor
cd my-laravel-app
pam composer require laravel/octane pushinbr/pam-octane
pam octane:start
```

PAM Octane follows PAM's versioned release train. Install a tagged stable
version for production; pre-release tags are intended for staging and feedback.

Open <http://127.0.0.1:8000>. That is the complete development setup.

Laravel Octane's options work as usual:

```bash
pam octane:start --host=0.0.0.0 --port=8080 --workers=8 --max-requests=10000
pam octane:start --watch          # foreground, restarts on file changes
pam octane:status | pam octane:reload | pam octane:stop
```

Each project gets its own managed application name, so several Laravel
projects can run side by side; pass `--name=` to choose one.

On Linux, `octane:start` boots Laravel once in a prefork zygote and forks the
workers from that booted application: a worker (a new one, a recycled one after
`--max-requests`, or one replacing a crashed worker) is ready in a few
milliseconds and shares the booted memory copy-on-write. `octane:reload` boots
a fresh zygote from the current code. Database and Redis connections opened
while booting are closed before the fork, PRNG seeds and file offsets are per
worker. If the boot leaves any other connection or pipe open (a socket client,
a helper started with `proc_open`), PAM boots Laravel in every worker instead
and its log names the descriptor; with `PAM_PREFORK_BOOT=app` PAM forks anyway
and closes it. Register `\Pam\Fork::beforeFork()` /
`\Pam\Fork::afterFork()` (or `pam_on_fork()`) callbacks for anything else your
application must reset per process. Set `PAM_PREFORK_BOOT=engine` to boot
Laravel in every worker instead. See
[docs/production.md](https://github.com/push-in/pam/blob/main/docs/production.md)
for details and measurements.

For public, anonymous read endpoints, PAM can serve an explicitly opted-in
response from the C core without re-entering PHP. The cache is disabled until paths
are listed, and authenticated or cookie-bearing requests always bypass it:

```dotenv
PAM_RESPONSE_CACHE_PATHS=/api/catalog,/api/health-summary
PAM_RESPONSE_CACHE_VARY_HEADERS=accept-language
PAM_RESPONSE_CACHE_TTL_MS=30000
PAM_RESPONSE_CACHE_STALE_WHILE_REVALIDATE_MS=5000
PAM_RESPONSE_CACHE_MAX_ENTRIES=1024
PAM_RESPONSE_CACHE_MAX_BYTES=67108864
PAM_PHP_QUEUE_CAPACITY=1024
PAM_ROUTE_METRICS=false
PAM_ROUTE_METRICS_MAX_ENTRIES=256
PAM_RESPONSE_CACHE_PURGE_PATH=/__pam/cache/purge
PAM_RESPONSE_CACHE_PURGE_SECRET=a-random-secret-with-at-least-32-bytes
PAM_RESPONSE_CACHE_TAG_HEADER=x-pam-cache-tags
```

Only `GET 200` responses without `Set-Cookie`, `private`, or `no-store` are
stored. Concurrent cold requests for the same key collapse into one Laravel
execution. Query strings are part of the key.

## Why this bridge exists

PAM already embeds PHP and provides a persistent native HTTP runtime. This
package deliberately does not duplicate Octane's Laravel lifecycle. It adapts
PAM's request and response objects to Octane's public `Client` contract and then
uses the real `Laravel\Octane\Worker`.

That gives an application:

- one warm Laravel application per worker;
- Octane's request sandbox and lifecycle events;
- PAM's bounded streaming and client backpressure;
- correct cookies, uploads, `HEAD`, streamed and binary responses;
- one safe Laravel execution slot per worker;
- normal Laravel package discovery and configuration.

## Configure

The defaults are production-safe and require no configuration. To customize
limits, publish the small configuration file:

```bash
pam artisan vendor:publish --tag=pam-octane-config
```

Environment variables include:

```dotenv
PAM_HOST=127.0.0.1
PAM_PORT=8000
PAM_REQUEST_TIMEOUT_MS=30000      # default: octane.max_execution_time
PAM_MAX_BODY_BYTES=2097152
PAM_MAX_RESPONSE_BYTES=268435456
```

HTTPS is terminated by PAM when `PAM_TLS_CERT` and `PAM_TLS_KEY` point to PEM
files (HTTP/2 and HTTP/3 are negotiated automatically).

Uploads are streamed to temporary files, like PHP-FPM does: a 1 GB upload
works with the default `memory_limit`. PHP's `upload_max_filesize`,
`post_max_size`, `max_file_uploads` and `upload_tmp_dir` apply, uploaded files
work with `is_uploaded_file()`/`move()`, and they are deleted when the request
ends. `PAM_MAX_BODY_BYTES` only bounds bodies held in memory (JSON, raw and
urlencoded bodies). PHP settings can be provided with a php.ini referenced by
`PHPRC` in the file passed to `--env-file`.

The request timeout follows Octane's `octane.max_execution_time` (seconds, `0`
disables it); `PAM_REQUEST_TIMEOUT_MS` overrides it. A request past the timeout
is answered `504 Gateway Timeout`, even when the handler blocks, and its worker
is replaced.

`octane:reload` and `--max-requests` recycling are make-before-break: the
replacement worker boots and warms up before the old one drains, and draining
finishes in-flight and just-accepted requests (`Connection: close`) instead of
closing connections. Listening sockets belong to the PAM master: a replacement
adopts the socket its predecessor listened on, so no listener with queued
connections is ever closed by a recycle or a reload, with or without
`net.ipv4.tcp_migrate_req`.

`--max-requests` is a ceiling on when a worker asks to be replaced, not on how
many requests it serves. With several workers each one gets a limit between
75% and 100% of the value, so they never recycle together. A worker that
reaches its limit keeps serving while its replacement boots (bounded by
`--startup-timeout`), then drains; the requests it serves past the limit are
the ones that arrive during that boot. A strict cut would leave the slot empty
for the boot and, with a single worker, refuse connections.

`maxConcurrentRequests` is intentionally fixed to `1` for Laravel. Framework
managers and facades contain process-global mutable state. Scale safely with
multiple supervised PAM workers instead of overriding that boundary.

## Edge page cache

PAM can serve whole pages from the C core without entering PHP, like a Varnish in
front of Laravel, with no extra process. It is opt-in: enable it, then mark the
routes that are the same for every visitor.

```dotenv
PAM_RESPONSE_CACHE=true
```

```php
use Pam\Octane\Http\Middleware\CacheResponse;

Route::get('/products/{product}', ShowProduct::class)
    ->middleware(CacheResponse::for(ttl: 600, staleWhileRevalidate: 60, tags: ['products', 'product:{product}']))
    ->withoutMiddleware(CacheResponse::STATEFUL);

// or the alias: ->middleware('pam.cache:600,60,products,product:{product}')
```

The middleware sets `Cache-Control: public, max-age=0, s-maxage=600,
stale-while-revalidate=60` and `Pam-Cache-Tags`; `{product}` becomes the route
parameter (a model's key). It leaves alone responses that set cookies, are
streamed or downloads, have a non-cacheable status, or that the application
marked `private`, `no-store` or `no-cache`.

A marked response also gets `Vary: Accept, X-Requested-With, X-PJAX`, after
any names it already lists. Laravel answers JSON or HTML by those headers
(`expectsJson()` in the exception handler, `wantsJson()` in controllers), so
the cache keeps one variant per value: an XHR's JSON is never served to a
browser, nor a PJAX response's HTML to an XHR. The cache key is the URL plus the `X-Forwarded-*`/`Forwarded`
headers: a page that changes with any other request header
(`Accept-Language`, for one) must list it in `Vary` itself.

PAM never stores a response that sets a cookie and, by default, never uses the
cache for requests that carry `Cookie` or `Authorization`, so a page rendered
for one user can never be served to another. Browsers send the session cookie
everywhere, so for public pages:

1. remove the session/cookie/CSRF middleware from the cached routes
   (`->withoutMiddleware(CacheResponse::STATEFUL)`), and
2. set `PAM_RESPONSE_CACHE_ALLOW_COOKIES=true` so those requests may be served
   from the cache.

Only do 2. when every cached route renders the same page for everyone (no
`@auth`, no CSRF tokens, no flashed messages).

Removing `STATEFUL` also removes CSRF protection, so keep state-changing
routes (`POST`, `PUT`, `DELETE`) out of a group that removes it.

Purge when data changes:

```php
use Pam\Octane\Facades\Pam;

Pam::purge('products', 'product:42');   // by tag
Pam::purgeUrl('/products/*');            // by URL or path prefix
Pam::purgeAll();
```

or let models purge their own tags (`products`, `products:42`) after the
transaction commits:

```php
use Pam\Octane\Cache\PurgesPageCache;

class Product extends Model
{
    use PurgesPageCache;   // override pageCacheTags() to choose the tags
}
```

Inside a PAM worker the purge is immediate and reaches the other workers in
about 100 ms. Queue workers, Artisan, the scheduler and `pam cache:purge
--tag=products` write to `storage/framework/cache/pam-page-cache.log`
(`PAM_RESPONSE_CACHE_INVALIDATION_LOG`), which every worker tails.

Other settings: `PAM_RESPONSE_CACHE_MAX_BYTES` (64 MiB per worker, LRU),
`PAM_RESPONSE_CACHE_MAX_ENTRIES`, `PAM_RESPONSE_CACHE_IGNORED_QUERY_PARAMS`
(`utm_*,gclid,fbclid`), `PAM_RESPONSE_CACHE_COMPRESS` (precompressed brotli
and gzip copies) and `PAM_RESPONSE_CACHE_STATUS_HEADER` (`X-Pam-Cache:
HIT|STALE|MISS|BYPASS`). Hits, misses, stale serves, bytes and evictions are in
PAM's Prometheus metrics (`pam_http_response_cache_*`). The full rules are in
PAM's [production guide](https://github.com/push-in/pam/blob/main/docs/production.md).

## Tables, cache, tasks and ticks

The Octane features that only work on Swoole in Octane itself also work on PAM
(runtime 2.2.15 or newer):

| Feature | On PAM |
| --- | --- |
| Octane tables (`octane.tables`) | Shared memory, one copy for every worker; `Swoole\Table` API (`set`, `get`, `incr`, `decr`, `del`, `exists`, `count`, iteration) and Octane's column size checks |
| `octane` cache store | A shared table sized by `octane.cache` (`rows`, `bytes`), with increments and `interval()` |
| `Octane::concurrently()` and task dispatch | Task workers started with `--task-workers` |
| `Octane::tick()` | One tick per second, delivered to a task worker |

```bash
pam octane:start --workers=8 --task-workers=2
```

```php
use Pam\Octane\PamOctane;

PamOctane::table('example')->incr('taylor', 'votes');

[$users, $orders] = Octane::concurrently([
    fn () => User::count(),
    fn () => Order::count(),
]);

Octane::tick('heartbeat', fn () => Cache::store('octane')->increment('beats'))->seconds(10);
```

- **Tables.** Released Octane versions declare `Octane::table()` with a
  `Swoole\Table` return type, so use `PamOctane::table($name)`. Octane versions
  with PAM table support (`octane:start --server=pam`) also accept
  `Octane::table($name)`. As on Swoole, the number of rows is fixed (rounded up
  to a power of two); `set()` returns `false` when the table is full. Keys
  longer than 64 bytes are stored under a digest instead of being truncated.
  A table's memory is reserved the first time a worker uses it and is only
  committed as rows are written; configured but unused tables cost nothing. The master
  owns the memory: rows survive `--max-requests` recycling, `octane:reload`
  and crashed workers, and are released when the server stops.
- **Cache.** With task workers the `octane` store is shared by every worker
  (ticks and intervals need one clock). Without them it stays the per-worker
  array store of earlier releases unless `PAM_OCTANE_SHARED_CACHE=true`
  (`pam-octane.shared_cache`); `false` keeps it per worker.
- **Task workers** are opt-in: `--task-workers=N` (or `auto`, one per CPU, or
  `PAM_OCTANE_TASK_WORKERS`). They boot the application like HTTP workers,
  listen only on a private loopback address with a per-server random token,
  are recycled, reloaded and restarted like HTTP workers, and a new task goes
  to an idle task worker first. `Octane::concurrently($tasks, $waitMs)`
  returns `false` for a task still running after `$waitMs` and throws
  `TaskTimeoutException` when none finished; exceptions in tasks are rethrown
  as `TaskException`, as on Swoole. Without task workers, `concurrently()`
  keeps running tasks sequentially. Each task counts towards `--max-requests`:
  PHP keeps a few hundred bytes for every serialized closure it unserializes
  (the same with `php-cli` and on Swoole), so a task worker that never
  recycles grows slowly; with the default limit its memory stays flat.
- **Ticks** honour `octane.tick` (default `true`) and need task workers.
- A worker killed in the middle of a table write (`SIGKILL`, out of memory)
  never leaves a torn row: the next worker that needs that part of the table
  repairs it, and the interrupted write is dropped like an evicted entry.
- `PAM_SHARED_MEMORY_MAX_BYTES` caps the shared memory a server can reserve
  (default: half of the machine's memory).

## Production

The package owns the Octane bridge; the PAM binary owns process supervision.
For a supervised production cluster, run Artisan as the worker entrypoint:

```bash
pam start artisan \
  --workers 8 \
  --max-requests 100000 \
  --admin-address 127.0.0.1:3010 \
  -- pam:octane --host=0.0.0.0 --port=8000
```

PAM then provides crash recovery, health checks, worker recycling and
generational `SIGHUP` reloads. Queue workers, Horizon and the scheduler remain
separate supervised processes.

For systemd, copy the hardened
[`pam-octane.service`](https://github.com/push-in/pam/blob/main/packaging/pam-octane.service)
unit and place deployment-specific values in
`/etc/pam/pam-octane.env`. The unit binds application HTTP to loopback and keeps
the control plane on `127.0.0.1:3010` by default.

Workloads with different latency or memory profiles can run in isolated pools:

```bash
pam octane:start \
  --ingress-address=0.0.0.0:8000 \
  --pool=api=8@/api,/graphql \
  --pool=web=4@* \
  -- --host=0.0.0.0 --port=8000
```

The C ingress streams HTTP and WebSocket traffic, uses segment-aware longest
prefix routing, and keeps each pool's Laravel container, PHP heap, OPcache and
restart boundary independent. Exactly one `*` fallback is required. Terminate
TLS/HTTP3 at the edge when pools are enabled; internal traffic is loopback-only.

## Compatibility

The maintained matrix is:

| PHP | Laravel | Octane |
| --- | --- | --- |
| 8.5 (default) | 12.x | 2.27+ |
| 8.5 (default) | 13.x | 2.27+ |
| 8.4 (supported) | 12.x | 2.27+ |
| 8.4 (supported) | 13.x | 2.27+ |

PAM Octane requires the PAM runtime. Running `php artisan pam:octane` reports a
clear error because ordinary PHP CLI does not contain PAM's native server.

## Troubleshooting

Run these commands from the Laravel project root before opening a report:

```bash
pam --version
pam doctor .
pam artisan about
pam octane:status
```

- If the package reports that the PAM runtime is missing, replace `php artisan`
  with `pam artisan` or use `pam octane:start`.
- If a worker grows after repeated requests, reproduce with one worker, inspect
  request-scoped singletons and run the soak contract before lowering
  `--max-requests`.
- If requests stall, identify blocking PDO, filesystem, HTTP or extension calls;
  use PAM's cooperative clients, an isolated process pool or additional workers.
- If a reverse proxy cannot connect, keep the PAM listener private but bind it to
  the interface reachable by that proxy. Never expose the admin listener publicly.

Sanitize diagnostics: remove credentials, cookies, authorization headers,
private URLs and application data.

## Quality

```bash
composer verify
```

The suite checks request marshalling, output buffers, repeated headers, cookies,
streaming, `HEAD`, package discovery and invalid context handling. Integration
tests in the PAM repository cover the native transport and Laravel runtime.

## Runtime capabilities

- generational reload, status, stop and control-plane health;
- route-aware worker pools with crash and memory isolation;
- cooperative Fiber scheduling and HTTP/Redis clients;
- isolated bounded PDO and process pools for blocking work;
- production response cache with tags, authenticated invalidation, collapse and
  stale-while-revalidate;
- bounded route metrics plus Pulse, Telescope and OpenTelemetry integration.

PAM Octane is Apache-2.0 licensed.

Usage questions belong in PAM GitHub Discussions. Reproducible defects use the
main PAM issue tracker, and vulnerabilities must use private GitHub Security
Advisories as described in `SECURITY.md`.

## Repository model

PAM Octane is developed in `packages/octane` alongside the runtime so transport
and lifecycle changes can be tested atomically. It remains an independent,
optional Composer package: applications that do not use Laravel or Octane do
not install it.
