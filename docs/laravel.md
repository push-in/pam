# Laravel on Pam

Pam runs an unmodified Laravel application in a persistent PHP Embed worker. The
integration classes live in the Pam binary under `Pam\Laravel`; the project only
depends on Laravel and its ordinary Composer packages.

## Executable compatibility matrix

Compatibility is a tested contract, not a claim based only on successful boot.
The dedicated workflow runs the same PAM binary against Laravel 12 and 13 on
PHP 8.5 Embed by default. PHP 8.4 remains in the maintained compatibility matrix.
The matrix exercises:

- HTTP kernel boot, providers, middleware, routing, validation, exceptions and
  terminating callbacks;
- Eloquent transactions and events on SQLite, MySQL and PostgreSQL;
- Redis and array cache stores, database queues, sync jobs, Artisan and scheduler
  discovery;
- encrypted cookies, CSRF, isolated sessions, authentication guards and Sanctum;
- multipart uploads, Flysystem, Blade, Livewire and Inertia;
- Scout, Reverb provider discovery, and Telescope/Pulse actively persisting
  records after real HTTP requests;
- streamed and binary responses, `HEAD`, byte ranges, backpressure,
  disconnection cancellation and response limits;
- request-scoped dependency injection through Events and Bus, locale reset,
  facade reset, scoped bindings and stable RSS.

The locked Laravel 13 contract installs Inertia, Livewire, Pulse, Reverb,
Sanctum, Scout and Telescope. Horizon and Socialite are additionally exercised
on Laravel 12 because their current stable Composer constraints do not accept
Laravel 13; PAM does not falsify or bypass upstream package constraints.

This matrix defines the technically supported surface. No runtime can truthfully guarantee
every future Laravel release, third-party package, PHP extension and application
singleton without executing that combination. Add production-specific packages
and extensions to the contract before deployment, and use only framework versions
that still receive upstream security fixes.

## Create and run

```bash
pam init my-app --template laravel
cd my-app
pam dev pam.php
curl http://127.0.0.1:3000/api/ping
```

The initializer performs the equivalent of an official Laravel `create-project`,
then adds `pam.php`, `routes/api.php`, the API route registration and Composer
scripts named `pam:dev` and `pam:start`. Use `--socket` to register Pam's native
WebSocket transport on the same listener.

Composer runs through the Embed SAPI:

```bash
pam composer install
pam composer require laravel/sanctum
pam composer update
```

Pam caches a verified Composer PHAR under the user's XDG cache. `PAM_COMPOSER`
may point to a specific trusted PHAR. The first automatic download verifies the
official SHA-384 installer signature before executing it.

## Artisan and console processes

Pam gives Artisan an explicit CLI lifecycle even though `pam start` workers
report the `pam` web server SAPI. Arguments, standard streams, exit codes, `PHP_BINARY`,
`APP_RUNNING_IN_CONSOLE`, and console package discovery remain available:

```bash
pam artisan migrate
pam artisan route:list
pam artisan test
pam artisan queue:work
pam artisan schedule:work
```

Queue workers, Horizon, and the scheduler are independent long-running console
processes. Supervise them separately from `pam start pam.php`; they must not share
the persistent HTTP worker process.

When a hardened service has a read-only application directory, set
`PAM_LARAVEL_STORAGE_PATH` to a writable directory. Pam applies it through
Laravel's `useStoragePath()` before the kernel boots and creates Laravel's
standard `app`, `framework/cache`, `framework/sessions`, `framework/views` and
`logs` subdirectories when absent. The packaged systemd unit uses `/var/lib/pam`,
provisioned by `StateDirectory=pam`.

## Request lifecycle

The worker boots `bootstrap/app.php`, Laravel's HTTP kernel, configuration,
providers and routes once. Before the first request it also resolves the services
every request shares, as Laravel Octane does: the auth, cache, database,
filesystem, mail, queue and session managers, the cookie jar and the database
transaction manager. Cookies queued without a path or domain take them from
`config/session.php` as the worker loaded it. For each request Pam:

