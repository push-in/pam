# Fixed cost per request of one worker

How much CPU and how many syscalls one long-lived PHP worker spends per
request outside the application: PAM (`pam start --workers 1`) against
FrankenPHP's worker mode (one thread), the same tiny app on both, the same
OPcache and JIT settings.

- `app-pam.php` / `worker-frankenphp.php`: the app. `/` answers 13 bytes;
  `/headers` answers the same body, reads every request header and cookie and
  sets 10 response headers; `/count` and `/settings` are for the script.
- `load.lua`: the wrk script. With `BENCH_HEADERS=1` it sends 20 request
  headers (plus `Host`), 5 of the values being cookies in one `Cookie` header.
- `run.sh`: CPU per request (every process and thread of the server, from
  `/proc/<pid>/task/*/schedstat`, split into user/system with the `stat`
  ticks) over a fixed number of keep-alive requests, 1 and 16 connections,
  3 rounds alternating the runtimes; then syscalls per request with
  `strace -c -f` (two traced runs that differ only in the request count, so
  start-up and shutdown cancel out). The server gets one core, wrk two others.
- `summarize.py`: the tables of one run.
- `profile.sh`: PAM's worker under callgrind, instrumentation on only for the
  timed requests; instructions per request by function.
- `prototypes/`: throwaway patches used only to measure the candidates below.
  They are not reviewed changes.

## Run

```bash
PAM_BIN=c/build/bin/pam \
FRANKENPHP_BIN=/path/to/frankenphp \
WRK_BIN=wrk \
benchmarks/per-request-cost/run.sh

PAM_BIN=c/build/bin/pam VALGRIND_DIR=/path/to/valgrind WRK_BIN=wrk \
benchmarks/per-request-cost/profile.sh /headers 1
```

`strace` must be allowed to trace its children (Yama `ptrace_scope` ≤ 1).
Each run writes `results/<UTC stamp>/` (ignored by git); `results/2026-12-26/`
is the run below.

## Results (2026-12-26)

Host: Intel i7-1255U (2 P-cores + 8 E-cores), Linux 7.0, server pinned to
CPU 2 (a P-core), wrk on CPUs 4-5. The machine is shared with other jobs (load
average 6-8 during the run), so absolute times move between batches by up to
±30 %. The ratio of the two runtimes in a single round went from 2.0× to 3.6×;
the table has the medians.

| | PAM | FrankenPHP |
|---|---|---|
| version | `main` @ `70d593f7` (2.2.43), built locally | 1.14.2 (static musl build, sha256 `241f2c59…`) |
| PHP | 8.5.13 (embed) | **8.6.1** |
| OPcache / JIT (read from the live worker) | on / `tracing`, 128M buffer, `validate_timestamps=0` | same |
| extensions loaded | 53 | 79 |

CPU per request (µs, median of 3 rounds of 20 000 requests):

| route | connections | PAM | FrankenPHP | ratio |
|---|---:|---:|---:|---:|
| `/` | 1 | 25.5 (user 15.0, sys 10.5) | 62.4 (38.6, 24.0) | 2.4× |
| `/` | 16 | 18.6 (11.3, 7.4) | 53.3 (35.7, 18.4) | 2.9× |
| `/headers` | 1 | 40.9 (29.3, 11.5) | 93.8 (67.1, 26.7) | 2.3× |
| `/headers` | 16 | 31.4 (22.4, 9.0) | 77.7 (57.3, 20.4) | 2.5× |

Syscalls per request:

| route | connections | PAM | FrankenPHP |
|---|---:|---:|---:|
| `/` | 1 | 3.01: `epoll_wait`, `recvfrom`, `sendmsg` | 12.9 |
| `/` | 16 | 2.08 (`epoll_wait` 0.07) | 11.9 |
| `/headers` | 1 | 3.01 | 13.6 |
| `/headers` | 16 | 2.07 | 11.9 |

PAM is at the floor of an epoll server (one wake-up, one read, one write per
request; batched wake-ups under concurrency). Of FrankenPHP's 12-14, 2 are
PHP's `max_execution_time` timer (`timer_settime`), 1 `rt_sigaction` and 1
`rt_sigprocmask` run per request, 1 `read` + 1 `write` move the request and the
response, and the rest is Go's scheduler (~4 `futex`, failed `read`s,
`nanosleep`, `epoll_pwait`).

`Caddyfile` puts the worker in `php_server` with `match *`, FrankenPHP's setup
for an app that is only a worker. A first run of this benchmark used a global
`worker` block with `try_files worker-frankenphp.php` instead: Caddy then
looks the file up on disk on every request (2 `openat`, 8 `fcntl`, 2 `fstat`,
2 `close`, 2 `epoll_ctl`), which took FrankenPHP to 28-31 syscalls and 23-33 %
more CPU per request, and the ratios to 3.0-4.9×. Those numbers belong to that
set-up, not to FrankenPHP itself. Full tables: `results/2026-12-26/summary.md`.

So the per-request work to cut in PAM is user CPU, not syscalls. callgrind
(`results/2026-12-26/callgrind-*.txt`): **60.7k instructions per request on
`/`, 134.6k on `/headers`**. The extra 74k for 20 headers is mostly the HTTP/1
head parser.

## Candidates

Instruction counts are exact (callgrind, same binary with and without the
prototype); the µs figure converts them with the user-CPU per instruction of
the same route. A timed A/B of candidate 1 on this shared host (4 alternating
batches) moved in the same direction but within the host's noise.

| # | where | what costs | measured gain |
|---|---|---|---|
| 1 | `c/src/http1.c:1363` (`memmem` for `\r\n\r\n`), `:1442` (`memmem` for each line end), `:999` `token_char()` (`strchr` per header-name byte) | glibc `memmem` with a 2- and 4-byte needle costs ~550 instructions per call (23 calls per request with 20 headers); `strchr` runs 258 times per request | **−17.0k instructions per request on `/headers` (−12.6 %, ≈2.6 µs user)**, −0.6k on `/` (−1 %). Prototype: `memchr('\n')` (the head has no bare LF, `bare_lf()` already checks that), a `memchr` loop for the head end, a 256-entry table for `token_char()` |
| 2 | `c/src/http1.c:517`, `:543` (status line and `content-length` with `snprintf`), `c/src/request.c:115` (request id with `snprintf`) | 3 `snprintf` per request, ~2.4k instructions | **−2.0k per request on `/` (−3.3 %, ≈0.36 µs)** with hand-written integer formatting |
| 3 | `runtime/bootstrap.php:1630` `ob_start(self::CAPTURE_HANDLER)` | PHP resolves the string callable `'Pam\Internal\Runtime::captureOutput'` on every dispatch | **−1.05k per request on `/` (−1.7 %, ≈0.19 µs)** with a cached first-class callable; the identity check at `:1671` compares the handler name and needs another way to recognise the capture buffer |
