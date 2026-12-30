# Benchmark matrix

One command measures every app of `apps/` on every server with the same
routes, the same PHP settings and the same database:

```bash
benchmarks/matrix/run.sh <framework|all> <server|all>
```

Servers: `pam` (`pam start`), `frankenphp` (worker mode) and `fpm` (nginx +
PHP-FPM). Apps: `slim` (Slim 4 through PSR-7/PSR-15, on every server) and
`nimbus` (the `pam init --template api` app; Nimbus runs on the PAM runtime
only, so it has no entry for the other servers and they are skipped).

## Quick start

```bash
export PAM_BIN=pam                                # or the bin/pam of a local build
export FRANKENPHP_BIN=/path/to/frankenphp
export PHP_FPM_BIN=/path/to/sbin/php-fpm PHP_FPM_EXTENSIONS="pdo.so pdo_pgsql.so"
export NGINX_BIN=/path/to/sbin/nginx
export PG_BIN=/usr/lib/postgresql/18/bin WRK_BIN=wrk
benchmarks/matrix/run.sh slim all
```

A server whose binary is not set is skipped. The run ends with a table (also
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
   `DURATION` on `CLIENT_CPUS`. The memory of the server's process tree and the
   1-minute load before and after are recorded with it. Memory is the PSS
   (`pss_mib`) and the part of it the kernel cannot drop (`anon_mib`:
   `Pss_Anon` + `Pss_Shmem`, that is heaps and OPcache). The rest of the PSS is
   file pages of the binary and its libraries, which come and go with the page
   cache: on an idle PAM server it moved from 3.8 to 6.1 MiB in 40 s while
   `anon_mib` stayed at 26.6. Compare `anon_mib`.
6. **Report:** the median of the rounds (req/s and p99) per server, and PAM's
   req/s over each other server's; then the median memory of each server over
   all its measurements, and PAM's `anon_mib` over each other server's. A measurement that started or ended with the
   load above `MAX_LOAD` is left out and counted under the table.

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
writes an existing session. `ROUTES` picks a subset.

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
```

## Evaluated packages

Used only by `apps/slim`, never by PAM itself:

| Package | Version | License | Notes |
| --- | --- | --- | --- |
| `slim/slim` | 4.16.3 (2026-12-21) | MIT | the reference PSR-15 micro-framework, maintained by the Slim team; no advisory (`composer audit`, 2026-12-30) |
| `slim/psr7` | 1.9.0 (2026-12-19) | MIT | Slim's own PSR-7 implementation for FrankenPHP and PHP-FPM; no advisory |
| `nikic/fast-route` | 1.4.0 | BSD-3-Clause | Slim's router |

On PAM, the Slim app gets its PSR-7 objects from `pushinbr/pam-http-psr`, as
the PSR frameworks recipe on pamphp.com shows.