1. creates an Illuminate request from the native request and isolated superglobals;
2. clones the booted application container into a request sandbox, which is the
   request's application: `app()`, the `App` facade, `app('app')` and an injected
   `Application` or `Container` all resolve to it;
3. points the kernel, router, events, Bus pipeline, Eloquent, database
   connections, managers, facades, validator/translator, authorization gate,
   pipeline hub, notification channels and scoped bindings at that sandbox,
   starts the translator and Carbon in the configured locale, and forgets the
   auth guards' users, the session store and the queued cookies, so a request
   whose cleanup never ran leaves nothing to this one. When the boot made
   Inertia's response factory or SSR gateway (any `Inertia::` call in a service
   provider, or a service injected with them), they go back to the state the
   boot left them in: what a request shares (a flash message, the user, a
   toast), its root view, version and SSR exclusions end with it, the props
   shared at boot stay, and Inertia's prop objects shared at boot
   (`Inertia::scroll()`, `Inertia::defer()`) are fresh copies in every request;
4. handles the Laravel request and converts status, repeated headers, cookies and body;
5. streams `StreamedResponse` and `BinaryFileResponse` incrementally through the bounded native queue, including `Range` and `HEAD` semantics;
6. terminates the Laravel request after the response finishes or is cancelled;
7. flushes what the request left on shared services:
   - transactions the request left open, rolled back with a warning that names
     the connection (`pam laravel: rolled back 1 open transaction level(s) left
     by a request on connection mysql`). When the rollback fails (a lost
     connection, an after-rollback callback that throws), the exception goes to
     the application's exception handler, the warning names its class, the
     connection is closed and the next request reconnects, and the
     transaction's after-commit work never runs. The steps below run anyway;
   - request facades, controllers and scoped bindings;
   - auth guards, including a guard resolved at boot;
   - queued cookies, and the session store's attributes and id;
   - views and the compiled-view cache of the Blade engine;
   - query logs, log context and buffering log handlers; database connections
     and cache repositories report their events to the root application's event
     dispatcher until the next request, and then to that request's, so a
     listener a request registered with `Event::listen()` hears its own queries
     and cache events, never another request's SQL and bindings;
   - mailers and notification channels;
   - Vite's preloaded assets, Livewire's per-request state, Scout engines and
     Socialite drivers;
   - Inertia's response factory and SSR gateway, back to their boot state;
8. destroys the sandbox and restores the root application.

This model protects framework state between requests, and follows the request
listeners of Laravel Octane. What it does not reset:

- The `array` cache store keeps its entries for the life of the worker, and every
  request the worker serves shares them: a value one request stores there is read
  by the next request, whoever sent it. Never store a user's data in it, even
  through `Cache::memo()`, which writes to the store underneath. Keep what belongs
  to one request on the request, in `once()` or in a scoped binding.
- What a request registers on a service the worker resolved at boot stays for
  every later request, as under Octane: a `Gate::before()` or `Gate::define()`
  callback, a value passed to `View::share()`. Register them in a service
  provider.
- Any other object shared at boot is the same object in every request: a
  `Collection` passed to `Inertia::share()` or `View::share()` in a service
  provider and changed in place by a request (a middleware that pushes the admin
  links on it) reaches every later request. Share a closure, which runs in each
  request, or change a copy. Make Inertia's prop objects (`Inertia::scroll()`,
  `Inertia::always()`...) inside that closure, not at boot: a closure that returns
  a `scroll()` it captured at boot hands the first visitor's page to the next.
- A transaction opened outside Laravel's transaction counter (a raw `BEGIN`
  statement, `DB::getPdo()->beginTransaction()`) is not detected, so it is not
  rolled back.
