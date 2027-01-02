# Benchmark matrix

One command measures every app of `apps/` on every server with the same
routes, the same PHP settings and the same database:

```bash
benchmarks/matrix/run.sh <framework|all> <server|all>
```

Servers: `pam` (`pam start`), `frankenphp` (worker mode), `fpm` (nginx +
PHP-FPM) and `swoole` (`Swoole\Http\Server`). Apps:

- `slim`: Slim 4 through PSR-7/PSR-15, on every server (on Swoole through a
  PSR-15 bridge, see [Swoole](#swoole));
- `laravel` also runs on Swoole, through Octane;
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
   `conf/Caddyfile` (FrankenPHP) give the other servers the same values. The
   reference is the `pam` worker; in a run without `pam` (one server alone,
   such as `run.sh slim swoole`) it is the values of `conf/php.ini`, so a
   server run on its own is held to the same settings. A different PHP version
   does not refuse: the report prints each server's.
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
writes an existing session. A session is every cookie its first visit set, sent
back as a browser does (Laravel sets its CSRF cookie before the session one). `ROUTES` picks a subset.

## Settings

| Variable | Default | |
| --- | --- | --- |
| `PAM_BIN` | `pam` | |
| `FRANKENPHP_BIN`, `PHP_FPM_BIN`, `NGINX_BIN`, `SWOOLE_PHP_BIN` | unset | unset = server skipped |
| `PHP_FPM_EXTENSIONS` | unset | shared extensions PHP-FPM loads (`-d extension=`) |
| `PHP_CLI_EXTENSIONS` | `$PHP_FPM_EXTENSIONS` | shared extensions the Swoole server's PHP CLI loads |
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
    under PHP-FPM;
  - `swoole.php`: the Swoole server script, listening on `BENCH_PORT` with
    `BENCH_WORKERS` workers.
- The seven routes above, plus `GET /_runtime` with `PamBench\Bench::runtime()`.
  The gate reads it.

The database comes in `BENCH_DSN`. `PamBench\Bench` holds what every app
computes (queries, fortunes, the session of apps without a session layer), so
that apps differ only in how their framework routes a request and builds a
response. A framework's own template engine or session may replace
`Bench::fortunesHtml()` or `Bench::visit()`, as long as `check.php` accepts the
answer.

## Swoole

The `swoole` server runs the app's `swoole.php` on the PHP CLI `SWOOLE_PHP_BIN`
with a php.ini of `conf/php.ini`, `opcache.enable_cli=1` (any long-running PHP
server needs it; without it the gate refuses the run, as it should) and the
`extension=` lines of `PHP_CLI_EXTENSIONS`. That php.ini comes through `PHPRC`,
with no scan directory, so the PHP processes the server itself starts read it
too.

```bash
export SWOOLE_PHP_BIN=/path/to/bin/php PHP_CLI_EXTENSIONS="pdo pdo_pgsql intl openssl swoole"
benchmarks/matrix/run.sh slim swoole
benchmarks/matrix/run.sh laravel swoole
```

- Swoole 6.3.3 from PECL, built as a shared extension of the same PHP as
  PHP-FPM, so both run the same PHP version.
- `slim`: `Swoole\Http\Server` in its default mode (`SWOOLE_BASE` since
  Swoole 5) with `worker_num` = `WORKERS`; each worker builds the app once in
  `workerStart`, as the other worker-mode servers do. `laravel`: whatever
  Octane configures (its defaults: `SWOOLE_PROCESS`, `reactor_num` and
  `worker_num` = `WORKERS`).
- No coroutine hooks: PDO blocks the worker, as it does on every other server
  of the matrix.
- OpenSwoole (a 2021 fork of Swoole 4) is not in the matrix: Swoole 6 builds on
  PHP 8.5 and is the more used of the two (Hyperf is built on it; Octane and
  `runtime/swoole` support both).
- `slim` runs on Swoole through a PSR-15 bridge, `laravel` through Octane's
  own Swoole server ([its README](apps/laravel/README.md)). A framework app
  gets a Swoole entry only through the framework's own Swoole integration
  (Octane, `runtime/swoole`), never a hand-written bridge. Leaf and
  CodeIgniter have none, Symfony's (`runtime/swoole`) is not in the matrix
  yet, and Nimbus runs on PAM only.
- `PHP_CLI_EXTENSIONS` must name `swoole.so` (a path, when it is not in the
  extension directory) and every extension the app needs (`intl` and
  `openssl` for Laravel), since the server's own child processes start from
  `PHP_BINARY` with only that php.ini.

## Cost per request

req/s needs a quiet machine. What a request costs does not:

```bash
export VALGRIND_BIN=/path/to/valgrind               # and strace on PATH
benchmarks/matrix/cost.sh <framework> <server>      # one server, one worker
php benchmarks/matrix/cost-report.php results/cost/*.csv
```

`cost.sh` uses the same apps, routes, PostgreSQL rows, `/session` cookies and
gate as `run.sh`, with `WORKERS=1` and `wrk -t1 -c8` (`COST_CONNECTIONS`). It
boots the server once per mode (`COST_MODES`, all three by default):

- `rss`: no tool around the server. Reads `/_runtime` (it goes to the `.env`
  and through the gate), checks every route with `check.php`, then sends
  `RSS_REQUESTS` (10,000) requests of each route in order and records the
  memory of the process tree after each (`pss_mib`, `anon_mib`, as `run.sh`)
  and the CPU time those requests took (`cpu_us_per_req`, user + system of
  the tree). The CPU time is a check on the two counts below with no tool in
  the way, and the one number here that moves with the load of the machine.
  A route the server answers wrong is `n/d` in every mode, with the reason.
- `ir`: the server under callgrind (`--trace-children=yes`, so every process:
  nginx and PHP-FPM alike, and `--smc-check=all-non-file` for the JIT's code).
  For each route, after `COST_WARMUP` seconds of requests, `callgrind_control`
  zeroes the counters of every process, `wrk` runs for `COST_DURATION`
  seconds and the counters are dumped: the instructions of the window over its
  requests. The instructions the idle server spends (timers, its event loop)
  are measured the same way with no request first and taken out. The split
  goes in the CSV too: `php` (the Zend engine and extensions), `jit` (code
  without an object file: what the JIT compiled), `libc` and `server` (the
  rest: the HTTP server and its runtime).
- `syscalls`: the server under `strace -f -ttt`; the system calls whose entry
  falls between the start and the end of a `wrk` window, over its requests.
  The log goes through a pipe into a count of calls a millisecond
  (`lib/cost.py buckets`), never to the disk.

FrankenPHP runs under callgrind with `GOMAXPROCS=1 GODEBUG=asyncpreemptoff=1`
(the `.env` says so). Without them callgrind aborts on the signals of Go's
asynchronous preemption, and because valgrind runs one thread at a time, the
Go scheduler's spinning threads fill the window (hundreds of millions of
instructions a request). Both settings only take instructions away from
FrankenPHP's count. The `rss` and `syscalls` modes run it as `run.sh` does.

pam runs under callgrind with `--watchdog-grace 600000 --startup-timeout
600000` (the `.env` says so). valgrind turns a pause of a few hundred
milliseconds (the GC, a tracing JIT compile) into tens of seconds without a
worker heartbeat, and the master replaced the worker for the hard request
deadline in the middle of Laravel's `/plaintext` windows. Neither option runs
code on the request path. A cell with `ir` also runs pam with
`PAM_REQUEST_TIMEOUT_MS=600000`, set before the install because pam-octane
reads it when Laravel caches its config: under callgrind, Laravel's first
`/session` request took 157 s, and the 504 at 30 s replaced the profiled worker
(the window's Ir a request came out below 0, which now stops the cell). No
request of the `rss` or `syscalls` modes comes near 30 s.
`VALGRIND_EXTRA` adds valgrind options for every server (for instance
`--fair-sched=yes`, to rule out valgrind's own thread lock when a window
answers no request); the `.env` records them.
`IR_BOOT_PER_ROUTE=1` boots a fresh server for every route in `ir`: under
callgrind, Laravel on pam grows about 44 MB a request (valgrind's own memory;
the same worker without valgrind grows as on FrankenPHP) and a whole cell
outgrows a 3 GiB `memory.high`. The `.env` records it.
Its binary has no symbols, so the Go side shows as addresses in
`.functions.txt`.

The JIT keeps compiling for a while after the warm-up (longer under valgrind),
so `ir` windows follow one another, up to `MAX_WINDOWS` (8), until the last
`REPEATS` (2) are within `STEADY` (1%) of their mean; those are the ones
recorded, and a route that does not settle is noted "not steady". `syscalls`
runs `REPEATS` windows after the warm-up. The report prints the spread when
the repeats are more than 1% apart. A tool slows the server, so the count of
`epoll_wait` and similar calls can differ from an unprofiled run: compare
servers measured the same way, not with run.sh's numbers.

`results/cost/<stamp>.<framework>.<server>.csv` has one line per number,
`.env` the binaries, versions and the `/_runtime` answer, and
`.functions.txt` the 30 functions with the most instructions per request of
every window.
`ir` also writes `.mem.txt`: the RSS and swap of the server's processes and
the sandbox cgroup's `memory.current`, `memory.high` and `high` events after
every window. valgrind grows with each trace the JIT compiles, and past
`memory.high` the kernel throttles the tree in reclaim instead of killing it:
a window then answers nothing (a `.stall.txt` shows the threads in
`folio_wait_bit_common`, not in a syscall).

## Tests

```bash
benchmarks/matrix/tests/gate_test.sh          # gate.php on fixed /_runtime answers
LIVE=1 benchmarks/matrix/tests/gate_test.sh   # run.sh with the JIT off in conf/php.ini: refused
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

| `chubbyphp/chubbyphp-swoole-request-handler` | 1.6.8 (2026-10-23) | MIT | Swoole request to PSR-7 and back, for `swoole.php`; maintained by chubbyphp (31 stars, ~570 downloads/month), the maintained PSR-15 bridge for Swoole 6 (Swoole ships none, and OpenSwoole's `openswoole/core` needs ext-openswoole); no advisory |
| `dflydev/fig-cookies` | v3.2.0 (2025-09-03) | MIT | dependency of the Swoole bridge (225 stars, ~264k downloads/month); no advisory |

On PAM, the Slim app gets its PSR-7 objects from `pushinbr/pam-http-psr`, as
the PSR frameworks recipe on pamphp.com shows. `composer.json` declares
`ext-swoole` in `config.platform`, so the one lock installs on every server and
Composer's platform check does not ask PAM, FrankenPHP or PHP-FPM for it.

Swoole itself (PECL `swoole` 6.3.3, 2026-12-25, Apache-2.0, the Swoole team;
no open advisory for 6.3.3) is a PHP extension of the benchmark machine, not a
package of any app.

The framework apps, each the framework's own skeleton and the adapter PAM
publishes for it:

| App | Packages | License | Notes |
| --- | --- | --- | --- |
| `symfony` | `symfony/framework-bundle` 8.2.3, `symfony/twig-bundle` 8.2.3, `twig/twig` 3.32.1, `symfony/runtime` 8.2.1 | MIT, BSD-3-Clause | Symfony's minimal web app with Twig; PAM through `pushinbr/pam-symfony-runtime` 0.1.0 (Apache-2.0) |
| `laravel` | `laravel/framework` 13.50.0, `laravel/octane` 2.28.0 | MIT | the `laravel/laravel` skeleton; PAM through `pushinbr/pam-octane` 1.4.2 (Apache-2.0) |
| `leaf` | `leafs/leaf` 5.2.0, `leafs/session` 5.2.0, `leafs/bareui` 5.0 | MIT | worker mode from the open leafsphp/leaf#344 (`patches/`); PAM through `pushinbr/pam-leaf` 0.1.0 (Apache-2.0) |
| `codeigniter` | `codeigniter4/framework` 4.7.7 | MIT | `codeigniter4/appstarter` with `spark worker:install`; PAM through `pushinbr/pam-codeigniter` 0.1.0 (Apache-2.0) |
