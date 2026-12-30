# Benchmark matrix

One command measures every app of `apps/` on every server with the same
routes, the same PHP settings and the same database:

```bash
benchmarks/matrix/run.sh <framework|all> <server|all>
```

Servers: `pam` (`pam start`), `frankenphp` (worker mode) and `fpm` (nginx +
PHP-FPM). Apps:

- `slim`: Slim 4 through PSR-7/PSR-15, on every server;
- `nimbus`: the `pam init --template api` app. Nimbus runs on the PAM runtime
  only, so it has no entry for the other servers and they are skipped;
- `symfony`, `laravel`, `leaf` and `codeigniter`: each framework's own app in
  production mode, on PAM through the published adapter and on FrankenPHP
  through the framework's own worker mode. Each app's README says how it runs
  on every server.

## Quick start

```bash
export PAM_BIN=pam                                # or the bin/pam of a local build
export FRANKENPHP_BIN=/path/to/frankenphp
export PHP_FPM_BIN=/path/to/sbin/php-fpm PHP_FPM_EXTENSIONS="pdo.so pdo_pgsql.so intl.so openssl.so"
export NGINX_BIN=/path/to/sbin/nginx
export PG_BIN=/usr/lib/postgresql/18/bin WRK_BIN=wrk
benchmarks/matrix/run.sh slim all
```

A server whose binary is not set is skipped. Slim and Nimbus need only `pdo` and
`pdo_pgsql` in PHP-FPM; CodeIgniter needs `intl`, and Laravel `openssl` (it
encrypts its cookies). The run ends with a table (also
`php report.php results/<stamp>.csv`) and leaves `results/<stamp>.csv` (one line
per measurement) and `results/<stamp>.env` (binaries and their versions, the
`/_runtime` answer of a live worker of each server, the commit, the settings).

## What a run does

1. Starts PostgreSQL in a temporary directory on the client CPUs and seeds it
   with the same rows for everyone (`apps/shared/seed.php`: 10,000 worlds, the
   TechEmpower fortunes).
2. Installs the app from its `composer.lock` (`setup.sh` when the app has one),
   then starts every server on its own port with `WORKERS` workers, pinned to
   `SERVER_CPUS`. A port that is already taken stops the run: another run on
   the same machine would otherwise be measured in place of this one.
3. **Gate:** reads `/_runtime` from a live worker of each server and refuses the
   run when `opcache.enable`, `opcache.jit`, `opcache.jit_buffer_size`,
   `opcache.validate_timestamps` or the effective OPcache/JIT state differ
   (`gate.php`). `pam start` workers run with the JIT on (`tracing`, 128M) and
   no timestamp checks. `conf/php.ini` (PHP-FPM) and the `php_ini` block of
   `conf/Caddyfile` (FrankenPHP) give the other servers the same values. A
   different PHP version does not refuse: the report prints each server's.
4. **Answers:** every route is requested once on every server and checked
   (`check.php`, the TechEmpower rules for each test). A server that answers
   wrong stops the run before anything is timed, and servers of one framework
   must send the same bytes for the routes whose answer is fixed.
5. **Rounds:** `ROUNDS` rounds. Each round goes route by route, and within a
   route server by server, in an order that rotates every round. A busy moment
   of the machine then lands on every server alike instead of on one block of
   numbers. Every measurement has a warm-up (`WARMUP`), then `wrk` for
   `DURATION` on `CLIENT_CPUS`. The PSS of the server's process tree, the CPU
   time that tree spent per request (user + system, every thread, from
   `/proc/<pid>/stat` before and after `wrk`) and the 1-minute load before and
   after are recorded with it.
6. **Report:** the median of the rounds (req/s and p99) per server, and PAM's
   req/s over each other server's. A measurement that started or ended with the
   load above `MAX_LOAD` is left out and counted under the table. A second
   table gives each server's CPU per request (median of every round, none left
   out) and the other servers' CPU over PAM's. On a busy machine, req/s follows
   how much CPU a server got; the CPU a request costs moves much less (with the
   1-minute load at 20 to 40 on 12 CPUs, PAM's `/json` req/s varied 7× between
   rounds and its CPU per request 1.5×), so that table still compares servers
   when the load empties the first one. Contention still raises the CPU of a
   request, so compare servers within one run, never across runs. It is not a
   replacement for req/s on a quiet machine: it leaves out the CPU of the
   database and of `wrk`, and it cannot show a server that waits on locks or
   queues without spending CPU.

On exit, Ctrl-C or a timeout, the `EXIT` trap stops every server, `wrk` and
PostgreSQL the run started.

## Routes

| Route | Rule |
| --- | --- |
| `/plaintext` | `Hello, World!`, `text/plain` |
| `/json` | `{"message":"Hello, World!"}` |
| `/db` | one random row of `world` (`id`, `randomNumber`) |
| `/queries?n=20` | 20 random rows, one query each (`n` clamped to 1..500) |
| `/fortunes` | all fortunes plus one added at request time, sorted, HTML-escaped, UTF-8 |
| `/session` | reads and writes one session key, answers `{"visits":n}` |
| `/upload` | `POST` of a 16 KiB JSON document, answers its sha256 |