- The rollback runs after the request terminates: what terminating callbacks
  (Telescope, Pulse, an audit log) wrote on the same connection inside the
  abandoned transaction is rolled back with it.

Application code must still
avoid retaining a request, user, tenant or response in global/static state, or on
the application a service provider captured at boot (`$this->app`). Worker
recycling remains a production safety boundary for third-party packages.

Laravel's managers, facades, router and several third-party packages still contain
process-global mutable state. PAM therefore enforces `maxConcurrentRequests=1`
for this host and applies the same execution slot to Socket callbacks. An unsafe
override is rejected during startup. Scale with multiple supervised workers:

```bash
pam start pam.php --workers "$(nproc)"
```

This restriction does not apply to a native PAM application, where isolated
request Fibers may remain suspended concurrently.

Streamed and binary responses are not accumulated in PHP memory. Output is split
into 64 KiB chunks, the bounded response queue applies client backpressure, disconnects cancel
the request Fiber, and `maxResponseBytes`/`maxResponseChunkBytes` enforce hard
transport boundaries. The generated `pam.php` includes production-safe defaults.

## Development reload

`pam dev pam.php` watches PHP source, routes, configuration, `.env` and Composer
metadata. Generated directories including `vendor`, `storage` and
`bootstrap/cache` are ignored. An invalid save may stop the child, but the watcher
stays alive and starts a fresh worker after the next valid change.

## Laravel Octane bridge

Applications that depend on Laravel Octane can use the optional PAM bridge while
keeping Octane's application factory, worker lifecycle events and request cleanup:

```bash
composer require laravel/octane pushinbr/pam-octane
php artisan octane:install --server=pam
php artisan octane:start
```

`pushinbr/pam-octane` 1.4 adds `pam` to Octane's own commands (`octane:start`,
`octane:reload`, `octane:stop`, `octane:status`, `octane:install`) with stock
`laravel/octane`. `pam octane:start` still starts a detached application under
PAM's supervisor.

PAM owns the native HTTP transport, event-loop I/O, streaming and process supervision;
Octane tables, the shared `octane` cache store, `Octane::concurrently()` on task
workers (`--task-workers=N`) and `Octane::tick()` work as on Swoole; see
[Tables, cache, tasks and ticks](https://pamphp.com/laravel/octane/#tables-cache-tasks-and-ticks).

Octane owns Laravel's worker lifecycle. The maintained package matrix is PHP 8.4,
Laravel 12 or 13, and Laravel Octane 2.19 or newer. Use `pam octane:status`,
`pam octane:reload` and `pam octane:stop` for the supervised lifecycle.

For production, run behind a reverse proxy, keep the admin listener private and
start with multiple process workers:

```bash
pam start artisan \
  --workers 8 \
  --max-requests 100000 \
  --admin-address 127.0.0.1:3010 \
  -- pam:octane --host=127.0.0.1 --port=8000
```

Queue workers, Horizon and the scheduler remain separate processes. See the
[package guide](https://pamphp.com/laravel/octane/), the
[production guide](production.md) and the
[Octane threat model](octane-security.md) before deploying.

## Production

```bash
pam composer install --no-dev --classmap-authoritative
pam start pam.php \
  --workers 10 \
  --max-requests 100000 \
  --admin-address 127.0.0.1:3010
```

Start with roughly one worker per available CPU core, then tune from p95/p99
latency, RSS and database capacity. Laravel is synchronous unless application I/O
uses a Pam-cooperative API, so extra workers are important for blocking database
drivers and extensions.

Run the executable compatibility and memory contract before a release:

```bash
pam composer install --working-dir=compat/laravel-smoke
PAM_BIN=c/build/bin/pam python3 tests/laravel/run.py
compat/laravel-smoke/vendor/bin/phpstan analyse \
  -c compat/laravel-smoke/phpstan.neon --no-progress
```

See [the benchmark protocol](../benchmarks/README.md) before comparing runtimes.