The first five are the [TechEmpower tests](https://github.com/TechEmpower/FrameworkBenchmarks/wiki/Project-Information-Framework-Tests-Overview).
For `/session`, the run opens `SESSIONS` sessions on each server first. `wrk`
then sends their cookies (`conf/sessions.lua`), so every request reads and
writes an existing session. A session is every cookie its first visit set, sent
back as a browser does (Laravel sets its CSRF cookie before the session one). `ROUTES` picks a subset.

## Settings

| Variable | Default | |
| --- | --- | --- |
| `PAM_BIN` | `pam` | |
| `FRANKENPHP_BIN`, `PHP_FPM_BIN`, `NGINX_BIN` | unset | unset = server skipped |
| `PHP_FPM_EXTENSIONS` | unset | shared extensions PHP-FPM loads (`-d extension=`) |
| `PG_BIN`, `PG_LIBRARY_PATH` | unset | PostgreSQL's `bin/`, and its libraries when they are not the system's |
| `WRK_BIN`, `PHP_BIN`, `COMPOSER_BIN` | `wrk`, `$PAM_BIN`, `pam composer` | |
| `WORKERS` | 4 | the same on every server |
| `CONNECTIONS`, `THREADS` | 64, 4 | `wrk -c`, `-t` |
| `DURATION`, `WARMUP`, `ROUNDS` | 20s, 5s, 5 | |
| `SERVER_CPUS`, `CLIENT_CPUS` | 0-3, 8-11 | `taskset` lists; never share a core |
| `ROUTES` | all seven | |
| `SESSIONS` | 256 | |
| `MAX_LOAD` | 12 | |
| `PORT`, `PG_PORT` | 18553, 15432 | servers take `PORT+1`.. |
| `RESULTS` | `results/` | |

On a shared machine, run it under the machine's lock for heavy jobs, so no other
benchmark or build runs at the same time.

## Contract of an app

`apps/<framework>/` holds:

- `composer.json` and `composer.lock`: the same install for every server. The
  shared code is `../shared/` (`PamBench\` by PSR-4).
- `setup.sh` (optional): installs the app when `composer install` is not enough.
  It runs in the app directory with `PHP_BIN` set.
- `server.env` (optional): `KEY=VALUE` lines every server of the app starts
  with, for what a framework reads before the entry script runs (Leaf's
  `LEAF_WORKER`, the production mode). `server.<server>.env` adds lines for one
  server only: what that server's own launcher sets, like the variables
  Octane's start commands give `pam start` and FrankenPHP.
- One entry per server. A server with no entry is skipped for that app:
  - `pam.php`: `pam start pam.php --workers N` (the port comes in `PAM_PORT`);
  - `worker.php`: the FrankenPHP worker script (`conf/Caddyfile` sends every
    request to it);
  - `public/index.php`: the front controller nginx sends every request to
    under PHP-FPM.
- The seven routes above, plus `GET /_runtime` with `PamBench\Bench::runtime()`.
  The gate reads it.

The database comes in `BENCH_DSN`. `PamBench\Bench` holds what every app
computes (queries, fortunes, the session of apps without a session layer), so
that apps differ only in how their framework routes a request and builds a
response. A framework's own template engine or session may replace
`Bench::fortunesHtml()` or `Bench::visit()`, as long as `check.php` accepts the
answer.

## Tests

```bash
benchmarks/matrix/tests/gate_test.sh          # gate.php on fixed /_runtime answers
LIVE=1 benchmarks/matrix/tests/gate_test.sh   # run.sh with the JIT off in conf/php.ini: refused
benchmarks/matrix/tests/cpu_test.sh           # CPU per request: the arithmetic and a busy process tree
```

## Evaluated packages

Used only by the apps, never by PAM itself. `composer audit --locked` finds no
advisory in any app's lock (2026-12-30).

`apps/slim`:

| Package | Version | License | Notes |
| --- | --- | --- | --- |
| `slim/slim` | 4.16.3 (2026-12-21) | MIT | the reference PSR-15 micro-framework, maintained by the Slim team; no advisory (`composer audit`, 2026-12-30) |
| `slim/psr7` | 1.9.0 (2026-12-19) | MIT | Slim's own PSR-7 implementation for FrankenPHP and PHP-FPM; no advisory |
| `nikic/fast-route` | 1.4.0 | BSD-3-Clause | Slim's router |

On PAM, the Slim app gets its PSR-7 objects from `pushinbr/pam-http-psr`, as
the PSR frameworks recipe on pamphp.com shows.

The framework apps, each the framework's own skeleton and the adapter PAM
publishes for it:

| App | Packages | License | Notes |
| --- | --- | --- | --- |
| `symfony` | `symfony/framework-bundle` 8.2.3, `symfony/twig-bundle` 8.2.3, `twig/twig` 3.32.1, `symfony/runtime` 8.2.1 | MIT, BSD-3-Clause | Symfony's minimal web app with Twig; PAM through `pushinbr/pam-symfony-runtime` 0.1.0 (Apache-2.0) |
| `laravel` | `laravel/framework` 13.50.0, `laravel/octane` 2.28.0 | MIT | the `laravel/laravel` skeleton; PAM through `pushinbr/pam-octane` 1.4.2 (Apache-2.0) |
| `leaf` | `leafs/leaf` 5.2.0, `leafs/session` 5.2.0, `leafs/bareui` 5.0 | MIT | worker mode from the open leafsphp/leaf#344 (`patches/`); PAM through `pushinbr/pam-leaf` 0.1.0 (Apache-2.0) |
| `codeigniter` | `codeigniter4/framework` 4.7.7 | MIT | `codeigniter4/appstarter` with `spark worker:install`; PAM through `pushinbr/pam-codeigniter` 0.1.0 (Apache-2.0) |
