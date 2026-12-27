# Rust-free `pam` vs Rust `pam` vs Laravel stacks: benchmarks

Round 4 was measured on 2026-12-05 on `norust/remove-rust` with the harness in `benchmarks/rustless/`. Round 1 was measured on 2026-12-02 on branch `feat/rustless-cli` (head
`9fa57072`); round 2, after the TLS, tooling and size work, on 2026-12-03
(head `9a6e6322`). Every number is a median of 5 or more alternated A/B
rounds, measured on one machine. The raw lines are in the appendix. The
sections after "Round 2" are round 1 unless they say otherwise.

## TL;DR

Round 4 (2026-12-05, `norust/remove-rust`, no Rust in the tree), C against
the Rust 2.2.27 binary: faster on every served-traffic row (HTTP/1.1,
h2c, HTTP/3, TLS, WebSocket, admin, ingress, Laravel, scripts, all 71
tooling commands, `pam start` operations), less memory everywhere, and a
0.95 MB `bin/pam`. Laravel on the same 4 CPUs: C `pam` is 1.30x to 1.50x
Octane/FrankenPHP and 3.42x to 3.71x PHP-FPM + nginx, with lower p50 and p99
than both; PHP-FPM still uses less memory. Details in "Round 4" below.
FrankenPHP ran with Octane's default `--max-requests` (500), so each of its
workers restarted every 500 requests while `pam`'s did not; the comparison
with the same settings on both sides is in
`benchmarks/octane/results/published/`.

Round 3 (2026-12-03, `a7539fff`), C against the Rust 2.2.27 binary:

- Faster on every row: HTTP/1.1 1.33x to 2.07x, h2c 1.09x to 1.22x,
  WebSocket 1.18x to 1.21x, TLS 1.14x to 2.56x (1 worker included), Laravel
  1.06x to 1.10x, scripts 1.16x to 2.86x, all 71 tooling commands 2.02x to
  15.6x (the PHP tooling commands now answered in C).
- p50 and p99 lower everywhere except Laravel's p50 at 4 workers on this
  branch alone; with the removal branch's connection balancing every Laravel
  p50 is 18–23% lower than Rust's.
- `bin/pam` is 0.95 MB (Rust 12.5 MB); PHP moved to `libexec/pam-engine`
  and ICU's data to `share/pam/icu`. Bundle 115.9 MB against 136 MB.

Round 2 (2026-12-03), C against the Rust 2.2.27 binary:

- C is faster on every throughput row: HTTP/1.1 1.43x to 2.05x, h2c 1.20x
  to 1.31x, WebSocket 1.20x to 1.28x, TLS 1.08x to 2.60x, Laravel 1.08x to
  1.13x, scripts 1.20x to 3.03x. p50 and p99 are lower on every row except
  Laravel `db`'s p50, which ties (see "Where C is still not better").
- TLS with 1 worker, the main loss of round 1, now wins: keep-alive 1.41x
  (was 0.72x), HTTP/2 1.36x (was 0.71x), handshakes 1.08x with a p99 of
  2.9 ms against 7.8 ms (was 0.47x). Helper threads give one worker two
  cores for TLS, and the static build moved to OpenSSL 3.5.
- Memory: about half of Rust's (PSS 21 against 46 MB at 1 worker, 27 against
  58 MB at 4).
- Tooling: 59 of the 71 commands are as fast as the bare Rust binary or
  faster; 12 lean PHP commands are at 0.88x to 0.99x (were 0.70x to 0.86x).
- Size: `bin/pam` is 80.4 MB stripped against 12.5 MB; the server bundle is
  smaller (114.8 against 136 MB).

Round 1 (2026-12-02):

- HTTP/1.1 and h2c: C is faster than Rust in every scenario, at 1, 4 and 8
  workers. The gain is 1.08x to 2.03x.
  - Streaming was 0.68x before `9fa57072`. It is now 1.14x to 1.19x.
- WebSocket:
  - Echo is 1.26x to 1.38x more messages per second, with lower p50 and p99.
  - Idle connections use 2.5x less memory each.
- TLS with 4 workers:
  - C wins for HTTP/1.1 keep-alive (1.24x) and HTTP/2 (1.34x).
  - The handshake rate ties, because the load generator is the limit.
- TLS with 1 worker: C is slower (0.47x to 0.72x). A Rust worker runs TLS on
  extra tokio threads and uses about 2 cores; a C worker uses 1. Per core, C is
  ahead on TLS traffic and behind on handshakes, because OpenSSL 3.0.2 handshakes
  more slowly than aws-lc. Details are in "Where C is not better".
- Script runs: C is 1.1x to 5x faster.
- Process management with `pam start`:
  - Reload is 3.6x faster.
  - Start to first 200 is 1.4x faster.
  - Shutdown is 5x faster.
  - Idle memory is about half.
- Tooling commands:
  - Against the installed `pam` (the Rust launcher on PATH), C is faster on
    every one of the 71 commands.
  - Against the bare Rust binary, the about 50 commands that run PHP in C are
    0.70x to 0.86x. Rust implements those commands natively.
- Laravel (same app, PHP 8.5.13 everywhere): C `pam` is fastest on every route
  and worker count:
  - 1.06x to 1.15x over Rust `pam`
  - 1.4x to 1.6x over Octane on FrankenPHP, whose workers restarted every
    500 requests (Octane's default `--max-requests`); see
    `benchmarks/octane/results/published/` for the comparison with the same
    settings
  - about 4x over PHP-FPM with nginx

## The release engine: PIE and full RELRO (2026-12-11)

The x86_64 engine (`libexec/pam-engine`) is the process that serves HTTP.
From 2.2.29 to 2.2.34 (`2f19e6c4`, `STATIC_PIE ?= 0`) releases linked it as a
position-dependent executable with lazy binding: its code at the same
address in every process, and a writable GOT at a fixed address. Since then
it is a position-independent executable with full RELRO (`-z relro -z now`)
again, as the aarch64 `bin/pam` and `libphp.so` already were, and
`scripts/check-elf-hardening.sh` refuses to package an engine that is not.
`STATIC_PIE=0` (`c/mk/static.mk`) still links the position-dependent engine,
for local benchmarks only.

The price is paid once per process, at start (stripped static engine,
`pam -r 'echo 1;'`, a 12-core x86_64 host, 5 alternated rounds of 100 runs on one pinned CPU,
load from other jobs on the host):

| Engine | Median of round medians | Fastest run | Minor page faults | ld.so startup |
|---|---:|---:|---:|---:|
| position dependent (`STATIC_PIE=0`) | 13.29 ms | 10.26 ms | 2,712 | 0.22M cycles |
| PIE, full RELRO (release) | 14.77 ms | 13.55 ms | 3,203 | 0.75M cycles |

The ~490 extra faults are the pages of PHP's, ICU's and OpenSSL's pointer
tables that the 111k relative relocations write; on the quieter machine of
round 2 they cost about 1.1 ms. A server and its workers pay it once (the
zygote forks workers already relocated); a tooling command pays it every
time, which is the trade the release makes for ASLR on the process that
parses network input.

## Round 4 (2026-12-05): the release candidate on `norust/remove-rust`

Branch `norust/remove-rust` at `4522f966` (no Rust left in the tree): the
PGO+LTO static bundle `c/build-pgo` (core profile retrained with
`c/tools/pgo-train.sh` after the last core change) against the Rust 2.2.27
binary. The harness is now in the repository: `benchmarks/rustless/run.sh
--c c/build-pgo/bin/pam --rounds 5` (alternated C/Rust order, medians of 5
rounds, 3 s per measurement, servers on CPUs 1-4,6-9 and load generators on
0,5,10,11, every line with its load average; no line was dropped, the load
stayed under 5). Raw lines and the generated report:
`benchmarks/rustless/results/2026-12-05-raw.txt` and `-report.md`. The CPU
governor was `powersave` (round 3: `performance`), so absolute numbers are
lower than round 3 on both sides; the ratios are what compares.

### What changed since round 3

| Change | Effect |
|---|---|
| Connection balancing between sibling workers (`3ca17fa8`) | Laravel p50 below Rust's at 4 and 8 workers |
| Admin responses assembled without `printf` (`ec1e6d4e`) | admin plane 1.11x to 1.24x (was 0.96x to 1.08x) |
| h2c on the ingress proxied to the pools (`aad31dba`) | Rust answers every ingress h2c stream 503; C serves them |
| CLI parity harness (`c/tools/cli-parity.py`): 2,951 argument lists | 0 differences from Rust 2.2.27 in stdout, stderr, exit code and written files, besides 23 deliberate `doctor` texts |

### Summary

- C wins every served-traffic row: HTTP/1.1 1.03x to 1.98x, h2c 1.17x to
  1.23x, HTTP/3 1.35x to 1.73x, TLS 1.08x to 2.59x, WebSocket 1.22x to
  1.30x, admin 1.11x to 1.24x, ingress HTTP/1.1 1.44x to 1.57x, Laravel
  1.05x to 1.08x with lower p50 and p99 on every Laravel row.
- Scripts 1.41x to 3.30x; the 71 read-only tooling commands 2.50x to 13.7x
  against the bare Rust binary (2.55x to 20.1x against the launcher).
- `pam start`: ready 1.38x, reload 3.68x, stop 5.21x faster. Memory 1.32x
  to 1.80x lower; an idle WebSocket costs 3.7 KB against 19.1 KB.
- `bin/pam` 0.95 MB against 12.5 MB. The packaged Linux x86_64 release
  (`scripts/package-runtime.sh`) is 98 MB unpacked (59 MB `.tar.gz`)
  against 136 MB.
- Not comparable, kept for the record: the ingress `h2c` row at 1 worker
  (84,478 against 179,736 req/s). Rust never reaches the pool there: it
  answers 503 at once, while C proxies each stream to the single PHP worker,
  whose own HTTP/1.1 limit is 87k req/s. Against Rust's best served ingress
  traffic (HTTP/1.1, 57,016 req/s) C's h2c is 1.48x; at 4 workers C's
  served h2c beats Rust's 503s too (1.05x).
- Laravel stacks, measured again (see "Laravel stacks (round 4)"; FrankenPHP
  restarted each worker every 500 requests): C `pam`
  1.30x to 1.50x Octane/FrankenPHP and 3.42x to 3.71x PHP-FPM + nginx, with
  lower p50 and p99 on every row; idle memory 88–106 MB against Octane's
  132–140 MB and PHP-FPM's 55–66 MB (FPM is the one stack that uses less).

#### HTTP/1.1 keep-alive (`apps/http`, wrk -t2 -c64; `close` sends Connection: close)

| Scenario | Workers | C | Rust | C adv. | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 1 | 87,043 | 59,760 | 1.46x | 0.733 | 1.030 | 0.767 | 1.700 | 0/0 | 5/5 |
| json | 1 | 74,489 | 52,584 | 1.42x | 0.860 | 1.170 | 0.890 | 1.940 | 0/0 | 5/5 |
| close | 1 | 46,751 | 36,289 | 1.29x | 1.320 | 1.590 | 1.430 | 2.290 | 0/0 | 5/5 |
| text | 4 | 345,275 | 220,287 | 1.57x | 0.163 | 0.285 | 0.279 | 0.392 | 0/0 | 5/5 |
| json | 4 | 297,742 | 192,757 | 1.54x | 0.207 | 0.320 | 0.251 | 0.472 | 0/0 | 5/5 |
| close | 4 | 75,750 | 73,005 | 1.04x | 0.243 | 0.417 | 0.665 | 0.990 | 0/0 | 5/5 |
| text | 8 | 457,754 | 237,103 | 1.93x | 0.114 | 0.264 | 0.197 | 0.395 | 0/0 | 5/5 |
| json | 8 | 412,663 | 208,691 | 1.98x | 0.148 | 0.298 | 0.192 | 0.459 | 0/0 | 5/5 |
| close | 8 | 75,036 | 73,006 | 1.03x | 0.214 | 0.382 | 0.656 | 0.827 | 0/0 | 5/5 |

#### h2c (h2bench -t2 -c16 -m16)

| Scenario | Workers | C | Rust | C adv. | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|
| text | 1 | 84,767 | 72,192 | 1.17x | 0/0 | 5/5 |
| text | 4 | 337,565 | 275,305 | 1.23x | 0/0 | 5/5 |

#### HTTP/3 (h2load --h3 -t2 -c16 -m16)

| Scenario | Workers | C | Rust | C adv. | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 1 | 124,165 | 92,180 | 1.35x | 2.005 | 2.843 | 3.824 | 3.970 | 0/0 | 5/5 |
| text | 4 | 268,901 | 155,703 | 1.73x | 0.604 | 1.191 | 1.450 | 2.733 | 0/0 | 5/5 |

#### TLS (`apps/tls`, EC P-256; h1-handshake sends Connection: close; h2-tls via h2bench)

| Scenario | Workers | C | Rust | C adv. | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| h1-keepalive | 1 | 126,356 | 93,196 | 1.36x | 0.497 | 0.673 | 0.534 | 0.767 | 0/0 | 5/5 |
| h1-handshake | 1 | 8,463 | 7,385 | 1.15x | 1.760 | 4.240 | 3.280 | 7.550 | 0/0 | 5/5 |
| h2-tls | 1 | 121,177 | 99,927 | 1.21x | - | - | - | - | 0/0 | 5/5 |
| h1-keepalive | 4 | 222,652 | 205,384 | 1.08x | 0.228 | 0.304 | 0.344 | 0.427 | 0/0 | 5/5 |
| h1-handshake | 4 | 8,497 | 3,282 | 2.59x | 1.760 | 6.590 | 2.410 | 13.790 | 0/0 | 5/5 |
| h2-tls | 4 | 268,815 | 232,872 | 1.15x | - | - | - | - | 0/0 | 5/5 |

#### WebSocket echo (wsbench, one message in flight per connection)

| Scenario | Workers | C | Rust | C adv. | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| c1 | 1 | 55,538 | 45,500 | 1.22x | 0.018 | 0.022 | 0.022 | 0.028 | 0/0 | 5/5 |
| c64 | 1 | 171,108 | 131,462 | 1.30x | 0.373 | 0.473 | 0.393 | 0.562 | 0/0 | 5/5 |

#### WebSocket idle connections (1 worker)

| Scenario | Workers | C | Rust | C adv. | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|
| ws5000-kb-per-conn | 1 | 3.73 | 19.1 | 5.12x | 0/0 | 5/5 |
| ws5000-base-mb | 1 | 38.6 | 62.3 | 1.61x | 0/0 | 5/5 |
| ws5000-held-mb | 1 | 56.8 | 155.7 | 2.74x | 0/0 | 5/5 |

#### Admin plane (`--admin-address`, wrk -t4 -c64, one connection per request)

| Scenario | Workers | C | Rust | C adv. | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| live | 1 | 112,361 | 101,183 | 1.11x | 0.273 | 0.559 | 0.494 | 0.713 | 0/0 | 5/5 |
| ready | 1 | 112,182 | 101,037 | 1.11x | 0.274 | 0.561 | 0.494 | 0.702 | 0/0 | 5/5 |
| metrics | 1 | 91,263 | 77,211 | 1.18x | 0.633 | 0.760 | 0.765 | 0.920 | 0/0 | 5/5 |
| diagnostics | 1 | 111,814 | 98,070 | 1.14x | 0.358 | 0.582 | 0.506 | 0.715 | 0/0 | 5/5 |
| live | 4 | 111,004 | 96,588 | 1.15x | 0.411 | 0.591 | 0.535 | 0.739 | 0/0 | 5/5 |
| ready | 4 | 110,838 | 95,709 | 1.16x | 0.421 | 0.598 | 0.553 | 0.736 | 0/0 | 5/5 |
| metrics | 4 | 81,532 | 65,564 | 1.24x | 0.717 | 0.900 | 0.850 | 1.020 | 0/0 | 5/5 |
| diagnostics | 4 | 104,595 | 90,779 | 1.15x | 0.527 | 0.633 | 0.653 | 0.771 | 0/0 | 5/5 |

#### Ingress (`--ingress-address --pool web=N@*`; h2c: C proxies to the pool, Rust answers 503 without reaching it)

| Scenario | Workers | C | Rust | C adv. | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| h1-text | 1 | 83,504 | 57,016 | 1.46x | 0.761 | 1.120 | 0.798 | 1.200 | 0/0 | 5/5 |
| h1-json | 1 | 72,375 | 50,344 | 1.44x | 0.880 | 1.270 | 0.910 | 1.340 | 0/0 | 5/5 |
| h2c ** | 1 | 84,478 | 179,736 | 0.47x | - | - | - | - | 0/0 | 5/5 |
| h1-text | 4 | 111,421 | 70,999 | 1.57x | 0.572 | 0.860 | 0.601 | 1.330 | 0/0 | 5/5 |
| h1-json | 4 | 110,673 | 70,962 | 1.56x | 0.576 | 0.860 | 0.603 | 1.350 | 0/0 | 5/5 |
| h2c | 4 | 188,133 | 179,666 | 1.05x | - | - | - | - | 0/0 | 5/5 |

#### Laravel 13 benchmark app (`pam start pam.php`, local SQLite, wrk -t2 -c64)

| Scenario | Workers | C | Rust | C adv. | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 4 | 8,133 | 7,570 | 1.07x | 7.630 | 7.640 | 9.490 | 14.040 | 0/0 | 5/5 |
| db | 4 | 5,625 | 5,344 | 1.05x | 9.960 | 11.000 | 13.930 | 20.670 | 0/0 | 5/5 |
| text | 8 | 11,271 | 10,434 | 1.08x | 5.520 | 5.840 | 7.130 | 10.230 | 0/0 | 5/5 |
| db | 8 | 8,142 | 7,735 | 1.05x | 7.550 | 7.930 | 9.640 | 13.790 | 0/0 | 5/5 |

#### `pam start` operations (ms)

| Scenario | Workers | C | Rust | C adv. | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|
| ready_ms | 4 | 29.700 | 40.900 | 1.38x | 0/0 | 5/5 |
| reload_ms | 4 | 55.400 | 204.0 | 3.68x | 0/0 | 5/5 |
| stop_ms | 4 | 31.400 | 163.6 | 5.21x | 0/0 | 5/5 |

#### Memory (MB, server process tree; KB per idle keep-alive HTTP connection)

| Scenario | Workers | C | Rust | C adv. | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|
| direct-idle-rss | 1 | 28.4 | 47.9 | 1.69x | 0/0 | 5/5 |
| direct-idle-pss | 1 | 26.1 | 41.9 | 1.61x | 0/0 | 5/5 |
| direct-loaded-rss | 1 | 29.5 | 50.5 | 1.71x | 0/0 | 5/5 |
| direct-loaded-pss | 1 | 27.3 | 44.5 | 1.63x | 0/0 | 5/5 |
| w1-idle-rss | 1 | 38.6 | 62.3 | 1.61x | 0/0 | 5/5 |
| w1-idle-pss | 1 | 29.6 | 46.8 | 1.58x | 0/0 | 5/5 |
| w1-loaded-rss | 1 | 40.6 | 65.2 | 1.61x | 0/0 | 5/5 |
| w1-loaded-pss | 1 | 31.6 | 49.6 | 1.57x | 0/0 | 5/5 |
| w4-idle-rss | 4 | 108.4 | 152.9 | 1.41x | 0/0 | 5/5 |
| w4-idle-pss | 4 | 31.0 | 55.7 | 1.80x | 0/0 | 5/5 |
| w4-loaded-rss | 4 | 121.7 | 160.5 | 1.32x | 0/0 | 5/5 |
| w4-loaded-pss | 4 | 35.5 | 58.8 | 1.66x | 0/0 | 5/5 |
| http2000-kb-per-conn | 1 | 17.9 | 20.0 | 1.12x | 0/0 | 5/5 |
| http2000-base-mb | 1 | 38.6 | 62.4 | 1.62x | 0/0 | 5/5 |
| http2000-held-mb | 1 | 73.7 | 101.6 | 1.38x | 0/0 | 5/5 |

#### Scripts (hyperfine median, ms)

| Scenario | Workers | C | Rust | Rust launcher | C adv. | C adv. vs launcher | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| hello.php | - | 9.355 | 30.841 | 32.658 | 3.30x | 3.49x | 0/0 | 5/5 |
| -r_echo1 | - | 9.305 | 30.727 | 32.582 | 3.30x | 3.50x | 0/0 | 5/5 |
| cpu.php_20 | - | 58.805 | 82.998 | 85.009 | 1.41x | 1.45x | 0/0 | 5/5 |

#### Binary and bundle size (MB, stripped)

| Scenario | Workers | C | Rust | C adv. | errors C/R | n C/R |
|---|---:|---:|---:|---:|---:|---:|
| bin-pam | - | 0.95 | 12.5 | 13.16x | 0/0 | 1/1 |
| engine | - | 53.2 | - | - | 0/0 | 1/0 |
| share-icu | - | 29.5 | - | - | 0/0 | 1/0 |
| bundle | - | 118.8 | 135.8 | 1.14x | 0/0 | 1/1 |

### Laravel stacks (round 4): PHP-FPM vs Octane vs Rust `pam` vs C `pam`

Measured on 2026-12-05 at `64bacb2d` with `benchmarks/rustless/run.sh --c
c/build-pgo/bin/pam --phases stacks --rounds 5` (the round 1 roles in the
harness now; raw lines and report:
`benchmarks/rustless/results/2026-12-05-stacks-raw.txt` and
`-stacks-report.md`). Medians of 5 rounds, 3 s per measurement after a 1 s
warm-up, wrk -t2 -c64 on CPUs 0,5,10,11, the stack started first rotating
each round. CPU governor `powersave` (intel_pstate, EPP
`balance_performance`, turbo on), load under 5.3 on every line, no errors.

- One app for all four stacks: the round 4 Laravel 13.45 app plus
  laravel/octane 2.26 (`benchmarks/rustless/laravel/setup.sh --octane`),
  routes `/api/text` and `/api/db` (Eloquent on the 1000-row SQLite file).
- One CPU budget: every stack is pinned to CPUs 1,3,6,8 (four physical
  cores), because the Docker stacks run with `--cpus=4 --cpu-shares=256
  --memory=4g`; `pam` gets the same four CPUs through `taskset`. (The raw
  header's `server 1-4,6-9` is the other phases' set; the stacks phase does
  not use it.) Absolute numbers are therefore not comparable with the
  8-CPU Laravel table above.
- PHP 8.5.13 everywhere, OPcache with `validate_timestamps=0` and the
  tracing JIT (128M), as `pam start` sets it
  (`benchmarks/rustless/laravel/stacks/php.ini`).
- PHP-FPM + nginx: `php:8.5.13-fpm` (NTS, `pm = static`, `max_children` =
  workers) behind `nginx:1-alpine` (1.31.10, one FastCGI connection per
  request, access log off), host network.
- Octane + FrankenPHP: `dunglas/frankenphp:1.14.0-php8.5.13` plus `pcntl`
  (`laravel/stacks/frankenphp.Dockerfile`), `php artisan octane:frankenphp
  --workers N` with Octane's default `--max-requests` (500), as in round 1.
  Each FrankenPHP worker therefore restarted (and booted Laravel again) every
  500 requests, while `pam start` recycles a worker after 10,000,000 by
  default, so the C/Octane column is not a like-for-like ratio.
  `benchmarks/octane` gives every runtime the same worker restart ceiling,
  1,000,000,000 requests (`--max-requests` of `pam start`, `octane:frankenphp`
  and `octane:start --server=swoole`, and `MAX_REQUESTS` of the `match *`
  worker), and the same OPcache and JIT settings read from every worker:
  `benchmarks/octane/results/published/`. The published 2026-12-26 run still
  had a ceiling of 1,000,000 for FrankenPHP and OpenSwoole: each of their
  configurations served about 1.2 million requests with the warm-up, so it
  restarted its worker once, where PAM did not.
- Rust `pam` 2.2.27 (through its launcher) and C `pam` (`c/build-pgo`):
  `pam start pam.php --workers N`.
- The FPM variant with upstream keep-alive of round 1 was not measured again.

| Workers | Route | C pam req/s | Rust pam req/s | PHP-FPM + nginx req/s | Octane + FrankenPHP req/s | C/Rust | C/Octane | C/FPM |
|---:|---|---:|---:|---:|---:|---:|---:|---:|
| 4 | text | 8,203 | 7,483 | 2,210 | 5,451 | 1.10x | 1.50x | 3.71x |
| 4 | db | 5,671 | 5,270 | 1,656 | 4,089 | 1.08x | 1.39x | 3.42x |
| 8 | text | 8,057 | 7,294 | 2,208 | 5,578 | 1.10x | 1.44x | 3.65x |
| 8 | db | 5,656 | 5,154 | 1,648 | 4,355 | 1.10x | 1.30x | 3.43x |

| Workers | Route | C pam p50 / p99 ms | Rust pam p50 / p99 ms | PHP-FPM + nginx p50 / p99 ms | Octane + FrankenPHP p50 / p99 ms |
|---:|---|---:|---:|---:|---:|
| 4 | text | 7.22 / 9.28 | 7.81 / 14.11 | 28.64 / 31.29 | 11.64 / 16.31 |
| 4 | db | 10.87 / 13.66 | 10.92 / 20.81 | 38.17 / 40.45 | 15.40 / 19.81 |
| 8 | text | 6.82 / 14.60 | 8.13 / 16.71 | 28.66 / 31.95 | 11.11 / 23.36 |
| 8 | db | 11.16 / 18.81 | 12.29 / 23.01 | 38.23 / 43.07 | 14.35 / 26.09 |

Idle memory after the routes (MB; PSS of the `pam` process tree, `docker
stats` cgroup usage for the Docker stacks, nginx plus PHP-FPM summed):

| Workers | C pam | Rust pam | PHP-FPM + nginx | Octane + FrankenPHP |
|---:|---:|---:|---:|---:|
| 4 | 87.8 | 125.2 | 54.8 | 131.7 |
| 8 | 106.4 | 153.0 | 66.0 | 140.0 |

- C is ahead of every stack on throughput, p50 and p99 in every row.
- With 4 CPUs, 8 workers do not add throughput for any stack: the CPUs are
  the limit.
- Where C is not better: memory against PHP-FPM (1.6x as much), as in
  round 1. FPM's workers hold no application between requests; `pam` and
  Octane keep Laravel booted in every worker.

## Round 3 (2026-12-03): every scenario, after the tooling port and the bundle split

Branch `feat/rustless-cli` at `a7539fff`, PGO+LTO static build (`c/build-pgo`)
against the Rust 2.2.27 binary, same method as round 2 (alternated rows,
medians of 5, 9 for Laravel `db` at 8 workers, 3 for memory; 1-minute load
2 to 8, recorded on every raw line).

### What changed

| Commit | Change |
|---|---|
| `686cd63a` | Static bundle: `bin/pam` is a small C binary (main.c built with `PAMC_FRONT`, 0.84–0.95 MB stripped) that answers `--version`, help and every tooling command done in C, and execs `libexec/pam-engine` (PHP and everything linked with it) with the same arguments for the rest (about 0.08 ms). The engine reports `bin/pam` as `PHP_BINARY`. |
| `9e52f6a5` | ICU's data (29.5 MB) is `share/pam/icu/icudt70l.dat`, mapped on first use; the engine links an empty package in its place. |
| `034267d8`, `2100178c`, `c049218c`, `117308de`, `a7539fff` | Tooling commands in C (`c/src/cli_native*.c`): `info`, `clean --dry-run`, `commands`, `packages`, `doctor --schema/--validate`, `catalog --validate/--compat`, `timeline`, `plan`, the argument and `pam.toml` errors of `apply`, and the argument errors of `completion`, `extensions`, `logs`, `top`, `doctor`, `support`, `benchmark` and `dev`. Golden check: 1,485 argument lists, PHP command against C, 0 differences in stdout, stderr, exit code and written files; anything the C code does not recognize still runs the PHP command. |
| `168bc3e5` | Inside a project, a name that is no catalog command goes through the C tooling first (unknown command errors without PHP). |

Not done: libmagic's database (10.4 MB) stays inside the engine. PHP's
fileinfo compiles it into `apprentice.c` as a static array, so moving it
out needs a patch to PHP and a rebuild of both static SDKs, for no change
in the bundle size (the file would move next to the engine). No ICU item is
filtered out: PHP intl reaches collation, formatting, break iteration,
transliteration, every converter (`UConverter`) and resource bundles.
`--gc-sections` saves 45 KB. Largest parts of the engine after ICU:
libmagic 10.4 MB, OpenSSL 4.7 MB, ICU code 3 MB, GnuTLS 1.3 MB (for
libldap and librtmp), libxml2 1.2 MB, SQLite 1 MB, X11 0.9 MB (gd's XPM).

### C vs Rust, every scenario (round 3)

HTTP/1.1 keep-alive (req/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 1 | 99,945 | 72,694 | 1.37x | 0.639 | 0.850 | 0.669 | 1.380 | 5/5 |
| text | 4 | 432,037 | 269,945 | 1.60x | 0.144 | 0.232 | 0.268 | 0.330 | 5/5 |
| text | 8 | 562,840 | 271,286 | 2.07x | 0.091 | 0.229 | 0.188 | 0.361 | 5/5 |
| json | 1 | 96,052 | 72,015 | 1.33x | 0.665 | 0.860 | 0.695 | 1.400 | 5/5 |
| json | 4 | 415,885 | 252,456 | 1.65x | 0.148 | 0.244 | 0.228 | 0.358 | 5/5 |
| json | 8 | 524,684 | 253,537 | 2.07x | 0.101 | 0.244 | 0.228 | 0.406 | 5/5 |

h2c (req/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 1 | 96,967 | 88,622 | 1.09x | - | - | - | - | 5/5 |
| text | 4 | 414,549 | 338,660 | 1.22x | - | - | - | - | 5/5 |

WebSocket echo (msg/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| c1 | 1 | 78,316 | 64,913 | 1.21x | 0.013 | 0.015 | 0.019 | 0.022 | 5/5 |
| c64 | 1 | 203,260 | 171,656 | 1.18x | 0.314 | 0.369 | 0.356 | 0.440 | 5/5 |

TLS (req/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| h1-keepalive | 1 | 155,288 | 113,155 | 1.37x | 0.405 | 0.554 | 0.610 | 0.649 | 5/5 |
| h1-keepalive | 4 | 289,043 | 233,397 | 1.24x | 0.185 | 0.265 | 0.340 | 0.407 | 5/5 |
| h2-tls | 1 | 144,612 | 115,137 | 1.26x | - | - | - | - | 5/5 |
| h2-tls | 4 | 339,565 | 244,255 | 1.39x | - | - | - | - | 5/5 |
| h1-handshake | 1 | 9,877 | 8,649 | 1.14x | 1.280 | 4.770 | 2.440 | 6.820 | 5/5 |
| h1-handshake | 4 | 11,234 | 4,381 | 2.56x | 1.300 | 4.960 | 4.350 | 10.410 | 5/5 |

Laravel (the benchmark app, local SQLite, 64 connections). The first table
is this branch; the second adds the removal branch's balancing commit
(`66ba9699` on `norust/remove-rust`, built static, measured in its own
interleaved run against Rust), which moves accepted keep-alive connections
to the least loaded sibling as Rust's balance module does:

| Scenario | Workers | C (this branch) | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 4 | 12,006 | 10,870 | 1.10x | 5.750 | 5.510 | 6.800 | 10.550 | 5/5 ** |
| db | 4 | 7,740 | 7,315 | 1.06x | 8.920 | 8.600 | 10.300 | 16.750 | 5/5 ** |
| db | 8 | 11,260 | 10,412 | 1.08x | 5.540 | 5.750 | 8.630 | 11.290 | 9/9 |

| Scenario | Workers | C + balancing | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 4 | 11,263 | 10,235 | 1.10x | 4.490 | 5.830 | 9.290 | 11.100 | 5/5 |
| db | 4 | 7,920 | 7,462 | 1.06x | 6.420 | 8.140 | 13.060 | 15.520 | 5/5 |
| text | 8 | 15,331 | 13,551 | 1.13x | 3.680 | 4.350 | 7.360 | 8.510 | 5/5 |
| db | 8 | 11,343 | 10,280 | 1.10x | 4.760 | 5.840 | 10.550 | 11.500 | 5/5 |
| `apps/http` close | 4 | 93,025 | 87,660 | 1.06x | 0.210 | 0.376 | 0.586 | 1.060 | 5/5 |
| `apps/http` close | 8 | 90,323 | 82,281 | 1.10x | 0.172 | 0.324 | 0.607 | 1.030 | 5/5 |

Server-side PHP settings tried for Laravel `db` at 8 workers (5 rounds,
this branch): tracing JIT off 0.79x throughput, function JIT 0.82x, a
16 MB/1 h realpath cache and `zend.enable_gc=0` within noise. None was
kept; the workers keep the booted application, so preloading only speeds
their start. A shared listener with `EPOLLEXCLUSIVE` balanced connections
but raised the p50 (a balanced queue has p50 close to its mean) and cost
`Connection: close` throughput at 8 workers; the balancing above is better.

Memory (MB, process tree)




| State | C RSS | Rust RSS | C PSS | Rust PSS | Rust/C PSS |
|---|---:|---:|---:|---:|---:|
| w1-idle | 24.8 | 48.2 | 22.6 | 31.3 | 1.38x |
| w1-loaded | 26.0 | 50.5 | 23.8 | 33.6 | 1.41x |
| w4-idle | 102.5 | 157.6 | 28.7 | 47.0 | 1.64x |
| w4-loaded | 106.8 | 162.2 | 32.0 | 49.8 | 1.56x |




Scripts (ms)




| Script | C | Rust binary | Rust/C |
|---|---:|---:|---:|
| `hello.php` | 9.99 | 26.22 | 2.62x |
| `-r_echo1` | 9.38 | 26.78 | 2.86x |
| `cpu.php_20` | 163.07 | 189.19 | 1.16x |

Binary and bundle (stripped):

| Artifact | C round 2 | C round 3 | Rust 2.2.27 |
|---|---:|---:|---:|
| `bin/pam` | 80.4 MB | 0.95 MB | 12.5 MB |
| `libexec/pam-engine` | - | 51.0 MB | - |
| `share/pam/icu` | - | 29.5 MB | - |
| Server bundle (binaries, `lib`, ICU data, CLI, runtime) | 114.8 MB | 115.9 MB | 136 MB |

All 71 read-only tooling commands (C ms, bare Rust binary ms, Rust/C):

| Command (e2e case) | C ms | Rust ms | Rust/C |
|---|---:|---:|---:|
| `cli-a-extensions` | 35.164 | 71.003 | 2.02x |
| `cli-a-extensions-toml` | 33.209 | 67.763 | 2.04x |
| `cli-a-extensions-json` | 32.606 | 68.235 | 2.09x |
| `cli-a-extensions-stale` | 13.202 | 30.173 | 2.29x |
| `cli-a-catalog-compat` | 1.353 | 3.632 | 2.68x |
| `cli-a-fibers` | 9.647 | 27.147 | 2.81x |
| `cli-a-routes` | 9.464 | 26.655 | 2.82x |
| `cli-a-catalog-compat-json` | 1.249 | 3.548 | 2.84x |
| `cli-a-connections` | 9.604 | 27.674 | 2.88x |
| `cli-unknown-command` | 1.117 | 3.439 | 3.08x |
| `cli-a-catalog-validate-json` | 0.731 | 3.387 | 4.63x |
| `cli-a-catalog-validate-invalid` | 0.728 | 3.404 | 4.68x |
| `cli-a-catalog-validate` | 0.718 | 3.587 | 5.00x |
| `cli-a-info-json` | 0.439 | 3.535 | 8.05x |
| `cli-a-clean-dry-run` | 0.429 | 3.524 | 8.21x |
| `cli-a-info` | 0.409 | 3.466 | 8.47x |
| `cli-a-commands-names` | 0.369 | 3.439 | 9.32x |
| `cli-a-commands-json` | 0.356 | 3.428 | 9.63x |
| `cli-a-commands` | 0.346 | 3.424 | 9.90x |
| `cli-a-unknown-in-project` | 0.339 | 3.522 | 10.39x |
| `cli-a-json-errors-tooling` | 0.317 | 3.338 | 10.53x |
| `cli-a-packages-json` | 0.333 | 3.532 | 10.61x |
| `cli-a-support-unknown-option` | 0.286 | 3.044 | 10.64x |
| `cli-b-top-unknown-option` | 0.308 | 3.336 | 10.83x |
| `cli-a-doctor-schema-alone` | 0.300 | 3.294 | 10.98x |
| `cli-b-plan` | 0.310 | 3.428 | 11.06x |
| `cli-b-timeline-invalid-contract` | 0.299 | 3.323 | 11.11x |
| `cli-a-doctor-validate-invalid` | 0.297 | 3.314 | 11.16x |
| `cli-b-plan-invalid` | 0.301 | 3.376 | 11.22x |
| `cli-a-info-outside` | 0.288 | 3.248 | 11.28x |
| `cli-b-logs-unknown` | 0.297 | 3.394 | 11.43x |
| `cli-a-doctor-validate` | 0.306 | 3.530 | 11.54x |
| `cli-b-timeline-server` | 0.292 | 3.376 | 11.56x |
| `cli-b-timeline-desktop-output` | 0.284 | 3.354 | 11.81x |
| `cli-b-benchmark-help` | 0.286 | 3.400 | 11.89x |
| `cli-a-doctor-invalid-manifest` | 0.288 | 3.440 | 11.94x |
| `cli-b-dev-directory` | 0.281 | 3.367 | 11.98x |
| `cli-b-apply-args` | 0.286 | 3.460 | 12.10x |
| `cli-a-completion-bash` | 0.267 | 3.254 | 12.19x |
| `cli-a-support-missing-target` | 0.273 | 3.331 | 12.20x |
| `cli-b-top-two-urls` | 0.268 | 3.310 | 12.35x |
| `cli-b-benchmark-zero` | 0.266 | 3.290 | 12.37x |
| `cli-b-timeline-missing` | 0.269 | 3.330 | 12.38x |
| `cli-a-extensions-exclusive` | 0.277 | 3.449 | 12.45x |
| `cli-b-dev-help` | 0.269 | 3.355 | 12.47x |
| `cli-a-completion-zsh` | 0.263 | 3.292 | 12.52x |
| `cli-b-top-scheme` | 0.271 | 3.401 | 12.55x |
| `cli-b-top-lag-warn-zero` | 0.268 | 3.367 | 12.56x |
| `cli-a-catalog-compat-schema` | 0.240 | 3.040 | 12.67x |
| `cli-b-top-zero-iterations` | 0.259 | 3.346 | 12.92x |
| `cli-b-benchmark-bad-option` | 0.279 | 3.623 | 12.99x |
| `cli-b-top-missing-value` | 0.262 | 3.416 | 13.04x |
| `cli-b-benchmark-missing-url` | 0.265 | 3.470 | 13.09x |
| `cli-b-timeline-unknown-option` | 0.257 | 3.390 | 13.19x |
| `cli-a-doctor-unknown-option` | 0.255 | 3.377 | 13.24x |
| `cli-a-catalog-schema` | 0.245 | 3.295 | 13.45x |
| `cli-a-catalog-json` | 0.254 | 3.423 | 13.48x |
| `cli-b-top-help` | 0.245 | 3.324 | 13.57x |
| `cli-a-doctor-schema` | 0.248 | 3.418 | 13.78x |
| `cli-a-completion-error` | 0.238 | 3.281 | 13.79x |
| `cli-b-logs-help` | 0.245 | 3.390 | 13.84x |
| `cli-c-help-distribution-verify` | 0.239 | 3.338 | 13.97x |
| `cli-help-command` | 0.236 | 3.299 | 13.98x |
| `cli-version` | 0.232 | 3.254 | 14.03x |
| `cli-help` | 0.233 | 3.271 | 14.04x |
| `cli-a-catalog-usage` | 0.231 | 3.263 | 14.13x |
| `cli-c-help-distribution-desktop-report` | 0.222 | 3.197 | 14.40x |
| `cli-help-start` | 0.231 | 3.329 | 14.41x |
| `cli-c-help-distribution-sign` | 0.226 | 3.281 | 14.52x |
| `cli-version-short` | 0.217 | 3.298 | 15.20x |
| `cli-c-help-self-update` | 0.217 | 3.382 | 15.59x |

Proof: e2e 205/205 on the shared, static and PGO builds; `c/tests/stress/run-all.sh` green (ASan/UBSan, fuzz, regress, netfuzz, abuse, tls-abuse, soak, valgrind).

### Where C is still not better (round 3)

- Laravel p50 with 4 workers on this branch alone (`text` 5.75 vs 5.51 ms,
  `db` 8.92 vs 8.60 ms; throughput and p99 better). With the balancing
  commit of the removal branch every Laravel p50 is 18–23% lower than Rust's.
- Nothing else: every throughput, p50, p99, startup, memory, size and TLS row is better.

## Round 2 (2026-12-03): C vs Rust after the TLS, tooling and size work

Branch `feat/rustless-cli` at `9a6e6322`, PGO+LTO static build
(`c/build-pgo`) against the Rust 2.2.27 binary called directly (its
launcher environment set, no launcher script). Same machine, CPU split and
load tools as below.

Method of this round:

- Rows alternate C and Rust, rotating which goes first. Medians of 5 rounds
  (9 for the Laravel row that was a close call), 3 for memory.
- Other agents shared the notebook, so the 1-minute load was 4 to 31 (mostly 6 to 13). Each
  row started only when fewer than 4 CPUs were busy (`quiet_gate`), and the
  load is recorded on every raw line in the appendix.
- `**` marks a row where C is not better on at least one column.

### What changed

| Commit | Change |
|---|---|
| `cc82d44f` | One set of session-ticket keys per process tree (drawn before the workers fork), so a session resumes on any worker; AES-128-GCM preferred over AES-256-GCM, as Mozilla's intermediate profile does (~10% more handshakes per client core). |
| `7cb89966` | TLS on helper threads (`c/src/tls_offload.c`): a worker hands each accepted TLS socket to one of its helper threads, which runs the handshake and the record crypto and relays plaintext to the worker over a socketpair. A 1-worker server now uses about 2 cores for TLS, as Rust's tokio threads do. |
| `92a9fef4`, `3d2da72d` | Helper threads only when a worker has 3 or more CPUs (2 helpers); handed-off handshakes start in arrival order, after the ready connections, at most 4 per loop turn. |
| `9a6e6322` | Without helpers, the first handshake step runs from the loop instead of inside the accept burst. |
| `dd5cbdc9` | The static SDK builds OpenSSL 3.5 LTS instead of linking Ubuntu's 3.0.2: full handshakes 8–15% cheaper, records 25% cheaper (in-memory handshake bench, server side). |
| `2f19e6c4` | The static `pam` links as a position-dependent executable: no 105k relative relocations at start (about 1 ms per command). `STATIC_PIE=1` keeps full ASLR. Later undone for releases: see [the release engine](#the-release-engine-pie-and-full-relro-2026-12-11). |
| `fb881a39` | The lean tooling engine runs without PCRE JIT and without the opcode checksum on every file-cache load (1.2M fewer instructions per command). |
| `c53b1dcc` | PGO training covers TLS on the worker thread and on helper threads. |

Evaluated and not kept (community first):

- **aws-lc** (5.15.0): server handshakes cost 80–84 µs against 169 µs for
  OpenSSL 3.5 and 184–199 µs for 3.0.2. PHP's openssl extension and curl in
  the same static binary need OpenSSL itself, so aws-lc would be a second,
  symbol-prefixed TLS library only for the server. With helper threads the
  handshake rate already beats Rust at 1 and 4 workers, so the extra library
  (and its build) was not worth it.
- **mimalloc** (3.7.2): TLS +3–4%, tooling slower (more page faults).
- **A bump allocator for the tooling engine's startup**: 2M fewer instructions
  per command, but 50 more page faults; wall time unchanged, so it was
  dropped.
- **Transparent huge pages for the engine's arenas**: fewer faults, but with
  `defrag=madvise` some runs stalled for milliseconds in compaction.
- **`--gc-sections`**: 45 KB smaller; PHP and its libraries are not built
  with per-function sections.

### C vs Rust, every scenario

HTTP/1.1 keep-alive (req/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 1 | 97,418 | 68,249 | 1.43x | 0.661 | 0.900 | 0.765 | 1.490 | 5/5 |
| text | 4 | 403,155 | 240,926 | 1.67x | 0.152 | 0.245 | 0.304 | 0.572 | 5/5 |
| text | 8 | 524,576 | 256,099 | 2.05x | 0.113 | 0.239 | 0.212 | 0.405 | 5/5 |
| json | 1 | 98,361 | 68,480 | 1.44x | 0.638 | 0.890 | 0.808 | 1.490 | 5/5 |
| json | 4 | 361,830 | 243,006 | 1.49x | 0.167 | 0.258 | 0.326 | 0.438 | 5/5 |
| json | 8 | 474,305 | 239,642 | 1.98x | 0.112 | 0.257 | 0.188 | 0.444 | 5/5 |

h2c (req/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 1 | 100,887 | 84,230 | 1.20x | - | - | - | - | 5/5 |
| text | 4 | 418,536 | 318,783 | 1.31x | - | - | - | - | 5/5 |

WebSocket echo (msg/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| c1 | 1 | 84,380 | 65,680 | 1.28x | 0.011 | 0.015 | 0.018 | 0.024 | 5/5 |
| c64 | 1 | 194,586 | 161,844 | 1.20x | 0.324 | 0.389 | 0.401 | 0.483 | 5/5 |

Laravel (req/s)

| Scenario | Workers | C | Rust | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 4 | 11,947 | 10,599 | 1.13x | 5.180 | 5.670 | 7.090 | 10.770 | 5/5 |
| db | 4 | 7,719 | 7,147 | 1.08x | 8.340 | 8.290 | 10.050 | 15.950 | 5/5 ** |
| db | 8 | 10,714 | 9,808 | 1.09x | 6.140 | 5.930 | 9.300 | 11.540 | 9/9 ** |

Memory (MB, process tree)

| State | C RSS | Rust RSS | C PSS | Rust PSS | Rust/C PSS |
|---|---:|---:|---:|---:|---:|
| w1-idle | 23.4 | 48.1 | 21.2 | 45.8 | 2.16x |
| w1-loaded | 24.6 | 50.5 | 22.4 | 48.3 | 2.16x |
| w4-idle | 102.0 | 157.0 | 27.3 | 57.8 | 2.12x |
| w4-loaded | 105.9 | 161.2 | 30.7 | 60.4 | 1.97x |

Scripts (ms)

| Script | C | Rust binary | Rust/C |
|---|---:|---:|---:|
| `hello.php` | 9.66 | 29.28 | 3.03x |
| `-r_echo1` | 10.24 | 28.98 | 2.83x |
| `cpu.php_20` | 174.07 | 208.76 | 1.20x |

TLS (`apps/tls/server.php`, EC P-256; `h1-handshake` is a full TLS 1.3
handshake per request; h2bench reports no latency):

| Scenario | Workers | C req/s | Rust req/s | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | n C/R |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| h1-keepalive | 1 | 148,063 | 104,918 | 1.41x | 0.420 | 0.581 | 0.663 | 1.020 | 5/5 |
| h1-keepalive | 4 | 269,480 | 220,300 | 1.22x | 0.207 | 0.272 | 0.406 | 0.940 | 5/5 |
| h2-tls | 1 | 143,153 | 105,495 | 1.36x | - | - | - | - | 5/5 |
| h2-tls | 4 | 320,309 | 232,975 | 1.37x | - | - | - | - | 5/5 |
| h1-handshake | 1 | 8,375 | 7,746 | 1.08x | 1.420 | 4.830 | 2.880 | 7.760 | 5/5 |
| h1-handshake | 4 | 10,422 | 4,010 | 2.60x | 1.360 | 5.160 | 5.910 | 12.340 | 5/5 |

Tooling, the 71 read-only e2e commands, C against the bare Rust binary
(the full list is in the appendix, "All 71 tooling commands, round 2"):

| Group | Commands | C ms | Rust binary ms | C vs binary | Below 1.0x |
|---|---:|---:|---:|---:|---:|
| Answered in C (`--version`, help, completion, catalog texts) | 15 | 0.80–0.92 | 3.33–4.06 | 3.71–4.70x | 0 |
| Lean PHP tooling (info, doctor, plan, logs, top, ...) | 49 | 3.11–4.25 | 3.21–4.13 | 0.88–1.22x (median 1.05x) | 12 |
| Commands that run project code | 7 | 10.4–37.0 | 29.5–76.2 | 2.04–2.97x | 0 |

Binary and bundle:

| Artifact | C round 1 | C round 2 | Rust 2.2.27 |
|---|---:|---:|---:|
| `bin/pam` stripped | 81.9 MB | 80.4 MB | 12.5 MB ** |
| Server bundle, stripped (binary, `lib`, CLI, runtime) | 116 MB | 114.8 MB | 136 MB |

### Before and after for the four losses of round 1

| Loss | Round 1 (C/Rust) | Round 2 (C/Rust) |
|---|---|---|
| TLS keep-alive, 1 worker | 0.72x | 1.41x |
| HTTP/2 over TLS, 1 worker | 0.71x | 1.36x |
| TLS handshakes, 1 worker | 0.47x | 1.08x, p99 2.9 ms against 7.8 ms |
| Lean tooling vs the bare Rust binary | 0.70–0.86x | 0.88–1.22x (37 of 49 at or above 1.0x) |
| `bin/pam` single file | 81.9 MB vs 12.5 MB | 80.4 MB vs 12.5 MB |
| Laravel `db`, 8 workers, p50 | 7.19 vs 7.00 ms | 5.84 vs 5.95 ms (14 rounds over two runs; throughput 1.07x, p99 9.3 vs 11.4 ms) |

### Where C is still not better (round 2)

1. **12 of the 49 lean PHP tooling commands against the bare Rust binary**
   (0.88x to 0.99x; worst `plan` and `plan --invalid`, then `clean
   --dry-run`).
   - Rust answers them natively; C starts a PHP engine with 16 modules and
     loads the CLI's compiled code from the OPcache file cache (`plan` loads
   819 KB of opcodes).
   - What is left is mostly page faults: over 200 runs of `plan` (each
     through a shell), C took about 1,040 page faults per run against 790
     for Rust. The engine's persistent tables are 1.5 MB of heap and `plan`
     uses 1 MB of request memory, each 4 KB page zeroed on first touch
     (about 0.9 µs a page on this machine).
   - Against the `pam` users run (the Rust launcher on PATH), C is faster on
     all 71 (round 1: 1.01x to 1.25x on these, before the changes above).
   - Closing it means porting those commands to C, as was done for
     `--version`, help, completion and the catalog texts.
2. **Laravel p50 is a tie, not a win** (`db` route; C is ahead on
   throughput and p99 in every round).
   - 8 workers: p50 6.14 against 5.93 ms in the 9-round run, 5.70 against
     5.98 ms in a second 5-round run; 5.84 against 5.95 ms over all 14.
   - 4 workers: 8.26 against 8.26 ms over 10 rounds.
   - Why C's p50 moves between runs: each C worker owns its own
     `SO_REUSEPORT` listener, so the kernel spreads the 64 keep-alive
     connections over the workers by a hash of the client port. Counted
     with `ss` during the run: C workers held 2 to 13 connections, Rust's 7
     to 9. Laravel serves one request at a time per worker, so a draw with
     crowded workers raises the median.
   - A shared listener (as the Darwin port does) balanced them to 7–9 per
     worker but did not lower the p50 over 5 rounds, and cost 6% on
     `Connection: close` at 8 workers, so it was not adopted.
3. **Single-file size**: `bin/pam` is 80.4 MB stripped against Rust's
   12.5 MB, because it contains PHP, its 38 extensions, ICU's data (29.5 MB)
   and libmagic's database (10.4 MB), which Rust ships as separate files.
   The bundle a server installs is smaller: 114.8 MB against 136 MB.

## Machine and method

- Machine:
  - CPU: Intel Core Ultra 9 185H (6 P-cores, 8 E-cores and 2 LP E-cores; 22 threads)
  - Memory: 31 GB RAM
  - OS: Linux 7.0.11, `performance` governor
  - Toolchain: gcc 11.4
  - Load tools: wrk 4.1.0, hyperfine 1.12.0, Docker 28.1.1
- CPU split: the servers are pinned to the 4 P-cores CPUs 1-4 and 6-9 (both
  hyper-threads of each), and the load generators to CPUs 0, 5, 10 and 11.
- Candidate: `c/build-pgo/bin/pam`.
  - It is the static PHP 8.5.13 embed built with PGO and LTO, with the profile
    regenerated by `c/tools/pgo-train.sh` after the last core change.
  - Its only DT_NEEDED entries are libc, libm, libgcc_s and ld.so.
  - The e2e suite passes 205/205 on the shared, static and PGO builds of
    `9fa57072`.
- Reference: Rust `pam` 2.2.27, as installed on PATH (`~/.local/bin/pam`). That
  is a shell launcher that execs `bin/pam` with `libphp.so` 8.5.13.
  - For one-shot commands the bare binary (`bin/pam`, run with the launcher's
    environment) is also measured. This removes the launcher's cost of about
    2 ms.
- Same app files for both servers. `pam start` turns on OPcache with the
  tracing JIT (128 MB buffer) in both.
- HTTP: `wrk -t2 -c64 -d3s --latency`, after a 1 s warm-up on every server
  start.
  - Each round runs C then Rust, or Rust then C, and the order alternates by
    round.
  - 5 rounds. The median is taken over the rounds.
- HTTP/2: `c/tools/h2bench` with `-t2 -c16 -m16` (h2load is not installed).
- WebSocket: a small epoll C client.
  - Echo test: 64 connections or 1 connection, with one message in flight per
    connection.
  - Idle test: 5000 idle connections. Memory is the server process tree RSS
    before and after.
- One-shot commands: `hyperfine -w2..3 -r10..12`.
  - The median per round is recorded, with the order rotating between C, the
    launcher and the binary.
  - Then the median of 5 rounds is taken.
  - hyperfine 1.12 runs commands through a shell and subtracts the shell's
    cost.
- `pam start` operations (`opsbench.py`):
  - Start time: from spawn to the first 200.
  - Reload: from SIGHUP until the log line `activated worker generation N`.
    Measured 3 times per round.
  - Shutdown: from SIGTERM to exit.
  - Idle memory: RSS and PSS of the process tree.
  - Per-connection memory: the RSS increase with 2000 idle keep-alive HTTP
    connections on 1 worker.
- Machine load: the machine was shared with other jobs. Wine containers
  started bursts that pushed the 1-minute load average to 60–105 for a few
  minutes at a time.
  - Each output line records the load average when it was taken.
  - TLS lines taken with a 1-minute load above 20 are dropped. Two extra TLS
    rounds were run to replace them.
  - Laravel lines taken with a load above 15 are dropped. The Rust and C
    Laravel stacks were run again in a quieter window.
  - The other phases ran with a 1-minute load of about 2–9. The HTTP median is
    5.9.
  - Phase start and end times are in the appendix.

## HTTP/1.1, C vs Rust

Routes of `apps/http/server.php`:

| Route | What it does |
|---|---|
| `text` | Returns `hello world` (11 bytes). |
| `json` | Encodes a small array as JSON. |
| `route` | Matches a 10-route regex table and reads a path parameter. |
| `tpl` | Renders a PHP template with 20 items. |
| `upload` | Takes a 32 KiB multipart upload through `$_FILES`. |
| `large` | Returns a 1 MiB body. |
| `stream` | Streams 16 chunks of 64 KiB from a generator. |
| `close` | Same as `text`, but each request sends `Connection: close`, so every request opens a new connection. The other rows are keep-alive. |

| Scenario | Workers | C req/s | Rust req/s | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| text | 1 | 113,505 | 67,391 | 1.68x | 0.562 | 0.910 | 0.598 | 1.490 | 0/0 | 5/5 |
| text | 4 | 386,692 | 266,057 | 1.45x | 0.144 | 0.229 | 0.286 | 0.453 | 0/0 | 5/5 |
| text | 8 | 492,376 | 258,929 | 1.90x | 0.094 | 0.238 | 0.213 | 0.530 | 0/0 | 5/5 |
| json | 1 | 104,790 | 62,558 | 1.68x | 0.606 | 0.980 | 0.718 | 1.620 | 0/0 | 5/5 |
| json | 4 | 377,647 | 247,206 | 1.53x | 0.165 | 0.251 | 0.297 | 0.417 | 0/0 | 5/5 |
| json | 8 | 489,860 | 241,513 | 2.03x | 0.124 | 0.251 | 0.198 | 0.465 | 0/0 | 5/5 |
| route | 1 | 99,584 | 60,548 | 1.64x | 0.641 | 1.020 | 0.682 | 1.690 | 0/0 | 5/5 |
| route | 4 | 321,741 | 234,761 | 1.37x | 0.182 | 0.265 | 0.308 | 0.432 | 0/0 | 5/5 |
| route | 8 | 435,792 | 226,656 | 1.92x | 0.114 | 0.264 | 0.221 | 0.689 | 0/0 | 5/5 |
| tpl | 1 | 56,767 | 42,691 | 1.33x | 1.120 | 1.440 | 1.170 | 2.490 | 0/0 | 5/5 |
| tpl | 4 | 204,773 | 161,347 | 1.27x | 0.317 | 0.362 | 0.480 | 0.768 | 0/0 | 5/5 |
| tpl | 8 | 246,167 | 163,851 | 1.50x | 0.238 | 0.356 | 0.421 | 0.770 | 0/0 | 5/5 |
| upload | 1 | 20,320 | 17,038 | 1.19x | 3.140 | 3.630 | 3.390 | 4.580 | 0/0 | 5/5 |
| upload | 4 | 66,390 | 50,488 | 1.31x | 0.970 | 1.230 | 1.290 | 2.090 | 0/0 | 5/5 |
| upload | 8 | 84,668 | 53,395 | 1.59x | 0.736 | 1.140 | 1.330 | 2.530 | 0/0 | 5/5 |
| large | 1 | 1,572 | 957 | 1.64x | 40.020 | 62.580 | 45.530 | 112.740 | 0/0 | 5/5 |
| large | 4 | 5,225 | 3,134 | 1.67x | 12.770 | 19.760 | 16.100 | 28.340 | 0/0 | 5/5 |
| large | 8 | 4,808 | 3,514 | 1.37x | 12.670 | 17.150 | 20.260 | 28.760 | 0/0 | 5/5 |
| stream | 1 | 650 | 545 | 1.19x | 96.090 | 113.140 | 99.740 | 143.420 | 0/0 | 5/5 |
| stream | 4 | 2,420 | 2,089 | 1.16x | 25.290 | 29.700 | 35.490 | 38.800 | 0/0 | 5/5 |
| stream | 8 | 2,557 | 2,234 | 1.14x | 24.010 | 26.210 | 36.130 | 46.900 | 0/0 | 5/5 |
| close | 1 | 59,449 | 42,359 | 1.40x | 0.990 | 1.370 | 1.250 | 1.890 | 0/0 | 5/5 |
| close | 4 | 93,802 | 86,843 | 1.08x | 0.184 | 0.333 | 0.540 | 6.850 | 0/0 | 5/5 |
| close | 8 | 92,894 | 80,628 | 1.15x | 0.157 | 0.339 | 0.525 | 1.200 | 0/0 | 5/5 |

## TLS and HTTP/2, C vs Rust

`apps/tls/server.php` `/text` with an EC P-256 certificate:

- `h1-handshake` sends `Connection: close`, so every request performs a full
  TLS 1.3 handshake. wrk does not resume sessions.
- `h2-tls` and `h2c` use h2bench with 16 connections and 16 streams each.
  Latency is not reported for them.

| Scenario | Workers | C req/s | Rust req/s | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R | n |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| h1-keepalive | 1 | 79,231 | 110,309 | 0.72x | 0.793 | 0.567 | 0.880 | 0.714 | 0/0 | 7/6 |
| h1-keepalive | 4 | 282,784 | 227,809 | 1.24x | 0.207 | 0.259 | 0.358 | 1.226 | 0/0 | 7/6 |
| h1-handshake | 1 | 4,285 | 9,033 | 0.47x | 7.590 | 4.335 | 10.970 | 6.595 | 0/0 | 7/6 |
| h1-handshake | 4 | 4,267 | 4,265 | 1.00x | 3.480 | 4.965 | 6.650 | 10.635 | 0/0 | 7/6 |
| h2-tls | 1 | 81,307 | 115,280 | 0.71x | - | - | - | - | 0/0 | 7/6 |
| h2-tls | 4 | 332,378 | 247,348 | 1.34x | - | - | - | - | 0/0 | 6/6 |
| h2c | 1 | 105,374 | 86,156 | 1.22x | - | - | - | - | 0/0 | 7/6 |
| h2c | 4 | 403,488 | 326,756 | 1.23x | - | - | - | - | 0/0 | 6/6 |

CPU used by the server process tree at 1 worker. These are the CPU-seconds
divided by the wall time over the 3 s run, as reported by `cpuphase.sh` (3
alternated rounds):

| Scenario | C req/s | C cores | Rust req/s | Rust cores | C per core / Rust per core |
|---|---:|---:|---:|---:|---:|
| h1-plain | 115,628 | 0.99 | 68,409 | 0.99 | 1.69x |
| h1-keepalive | 80,675 | 0.99 | 107,015 | 1.93 | 1.47x |
| h2-tls | 86,086 | 1.00 | 114,847 | 1.97 | 1.48x |
| h1-handshake | 4,507 | 0.99 | 8,324 | 1.12 | 0.61x |

## WebSocket, C vs Rust

| Workers | Connections | C msg/s | Rust msg/s | C/Rust | C p50 ms | Rust p50 ms | C p99 ms | Rust p99 ms | errors C/R |
|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 | 1 | 89,016 | 70,896 | 1.26x | 0.010 | 0.012 | 0.016 | 0.020 | 0/0 |
| 1 | 64 | 209,994 | 156,497 | 1.34x | 0.302 | 0.395 | 0.347 | 0.504 | 0/0 |
| 4 | 1 | 89,532 | 69,298 | 1.29x | 0.009 | 0.013 | 0.017 | 0.020 | 0/0 |
| 4 | 64 | 703,107 | 510,021 | 1.38x | 0.079 | 0.113 | 0.205 | 0.263 | 0/0 |

Idle connections on 1 worker, 5000 open:

| Workers | C idle MB | Rust idle MB | C with 5000 WS MB | Rust with 5000 WS MB | C KB/conn | Rust KB/conn | Rust/C |
|---:|---:|---:|---:|---:|---:|---:|---:|
| 1 | 35.6 | 63.4 | 91.9 | 201.7 | 11.5 | 28.3 | 2.46x |

## Script runs (`pam script.php`)

Scripts:

| Script | What it does |
|---|---|
| `hello.php` | Prints a line. |
| `cpu.php 20` | fib, sort, map and object work. |
| `untrained.php` | CPU work outside the PGO training set. |
| `extensions.php` | Touches 20 extensions. |
| `boot.php` | Boots the Laravel app below and resolves its router. |
| `artisan --version` | Runs Laravel's artisan. |

| Script | C ms | Rust (launcher) ms | Rust binary ms | C vs launcher | C vs binary |
|---|---:|---:|---:|---:|---:|
| `hello.php` | 9.99 | 29.93 | 28.41 | 3.00x | 2.84x |
| `-r 'echo 1;'` | 10.16 | 30.32 | 27.27 | 2.99x | 2.69x |
| `cpu.php 20` | 170.93 | 199.51 | 203.19 | 1.17x | 1.19x |
| `untrained.php` | 205.15 | 228.55 | 223.18 | 1.11x | 1.09x |
| `extensions.php` | 10.11 | 30.72 | 29.00 | 3.04x | 2.87x |
| `boot.php` | 28.20 | 141.31 | 138.07 | 5.01x | 4.90x |
| `artisan --version` | 36.44 | 91.87 | 89.67 | 2.52x | 2.46x |

Causes of the gains:

- C starts the static engine in about 2 ms. The Rust binary loads `libphp.so`
  plus 38 shared extensions through `conf.d`.
- C keeps compiled scripts in OPcache's file cache across runs. The Rust bundle
  runs CLI scripts without OPcache, which explains most of the 5x on
  `boot.php`.
- `cpu.php` and `untrained.php` show the PGO and LTO gain on pure PHP
  execution.

## Tooling startup (every read-only e2e command)

Commands fall into three groups:

| Group | C | Rust launcher | Rust binary | C vs launcher | C vs binary |
|---|---:|---:|---:|---:|---:|
| Answered in C: `--version`, `-V`, `--help`, `help <cmd>`, unknown command, `completion bash/zsh`, `catalog --json/--schema/--compat-schema` | 1.8–2.5 ms | 4.7–6.6 ms | 3.0–4.4 ms | 2.5–2.8x | 1.6–1.8x |
| Lean PHP tooling (info, doctor, commands, plan, benchmark, top, timeline, logs, packages, support, apply, clean, dev, the other `catalog`/`completion` forms; ~50 commands) | 4.0–5.0 ms | 4.7–5.6 ms | 2.9–3.7 ms | 1.01–1.25x | **0.70–0.86x** |
| Commands that run project code (`extensions app`, `extensions stale`, `routes`, `fibers`, `connections`) | 10.6–40 ms | 29.6–74 ms | 28–75 ms | 1.8–2.8x | 1.8–2.6x |

The full table for all 71 commands is in the appendix.

### The two commands flagged before this round

| Command | Before | Now (C) | Rust launcher | Rust binary |
|---|---:|---:|---:|---:|
| `info --json` | 7.1 ms | **4.48 ms** | 4.94 ms | 3.45 ms |
| `benchmark http://127.0.0.1:9/ --requests 0` | 6.2 ms | **4.30 ms** | 5.07 ms | 3.30 ms |

The "Before" column is the measurement in the task brief. Two changes brought
both commands under the installed Rust `pam`:

- `b269994d` stops linking Kerberos (gssapi_krb5 and its krb5, k5crypto,
  com_err and keyutils dependencies), p11-kit and SASL eagerly. They now load
  on their first call, through the same lazy trampolines as libavif and
  libheif. That leaves the static binary's DT_NEEDED with libc, libm, libgcc_s
  and ld.so only.
  - `--version` went from 2.6 to 1.7 ms.
  - Lean tooling went from 5.0 to 4.5 ms.
  - curl's Negotiate auth still loads gssapi; this was checked with strace.
- The PGO profile was regenerated on the result.

The bare Rust binary is still faster; see "Where C is not better" below.

## `pam start` operations and memory

| Measure | C | Rust | Rust/C |
|---|---:|---:|---:|
| `start --workers 4` to first 200 (ms) | 23.1 | 33.2 | 1.44x |
| SIGHUP reload to new generation active (ms) | 54.4 | 197.5 | 3.63x |
| SIGTERM to exit (ms) | 31.4 | 164.1 | 5.23x |
| idle RSS, `pam server.php` (MB) | 25.7 | 46.6 | 1.81x |
| idle PSS, `pam server.php` (MB) | 23.6 | 44.5 | 1.89x |
| idle RSS, `start --workers 1` (MB) | 34.2 | 60.1 | 1.76x |
| idle PSS, `start --workers 1` (MB) | 26.6 | 47.9 | 1.80x |
| idle RSS, `start --workers 4` (MB) | 97.3 | 152.4 | 1.57x |
| idle PSS, `start --workers 4` (MB) | 28.1 | 59.2 | 2.10x |
| memory per idle keep-alive HTTP connection (KB, 2000 conns, 1 worker) | 17.9 | 19.9 | 1.11x |

PSS counts shared pages once. Copy-on-write workers forked from one master
share most of their memory, which is why the 4-worker RSS sum overstates the
real footprint.

## Binary and bundle size

| Artifact | C (static, PGO+LTO) | Rust 2.2.27 |
|---|---:|---:|
| `bin/pam` as built | 99.6 MB | 12.5 MB (already stripped) |
| `bin/pam` stripped | 81.9 MB | 12.5 MB |
| PHP engine and extensions outside the binary | none: libphp and the 38 extensions are inside `bin/pam` | `lib/libphp.so` 10.4 MB, `lib/php/extensions` 17.2 MB |
| Shared libraries shipped in `lib/` | 32.9 MB, loaded lazily on first use (libavif, libheif, gssapi, p11-kit, SASL and their dependencies) | 123.1 MB in total (includes libphp and the extensions) |
| PHP CLI and runtime sources (`share/pam/cli`, the runtime `*.php`) | 1.2 MB and 0.3 MB | inside the binary or the runtime |
| Server bundle (binary, `lib`, CLI; mobile runtimes excluded) | 134 MB, or 116 MB stripped | 136 MB |

Other builds, for reference:

- The static build without PGO (`build-static`) is 86.5 MB, or 79.9 MB
  stripped.
- The shared build (`build`) is 3.0 MB, or 1.2 MB stripped. It needs the
  bundle's `libphp.so`.
- Both bundles also carry mobile runtimes, which are not comparable:
  - Rust's `share/pam/runtime/android` is 219 MB, plus `share/pam/native` at
    92 MB.
  - The repo's `runtime/android` is 55 MB.

## Laravel: PHP-FPM vs Octane vs Rust `pam` vs C `pam` (round 1)

Round 4 measured these stacks again; see "Laravel stacks (round 4)".

The app:

- Laravel 13.45 skeleton, run with `APP_ENV=production` and `APP_DEBUG=false`.
- Caches built: config, route, event and view.
- Dependencies installed with `composer install --no-dev -o --classmap-authoritative`.
- Sessions, cache and queue use the `array` and `sync` drivers.
- Routes are in `routes/api.php`, handled by one controller:

| Route | What it returns |
|---|---|
| `/api/text` | `Hello, World!` as text/plain |
| `/api/json` | A constant array of 5 products, as JSON |
| `/api/db` | `Item::findOrFail(random_int(1, 1000))` through Eloquent, on a throwaway SQLite file in the scratch directory (1000 rows) |

The same app directory is mounted into every stack. All stacks run PHP 8.5.13
with OPcache on and the tracing JIT:

- **PHP-FPM + nginx**: official Docker images `php:8.5-fpm` (NTS) and
  `nginx:1-alpine` (1.31).
  - Setup: `pm = static` with `max_children` = workers, and a standard
    `fastcgi_pass` per request.
  - Both containers are pinned to the server CPUs and use host networking on
    127.0.0.1.
  - PHP-FPM could not be installed locally without sudo, and `php -S` is not
    an FPM stand-in, so FPM was run in Docker.
  - The variant with upstream keep-alive (`fastcgi_keep_conn` plus
    `keepalive 64`) is shown for reference. It has more throughput, but some
    connections wait almost a second: p99 of 0.3–1 s, and a few wrk timeouts
    counted as errors.
- **Octane + FrankenPHP**: laravel/octane 2.26 with FrankenPHP 1.14.0 (PHP
  8.5.13 ZTS, Caddy 2.11.9), in `dunglas/frankenphp:php8.5`.
  - `pcntl` was added through `install-php-extensions`, because Octane
    requires it.
  - Started with `--workers N`, so with Octane's default `--max-requests`
    (500): each FrankenPHP worker restarted every 500 requests (see the note
    in "Laravel stacks (round 4)").
- **Rust `pam`** and **C `pam`**: `pam start pam.php --workers N`, using the
  `pam.php` front controller from PAM's Laravel template
  (`Pam\Laravel\Application::boot(__DIR__)->listen(...)`).
  - This is how PAM serves Laravel natively. `pushinbr/pam-octane` is only an
    optional Octane bridge.

### Throughput (req/s; n = rounds kept for the two `pam` stacks)

| Workers | Route | PHP-FPM + nginx req/s | FPM + nginx (upstream keep-alive) req/s | Octane + FrankenPHP req/s | Rust pam req/s | C pam req/s | C/Rust | C/Octane | C/FPM |
|---:|---|---:|---:|---:|---:|---:|---:|---:|---:|
| 4 | text | 2,782 | 3,150 (15 err) | 7,178 | 10,544 (n=9) | 11,638 (n=8) | 1.10x | 1.62x | 4.18x |
| 4 | json | 2,808 | 3,162 (15 err) | 7,149 | 10,213 (n=9) | 11,345 (n=8) | 1.11x | 1.59x | 4.04x |
| 4 | db | 1,760 | 1,771 (8 err) | 4,712 | 6,260 (n=8) | 6,610 (n=8) | 1.06x | 1.40x | 3.76x |
| 8 | text | 3,944 | 4,158 (26 err) | 10,220 | 13,709 (n=8) | 15,743 (n=8) | 1.15x | 1.54x | 3.99x |
| 8 | json | 3,957 | 4,160 (28 err) | 10,221 | 13,686 (n=8) | 15,142 (n=9) | 1.11x | 1.48x | 3.83x |
| 8 | db | 2,352 | 2,355 (5 err) | 6,511 | 8,571 (n=8) | 9,067 (n=9) | 1.06x | 1.39x | 3.85x |

### Latency

| Workers | Route | PHP-FPM + nginx p50 / p99 ms | FPM + nginx (upstream keep-alive) p50 / p99 ms | Octane + FrankenPHP p50 / p99 ms | Rust pam p50 / p99 ms | C pam p50 / p99 ms |
|---:|---|---:|---:|---:|---:|---:|
| 4 | text | 22.95 / 27.02 | 1.23 / 981.24 | 8.84 / 10.22 | 5.86 / 13.83 | 5.44 / 7.83 |
| 4 | json | 22.00 / 26.43 | 1.24 / 660.91 | 8.94 / 10.42 | 6.31 / 14.60 | 5.63 / 7.80 |
| 4 | db | 35.42 / 42.33 | 2.10 / 265.64 | 13.29 / 15.71 | 10.20 / 23.48 | 9.78 / 12.59 |
| 8 | text | 16.03 / 18.37 | 1.83 / 708.06 | 6.05 / 11.14 | 4.32 / 11.90 | 4.09 / 6.30 |
| 8 | json | 15.96 / 17.93 | 1.85 / 540.75 | 6.07 / 11.30 | 4.50 / 10.71 | 4.13 / 6.98 |
| 8 | db | 26.56 / 30.64 | 3.26 / 1023.49 | 9.58 / 14.29 | 7.00 / 17.77 | 7.19 / 12.39 |

### Memory with the server idle after the run

Memory is measured differently for each kind of stack:

- `pam`: PSS of the process tree.
- Docker stacks: `docker stats` memory, which is the cgroup usage.

| Workers | PHP-FPM + nginx RSS MB | FPM + nginx (upstream keep-alive) RSS MB | Octane + FrankenPHP RSS MB | Rust pam RSS MB | C pam RSS MB |
|---:|---:|---:|---:|---:|---:|
| 4 | 59 | 57 | 196 | 127 | 92 |
| 8 | 69 | 69 | 209 | 168 | 113 |

## Where C is not better, and why (round 1)

Round 2 fixed items 1 and 5 and narrowed item 2; see "Where C is still not
better (round 2)" above.

1. **TLS with 1 worker** (HTTP/1.1 keep-alive 0.72x, HTTP/2 over TLS 0.71x,
   full handshakes 0.47x).
   - A Rust worker runs rustls on tokio I/O threads, so one Rust "worker"
     used 1.9–2.0 cores in the CPU table above. A C worker is one thread and
     used 1.0 core.
   - Per core, C is ahead on TLS traffic: 1.47x on keep-alive and 1.48x on
     HTTP/2.
   - Per core, C is behind on handshakes: about 0.6x. The static build uses
     OpenSSL 3.0.2. Its TLS 1.3 handshake path (X25519 and ECDSA P-256 sign,
     plus the per-handshake state and ticket work) is slower than aws-lc's,
     which rustls uses.
   - Experiments with the C server's OpenSSL settings did not close the gap
     and were not kept (`r` lines in the appendix, "TLS knobs"):

     | Setting | Handshakes/s | Change |
     |---|---:|---:|
     | Default | 4.5k | none |
     | 1 ticket instead of 2 | no change | none |
     | AES-128-GCM preferred | 4.7–4.9k | +4% |
     | No session tickets | 5.0–5.1k | +10% |

     Turning off tickets also turns off resumption, so it was not adopted.
   - The real fix is a faster TLS library in the static build: OpenSSL 3.2 or
     later, or aws-lc/BoringSSL. It is not done here.
   - With 4 or more workers both servers reach the same handshake rate
     (4.2k/s, limited by the wrk client), and C is faster for TLS traffic.
2. **Lean PHP tooling commands vs the bare Rust binary** (0.70–0.86x, about
   50 commands, 1.0–1.4 ms slower).
   - Rust implements these commands natively. In C they are PHP (`c/cli`) run
     by a lean embedded engine. Starting that engine costs:
     - about 9.6M instructions: 2M for PIE relative relocations in ld.so, 3M
       for module startup and 2M in malloc;
     - 1.3k page faults (16.8 MB RSS), against 0.74k (12.9 MB) for Rust.
   - Against the `pam` users actually run (the launcher on PATH), C is 1.01x
     to 1.25x faster on every one of them.
   - Closing the rest means one of:
     - porting those commands to C, as was done for `--version`, help,
       completion and catalog;
     - linking without PIE (`STATIC_PIE=0`), a security trade-off: releases
       2.2.29 to 2.2.34 did it, later ones no longer do (see
       [the release engine](#the-release-engine-pie-and-full-relro-2026-12-11)).
3. **Single-file size.** `bin/pam` is 82 MB stripped, against Rust's 12.5 MB,
   because it embeds PHP, its 38 extensions and their static dependencies.
   - The server bundle as a whole is smaller: 116 MB stripped against 136 MB.
4. **Laravel memory vs PHP-FPM.** This is not a C vs Rust result.
   - FPM uses the least memory (59–69 MB) but is about 4x slower.
   - C `pam` uses 92–113 MB, Rust `pam` 127–168 MB and Octane 196–209 MB.
5. **Latency on one Laravel row.** On `db` at 8 workers, C's median latency
   is slightly higher than Rust's: p50 7.19 ms against 7.00 ms.
   - On that same row C has 1.06x the throughput and a lower p99 (12.4 ms
     against 17.8 ms).
   - Every other row with higher throughput for C also has a lower or equal
     p50 and p99, except the TLS 1-worker rows in item 1.

Fixed in this round:

- **Streaming responses**: 0.68x before, now 1.14x to 1.19x.
  - The PHP side sends each streamed chunk base64-encoded inside the
    suspension JSON. The C side's JSON string scan and base64 decoder went
    byte by byte through it.
  - `9fa57072` decodes four symbols at a time and scans strings with
    `memchr`. A 64 KiB chunk now decodes 2.2x faster.
- **Tooling startup**: `b269994d`, described above.

## Appendix: raw data

### Round 3

<details><summary>Round 3 battery (`allbench.sh`, PGO build of `a7539fff` against Rust)</summary>

```
# gate busy=0.3 load=1.81 waited=1s
# start tls 2026-12-03T10:35:13Z load 1.81 2.50 4.59
# gate busy=1.0 load=1.81 waited=1s
tls r1 c w1 h1-keepalive 155475.77 405.00us 436.00us 0 cores 2.25 load 1.91 2.51 4.58
tls r1 c w1 h1-handshake 10444.22 1.28ms 2.82ms 0 cores 2.10 load 2.08 2.54 4.58
tls r1 c w1 h2-tls 144878 - - 0 cores 1.85 load 2.08 2.54 4.58
# gate busy=0.2 load=2.08 waited=1s
tls r1 rust w1 h1-keepalive 114032.48 545.00us 0.89ms 0 cores 1.92 load 1.99 2.51 4.56
tls r1 rust w1 h1-handshake 9266.02 4.00ms 6.28ms 0 cores 1.09 load 2.15 2.53 4.55
tls r1 rust w1 h2-tls 115137 - - 0 cores 1.97 load 2.22 2.54 4.54
# gate busy=0.1 load=2.22 waited=2s
tls r1 c0 w1 h1-keepalive 90669.24 696.00us 730.00us 0 cores 0.98 load 2.12 2.52 4.53
tls r1 c0 w1 h1-handshake 5580.19 5.33ms 6.22ms 0 cores 0.98 load 2.12 2.52 4.53
tls r1 c0 w1 h2-tls 83990 - - 0 cores 0.99 load 2.03 2.49 4.51
# gate busy=0.1 load=2.03 waited=1s
tls r1 c w4 h1-keepalive 346162.54 162.00us 285.00us 0 cores 3.84 load 2.27 2.53 4.51
tls r1 c w4 h1-handshake 11312.06 1.29ms 4.05ms 0 cores 2.58 load 2.57 2.59 4.52
tls r1 c w4 h2-tls 339565 - - 0 cores 3.87 load 2.57 2.59 4.52
# gate busy=1.4 load=2.57 waited=1s
tls r1 rust w4 h1-keepalive 235015.41 263.00us 370.00us 0 cores 7.23 load 3.00 2.68 4.54
tls r1 rust w4 h1-handshake 4381.26 5.00ms 10.57ms 0 cores 0.77 load 3.08 2.70 4.53
tls r1 rust w4 h2-tls 235096 - - 0 cores 7.50 load 3.48 2.79 4.55
# gate busy=0.1 load=3.48 waited=1s
tls r1 c0 w4 h1-keepalive 344163.28 183.00us 233.00us 0 cores 3.83 load 3.68 2.84 4.56
tls r1 c0 w4 h1-handshake 11060.84 1.29ms 4.66ms 0 cores 2.80 load 3.68 2.84 4.56
tls r1 c0 w4 h2-tls 331982 - - 0 cores 3.88 load 3.87 2.90 4.57
# gate busy=1.1 load=3.87 waited=1s
tls r2 rust w1 h1-keepalive 110067.19 578.00us 649.00us 0 cores 1.92 load 3.80 2.90 4.56
tls r2 rust w1 h1-handshake 8649.16 4.77ms 6.82ms 0 cores 1.09 load 3.73 2.90 4.55
tls r2 rust w1 h2-tls 119335 - - 0 cores 1.96 load 3.73 2.90 4.55
# gate busy=0.2 load=3.73 waited=1s
tls r2 c0 w1 h1-keepalive 85345.95 740.00us 816.00us 0 cores 0.98 load 3.59 2.89 4.54
tls r2 c0 w1 h1-handshake 5090.44 6.02ms 8.03ms 0 cores 0.98 load 3.47 2.87 4.52
tls r2 c0 w1 h2-tls 82011 - - 0 cores 0.99 load 3.35 2.86 4.51
# gate busy=0.2 load=3.35 waited=1s
tls r2 c w1 h1-keepalive 159888.93 386.00us 610.00us 0 cores 2.37 load 3.40 2.87 4.51
tls r2 c w1 h1-handshake 9952.36 1.24ms 2.46ms 0 cores 2.08 load 3.40 2.87 4.51
tls r2 c w1 h2-tls 144259 - - 0 cores 1.86 load 3.29 2.86 4.49
# gate busy=0.2 load=3.29 waited=2s
tls r2 rust w4 h1-keepalive 231241.92 265.00us 1.23ms 0 cores 7.11 load 3.99 3.01 4.53
tls r2 rust w4 h1-handshake 4424.29 4.89ms 10.28ms 0 cores 0.76 load 3.83 3.00 4.52
tls r2 rust w4 h2-tls 253046 - - 0 cores 7.69 load 3.83 3.00 4.52
# gate busy=0.6 load=3.83 waited=1s
tls r2 c0 w4 h1-keepalive 269618.98 210.00us 330.00us 0 cores 3.84 load 4.00 3.05 4.53
tls r2 c0 w4 h1-handshake 11288.61 1.27ms 5.05ms 0 cores 2.73 load 4.08 3.08 4.53
tls r2 c0 w4 h2-tls 336712 - - 0 cores 3.86 load 4.15 3.11 4.53
# gate busy=0.2 load=4.15 waited=1s
tls r2 c w4 h1-keepalive 262864.14 199.00us 360.00us 0 cores 3.80 load 4.30 3.16 4.54
tls r2 c w4 h1-handshake 11233.72 1.28ms 4.65ms 0 cores 2.61 load 4.30 3.16 4.54
tls r2 c w4 h2-tls 343810 - - 0 cores 3.87 load 4.76 3.27 4.57
# gate busy=0.8 load=4.76 waited=1s
tls r3 c0 w1 h1-keepalive 88899.93 713.00us 751.00us 0 cores 0.98 load 4.54 3.25 4.56
tls r3 c0 w1 h1-handshake 5368.14 5.55ms 7.17ms 0 cores 0.99 load 4.41 3.25 4.55
tls r3 c0 w1 h2-tls 86151 - - 0 cores 0.98 load 4.41 3.25 4.55
# gate busy=0.1 load=4.41 waited=1s
tls r3 c w1 h1-keepalive 155288.24 402.00us 613.00us 0 cores 2.29 load 4.30 3.24 4.54
tls r3 c w1 h1-handshake 9713.95 1.17ms 2.33ms 0 cores 2.08 load 4.28 3.25 4.54
tls r3 c w1 h2-tls 136552 - - 0 cores 1.83 load 4.28 3.25 4.54
# gate busy=0.1 load=3.93 waited=1s
tls r3 rust w1 h1-keepalive 112959.16 550.00us 672.00us 0 cores 1.92 load 3.78 3.18 4.50
tls r3 rust w1 h1-handshake 9305.40 4.13ms 6.29ms 0 cores 1.10 load 3.78 3.18 4.50
tls r3 rust w1 h2-tls 111062 - - 0 cores 1.97 load 3.72 3.18 4.49
# gate busy=0.1 load=3.72 waited=1s
tls r3 c0 w4 h1-keepalive 333714.72 180.00us 298.00us 0 cores 3.83 load 3.90 3.22 4.50
tls r3 c0 w4 h1-handshake 11267.53 1.28ms 5.47ms 0 cores 2.62 load 4.07 3.27 4.51
tls r3 c0 w4 h2-tls 332033 - - 0 cores 3.87 load 4.07 3.27 4.51
# gate busy=0.4 load=4.07 waited=1s
tls r3 c w4 h1-keepalive 332216.17 185.00us 315.00us 0 cores 3.83 load 4.22 3.32 4.52
tls r3 c w4 h1-handshake 11205.75 1.30ms 4.35ms 0 cores 2.52 load 4.20 3.33 4.51
tls r3 c w4 h2-tls 333665 - - 0 cores 3.87 load 4.35 3.37 4.52
# gate busy=0.2 load=4.35 waited=1s
tls r3 rust w4 h1-keepalive 233397.33 249.00us 407.00us 0 cores 7.35 load 4.80 3.48 4.55
tls r3 rust w4 h1-handshake 4405.21 5.11ms 10.41ms 0 cores 0.76 load 4.80 3.48 4.55
tls r3 rust w4 h2-tls 244255 - - 0 cores 7.70 load 5.22 3.59 4.58
# gate busy=0.2 load=5.22 waited=1s
tls r4 c w1 h1-keepalive 152462.49 412.00us 556.00us 0 cores 2.32 load 5.12 3.60 4.58
tls r4 c w1 h1-handshake 9533.13 1.28ms 2.26ms 0 cores 2.17 load 5.11 3.62 4.58
tls r4 c w1 h2-tls 147934 - - 0 cores 1.87 load 5.11 3.62 4.58
# gate busy=0.3 load=5.11 waited=1s
tls r4 rust w1 h1-keepalive 113879.40 554.00us 620.00us 0 cores 1.94 load 5.10 3.64 4.58
tls r4 rust w1 h1-handshake 8461.62 4.91ms 6.89ms 0 cores 1.08 load 4.93 3.63 4.57
tls r4 rust w1 h2-tls 118361 - - 0 cores 1.95 load 4.93 3.63 4.57
# gate busy=0.6 load=4.70 waited=1s
tls r4 c0 w1 h1-keepalive 83425.05 758.00us 795.00us 0 cores 0.98 load 4.40 3.56 4.54
tls r4 c0 w1 h1-handshake 5004.06 6.13ms 8.18ms 0 cores 0.98 load 4.40 3.56 4.54
tls r4 c0 w1 h2-tls 81583 - - 0 cores 0.99 load 4.21 3.54 4.53
# gate busy=0.1 load=4.21 waited=1s
tls r4 c w4 h1-keepalive 278584.83 140.00us 350.00us 0 cores 3.75 load 4.35 3.58 4.53
tls r4 c w4 h1-handshake 11261.85 1.30ms 3.91ms 0 cores 2.54 load 4.32 3.58 4.53
tls r4 c w4 h2-tls 344698 - - 0 cores 3.87 load 4.32 3.58 4.53
# gate busy=1.4 load=4.32 waited=1s
tls r4 rust w4 h1-keepalive 230964.58 270.00us 400.00us 0 cores 7.28 load 4.78 3.69 4.56
tls r4 rust w4 h1-handshake 4352.59 4.93ms 10.33ms 0 cores 0.80 load 4.64 3.68 4.55
tls r4 rust w4 h2-tls 234029 - - 0 cores 7.49 load 4.99 3.77 4.58
# gate busy=0.3 load=4.99 waited=1s
tls r4 c0 w4 h1-keepalive 285036.72 202.00us 350.00us 0 cores 3.82 load 5.23 3.84 4.59
tls r4 c0 w4 h1-handshake 10948.87 1.29ms 6.40ms 0 cores 2.67 load 5.23 3.84 4.59
tls r4 c0 w4 h2-tls 334946 - - 0 cores 3.87 load 5.21 3.86 4.60
# gate busy=1.2 load=5.21 waited=1s
tls r5 rust w1 h1-keepalive 113155.06 555.00us 642.00us 0 cores 1.93 load 5.03 3.84 4.59
tls r5 rust w1 h1-handshake 8367.16 4.94ms 7.02ms 0 cores 1.09 load 4.95 3.85 4.58
tls r5 rust w1 h2-tls 112469 - - 0 cores 1.95 load 4.95 3.85 4.58
# gate busy=0.3 load=4.95 waited=1s
tls r5 c0 w1 h1-keepalive 82238.34 767.00us 838.00us 0 cores 0.98 load 4.71 3.82 4.57
tls r5 c0 w1 h1-handshake 4820.72 6.35ms 8.63ms 0 cores 0.99 load 4.65 3.82 4.57
tls r5 c0 w1 h2-tls 81251 - - 0 cores 0.99 load 4.68 3.84 4.57
# gate busy=0.3 load=4.68 waited=1s
tls r5 c w1 h1-keepalive 138244.55 432.00us 831.00us 0 cores 2.16 load 4.71 3.86 4.57
tls r5 c w1 h1-handshake 9877.49 1.33ms 2.44ms 0 cores 2.11 load 4.71 3.86 4.57
tls r5 c w1 h2-tls 144612 - - 0 cores 1.86 load 4.57 3.84 4.56
# gate busy=1.6 load=4.57 waited=1s
tls r5 rust w4 h1-keepalive 238613.22 273.00us 426.00us 0 cores 7.34 load 5.09 3.96 4.60
tls r5 rust w4 h1-handshake 4291.70 4.96ms 10.56ms 0 cores 0.79 load 4.92 3.95 4.59
tls r5 rust w4 h2-tls 248453 - - 0 cores 7.69 load 4.92 3.95 4.59
# gate busy=0.2 load=4.92 waited=1s
tls r5 c0 w4 h1-keepalive 290262.23 194.00us 358.00us 0 cores 3.77 load 5.01 3.98 4.60
tls r5 c0 w4 h1-handshake 11005.86 1.31ms 5.02ms 0 cores 2.66 load 5.01 4.00 4.60
tls r5 c0 w4 h2-tls 331121 - - 0 cores 3.87 load 5.17 4.05 4.61
# gate busy=0.8 load=5.17 waited=1s
tls r5 c w4 h1-keepalive 289042.75 187.00us 340.00us 0 cores 3.81 load 5.23 4.08 4.62
tls r5 c w4 h1-handshake 11134.21 1.30ms 4.58ms 0 cores 2.58 load 5.23 4.08 4.62
tls r5 c w4 h2-tls 328009 - - 0 cores 3.85 load 5.45 4.15 4.64
# gate busy=1.1 load=5.45 waited=1s
# start laravel 2026-12-03T10:41:04Z load 5.45 4.15 4.64
# gate busy=0.9 load=5.45 waited=1s
laravel r1 c w8 db 11107.60 5.59ms 9.99ms 0 load 5.66 4.21 4.66
# gate busy=2.3 load=5.66 waited=1s
laravel r1 rust w8 db 10514.99 5.36ms 11.33ms 0 load 6.25 4.36 4.70
# gate busy=0.2 load=5.75 waited=1s
laravel r2 rust w8 db 10245.64 6.22ms 12.38ms 0 load 5.75 4.28 4.68
# gate busy=0.3 load=5.29 waited=1s
laravel r2 c w8 db 11240.43 6.13ms 8.51ms 0 load 5.58 4.29 4.67
# gate busy=1.2 load=5.58 waited=1s
laravel r3 c w8 db 11348.94 5.71ms 8.28ms 0 load 5.78 4.35 4.69
# gate busy=0.3 load=5.78 waited=1s
laravel r3 rust w8 db 10349.04 6.07ms 11.60ms 0 load 6.04 4.43 4.72
# gate busy=0.5 load=6.04 waited=1s
laravel r4 rust w8 db 10538.58 5.65ms 11.25ms 0 load 6.27 4.51 4.74
# gate busy=0.5 load=6.27 waited=1s
laravel r4 c w8 db 11323.34 4.73ms 8.72ms 0 load 6.41 4.57 4.76
# gate busy=0.3 load=6.41 waited=1s
laravel r5 c w8 db 11234.94 5.44ms 8.61ms 0 load 6.54 4.62 4.77
# gate busy=1.1 load=6.54 waited=1s
laravel r5 rust w8 db 10563.79 5.76ms 11.10ms 0 load 6.66 4.68 4.79
# gate busy=0.8 load=6.66 waited=1s
laravel r6 rust w8 db 10412.46 5.75ms 11.29ms 0 load 6.84 4.75 4.81
# gate busy=0.2 load=6.84 waited=1s
laravel r6 c w8 db 11300.60 5.50ms 8.63ms 0 load 6.94 4.81 4.83
# gate busy=1.4 load=6.94 waited=1s
laravel r7 c w8 db 11260.26 5.29ms 9.19ms 0 load 7.10 4.87 4.85
# gate busy=0.3 load=6.53 waited=1s
laravel r7 rust w8 db 10340.08 6.20ms 13.91ms 0 load 6.53 4.79 4.83
# gate busy=0.3 load=6.01 waited=1s
laravel r8 rust w8 db 10392.24 5.46ms 10.60ms 0 load 8.09 5.17 4.95
# gate busy=1.4 load=8.09 waited=1s
laravel r8 c w8 db 11314.44 5.86ms 7.24ms 0 load 8.16 5.23 4.97
# gate busy=0.3 load=8.16 waited=1s
laravel r9 c w8 db 11145.07 5.54ms 9.34ms 0 load 8.31 5.31 5.00
# gate busy=0.3 load=8.31 waited=1s
laravel r9 rust w8 db 10499.77 5.74ms 11.26ms 0 load 8.37 5.37 5.02
# gate busy=1.4 load=8.37 waited=2s
# start laravel4 2026-12-03T10:42:44Z load 8.37 5.37 5.02
# gate busy=1.6 load=8.37 waited=1s
laravel r1 c w4 text 12096.85 6.12ms 8.28ms 0 load 8.10 5.37 5.02
laravel r1 c w4 db 7698.77 9.02ms 14.47ms 0 load 7.85 5.36 5.02
# gate busy=0.3 load=7.85 waited=1s
laravel r1 rust w4 text 10963.82 5.51ms 10.40ms 0 load 7.70 5.37 5.02
laravel r1 rust w4 db 7315.12 8.12ms 16.30ms 0 load 7.48 5.36 5.02
# gate busy=0.2 load=7.48 waited=1s
laravel r2 rust w4 text 10869.57 5.79ms 11.40ms 0 load 7.20 5.34 5.02
laravel r2 rust w4 db 7276.20 9.08ms 18.23ms 0 load 7.03 5.34 5.02
# gate busy=0.3 load=7.03 waited=1s
laravel r2 c w4 text 12259.13 5.75ms 6.64ms 0 load 6.79 5.31 5.01
laravel r2 c w4 db 7870.66 9.35ms 10.30ms 0 load 6.64 5.31 5.01
# gate busy=0.7 load=6.64 waited=1s
laravel r3 c w4 text 12005.94 5.71ms 6.58ms 0 load 6.59 5.32 5.02
laravel r3 c w4 db 7798.32 8.92ms 9.91ms 0 load 6.38 5.30 5.01
# gate busy=0.2 load=6.38 waited=1s
laravel r3 rust w4 text 10831.56 5.42ms 10.55ms 0 load 6.19 5.28 5.00
laravel r3 rust w4 db 7421.42 8.25ms 15.69ms 0 load 6.19 5.28 5.00
# gate busy=1.0 load=5.70 waited=1s
laravel r4 rust w4 text 9235.41 5.91ms 16.15ms 0 load 5.56 5.17 4.97
laravel r4 rust w4 db 6185.47 9.28ms 24.26ms 0 load 5.56 5.17 4.97
# gate busy=0.2 load=5.11 waited=1s
laravel r4 c w4 text 11977.86 5.68ms 6.80ms 0 load 5.11 5.08 4.95
laravel r4 c w4 db 7710.77 7.24ms 11.12ms 0 load 5.11 5.08 4.95
# gate busy=0.7 load=4.70 waited=1s
laravel r5 c w4 text 11976.19 6.15ms 9.89ms 0 load 4.70 5.00 4.92
laravel r5 c w4 db 7739.60 8.89ms 9.82ms 0 load 4.88 5.03 4.93
# gate busy=1.7 load=4.88 waited=1s
laravel r5 rust w4 text 10923.58 5.40ms 10.22ms 0 load 4.73 5.00 4.92
laravel r5 rust w4 db 7515.06 8.60ms 16.75ms 0 load 4.67 4.98 4.91
# gate busy=0.3 load=4.67 waited=1s
# start sanity 2026-12-03T10:44:20Z load 4.67 4.98 4.91
# gate busy=0.1 load=4.30 waited=1s
http r1 c w1 text 98714.16 648.00us 672.00us 0 load 4.30 4.90 4.89
http r1 c w1 json 95405.67 670.00us 698.00us 0 load 4.03 4.83 4.87
h2c r1 c w1 text 96223 - - - load 3.79 4.77 4.85
# gate busy=0.9 load=3.79 waited=1s
http r1 c w4 text 424614.81 148.00us 277.00us 0 load 3.89 4.77 4.85
http r1 c w4 json 406558.46 159.00us 253.00us 0 load 4.06 4.79 4.85
h2c r1 c w4 text 414683 - - - load 4.29 4.83 4.86
# gate busy=0.3 load=4.29 waited=1s
http r1 c w8 text 547518.25 91.00us 229.00us 0 load 4.75 4.91 4.89
http r1 c w8 json 532168.20 101.00us 228.00us 0 load 5.25 5.02 4.93
# gate busy=0.6 load=5.25 waited=1s
ws r1 c w1 c1 78764 0.012 0.020 0 load 4.91 4.95 4.90
ws r1 c w1 c64 191646 0.333 0.356 0 load 4.91 4.95 4.90
# gate busy=0.2 load=4.52 waited=1s
http r1 rust w1 text 72694.05 0.85ms 1.38ms 0 load 4.23 4.80 4.86
http r1 rust w1 json 68045.91 0.91ms 1.49ms 0 load 4.23 4.80 4.86
h2c r1 rust w1 text 88622 - - - load 4.06 4.75 4.84
# gate busy=0.1 load=4.06 waited=1s
http r1 rust w4 text 266708.05 234.00us 398.00us 0 load 4.13 4.76 4.84
http r1 rust w4 json 252455.60 241.00us 358.00us 0 load 4.20 4.76 4.84
h2c r1 rust w4 text 339766 - - - load 4.18 4.75 4.84
# gate busy=0.2 load=4.18 waited=1s
http r1 rust w8 text 271285.54 229.00us 349.00us 0 load 4.65 4.84 4.87
http r1 rust w8 json 252418.19 245.00us 451.00us 0 load 5.08 4.92 4.89
# gate busy=1.0 load=5.08 waited=1s
ws r1 rust w1 c1 63194 0.017 0.022 0 load 4.67 4.84 4.87
ws r1 rust w1 c64 171656 0.369 0.440 0 load 4.38 4.78 4.85
# gate busy=1.2 load=4.38 waited=1s
http r2 rust w1 text 77424.77 799.00us 1.30ms 0 load 4.11 4.72 4.83
http r2 rust w1 json 72293.34 0.85ms 1.39ms 0 load 3.94 4.67 4.81
h2c r2 rust w1 text 94326 - - - load 3.94 4.67 4.81
# gate busy=0.2 load=3.62 waited=1s
http r2 rust w4 text 271522.07 232.00us 321.00us 0 load 3.62 4.59 4.78
http r2 rust w4 json 252844.60 245.00us 357.00us 0 load 3.81 4.62 4.79
h2c r2 rust w4 text 338660 - - - load 3.83 4.61 4.79
# gate busy=0.1 load=3.83 waited=1s
http r2 rust w8 text 272534.49 227.00us 361.00us 0 load 4.32 4.70 4.81
http r2 rust w8 json 253537.48 244.00us 406.00us 0 load 4.78 4.78 4.84
# gate busy=0.2 load=4.78 waited=1s
ws r2 rust w1 c1 64913 0.015 0.021 0 load 4.47 4.72 4.82
ws r2 rust w1 c64 168183 0.372 0.444 0 load 4.44 4.71 4.82
# gate busy=0.1 load=4.44 waited=1s
http r2 c w1 text 100374.90 635.00us 663.00us 0 load 4.16 4.65 4.80
http r2 c w1 json 101175.81 622.00us 697.00us 0 load 3.91 4.59 4.78
h2c r2 c w1 text 96967 - - - load 3.68 4.53 4.76
# gate busy=0.2 load=3.68 waited=1s
http r2 c w4 text 444150.68 138.00us 180.00us 0 load 3.86 4.55 4.76
http r2 c w4 json 409024.99 150.00us 215.00us 0 load 3.95 4.56 4.76
h2c r2 c w4 text 414059 - - - load 3.95 4.56 4.76
# gate busy=0.2 load=3.64 waited=1s
http r2 c w8 text 562840.29 91.00us 173.00us 0 load 3.64 4.48 4.74
http r2 c w8 json 419335.68 86.00us 207.00us 0 load 4.23 4.59 4.77
# gate busy=0.6 load=4.23 waited=1s
ws r2 c w1 c1 78316 0.013 0.019 0 load 3.97 4.53 4.75
ws r2 c w1 c64 204842 0.310 0.358 0 load 3.81 4.49 4.74
# gate busy=0.2 load=3.81 waited=1s
http r3 c w1 text 99945.20 639.00us 669.00us 0 load 3.58 4.43 4.72
http r3 c w1 json 95574.19 668.00us 695.00us 0 load 3.46 4.39 4.70
h2c r3 c w1 text 96947 - - - load 3.34 4.35 4.69
# gate busy=0.1 load=3.34 waited=1s
http r3 c w4 text 421993.54 164.00us 268.00us 0 load 3.47 4.36 4.69
http r3 c w4 json 418215.50 131.00us 271.00us 0 load 3.60 4.37 4.69
h2c r3 c w4 text 414519 - - - load 3.60 4.37 4.69
# gate busy=0.2 load=3.31 waited=1s
http r3 c w8 text 560472.63 101.00us 191.00us 0 load 3.84 4.39 4.69
http r3 c w8 json 518382.38 110.00us 312.00us 0 load 3.84 4.39 4.69
# gate busy=1.3 load=3.54 waited=1s
ws r3 c w1 c1 83651 0.011 0.019 0 load 3.54 4.32 4.67
ws r3 c w1 c64 199534 0.315 0.471 0 load 3.49 4.30 4.66
# gate busy=0.3 load=3.49 waited=1s
http r3 rust w1 text 70954.72 0.87ms 1.41ms 0 load 3.29 4.24 4.64
http r3 rust w1 json 68592.35 0.90ms 1.47ms 0 load 3.11 4.19 4.62
h2c r3 rust w1 text 87517 - - - load 3.02 4.15 4.60
# gate busy=0.3 load=3.02 waited=1s
http r3 rust w4 text 272459.74 227.00us 325.00us 0 load 3.26 4.18 4.61
http r3 rust w4 json 255354.19 241.00us 355.00us 0 load 3.40 4.20 4.61
h2c r3 rust w4 text 339684 - - - load 3.45 4.19 4.61
# gate busy=0.1 load=3.45 waited=1s
http r3 rust w8 text 272854.47 227.00us 343.00us 0 load 3.89 4.27 4.64
http r3 rust w8 json 251416.69 242.00us 424.00us 0 load 3.89 4.27 4.64
# gate busy=1.3 load=3.66 waited=1s
ws r3 rust w1 c1 65818 0.015 0.021 0 load 3.66 4.22 4.62
ws r3 rust w1 c64 176300 0.354 0.420 0 load 3.53 4.18 4.60
# gate busy=0.5 load=3.24 waited=1s
http r4 rust w1 text 77147.63 800.00us 1.29ms 0 load 3.24 4.11 4.58
http r4 rust w1 json 72530.02 0.85ms 1.37ms 0 load 3.14 4.08 4.56
h2c r4 rust w1 text 95134 - - - load 2.97 4.03 4.54
# gate busy=0.2 load=2.97 waited=1s
http r4 rust w4 text 269944.66 232.00us 330.00us 0 load 3.21 4.06 4.55
http r4 rust w4 json 250566.61 244.00us 453.00us 0 load 3.36 4.07 4.55
h2c r4 rust w4 text 337068 - - - load 3.41 4.07 4.55
# gate busy=0.2 load=3.41 waited=1s
http r4 rust w8 text 268505.29 230.00us 381.00us 0 load 3.94 4.17 4.58
http r4 rust w8 json 254053.03 244.00us 387.00us 0 load 4.42 4.27 4.61
# gate busy=0.5 load=4.42 waited=1s
ws r4 rust w1 c1 64086 0.016 0.022 0 load 4.23 4.23 4.59
ws r4 rust w1 c64 166805 0.375 0.441 0 load 4.21 4.23 4.59
# gate busy=0.2 load=4.21 waited=1s
http r4 c w1 text 99527.77 642.00us 669.00us 0 load 4.11 4.21 4.58
http r4 c w1 json 96051.91 665.00us 690.00us 0 load 4.11 4.21 4.58
h2c r4 c w1 text 97063 - - - load 3.94 4.17 4.57
# gate busy=0.2 load=3.94 waited=1s
http r4 c w4 text 434900.82 144.00us 254.00us 0 load 4.03 4.18 4.57
http r4 c w4 json 420236.00 137.00us 204.00us 0 load 4.11 4.20 4.57
h2c r4 c w4 text 415216 - - - load 4.26 4.23 4.58
# gate busy=1.3 load=4.26 waited=1s
http r4 c w8 text 563806.59 100.00us 158.00us 0 load 4.72 4.32 4.61
http r4 c w8 json 538689.01 98.00us 197.00us 0 load 5.38 4.47 4.66
# gate busy=0.2 load=5.38 waited=1s
ws r4 c w1 c1 77372 0.014 0.019 0 load 5.03 4.41 4.64
ws r4 c w1 c64 203260 0.314 0.334 0 load 4.79 4.37 4.62
# gate busy=0.1 load=4.79 waited=1s
http r5 c w1 text 105180.49 605.00us 661.00us 0 load 4.48 4.31 4.60
http r5 c w1 json 101985.87 626.00us 651.00us 0 load 4.20 4.26 4.58
h2c r5 c w1 text 103724 - - - load 4.20 4.26 4.58
# gate busy=0.6 load=3.95 waited=1s
http r5 c w4 text 432037.20 135.00us 276.00us 0 load 3.95 4.20 4.56
http r5 c w4 json 415885.34 148.00us 228.00us 0 load 4.03 4.22 4.57
h2c r5 c w4 text 414549 - - - load 4.27 4.26 4.58
# gate busy=0.1 load=4.27 waited=1s
http r5 c w8 text 565323.17 89.00us 188.00us 0 load 4.73 4.36 4.61
http r5 c w8 json 524684.28 108.00us 1.29ms 0 load 5.15 4.45 4.64
# gate busy=0.2 load=5.15 waited=1s
ws r5 c w1 c1 77418 0.014 0.019 0 load 4.90 4.41 4.62
ws r5 c w1 c64 205408 0.311 0.329 0 load 4.67 4.37 4.61
# gate busy=0.8 load=4.67 waited=1s
http r5 rust w1 text 71924.27 0.86ms 1.39ms 0 load 4.37 4.32 4.59
http r5 rust w1 json 72014.99 0.86ms 1.40ms 0 load 4.10 4.26 4.57
h2c r5 rust w1 text 86878 - - - load 4.10 4.26 4.57
# gate busy=0.1 load=3.77 waited=1s
http r5 rust w4 text 268877.27 236.00us 335.00us 0 load 3.95 4.22 4.55
http r5 rust w4 json 250613.65 250.00us 365.00us 0 load 3.95 4.22 4.55
h2c r5 rust w4 text 333342 - - - load 4.12 4.25 4.56
# gate busy=0.4 load=4.12 waited=1s
http r5 rust w8 text 268240.15 229.00us 444.00us 0 load 4.59 4.35 4.59
http r5 rust w8 json 255288.62 244.00us 387.00us 0 load 5.10 4.46 4.62
# gate busy=0.3 load=5.10 waited=1s
ws r5 rust w1 c1 66355 0.014 0.022 0 load 4.85 4.42 4.61
ws r5 rust w1 c64 177146 0.353 0.412 0 load 4.54 4.36 4.59
# gate busy=0.3 load=4.54 waited=1s
# start memory 2026-12-03T10:52:00Z load 4.54 4.36 4.59
# gate busy=1.3 load=4.54 waited=1s
mem r1 c w1-idle 24.8 22.6 load 4.26
mem r1 c w1-loaded 26.0 23.8 load 4.26
# gate busy=0.6 load=3.92 waited=1s
mem r1 c w4-idle 103.2 28.9 load 3.92
mem r1 c w4-loaded 106.8 32.4 load 4.01
# gate busy=0.6 load=4.01 waited=1s
mem r1 rust w1-idle 48.2 31.3 load 4.01
mem r1 rust w1-loaded 50.5 33.5 load 3.77
# gate busy=0.1 load=3.77 waited=1s
mem r1 rust w4-idle 157.6 47.0 load 3.77
mem r1 rust w4-loaded 162.2 49.8 load 3.78
# gate busy=0.1 load=3.78 waited=1s
mem r2 rust w1-idle 48.1 31.2 load 3.48
mem r2 rust w1-loaded 50.5 33.6 load 3.48
# gate busy=0.2 load=3.48 waited=1s
mem r2 rust w4-idle 157.1 46.9 load 3.28
mem r2 rust w4-loaded 162.0 49.6 load 3.28
# gate busy=0.8 load=3.02 waited=1s
mem r2 c w1-idle 24.8 22.6 load 3.02
mem r2 c w1-loaded 26.0 23.8 load 2.94
# gate busy=0.1 load=2.94 waited=1s
mem r2 c w4-idle 102.4 28.7 load 2.94
mem r2 c w4-loaded 106.6 32.0 load 3.18
# gate busy=0.1 load=3.18 waited=1s
mem r3 c w1-idle 24.8 22.6 load 3.01
mem r3 c w1-loaded 26.0 23.9 load 3.01
# gate busy=0.6 load=3.01 waited=1s
mem r3 c w4-idle 102.5 28.6 load 2.85
mem r3 c w4-loaded 106.8 31.7 load 2.85
# gate busy=0.7 load=2.78 waited=1s
mem r3 rust w1-idle 48.3 31.3 load 2.78
mem r3 rust w1-loaded 50.8 33.8 load 2.72
# gate busy=0.1 load=2.72 waited=1s
mem r3 rust w4-idle 158.0 47.2 load 2.72
mem r3 rust w4-loaded 162.5 49.8 load 2.82
# gate busy=0.1 load=2.82 waited=1s
# start scripts 2026-12-03T10:53:13Z load 2.82 3.84 4.39
# gate busy=0.2 load=2.82 waited=1s
script r1 hello.php c 9.38
script r1 hello.php rust 24.51
script r1 -r_echo1 c 9.38
script r1 -r_echo1 rust 26.78
script r1 cpu.php_20 c 163.07
script r1 cpu.php_20 rust 189.30
# load 2.67 3.79 4.37
# gate busy=2.3 load=2.67 waited=1s
script r2 hello.php c 10.08
script r2 hello.php rust 26.63
script r2 -r_echo1 c 9.85
script r2 -r_echo1 rust 27.18
script r2 cpu.php_20 c 164.80
script r2 cpu.php_20 rust 193.80
# load 2.72 3.77 4.35
# gate busy=1.8 load=2.72 waited=1s
script r3 hello.php c 9.99
script r3 hello.php rust 26.22
script r3 -r_echo1 c 10.56
script r3 -r_echo1 rust 25.95
script r3 cpu.php_20 c 163.08
script r3 cpu.php_20 rust 189.19
# load 2.67 3.74 4.34
# gate busy=1.2 load=2.67 waited=1s
script r4 hello.php c 10.22
script r4 hello.php rust 26.38
script r4 -r_echo1 c 9.19
script r4 -r_echo1 rust 25.29
script r4 cpu.php_20 c 157.42
script r4 cpu.php_20 rust 185.34
# load 2.61 3.71 4.33
# gate busy=1.2 load=2.61 waited=1s
script r5 hello.php c 9.01
script r5 hello.php rust 25.17
script r5 -r_echo1 c 8.98
script r5 -r_echo1 rust 26.99
script r5 cpu.php_20 c 160.08
script r5 cpu.php_20 rust 185.80
# load 2.56 3.68 4.32
# gate busy=1.2 load=2.56 waited=1s
# start tooling 2026-12-03T10:53:46Z load 2.56 3.68 4.32
# gate busy=1.1 load=2.44 waited=1s
tool r1 cli-a-catalog-compat c 1.450 load 2.44
tool r1 cli-a-catalog-compat rust 3.632 load 2.44
# gate busy=1.1 load=2.44 waited=1s
tool r1 cli-a-catalog-compat-json c 1.410 load 2.44
tool r1 cli-a-catalog-compat-json rust 3.462 load 2.44
# gate busy=1.2 load=2.44 waited=1s
tool r1 cli-a-catalog-compat-schema c 0.240 load 2.44
tool r1 cli-a-catalog-compat-schema rust 3.398 load 2.44
# gate busy=1.1 load=2.44 waited=1s
tool r1 cli-a-catalog-json c 0.243 load 2.44
tool r1 cli-a-catalog-json rust 3.423 load 2.44
# gate busy=1.7 load=2.48 waited=1s
tool r1 cli-a-catalog-schema c 0.245 load 2.48
tool r1 cli-a-catalog-schema rust 3.124 load 2.48
# gate busy=1.1 load=2.48 waited=1s
tool r1 cli-a-catalog-usage c 0.231 load 2.48
tool r1 cli-a-catalog-usage rust 3.370 load 2.48
# gate busy=0.5 load=2.48 waited=1s
tool r1 cli-a-catalog-validate c 0.718 load 2.48
tool r1 cli-a-catalog-validate rust 3.587 load 2.48
# gate busy=0.1 load=2.48 waited=1s
tool r1 cli-a-catalog-validate-invalid c 0.821 load 2.48
tool r1 cli-a-catalog-validate-invalid rust 3.242 load 2.48
# gate busy=0.2 load=2.48 waited=1s
tool r1 cli-a-catalog-validate-json c 0.708 load 2.48
tool r1 cli-a-catalog-validate-json rust 3.540 load 2.48
# gate busy=0.1 load=2.28 waited=1s
tool r1 cli-a-clean-dry-run c 0.429 load 2.28
tool r1 cli-a-clean-dry-run rust 3.746 load 2.28
# gate busy=0.2 load=2.28 waited=1s
tool r1 cli-a-commands c 0.315 load 2.28
tool r1 cli-a-commands rust 3.450 load 2.28
# gate busy=0.2 load=2.28 waited=1s
tool r1 cli-a-commands-json c 0.327 load 2.28
tool r1 cli-a-commands-json rust 3.309 load 2.28
# gate busy=0.2 load=2.28 waited=1s
tool r1 cli-a-commands-names c 0.372 load 2.28
tool r1 cli-a-commands-names rust 3.446 load 2.28
# gate busy=0.2 load=2.10 waited=1s
tool r1 cli-a-completion-bash c 0.267 load 2.10
tool r1 cli-a-completion-bash rust 3.254 load 2.10
# gate busy=0.1 load=2.10 waited=1s
tool r1 cli-a-completion-error c 0.238 load 2.10
tool r1 cli-a-completion-error rust 3.281 load 2.10
# gate busy=0.2 load=2.10 waited=1s
tool r1 cli-a-completion-zsh c 0.255 load 2.10
tool r1 cli-a-completion-zsh rust 2.937 load 2.10
# gate busy=0.1 load=2.10 waited=1s
tool r1 cli-a-doctor-invalid-manifest c 0.261 load 2.10
tool r1 cli-a-doctor-invalid-manifest rust 3.374 load 2.10
# gate busy=0.2 load=2.10 waited=1s
tool r1 cli-a-doctor-schema c 0.234 load 2.01
tool r1 cli-a-doctor-schema rust 3.151 load 2.01
# gate busy=0.6 load=2.01 waited=1s
tool r1 cli-a-doctor-schema-alone c 0.297 load 2.01
tool r1 cli-a-doctor-schema-alone rust 3.929 load 2.01
# gate busy=1.0 load=2.01 waited=1s
tool r1 cli-a-doctor-unknown-option c 0.272 load 2.01
tool r1 cli-a-doctor-unknown-option rust 2.862 load 2.01
# gate busy=0.2 load=2.01 waited=1s
tool r1 cli-a-doctor-validate c 0.306 load 2.01
tool r1 cli-a-doctor-validate rust 3.811 load 2.01
# gate busy=0.2 load=2.01 waited=1s
tool r1 cli-a-doctor-validate-invalid c 0.257 load 2.01
tool r1 cli-a-doctor-validate-invalid rust 3.097 load 2.01
# gate busy=0.1 load=1.85 waited=1s
tool r1 cli-a-extensions c 32.385 load 1.85
tool r1 cli-a-extensions rust 67.362 load 1.85
# gate busy=0.1 load=1.85 waited=1s
tool r1 cli-a-extensions-exclusive c 0.276 load 1.85
tool r1 cli-a-extensions-exclusive rust 3.375 load 1.85
# gate busy=0.2 load=1.85 waited=1s
tool r1 cli-a-extensions-json c 31.061 load 1.78
tool r1 cli-a-extensions-json rust 65.428 load 1.78
# gate busy=0.1 load=1.78 waited=1s
tool r1 cli-a-extensions-stale c 14.364 load 1.78
tool r1 cli-a-extensions-stale rust 29.808 load 1.78
# gate busy=0.2 load=1.78 waited=1s
tool r1 cli-a-extensions-toml c 33.209 load 1.72
tool r1 cli-a-extensions-toml rust 76.845 load 1.72
# gate busy=0.1 load=1.72 waited=1s
tool r1 cli-a-info c 0.383 load 1.72
tool r1 cli-a-info rust 3.466 load 1.72
# gate busy=0.2 load=1.72 waited=1s
tool r1 cli-a-info-json c 0.427 load 1.72
tool r1 cli-a-info-json rust 3.311 load 1.72
# gate busy=0.2 load=1.72 waited=1s
tool r1 cli-a-info-outside c 0.290 load 1.72
tool r1 cli-a-info-outside rust 2.978 load 1.72
# gate busy=0.1 load=1.58 waited=1s
tool r1 cli-a-json-errors-tooling c 0.348 load 1.58
tool r1 cli-a-json-errors-tooling rust 3.280 load 1.58
# gate busy=0.4 load=1.58 waited=1s
tool r1 cli-a-packages-json c 0.310 load 1.58
tool r1 cli-a-packages-json rust 3.077 load 1.58
# gate busy=0.1 load=1.58 waited=1s
tool r1 cli-a-support-missing-target c 0.270 load 1.58
tool r1 cli-a-support-missing-target rust 3.211 load 1.58
# gate busy=0.2 load=1.58 waited=1s
tool r1 cli-a-support-unknown-option c 0.286 load 1.58
tool r1 cli-a-support-unknown-option rust 3.547 load 1.58
# gate busy=0.1 load=1.45 waited=1s
tool r1 cli-a-unknown-in-project c 0.352 load 1.45
tool r1 cli-a-unknown-in-project rust 3.522 load 1.45
# gate busy=0.3 load=1.45 waited=1s
tool r1 cli-b-apply-args c 0.203 load 1.45
tool r1 cli-b-apply-args rust 3.433 load 1.45
# gate busy=0.2 load=1.45 waited=1s
tool r1 cli-b-benchmark-bad-option c 0.288 load 1.45
tool r1 cli-b-benchmark-bad-option rust 3.360 load 1.45
# gate busy=0.2 load=1.45 waited=1s
tool r1 cli-b-benchmark-help c 0.224 load 1.45
tool r1 cli-b-benchmark-help rust 3.259 load 1.45
# gate busy=0.1 load=1.45 waited=1s
tool r1 cli-b-benchmark-missing-url c 0.253 load 1.45
tool r1 cli-b-benchmark-missing-url rust 3.470 load 1.45
# gate busy=0.1 load=1.34 waited=1s
tool r1 cli-b-benchmark-zero c 0.262 load 1.34
tool r1 cli-b-benchmark-zero rust 2.914 load 1.34
# gate busy=0.1 load=1.34 waited=1s
tool r1 cli-b-dev-directory c 0.300 load 1.34
tool r1 cli-b-dev-directory rust 3.311 load 1.34
# gate busy=0.1 load=1.34 waited=1s
tool r1 cli-b-dev-help c 0.269 load 1.34
tool r1 cli-b-dev-help rust 2.906 load 1.34
# gate busy=0.2 load=1.34 waited=1s
tool r1 cli-b-logs-help c 0.237 load 1.34
tool r1 cli-b-logs-help rust 3.401 load 1.34
# gate busy=0.1 load=1.23 waited=1s
tool r1 cli-b-logs-unknown c 0.290 load 1.23
tool r1 cli-b-logs-unknown rust 3.457 load 1.23
# gate busy=0.2 load=1.23 waited=1s
tool r1 cli-b-plan c 0.279 load 1.23
tool r1 cli-b-plan rust 3.215 load 1.23
# gate busy=0.1 load=1.23 waited=1s
tool r1 cli-b-plan-invalid c 0.315 load 1.23
tool r1 cli-b-plan-invalid rust 3.346 load 1.23
# gate busy=0.2 load=1.23 waited=1s
tool r1 cli-b-timeline-desktop-output c 0.252 load 1.23
tool r1 cli-b-timeline-desktop-output rust 3.308 load 1.23
# gate busy=0.1 load=1.23 waited=1s
tool r1 cli-b-timeline-invalid-contract c 0.299 load 1.21
tool r1 cli-b-timeline-invalid-contract rust 3.468 load 1.21
# gate busy=0.1 load=1.21 waited=1s
tool r1 cli-b-timeline-missing c 0.263 load 1.21
tool r1 cli-b-timeline-missing rust 3.224 load 1.21
# gate busy=0.2 load=1.21 waited=1s
tool r1 cli-b-timeline-server c 0.295 load 1.21
tool r1 cli-b-timeline-server rust 3.511 load 1.21
# gate busy=0.1 load=1.21 waited=1s
tool r1 cli-b-timeline-unknown-option c 0.247 load 1.21
tool r1 cli-b-timeline-unknown-option rust 3.319 load 1.21
# gate busy=0.2 load=1.21 waited=1s
tool r1 cli-b-top-help c 0.259 load 1.21
tool r1 cli-b-top-help rust 3.324 load 1.21
# gate busy=0.1 load=1.11 waited=1s
tool r1 cli-b-top-lag-warn-zero c 0.244 load 1.11
tool r1 cli-b-top-lag-warn-zero rust 3.496 load 1.11
# gate busy=0.3 load=1.11 waited=1s
tool r1 cli-b-top-missing-value c 0.274 load 1.11
tool r1 cli-b-top-missing-value rust 3.153 load 1.11
# gate busy=0.4 load=1.11 waited=1s
tool r1 cli-b-top-scheme c 0.277 load 1.11
tool r1 cli-b-top-scheme rust 3.299 load 1.11
# gate busy=0.2 load=1.11 waited=1s
tool r1 cli-b-top-two-urls c 0.249 load 1.11
tool r1 cli-b-top-two-urls rust 3.504 load 1.11
# gate busy=0.2 load=1.11 waited=1s
tool r1 cli-b-top-unknown-option c 0.308 load 1.11
tool r1 cli-b-top-unknown-option rust 3.336 load 1.11
# gate busy=0.1 load=1.11 waited=1s
tool r1 cli-b-top-zero-iterations c 0.265 load 1.11
tool r1 cli-b-top-zero-iterations rust 3.346 load 1.11
# gate busy=0.2 load=1.11 waited=1s
tool r1 cli-c-help-distribution-desktop-report c 0.185 load 1.11
tool r1 cli-c-help-distribution-desktop-report rust 3.197 load 1.11
# gate busy=0.1 load=1.11 waited=1s
tool r1 cli-c-help-distribution-sign c 0.214 load 1.11
tool r1 cli-c-help-distribution-sign rust 2.930 load 1.11
# gate busy=0.3 load=1.11 waited=1s
tool r1 cli-c-help-distribution-verify c 0.239 load 1.11
tool r1 cli-c-help-distribution-verify rust 3.526 load 1.11
# gate busy=0.2 load=1.02 waited=1s
tool r1 cli-c-help-self-update c 0.208 load 1.02
tool r1 cli-c-help-self-update rust 3.382 load 1.02
# gate busy=0.2 load=1.02 waited=1s
tool r1 cli-help c 0.233 load 1.02
tool r1 cli-help rust 3.093 load 1.02
# gate busy=0.1 load=1.02 waited=1s
tool r1 cli-help-command c 0.236 load 1.02
tool r1 cli-help-command rust 3.299 load 1.02
# gate busy=0.2 load=1.02 waited=1s
tool r1 cli-help-start c 0.231 load 1.02
tool r1 cli-help-start rust 3.329 load 1.02
# gate busy=0.1 load=0.93 waited=1s
tool r1 cli-unknown-command c 1.143 load 0.93
tool r1 cli-unknown-command rust 3.547 load 0.93
# gate busy=0.2 load=0.93 waited=2s
tool r1 cli-version c 0.232 load 0.93
tool r1 cli-version rust 3.281 load 0.93
# gate busy=0.2 load=0.93 waited=1s
tool r1 cli-version-short c 0.210 load 0.93
tool r1 cli-version-short rust 3.344 load 0.93
# gate busy=0.2 load=0.93 waited=1s
tool r1 cli-a-connections c 11.676 load 0.93
tool r1 cli-a-connections rust 29.457 load 0.93
# gate busy=0.2 load=0.86 waited=1s
tool r1 cli-a-fibers c 9.226 load 0.86
tool r1 cli-a-fibers rust 27.501 load 0.86
# gate busy=0.2 load=0.86 waited=1s
tool r1 cli-a-routes c 9.464 load 0.86
tool r1 cli-a-routes rust 27.577 load 0.86
# gate busy=2.2 load=0.86 waited=1s
tool r2 cli-a-catalog-compat rust 4.207 load 0.86
tool r2 cli-a-catalog-compat c 1.380 load 0.86
# gate busy=1.5 load=0.87 waited=1s
tool r2 cli-a-catalog-compat-json rust 3.993 load 0.87
tool r2 cli-a-catalog-compat-json c 1.312 load 0.87
# gate busy=0.5 load=0.87 waited=1s
tool r2 cli-a-catalog-compat-schema rust 2.874 load 0.87
tool r2 cli-a-catalog-compat-schema c 0.240 load 0.87
# gate busy=0.1 load=0.87 waited=1s
tool r2 cli-a-catalog-json rust 3.453 load 0.87
tool r2 cli-a-catalog-json c 0.307 load 0.87
# gate busy=0.2 load=0.87 waited=1s
tool r2 cli-a-catalog-schema rust 3.403 load 0.87
tool r2 cli-a-catalog-schema c 0.266 load 0.87
# gate busy=0.2 load=0.87 waited=1s
tool r2 cli-a-catalog-usage rust 3.701 load 0.87
tool r2 cli-a-catalog-usage c 0.241 load 0.87
# gate busy=0.4 load=0.80 waited=1s
tool r2 cli-a-catalog-validate rust 3.728 load 0.80
tool r2 cli-a-catalog-validate c 0.726 load 0.80
# gate busy=1.2 load=0.80 waited=1s
tool r2 cli-a-catalog-validate-invalid rust 3.839 load 0.80
tool r2 cli-a-catalog-validate-invalid c 0.860 load 0.80
# gate busy=1.3 load=0.80 waited=1s
tool r2 cli-a-catalog-validate-json rust 3.416 load 0.80
tool r2 cli-a-catalog-validate-json c 0.794 load 0.80
# gate busy=0.2 load=0.80 waited=1s
tool r2 cli-a-clean-dry-run rust 3.678 load 0.80
tool r2 cli-a-clean-dry-run c 0.524 load 0.80
# gate busy=0.1 load=0.74 waited=2s
tool r2 cli-a-commands rust 3.472 load 0.74
tool r2 cli-a-commands c 0.354 load 0.74
# gate busy=0.2 load=0.74 waited=1s
tool r2 cli-a-commands-json rust 3.650 load 0.74
tool r2 cli-a-commands-json c 0.332 load 0.74
# gate busy=0.1 load=0.74 waited=1s
tool r2 cli-a-commands-names rust 3.479 load 0.74
tool r2 cli-a-commands-names c 0.332 load 0.74
# gate busy=1.0 load=0.74 waited=1s
tool r2 cli-a-completion-bash rust 3.736 load 0.74
tool r2 cli-a-completion-bash c 0.265 load 0.74
# gate busy=0.6 load=0.74 waited=1s
tool r2 cli-a-completion-error rust 3.646 load 1.00
tool r2 cli-a-completion-error c 0.212 load 1.00
# gate busy=0.1 load=1.00 waited=1s
tool r2 cli-a-completion-zsh rust 3.582 load 1.00
tool r2 cli-a-completion-zsh c 0.274 load 1.00
# gate busy=0.2 load=1.00 waited=1s
tool r2 cli-a-doctor-invalid-manifest rust 3.128 load 1.00
tool r2 cli-a-doctor-invalid-manifest c 0.290 load 1.00
# gate busy=0.2 load=1.00 waited=1s
tool r2 cli-a-doctor-schema rust 3.418 load 1.00
tool r2 cli-a-doctor-schema c 0.248 load 1.00
# gate busy=0.2 load=1.00 waited=1s
tool r2 cli-a-doctor-schema-alone rust 3.241 load 1.00
tool r2 cli-a-doctor-schema-alone c 0.312 load 1.00
# gate busy=0.4 load=0.92 waited=1s
tool r2 cli-a-doctor-unknown-option rust 3.357 load 0.92
tool r2 cli-a-doctor-unknown-option c 0.228 load 0.92
# gate busy=0.3 load=0.92 waited=1s
tool r2 cli-a-doctor-validate rust 3.706 load 0.92
tool r2 cli-a-doctor-validate c 0.312 load 0.92
# gate busy=0.1 load=0.92 waited=1s
tool r2 cli-a-doctor-validate-invalid rust 2.939 load 0.92
tool r2 cli-a-doctor-validate-invalid c 0.301 load 0.92
# gate busy=0.2 load=0.92 waited=1s
tool r2 cli-a-extensions rust 75.520 load 0.93
tool r2 cli-a-extensions c 39.963 load 0.93
# gate busy=0.1 load=0.93 waited=1s
tool r2 cli-a-extensions-exclusive rust 3.676 load 0.93
tool r2 cli-a-extensions-exclusive c 0.309 load 0.93
# gate busy=0.1 load=0.93 waited=1s
tool r2 cli-a-extensions-json rust 69.408 load 0.93
tool r2 cli-a-extensions-json c 34.059 load 0.93
# gate busy=0.1 load=0.93 waited=1s
tool r2 cli-a-extensions-stale rust 29.933 load 0.93
tool r2 cli-a-extensions-stale c 13.032 load 0.93
# gate busy=0.1 load=0.93 waited=1s
tool r2 cli-a-extensions-toml rust 66.552 load 0.93
tool r2 cli-a-extensions-toml c 31.675 load 0.93
# gate busy=0.3 load=0.94 waited=1s
tool r2 cli-a-info rust 3.441 load 0.94
tool r2 cli-a-info c 0.423 load 0.94
# gate busy=0.1 load=0.94 waited=1s
tool r2 cli-a-info-json rust 3.741 load 0.94
tool r2 cli-a-info-json c 0.462 load 0.94
# gate busy=0.2 load=0.94 waited=1s
tool r2 cli-a-info-outside rust 3.479 load 0.94
tool r2 cli-a-info-outside c 0.283 load 0.94
# gate busy=0.8 load=0.94 waited=1s
tool r2 cli-a-json-errors-tooling rust 3.149 load 0.94
tool r2 cli-a-json-errors-tooling c 0.323 load 0.94
# gate busy=0.2 load=0.86 waited=1s
tool r2 cli-a-packages-json rust 3.539 load 0.86
tool r2 cli-a-packages-json c 0.321 load 0.86
# gate busy=0.2 load=0.86 waited=1s
tool r2 cli-a-support-missing-target rust 3.154 load 0.86
tool r2 cli-a-support-missing-target c 0.262 load 0.86
# gate busy=0.1 load=0.86 waited=1s
tool r2 cli-a-support-unknown-option rust 3.044 load 0.86
tool r2 cli-a-support-unknown-option c 0.276 load 0.86
# gate busy=0.3 load=0.86 waited=1s
tool r2 cli-a-unknown-in-project rust 3.388 load 0.86
tool r2 cli-a-unknown-in-project c 0.296 load 0.86
# gate busy=0.2 load=0.79 waited=1s
tool r2 cli-b-apply-args rust 3.460 load 0.79
tool r2 cli-b-apply-args c 0.288 load 0.79
# gate busy=0.2 load=0.79 waited=1s
tool r2 cli-b-benchmark-bad-option rust 3.416 load 0.79
tool r2 cli-b-benchmark-bad-option c 0.290 load 0.79
# gate busy=0.2 load=0.79 waited=1s
tool r2 cli-b-benchmark-help rust 3.400 load 0.79
tool r2 cli-b-benchmark-help c 0.282 load 0.79
# gate busy=0.2 load=0.79 waited=1s
tool r2 cli-b-benchmark-missing-url rust 3.128 load 0.79
tool r2 cli-b-benchmark-missing-url c 0.248 load 0.79
# gate busy=0.3 load=0.79 waited=1s
tool r2 cli-b-benchmark-zero rust 3.290 load 0.79
tool r2 cli-b-benchmark-zero c 0.266 load 0.79
# gate busy=0.2 load=0.73 waited=1s
tool r2 cli-b-dev-directory rust 3.436 load 0.73
tool r2 cli-b-dev-directory c 0.281 load 0.73
# gate busy=0.2 load=0.73 waited=1s
tool r2 cli-b-dev-help rust 3.355 load 0.73
tool r2 cli-b-dev-help c 0.239 load 0.73
# gate busy=0.1 load=0.73 waited=1s
tool r2 cli-b-logs-help rust 3.390 load 0.73
tool r2 cli-b-logs-help c 0.280 load 0.73
# gate busy=0.3 load=0.73 waited=1s
tool r2 cli-b-logs-unknown rust 3.289 load 0.73
tool r2 cli-b-logs-unknown c 0.324 load 0.73
# gate busy=0.1 load=0.67 waited=1s
tool r2 cli-b-plan rust 3.495 load 0.67
tool r2 cli-b-plan c 0.319 load 0.67
# gate busy=0.2 load=0.67 waited=1s
tool r2 cli-b-plan-invalid rust 3.376 load 0.67
tool r2 cli-b-plan-invalid c 0.300 load 0.67
# gate busy=0.1 load=0.67 waited=1s
tool r2 cli-b-timeline-desktop-output rust 3.354 load 0.67
tool r2 cli-b-timeline-desktop-output c 0.286 load 0.67
# gate busy=0.1 load=0.67 waited=1s
tool r2 cli-b-timeline-invalid-contract rust 3.317 load 0.67
tool r2 cli-b-timeline-invalid-contract c 0.276 load 0.67
# gate busy=0.1 load=0.67 waited=1s
tool r2 cli-b-timeline-missing rust 3.353 load 0.67
tool r2 cli-b-timeline-missing c 0.274 load 0.67
# gate busy=0.2 load=0.62 waited=1s
tool r2 cli-b-timeline-server rust 3.277 load 0.62
tool r2 cli-b-timeline-server c 0.260 load 0.62
# gate busy=0.1 load=0.62 waited=1s
tool r2 cli-b-timeline-unknown-option rust 3.300 load 0.62
tool r2 cli-b-timeline-unknown-option c 0.284 load 0.62
# gate busy=0.1 load=0.62 waited=1s
tool r2 cli-b-top-help rust 3.499 load 0.62
tool r2 cli-b-top-help c 0.245 load 0.62
# gate busy=0.2 load=0.62 waited=1s
tool r2 cli-b-top-lag-warn-zero rust 3.354 load 0.62
tool r2 cli-b-top-lag-warn-zero c 0.266 load 0.62
# gate busy=0.1 load=0.57 waited=1s
tool r2 cli-b-top-missing-value rust 3.379 load 0.57
tool r2 cli-b-top-missing-value c 0.224 load 0.57
# gate busy=0.1 load=0.57 waited=1s
tool r2 cli-b-top-scheme rust 3.401 load 0.57
tool r2 cli-b-top-scheme c 0.271 load 0.57
# gate busy=0.1 load=0.57 waited=1s
tool r2 cli-b-top-two-urls rust 3.310 load 0.57
tool r2 cli-b-top-two-urls c 0.270 load 0.57
# gate busy=0.2 load=0.57 waited=1s
tool r2 cli-b-top-unknown-option rust 3.124 load 0.57
tool r2 cli-b-top-unknown-option c 0.284 load 0.57
# gate busy=0.8 load=0.57 waited=1s
tool r2 cli-b-top-zero-iterations rust 3.420 load 0.57
tool r2 cli-b-top-zero-iterations c 0.259 load 0.57
# gate busy=0.2 load=0.60 waited=1s
tool r2 cli-c-help-distribution-desktop-report rust 3.332 load 0.60
tool r2 cli-c-help-distribution-desktop-report c 0.215 load 0.60
# gate busy=0.2 load=0.60 waited=1s
tool r2 cli-c-help-distribution-sign rust 3.322 load 0.60
tool r2 cli-c-help-distribution-sign c 0.228 load 0.60
# gate busy=0.1 load=0.60 waited=1s
tool r2 cli-c-help-distribution-verify rust 3.253 load 0.60
tool r2 cli-c-help-distribution-verify c 0.220 load 0.60
# gate busy=0.2 load=0.60 waited=1s
tool r2 cli-c-help-self-update rust 3.171 load 0.60
tool r2 cli-c-help-self-update c 0.228 load 0.60
# gate busy=0.1 load=0.55 waited=1s
tool r2 cli-help rust 3.271 load 0.55
tool r2 cli-help c 0.232 load 0.55
# gate busy=0.2 load=0.55 waited=1s
tool r2 cli-help-command rust 3.255 load 0.55
tool r2 cli-help-command c 0.246 load 0.55
# gate busy=0.1 load=0.55 waited=1s
tool r2 cli-help-start rust 3.209 load 0.55
tool r2 cli-help-start c 0.225 load 0.55
# gate busy=0.2 load=0.55 waited=1s
tool r2 cli-unknown-command rust 3.377 load 0.55
tool r2 cli-unknown-command c 1.117 load 0.55
# gate busy=0.2 load=0.51 waited=1s
tool r2 cli-version rust 3.188 load 0.51
tool r2 cli-version c 0.248 load 0.51
# gate busy=0.2 load=0.51 waited=1s
tool r2 cli-version-short rust 3.182 load 0.51
tool r2 cli-version-short c 0.207 load 0.51
# gate busy=0.1 load=0.51 waited=1s
tool r2 cli-a-connections rust 25.533 load 0.51
tool r2 cli-a-connections c 9.604 load 0.51
# gate busy=0.1 load=0.51 waited=1s
tool r2 cli-a-fibers rust 26.986 load 0.51
tool r2 cli-a-fibers c 10.895 load 0.51
# gate busy=0.1 load=0.47 waited=1s
tool r2 cli-a-routes rust 26.287 load 0.47
tool r2 cli-a-routes c 9.276 load 0.47
# gate busy=0.2 load=0.47 waited=1s
tool r3 cli-a-catalog-compat c 1.206 load 0.47
tool r3 cli-a-catalog-compat rust 4.111 load 0.47
# gate busy=1.2 load=0.47 waited=1s
tool r3 cli-a-catalog-compat-json c 1.233 load 0.47
tool r3 cli-a-catalog-compat-json rust 3.548 load 0.47
# gate busy=0.7 load=0.47 waited=1s
tool r3 cli-a-catalog-compat-schema c 0.222 load 0.47
tool r3 cli-a-catalog-compat-schema rust 3.039 load 0.47
# gate busy=0.2 load=0.43 waited=1s
tool r3 cli-a-catalog-json c 0.274 load 0.43
tool r3 cli-a-catalog-json rust 3.350 load 0.43
# gate busy=0.1 load=0.43 waited=1s
tool r3 cli-a-catalog-schema c 0.253 load 0.43
tool r3 cli-a-catalog-schema rust 3.295 load 0.43
# gate busy=0.2 load=0.43 waited=1s
tool r3 cli-a-catalog-usage c 0.221 load 0.43
tool r3 cli-a-catalog-usage rust 3.200 load 0.43
# gate busy=0.3 load=0.43 waited=1s
tool r3 cli-a-catalog-validate c 0.692 load 0.43
tool r3 cli-a-catalog-validate rust 3.085 load 0.43
# gate busy=0.2 load=0.40 waited=1s
tool r3 cli-a-catalog-validate-invalid c 0.705 load 0.40
tool r3 cli-a-catalog-validate-invalid rust 3.440 load 0.40
# gate busy=0.1 load=0.40 waited=1s
tool r3 cli-a-catalog-validate-json c 0.765 load 0.40
tool r3 cli-a-catalog-validate-json rust 3.326 load 0.40
# gate busy=0.1 load=0.40 waited=1s
tool r3 cli-a-clean-dry-run c 0.391 load 0.40
tool r3 cli-a-clean-dry-run rust 3.524 load 0.40
# gate busy=0.2 load=0.40 waited=1s
tool r3 cli-a-commands c 0.345 load 0.40
tool r3 cli-a-commands rust 3.424 load 0.40
# gate busy=0.8 load=0.36 waited=1s
tool r3 cli-a-commands-json c 0.402 load 0.36
tool r3 cli-a-commands-json rust 3.834 load 0.36
# gate busy=0.2 load=0.36 waited=1s
tool r3 cli-a-commands-names c 0.327 load 0.36
tool r3 cli-a-commands-names rust 3.410 load 0.36
# gate busy=0.2 load=0.36 waited=1s
tool r3 cli-a-completion-bash c 0.287 load 0.36
tool r3 cli-a-completion-bash rust 2.786 load 0.36
# gate busy=0.3 load=0.36 waited=1s
tool r3 cli-a-completion-error c 0.255 load 0.36
tool r3 cli-a-completion-error rust 3.274 load 0.36
# gate busy=0.3 load=0.36 waited=1s
tool r3 cli-a-completion-zsh c 0.193 load 0.36
tool r3 cli-a-completion-zsh rust 3.292 load 0.36
# gate busy=0.3 load=0.33 waited=1s
tool r3 cli-a-doctor-invalid-manifest c 0.302 load 0.33
tool r3 cli-a-doctor-invalid-manifest rust 3.490 load 0.33
# gate busy=0.3 load=0.33 waited=1s
tool r3 cli-a-doctor-schema c 0.244 load 0.33
tool r3 cli-a-doctor-schema rust 3.586 load 0.33
# gate busy=0.2 load=0.33 waited=1s
tool r3 cli-a-doctor-schema-alone c 0.300 load 0.33
tool r3 cli-a-doctor-schema-alone rust 3.016 load 0.33
# gate busy=0.6 load=0.33 waited=1s
tool r3 cli-a-doctor-unknown-option c 0.322 load 0.33
tool r3 cli-a-doctor-unknown-option rust 3.451 load 0.33
# gate busy=0.2 load=0.31 waited=1s
tool r3 cli-a-doctor-validate c 0.305 load 0.31
tool r3 cli-a-doctor-validate rust 3.530 load 0.31
# gate busy=0.2 load=0.31 waited=1s
tool r3 cli-a-doctor-validate-invalid c 0.297 load 0.31
tool r3 cli-a-doctor-validate-invalid rust 3.408 load 0.31
# gate busy=0.1 load=0.31 waited=1s
tool r3 cli-a-extensions c 32.366 load 0.31
tool r3 cli-a-extensions rust 71.003 load 0.31
# gate busy=1.3 load=0.36 waited=1s
tool r3 cli-a-extensions-exclusive c 0.274 load 0.36
tool r3 cli-a-extensions-exclusive rust 3.535 load 0.36
# gate busy=0.8 load=0.36 waited=1s
tool r3 cli-a-extensions-json c 32.638 load 0.36
tool r3 cli-a-extensions-json rust 68.235 load 0.36
# gate busy=0.4 load=0.36 waited=1s
tool r3 cli-a-extensions-stale c 13.202 load 0.41
tool r3 cli-a-extensions-stale rust 32.798 load 0.41
# gate busy=0.2 load=0.41 waited=1s
tool r3 cli-a-extensions-toml c 36.416 load 0.41
tool r3 cli-a-extensions-toml rust 71.068 load 0.41
# gate busy=0.8 load=0.41 waited=1s
tool r3 cli-a-info c 0.413 load 0.41
tool r3 cli-a-info rust 3.623 load 0.41
# gate busy=0.2 load=0.38 waited=1s
tool r3 cli-a-info-json c 0.439 load 0.38
tool r3 cli-a-info-json rust 3.535 load 0.38
# gate busy=0.3 load=0.38 waited=1s
tool r3 cli-a-info-outside c 0.288 load 0.38
tool r3 cli-a-info-outside rust 3.184 load 0.38
# gate busy=0.2 load=0.38 waited=1s
tool r3 cli-a-json-errors-tooling c 0.273 load 0.38
tool r3 cli-a-json-errors-tooling rust 3.338 load 0.38
# gate busy=0.1 load=0.38 waited=1s
tool r3 cli-a-packages-json c 0.338 load 0.38
tool r3 cli-a-packages-json rust 3.532 load 0.38
# gate busy=0.2 load=0.38 waited=1s
tool r3 cli-a-support-missing-target c 0.293 load 0.35
tool r3 cli-a-support-missing-target rust 3.346 load 0.35
# gate busy=0.6 load=0.35 waited=1s
tool r3 cli-a-support-unknown-option c 0.307 load 0.35
tool r3 cli-a-support-unknown-option rust 2.975 load 0.35
# gate busy=0.2 load=0.35 waited=1s
tool r3 cli-a-unknown-in-project c 0.339 load 0.35
tool r3 cli-a-unknown-in-project rust 3.753 load 0.35
# gate busy=0.1 load=0.35 waited=1s
tool r3 cli-b-apply-args c 0.327 load 0.35
tool r3 cli-b-apply-args rust 3.570 load 0.35
# gate busy=0.1 load=0.35 waited=1s
tool r3 cli-b-benchmark-bad-option c 0.279 load 0.35
tool r3 cli-b-benchmark-bad-option rust 3.683 load 0.35
# gate busy=0.2 load=0.32 waited=1s
tool r3 cli-b-benchmark-help c 0.321 load 0.32
tool r3 cli-b-benchmark-help rust 3.378 load 0.32
# gate busy=0.1 load=0.32 waited=1s
tool r3 cli-b-benchmark-missing-url c 0.265 load 0.32
tool r3 cli-b-benchmark-missing-url rust 3.794 load 0.32
# gate busy=1.4 load=0.32 waited=1s
tool r3 cli-b-benchmark-zero c 0.279 load 0.32
tool r3 cli-b-benchmark-zero rust 3.490 load 0.32
# gate busy=0.4 load=0.32 waited=1s
tool r3 cli-b-dev-directory c 0.269 load 0.32
tool r3 cli-b-dev-directory rust 3.507 load 0.32
# gate busy=0.2 load=0.30 waited=1s
tool r3 cli-b-dev-help c 0.222 load 0.30
tool r3 cli-b-dev-help rust 3.091 load 0.30
# gate busy=0.2 load=0.30 waited=1s
tool r3 cli-b-logs-help c 0.268 load 0.30
tool r3 cli-b-logs-help rust 3.416 load 0.30
# gate busy=0.2 load=0.30 waited=1s
tool r3 cli-b-logs-unknown c 0.297 load 0.30
tool r3 cli-b-logs-unknown rust 3.180 load 0.30
# gate busy=0.1 load=0.30 waited=1s
tool r3 cli-b-plan c 0.306 load 0.30
tool r3 cli-b-plan rust 3.596 load 0.30
# gate busy=0.2 load=0.30 waited=1s
tool r3 cli-b-plan-invalid c 0.300 load 0.30
tool r3 cli-b-plan-invalid rust 3.599 load 0.30
# gate busy=0.2 load=0.35 waited=1s
tool r3 cli-b-timeline-desktop-output c 0.284 load 0.35
tool r3 cli-b-timeline-desktop-output rust 3.345 load 0.35
# gate busy=0.1 load=0.35 waited=1s
tool r3 cli-b-timeline-invalid-contract c 0.260 load 0.35
tool r3 cli-b-timeline-invalid-contract rust 3.323 load 0.35
# gate busy=0.2 load=0.35 waited=1s
tool r3 cli-b-timeline-missing c 0.269 load 0.35
tool r3 cli-b-timeline-missing rust 3.341 load 0.35
# gate busy=0.1 load=0.35 waited=1s
tool r3 cli-b-timeline-server c 0.287 load 0.35
tool r3 cli-b-timeline-server rust 3.376 load 0.35
# gate busy=0.2 load=0.41 waited=1s
tool r3 cli-b-timeline-unknown-option c 0.229 load 0.41
tool r3 cli-b-timeline-unknown-option rust 3.457 load 0.41
# gate busy=0.1 load=0.41 waited=1s
tool r3 cli-b-top-help c 0.269 load 0.41
tool r3 cli-b-top-help rust 3.347 load 0.41
# gate busy=0.5 load=0.41 waited=1s
tool r3 cli-b-top-lag-warn-zero c 0.270 load 0.41
tool r3 cli-b-top-lag-warn-zero rust 3.367 load 0.41
# gate busy=1.0 load=0.41 waited=1s
tool r3 cli-b-top-missing-value c 0.241 load 0.41
tool r3 cli-b-top-missing-value rust 3.812 load 0.41
# gate busy=0.5 load=0.41 waited=1s
tool r3 cli-b-top-scheme c 0.268 load 0.61
tool r3 cli-b-top-scheme rust 3.597 load 0.61
# gate busy=1.1 load=0.61 waited=1s
tool r3 cli-b-top-two-urls c 0.256 load 0.61
tool r3 cli-b-top-two-urls rust 3.051 load 0.61
# gate busy=0.1 load=0.61 waited=1s
tool r3 cli-b-top-unknown-option c 0.225 load 0.61
tool r3 cli-b-top-unknown-option rust 3.366 load 0.61
# gate busy=0.2 load=0.61 waited=1s
tool r3 cli-b-top-zero-iterations c 0.238 load 0.61
tool r3 cli-b-top-zero-iterations rust 3.252 load 0.61
# gate busy=0.3 load=0.61 waited=1s
tool r3 cli-c-help-distribution-desktop-report c 0.234 load 0.61
tool r3 cli-c-help-distribution-desktop-report rust 2.886 load 0.61
# gate busy=0.2 load=0.64 waited=1s
tool r3 cli-c-help-distribution-sign c 0.211 load 0.64
tool r3 cli-c-help-distribution-sign rust 3.147 load 0.64
# gate busy=0.6 load=0.64 waited=1s
tool r3 cli-c-help-distribution-verify c 0.259 load 0.64
tool r3 cli-c-help-distribution-verify rust 3.379 load 0.64
# gate busy=0.2 load=0.64 waited=1s
tool r3 cli-c-help-self-update c 0.206 load 0.64
tool r3 cli-c-help-self-update rust 2.974 load 0.64
# gate busy=0.2 load=0.64 waited=1s
tool r3 cli-help c 0.222 load 0.64
tool r3 cli-help rust 3.324 load 0.64
# gate busy=0.3 load=0.59 waited=1s
tool r3 cli-help-command c 0.267 load 0.59
tool r3 cli-help-command rust 3.269 load 0.59
# gate busy=0.2 load=0.59 waited=1s
tool r3 cli-help-start c 0.211 load 0.59
tool r3 cli-help-start rust 3.344 load 0.59
# gate busy=0.1 load=0.59 waited=1s
tool r3 cli-unknown-command c 1.095 load 0.59
tool r3 cli-unknown-command rust 3.064 load 0.59
# gate busy=0.2 load=0.59 waited=1s
tool r3 cli-version c 0.241 load 0.59
tool r3 cli-version rust 3.254 load 0.59
# gate busy=0.2 load=0.59 waited=1s
tool r3 cli-version-short c 0.217 load 0.59
tool r3 cli-version-short rust 3.298 load 0.59
# gate busy=0.2 load=0.54 waited=1s
tool r3 cli-a-connections c 9.584 load 0.54
tool r3 cli-a-connections rust 27.439 load 0.54
# gate busy=0.2 load=0.54 waited=1s
tool r3 cli-a-fibers c 9.647 load 0.54
tool r3 cli-a-fibers rust 27.147 load 0.54
# gate busy=0.2 load=0.54 waited=1s
tool r3 cli-a-routes c 11.756 load 0.54
tool r3 cli-a-routes rust 26.655 load 0.54
# gate busy=1.1 load=0.58 waited=1s
tool r4 cli-a-catalog-compat rust 3.453 load 0.58
tool r4 cli-a-catalog-compat c 1.276 load 0.58
# gate busy=0.8 load=0.58 waited=1s
tool r4 cli-a-catalog-compat-json rust 3.488 load 0.58
tool r4 cli-a-catalog-compat-json c 1.240 load 0.58
# gate busy=0.1 load=0.58 waited=1s
tool r4 cli-a-catalog-compat-schema rust 3.040 load 0.58
tool r4 cli-a-catalog-compat-schema c 0.265 load 0.58
# gate busy=0.2 load=0.58 waited=1s
tool r4 cli-a-catalog-json rust 3.686 load 0.58
tool r4 cli-a-catalog-json c 0.254 load 0.58
# gate busy=0.2 load=0.53 waited=1s
tool r4 cli-a-catalog-schema rust 3.408 load 0.53
tool r4 cli-a-catalog-schema c 0.215 load 0.53
# gate busy=0.1 load=0.53 waited=1s
tool r4 cli-a-catalog-usage rust 3.263 load 0.53
tool r4 cli-a-catalog-usage c 0.218 load 0.53
# gate busy=0.1 load=0.53 waited=1s
tool r4 cli-a-catalog-validate rust 3.319 load 0.53
tool r4 cli-a-catalog-validate c 0.694 load 0.53
# gate busy=0.1 load=0.53 waited=1s
tool r4 cli-a-catalog-validate-invalid rust 3.404 load 0.53
tool r4 cli-a-catalog-validate-invalid c 0.714 load 0.53
# gate busy=0.2 load=0.49 waited=1s
tool r4 cli-a-catalog-validate-json rust 3.387 load 0.49
tool r4 cli-a-catalog-validate-json c 0.731 load 0.49
# gate busy=0.1 load=0.49 waited=1s
tool r4 cli-a-clean-dry-run rust 3.442 load 0.49
tool r4 cli-a-clean-dry-run c 0.387 load 0.49
# gate busy=0.1 load=0.49 waited=2s
tool r4 cli-a-commands rust 3.403 load 0.49
tool r4 cli-a-commands c 0.346 load 0.49
# gate busy=1.4 load=0.49 waited=1s
tool r4 cli-a-commands-json rust 3.338 load 0.49
tool r4 cli-a-commands-json c 0.356 load 0.49
# gate busy=0.3 load=0.49 waited=1s
tool r4 cli-a-commands-names rust 3.271 load 0.49
tool r4 cli-a-commands-names c 0.372 load 0.49
# gate busy=0.3 load=0.45 waited=1s
tool r4 cli-a-completion-bash rust 3.375 load 0.45
tool r4 cli-a-completion-bash c 0.270 load 0.45
# gate busy=0.3 load=0.45 waited=1s
tool r4 cli-a-completion-error rust 3.530 load 0.45
tool r4 cli-a-completion-error c 0.260 load 0.45
# gate busy=0.6 load=0.45 waited=1s
tool r4 cli-a-completion-zsh rust 3.434 load 0.45
tool r4 cli-a-completion-zsh c 0.282 load 0.45
# gate busy=0.4 load=0.45 waited=1s
tool r4 cli-a-doctor-invalid-manifest rust 3.463 load 0.45
tool r4 cli-a-doctor-invalid-manifest c 0.288 load 0.45
# gate busy=0.4 load=0.42 waited=1s
tool r4 cli-a-doctor-schema rust 3.425 load 0.42
tool r4 cli-a-doctor-schema c 0.296 load 0.42
# gate busy=0.1 load=0.42 waited=1s
tool r4 cli-a-doctor-schema-alone rust 3.294 load 0.42
tool r4 cli-a-doctor-schema-alone c 0.262 load 0.42
# gate busy=0.2 load=0.42 waited=1s
tool r4 cli-a-doctor-unknown-option rust 3.377 load 0.42
tool r4 cli-a-doctor-unknown-option c 0.255 load 0.42
# gate busy=0.2 load=0.42 waited=1s
tool r4 cli-a-doctor-validate rust 3.320 load 0.42
tool r4 cli-a-doctor-validate c 0.263 load 0.42
# gate busy=0.4 load=0.42 waited=1s
tool r4 cli-a-doctor-validate-invalid rust 3.314 load 0.42
tool r4 cli-a-doctor-validate-invalid c 0.272 load 0.42
# gate busy=0.3 load=0.38 waited=1s
tool r4 cli-a-extensions rust 69.774 load 0.38
tool r4 cli-a-extensions c 35.164 load 0.38
# gate busy=0.2 load=0.38 waited=1s
tool r4 cli-a-extensions-exclusive rust 3.449 load 0.38
tool r4 cli-a-extensions-exclusive c 0.277 load 0.38
# gate busy=0.2 load=0.35 waited=1s
tool r4 cli-a-extensions-json rust 65.348 load 0.35
tool r4 cli-a-extensions-json c 31.963 load 0.35
# gate busy=0.2 load=0.35 waited=1s
tool r4 cli-a-extensions-stale rust 30.173 load 0.35
tool r4 cli-a-extensions-stale c 12.803 load 0.35
# gate busy=0.2 load=0.35 waited=1s
tool r4 cli-a-extensions-toml rust 65.509 load 0.48
tool r4 cli-a-extensions-toml c 30.733 load 0.48
# gate busy=0.1 load=0.48 waited=1s
tool r4 cli-a-info rust 3.708 load 0.48
tool r4 cli-a-info c 0.409 load 0.48
# gate busy=0.2 load=0.48 waited=1s
tool r4 cli-a-info-json rust 3.532 load 0.48
tool r4 cli-a-info-json c 0.409 load 0.48
# gate busy=0.2 load=0.48 waited=1s
tool r4 cli-a-info-outside rust 3.248 load 0.60
tool r4 cli-a-info-outside c 0.265 load 0.60
# gate busy=0.2 load=0.60 waited=1s
tool r4 cli-a-json-errors-tooling rust 3.346 load 0.60
tool r4 cli-a-json-errors-tooling c 0.266 load 0.60
# gate busy=0.1 load=0.60 waited=1s
tool r4 cli-a-packages-json rust 3.460 load 0.60
tool r4 cli-a-packages-json c 0.333 load 0.60
# gate busy=0.1 load=0.60 waited=1s
tool r4 cli-a-support-missing-target rust 3.331 load 0.60
tool r4 cli-a-support-missing-target c 0.273 load 0.60
# gate busy=0.3 load=0.60 waited=1s
tool r4 cli-a-support-unknown-option rust 2.954 load 0.60
tool r4 cli-a-support-unknown-option c 0.236 load 0.60
# gate busy=0.5 load=0.56 waited=1s
tool r4 cli-a-unknown-in-project rust 3.427 load 0.56
tool r4 cli-a-unknown-in-project c 0.267 load 0.56
# gate busy=0.6 load=0.56 waited=1s
tool r4 cli-b-apply-args rust 3.287 load 0.56
tool r4 cli-b-apply-args c 0.266 load 0.56
# gate busy=1.4 load=0.56 waited=1s
tool r4 cli-b-benchmark-bad-option rust 3.623 load 0.56
tool r4 cli-b-benchmark-bad-option c 0.259 load 0.56
# gate busy=0.3 load=0.56 waited=1s
tool r4 cli-b-benchmark-help rust 3.480 load 0.56
tool r4 cli-b-benchmark-help c 0.286 load 0.56
# gate busy=0.3 load=0.51 waited=1s
tool r4 cli-b-benchmark-missing-url rust 3.275 load 0.51
tool r4 cli-b-benchmark-missing-url c 0.280 load 0.51
# gate busy=0.2 load=0.51 waited=1s
tool r4 cli-b-benchmark-zero rust 3.279 load 0.51
tool r4 cli-b-benchmark-zero c 0.252 load 0.51
# gate busy=0.2 load=0.51 waited=1s
tool r4 cli-b-dev-directory rust 3.367 load 0.51
tool r4 cli-b-dev-directory c 0.322 load 0.51
# gate busy=0.2 load=0.51 waited=1s
tool r4 cli-b-dev-help rust 3.372 load 0.51
tool r4 cli-b-dev-help c 0.273 load 0.51
# gate busy=0.2 load=0.51 waited=1s
tool r4 cli-b-logs-help rust 3.378 load 0.51
tool r4 cli-b-logs-help c 0.245 load 0.51
# gate busy=0.1 load=0.55 waited=1s
tool r4 cli-b-logs-unknown rust 3.394 load 0.55
tool r4 cli-b-logs-unknown c 0.287 load 0.55
# gate busy=0.1 load=0.55 waited=1s
tool r4 cli-b-plan rust 3.428 load 0.55
tool r4 cli-b-plan c 0.310 load 0.55
# gate busy=0.1 load=0.55 waited=1s
tool r4 cli-b-plan-invalid rust 3.063 load 0.55
tool r4 cli-b-plan-invalid c 0.301 load 0.55
# gate busy=0.2 load=0.55 waited=1s
tool r4 cli-b-timeline-desktop-output rust 3.363 load 0.55
tool r4 cli-b-timeline-desktop-output c 0.277 load 0.55
# gate busy=0.1 load=0.51 waited=1s
tool r4 cli-b-timeline-invalid-contract rust 2.877 load 0.51
tool r4 cli-b-timeline-invalid-contract c 0.300 load 0.51
# gate busy=0.3 load=0.51 waited=1s
tool r4 cli-b-timeline-missing rust 3.330 load 0.51
tool r4 cli-b-timeline-missing c 0.238 load 0.51
# gate busy=0.1 load=0.51 waited=1s
tool r4 cli-b-timeline-server rust 3.326 load 0.51
tool r4 cli-b-timeline-server c 0.292 load 0.51
# gate busy=0.2 load=0.51 waited=1s
tool r4 cli-b-timeline-unknown-option rust 3.390 load 0.51
tool r4 cli-b-timeline-unknown-option c 0.257 load 0.51
# gate busy=0.2 load=0.51 waited=1s
tool r4 cli-b-top-help rust 3.186 load 0.51
tool r4 cli-b-top-help c 0.244 load 0.51
# gate busy=0.2 load=0.55 waited=1s
tool r4 cli-b-top-lag-warn-zero rust 3.356 load 0.55
tool r4 cli-b-top-lag-warn-zero c 0.268 load 0.55
# gate busy=0.2 load=0.55 waited=1s
tool r4 cli-b-top-missing-value rust 3.416 load 0.55
tool r4 cli-b-top-missing-value c 0.262 load 0.55
# gate busy=1.4 load=0.55 waited=1s
tool r4 cli-b-top-scheme rust 3.309 load 0.55
tool r4 cli-b-top-scheme c 0.241 load 0.55
# gate busy=0.3 load=0.55 waited=1s
tool r4 cli-b-top-two-urls rust 3.301 load 0.55
tool r4 cli-b-top-two-urls c 0.281 load 0.55
# gate busy=0.4 load=0.50 waited=1s
tool r4 cli-b-top-unknown-option rust 3.325 load 0.50
tool r4 cli-b-top-unknown-option c 0.322 load 0.50
# gate busy=0.4 load=0.50 waited=1s
tool r4 cli-b-top-zero-iterations rust 3.339 load 0.50
tool r4 cli-b-top-zero-iterations c 0.298 load 0.50
# gate busy=0.2 load=0.50 waited=1s
tool r4 cli-c-help-distribution-desktop-report rust 3.169 load 0.50
tool r4 cli-c-help-distribution-desktop-report c 0.222 load 0.50
# gate busy=0.3 load=0.50 waited=1s
tool r4 cli-c-help-distribution-sign rust 3.281 load 0.50
tool r4 cli-c-help-distribution-sign c 0.242 load 0.50
# gate busy=0.4 load=0.50 waited=1s
tool r4 cli-c-help-distribution-verify rust 2.823 load 0.50
tool r4 cli-c-help-distribution-verify c 0.266 load 0.50
# gate busy=0.3 load=0.62 waited=1s
tool r4 cli-c-help-self-update rust 3.554 load 0.62
tool r4 cli-c-help-self-update c 0.217 load 0.62
# gate busy=0.3 load=0.62 waited=1s
tool r4 cli-help rust 3.668 load 0.62
tool r4 cli-help c 0.242 load 0.62
# gate busy=0.3 load=0.62 waited=1s
tool r4 cli-help-command rust 3.369 load 0.62
tool r4 cli-help-command c 0.233 load 0.62
# gate busy=0.3 load=0.62 waited=1s
tool r4 cli-help-start rust 3.196 load 0.62
tool r4 cli-help-start c 0.247 load 0.62
# gate busy=0.1 load=0.57 waited=1s
tool r4 cli-unknown-command rust 3.439 load 0.57
tool r4 cli-unknown-command c 1.094 load 0.57
# gate busy=0.2 load=0.57 waited=1s
tool r4 cli-version rust 3.159 load 0.57
tool r4 cli-version c 0.231 load 0.57
# gate busy=0.3 load=0.57 waited=1s
tool r4 cli-version-short rust 3.247 load 0.57
tool r4 cli-version-short c 0.228 load 0.57
# gate busy=0.2 load=0.57 waited=1s
tool r4 cli-a-connections rust 27.674 load 0.57
tool r4 cli-a-connections c 9.398 load 0.57
# gate busy=0.3 load=0.61 waited=1s
tool r4 cli-a-fibers rust 26.036 load 0.61
tool r4 cli-a-fibers c 9.458 load 0.61
# gate busy=0.2 load=0.61 waited=1s
tool r4 cli-a-routes rust 27.169 load 0.61
tool r4 cli-a-routes c 9.882 load 0.61
# gate busy=0.2 load=0.61 waited=1s
tool r5 cli-a-catalog-compat c 1.353 load 0.61
tool r5 cli-a-catalog-compat rust 2.928 load 0.61
# gate busy=0.1 load=0.56 waited=1s
tool r5 cli-a-catalog-compat-json c 1.249 load 0.56
tool r5 cli-a-catalog-compat-json rust 3.768 load 0.56
# gate busy=0.2 load=0.56 waited=1s
tool r5 cli-a-catalog-compat-schema c 0.261 load 0.56
tool r5 cli-a-catalog-compat-schema rust 3.636 load 0.56
# gate busy=0.1 load=0.56 waited=1s
tool r5 cli-a-catalog-json c 0.253 load 0.56
tool r5 cli-a-catalog-json rust 3.362 load 0.56
# gate busy=0.2 load=0.56 waited=1s
tool r5 cli-a-catalog-schema c 0.217 load 0.56
tool r5 cli-a-catalog-schema rust 3.279 load 0.56
# gate busy=0.2 load=0.56 waited=1s
tool r5 cli-a-catalog-usage c 0.232 load 0.56
tool r5 cli-a-catalog-usage rust 3.203 load 0.56
# gate busy=0.2 load=0.59 waited=1s
tool r5 cli-a-catalog-validate c 0.771 load 0.59
tool r5 cli-a-catalog-validate rust 3.602 load 0.59
# gate busy=0.1 load=0.59 waited=1s
tool r5 cli-a-catalog-validate-invalid c 0.728 load 0.59
tool r5 cli-a-catalog-validate-invalid rust 3.396 load 0.59
# gate busy=0.2 load=0.59 waited=1s
tool r5 cli-a-catalog-validate-json c 0.712 load 0.59
tool r5 cli-a-catalog-validate-json rust 3.345 load 0.59
# gate busy=0.3 load=0.59 waited=1s
tool r5 cli-a-clean-dry-run c 0.458 load 0.59
tool r5 cli-a-clean-dry-run rust 3.273 load 0.59
# gate busy=0.1 load=0.55 waited=1s
tool r5 cli-a-commands c 0.361 load 0.55
tool r5 cli-a-commands rust 3.269 load 0.55
# gate busy=0.2 load=0.55 waited=1s
tool r5 cli-a-commands-json c 0.381 load 0.55
tool r5 cli-a-commands-json rust 3.428 load 0.55
# gate busy=0.1 load=0.55 waited=1s
tool r5 cli-a-commands-names c 0.369 load 0.55
tool r5 cli-a-commands-names rust 3.439 load 0.55
# gate busy=0.2 load=0.55 waited=1s
tool r5 cli-a-completion-bash c 0.244 load 0.55
tool r5 cli-a-completion-bash rust 3.227 load 0.55
# gate busy=0.4 load=0.50 waited=1s
tool r5 cli-a-completion-error c 0.228 load 0.50
tool r5 cli-a-completion-error rust 3.209 load 0.50
# gate busy=0.3 load=0.50 waited=1s
tool r5 cli-a-completion-zsh c 0.263 load 0.50
tool r5 cli-a-completion-zsh rust 2.957 load 0.50
# gate busy=0.2 load=0.50 waited=1s
tool r5 cli-a-doctor-invalid-manifest c 0.280 load 0.50
tool r5 cli-a-doctor-invalid-manifest rust 3.440 load 0.50
# gate busy=0.3 load=0.50 waited=1s
tool r5 cli-a-doctor-schema c 0.248 load 0.50
tool r5 cli-a-doctor-schema rust 3.407 load 0.50
# gate busy=2.2 load=0.50 waited=1s
tool r5 cli-a-doctor-schema-alone c 0.440 load 0.50
tool r5 cli-a-doctor-schema-alone rust 3.430 load 0.50
# gate busy=0.7 load=0.46 waited=1s
tool r5 cli-a-doctor-unknown-option c 0.248 load 0.46
tool r5 cli-a-doctor-unknown-option rust 3.412 load 0.46
# gate busy=0.2 load=0.46 waited=1s
tool r5 cli-a-doctor-validate c 0.325 load 0.46
tool r5 cli-a-doctor-validate rust 3.438 load 0.46
# gate busy=0.2 load=0.46 waited=1s
tool r5 cli-a-doctor-validate-invalid c 0.317 load 0.46
tool r5 cli-a-doctor-validate-invalid rust 3.369 load 0.46
# gate busy=0.2 load=0.46 waited=1s
tool r5 cli-a-extensions c 37.005 load 0.58
tool r5 cli-a-extensions rust 71.003 load 0.58
# gate busy=0.2 load=0.58 waited=1s
tool r5 cli-a-extensions-exclusive c 0.288 load 0.58
tool r5 cli-a-extensions-exclusive rust 3.106 load 0.58
# gate busy=0.2 load=0.58 waited=1s
tool r5 cli-a-extensions-json c 32.606 load 0.62
tool r5 cli-a-extensions-json rust 78.747 load 0.62
# gate busy=0.8 load=0.62 waited=1s
tool r5 cli-a-extensions-stale c 16.278 load 0.62
tool r5 cli-a-extensions-stale rust 33.960 load 0.62
# gate busy=6.2 load=0.62 waited=1s
tool r5 cli-a-extensions-toml c 37.480 load 0.73
tool r5 cli-a-extensions-toml rust 67.763 load 0.73
# gate busy=0.6 load=0.73 waited=1s
tool r5 cli-a-info c 0.393 load 0.73
tool r5 cli-a-info rust 3.088 load 0.73
# gate busy=0.4 load=0.73 waited=1s
tool r5 cli-a-info-json c 0.448 load 0.73
tool r5 cli-a-info-json rust 3.797 load 0.73
# gate busy=2.8 load=0.73 waited=1s
tool r5 cli-a-info-outside c 0.290 load 0.73
tool r5 cli-a-info-outside rust 3.338 load 0.73
# gate busy=1.8 load=0.73 waited=1s
tool r5 cli-a-json-errors-tooling c 0.317 load 0.73
tool r5 cli-a-json-errors-tooling rust 4.247 load 0.73
# gate busy=4.4 load=1.07 waited=1s
tool r5 cli-a-packages-json c 0.465 load 1.07
tool r5 cli-a-packages-json rust 4.342 load 1.07
# gate busy=4.4 load=1.07 waited=1s
tool r5 cli-a-support-missing-target c 0.368 load 1.07
tool r5 cli-a-support-missing-target rust 4.450 load 1.07
# gate busy=4.4 load=1.07 waited=1s
tool r5 cli-a-support-unknown-option c 0.322 load 1.07
tool r5 cli-a-support-unknown-option rust 4.713 load 1.07
# gate busy=5.3 load=1.07 waited=1s
tool r5 cli-a-unknown-in-project c 0.426 load 1.07
tool r5 cli-a-unknown-in-project rust 4.876 load 1.07
# gate busy=5.2 load=1.39 waited=1s
tool r5 cli-b-apply-args c 0.286 load 1.39
tool r5 cli-b-apply-args rust 3.656 load 1.39
# gate busy=4.7 load=1.39 waited=1s
tool r5 cli-b-benchmark-bad-option c 0.139 load 1.39
tool r5 cli-b-benchmark-bad-option rust 4.532 load 1.39
# gate busy=2.3 load=1.39 waited=1s
tool r5 cli-b-benchmark-help c 0.361 load 1.39
tool r5 cli-b-benchmark-help rust 3.682 load 1.39
# gate busy=1.3 load=1.39 waited=1s
tool r5 cli-b-benchmark-missing-url c 0.295 load 1.39
tool r5 cli-b-benchmark-missing-url rust 3.643 load 1.39
# gate busy=1.3 load=1.27 waited=1s
tool r5 cli-b-benchmark-zero c 0.341 load 1.27
tool r5 cli-b-benchmark-zero rust 3.428 load 1.27
# gate busy=0.3 load=1.27 waited=1s
tool r5 cli-b-dev-directory c 0.221 load 1.27
tool r5 cli-b-dev-directory rust 3.311 load 1.27
# gate busy=0.4 load=1.27 waited=1s
tool r5 cli-b-dev-help c 0.274 load 1.27
tool r5 cli-b-dev-help rust 3.654 load 1.27
# gate busy=0.1 load=1.27 waited=1s
tool r5 cli-b-logs-help c 0.231 load 1.27
tool r5 cli-b-logs-help rust 2.607 load 1.27
# gate busy=0.4 load=1.27 waited=1s
tool r5 cli-b-logs-unknown c 0.319 load 1.27
tool r5 cli-b-logs-unknown rust 3.462 load 1.27
# gate busy=0.4 load=1.25 waited=1s
tool r5 cli-b-plan c 0.318 load 1.25
tool r5 cli-b-plan rust 3.288 load 1.25
# gate busy=0.2 load=1.25 waited=1s
tool r5 cli-b-plan-invalid c 0.306 load 1.25
tool r5 cli-b-plan-invalid rust 3.778 load 1.25
# gate busy=0.5 load=1.25 waited=1s
tool r5 cli-b-timeline-desktop-output c 0.289 load 1.25
tool r5 cli-b-timeline-desktop-output rust 3.821 load 1.25
# gate busy=1.1 load=1.25 waited=1s
tool r5 cli-b-timeline-invalid-contract c 0.327 load 1.25
tool r5 cli-b-timeline-invalid-contract rust 3.327 load 1.25
# gate busy=1.6 load=1.23 waited=1s
tool r5 cli-b-timeline-missing c 0.315 load 1.23
tool r5 cli-b-timeline-missing rust 3.222 load 1.23
# gate busy=0.8 load=1.23 waited=1s
tool r5 cli-b-timeline-server c 0.333 load 1.23
tool r5 cli-b-timeline-server rust 3.849 load 1.23
# gate busy=1.6 load=1.23 waited=1s
tool r5 cli-b-timeline-unknown-option c 0.303 load 1.23
tool r5 cli-b-timeline-unknown-option rust 3.844 load 1.23
# gate busy=0.6 load=1.23 waited=1s
tool r5 cli-b-top-help c 0.225 load 1.23
tool r5 cli-b-top-help rust 3.275 load 1.23
# gate busy=2.6 load=1.23 waited=1s
tool r5 cli-b-top-lag-warn-zero c 0.361 load 1.23
tool r5 cli-b-top-lag-warn-zero rust 4.144 load 1.23
# gate busy=4.5 load=1.61 waited=1s
tool r5 cli-b-top-missing-value c 0.292 load 1.61
tool r5 cli-b-top-missing-value rust 4.060 load 1.61
# gate busy=4.5 load=1.61 waited=1s
tool r5 cli-b-top-scheme c 0.306 load 1.61
tool r5 cli-b-top-scheme rust 4.195 load 1.61
# gate busy=5.0 load=1.61 waited=1s
tool r5 cli-b-top-two-urls c 0.268 load 1.61
tool r5 cli-b-top-two-urls rust 3.843 load 1.61
# gate busy=1.1 load=1.61 waited=1s
tool r5 cli-b-top-unknown-option c 0.343 load 1.61
tool r5 cli-b-top-unknown-option rust 3.445 load 1.61
# gate busy=1.8 load=1.48 waited=1s
tool r5 cli-b-top-zero-iterations c 0.241 load 1.48
tool r5 cli-b-top-zero-iterations rust 3.746 load 1.48
# gate busy=0.2 load=1.48 waited=1s
tool r5 cli-c-help-distribution-desktop-report c 0.279 load 1.48
tool r5 cli-c-help-distribution-desktop-report rust 3.951 load 1.48
# gate busy=0.2 load=1.48 waited=1s
tool r5 cli-c-help-distribution-sign c 0.226 load 1.48
tool r5 cli-c-help-distribution-sign rust 3.375 load 1.48
# gate busy=0.1 load=1.48 waited=1s
tool r5 cli-c-help-distribution-verify c 0.220 load 1.48
tool r5 cli-c-help-distribution-verify rust 3.338 load 1.48
# gate busy=0.8 load=1.45 waited=1s
tool r5 cli-c-help-self-update c 0.242 load 1.45
tool r5 cli-c-help-self-update rust 3.845 load 1.45
# gate busy=0.9 load=1.45 waited=1s
tool r5 cli-help c 0.259 load 1.45
tool r5 cli-help rust 2.864 load 1.45
# gate busy=1.0 load=1.45 waited=1s
tool r5 cli-help-command c 0.210 load 1.45
tool r5 cli-help-command rust 3.552 load 1.45
# gate busy=2.0 load=1.45 waited=1s
tool r5 cli-help-start c 0.261 load 1.45
tool r5 cli-help-start rust 4.405 load 1.45
# gate busy=5.6 load=1.45 waited=1s
tool r5 cli-unknown-command c 1.245 load 1.45
tool r5 cli-unknown-command rust 4.446 load 1.45
# gate busy=4.7 load=1.73 waited=1s
tool r5 cli-version c 0.192 load 1.73
tool r5 cli-version rust 3.960 load 1.73
# gate busy=4.5 load=1.73 waited=1s
tool r5 cli-version-short c 0.232 load 1.73
tool r5 cli-version-short rust 4.274 load 1.73
# gate busy=2.7 load=1.73 waited=1s
tool r5 cli-a-connections c 13.895 load 1.73
tool r5 cli-a-connections rust 28.022 load 1.73
# gate busy=0.4 load=1.73 waited=1s
tool r5 cli-a-fibers c 9.676 load 1.67
tool r5 cli-a-fibers rust 27.705 load 1.67
# gate busy=0.6 load=1.67 waited=1s
tool r5 cli-a-routes c 8.989 load 1.67
tool r5 cli-a-routes rust 25.246 load 1.67
# end 2026-12-03T11:01:09Z load 1.67 1.55 2.97
```

</details>

<details><summary>Round 3 Laravel and HTTP: removal branch with balancing (`bal`), this branch (`mine`), Rust; static builds</summary>

```
[heavy] slot 2: /tmp/claude-1000/-home-davidbalbino/f0f3ea29-0781-4965-b74b-463c58e15081/scratchpad/shbench3.sh
# gate busy=3.5 load=9.12 waited=11s
lv-w4-db r1 bal 7919.81 6.40ms 14.35ms 0 load 8.95
lv-w4-text r1 bal 11262.94 4.41ms 10.30ms 0 load 9.44
# gate busy=3.6 load=8.56 waited=51s
http-w4-text r1 bal 370692.12 154.00us 437.00us 0 load 8.68
http-w4-close r1 bal 95563.21 203.00us 554.00us 0 load 9.02
# gate busy=3.6 load=10.43 waited=111s
lv-w8-db r1 bal 11441.00 5.39ms 8.21ms 0 load 11.12
lv-w8-text r1 bal 15471.59 3.57ms 7.36ms 0 load 11.19
# gate busy=3.9 load=11.19 waited=1s
http-w8-text r1 bal 465011.74 91.00us 204.00us 0 load 11.98
http-w8-close r1 bal 93522.77 170.00us 552.00us 0 load 11.42
# gate busy=0.4 load=10.50 waited=6s
lv-w4-db r1 mine 7980.95 7.62ms 10.79ms 0 load 10.14
lv-w4-text r1 mine 11265.24 5.08ms 13.82ms 0 load 9.65
# gate busy=0.5 load=9.65 waited=1s
http-w4-text r1 mine 383804.27 160.00us 250.00us 0 load 9.60
http-w4-close r1 mine 94644.27 203.00us 586.00us 0 load 9.15
# gate busy=1.9 load=9.15 waited=1s
lv-w8-db r1 mine 11215.61 5.43ms 9.19ms 0 load 9.14
lv-w8-text r1 mine 15227.80 4.14ms 7.06ms 0 load 9.05
# gate busy=1.6 load=9.05 waited=1s
http-w8-text r1 mine 499596.26 104.00us 203.00us 0 load 9.20
http-w8-close r1 mine 85947.42 182.00us 786.00us 0 load 9.11
# gate busy=1.7 load=9.11 waited=1s
lv-w4-db r1 rust 7491.37 8.07ms 15.44ms 0 load 9.02
lv-w4-text r1 rust 10227.31 6.01ms 11.61ms 0 load 9.02
# gate busy=3.1 load=8.03 waited=11s
http-w4-text r1 rust 266690.60 231.00us 413.00us 0 load 8.03
http-w4-close r1 rust 87659.98 366.00us 1.05ms 0 load 8.19
# gate busy=3.9 load=7.86 waited=1s
lv-w8-db r1 rust 10422.95 5.56ms 10.71ms 0 load 7.86
lv-w8-text r1 rust 13819.42 4.35ms 8.95ms 0 load 8.19
# gate busy=4.1 load=7.93 waited=6s
http-w8-text r1 rust 266719.62 229.00us 0.89ms 0 load 8.58
http-w8-close r1 rust 85451.99 313.00us 808.00us 0 load 8.61
# gate busy=2.8 load=8.24 waited=6s
lv-w4-db r2 mine 7802.75 7.70ms 10.99ms 0 load 8.14
lv-w4-text r2 mine 10873.15 5.99ms 7.72ms 0 load 8.21
# gate busy=3.5 load=8.21 waited=1s
http-w4-text r2 mine 378309.99 158.00us 312.00us 0 load 8.68
http-w4-close r2 mine 91940.93 206.00us 647.00us 0 load 8.86
# gate busy=4.0 load=7.88 waited=21s
lv-w8-db r2 mine 11205.98 4.90ms 9.52ms 0 load 8.29
lv-w8-text r2 mine 15296.46 4.15ms 6.55ms 0 load 8.83
# gate busy=3.7 load=8.83 waited=1s
http-w8-text r2 mine 504093.35 105.00us 218.00us 0 load 9.08
http-w8-close r2 mine 88754.81 170.00us 618.00us 0 load 9.16
# gate busy=3.4 load=8.73 waited=16s
lv-w4-db r2 rust 7057.03 8.33ms 16.57ms 0 load 9.07
lv-w4-text r2 rust 10065.88 5.83ms 11.92ms 0 load 8.99
# gate busy=3.4 load=8.99 waited=1s
http-w4-text r2 rust 208387.97 271.00us 611.00us 0 load 8.91
http-w4-close r2 rust 69722.60 496.00us 1.30ms 0 load 8.91
# gate busy=2.8 load=17.25 waited=96s
lv-w8-db r2 rust 10666.70 5.77ms 10.92ms 0 load 17.23
lv-w8-text r2 rust 14202.62 4.11ms 8.82ms 0 load 17.23
# gate busy=3.1 load=21.22 waited=1s
http-w8-text r2 rust 276415.78 226.00us 354.00us 0 load 21.22
http-w8-close r2 rust 82281.07 326.00us 1.21ms 0 load 22.16
# gate busy=3.8 load=18.93 waited=16s
lv-w4-db r2 bal 8066.17 6.48ms 12.98ms 0 load 18.93
lv-w4-text r2 bal 11515.33 4.49ms 8.25ms 0 load 18.78
# gate busy=3.8 load=16.15 waited=16s
http-w4-text r2 bal 386155.89 166.00us 262.00us 0 load 15.98
http-w4-close r2 bal 92966.69 208.00us 566.00us 0 load 15.90
# gate busy=3.5 load=12.03 waited=31s
lv-w8-db r2 bal 11342.77 4.76ms 12.84ms 0 load 12.19
lv-w8-text r2 bal 15443.97 4.02ms 5.27ms 0 load 12.17
# gate busy=3.0 load=12.17 waited=1s
http-w8-text r2 bal 542036.89 108.00us 155.00us 0 load 12.24
http-w8-close r2 bal 90323.38 172.00us 607.00us 0 load 12.22
# gate busy=3.9 load=12.22 waited=1s
lv-w4-db r3 rust 7549.64 7.95ms 15.42ms 0 load 11.96
lv-w4-text r3 rust 10554.62 5.74ms 10.75ms 0 load 11.88
# gate busy=3.0 load=11.88 waited=1s
http-w4-text r3 rust 269295.67 233.00us 377.00us 0 load 11.57
http-w4-close r3 rust 88867.32 357.00us 1.02ms 0 load 11.45
# gate busy=3.9 load=11.45 waited=1s
lv-w8-db r3 rust 10061.15 6.17ms 12.08ms 0 load 11.73
lv-w8-text r3 rust 13342.36 4.43ms 8.51ms 0 load 11.75
# gate busy=2.9 load=8.07 waited=77s
http-w8-text r3 rust 258397.23 221.00us 2.83ms 0 load 8.62
http-w8-close r3 rust 76396.66 324.00us 1.03ms 0 load 8.73
# gate busy=3.1 load=8.61 waited=46s
lv-w4-db r3 bal 7955.54 6.42ms 14.76ms 0 load 13.60
lv-w4-text r3 bal 11132.37 4.89ms 8.69ms 0 load 13.60
# gate busy=3.1 load=12.19 waited=6s
http-w4-text r3 bal 362486.48 151.00us 315.00us 0 load 12.10
http-w4-close r3 bal 93025.22 215.00us 635.00us 0 load 12.10
# gate busy=2.8 load=11.45 waited=1s
lv-w8-db r3 bal 11272.98 4.41ms 11.59ms 0 load 11.45
lv-w8-text r3 bal 15211.15 4.38ms 7.25ms 0 load 11.97
# gate busy=3.8 load=10.25 waited=26s
http-w8-text r3 bal 533722.96 104.00us 408.00us 0 load 10.25
http-w8-close r3 bal 91029.64 171.00us 558.00us 0 load 10.63
# gate busy=3.9 load=10.22 waited=22s
lv-w4-db r3 mine 8195.45 7.62ms 10.90ms 0 load 10.20
lv-w4-text r3 mine 11242.69 5.30ms 8.64ms 0 load 10.10
# gate busy=3.9 load=10.10 waited=1s
http-w4-text r3 mine 392839.70 177.00us 271.00us 0 load 10.26
http-w4-close r3 mine 91063.66 220.00us 680.00us 0 load 10.32
# gate busy=2.6 load=10.32 waited=1s
lv-w8-db r3 mine 11107.53 5.95ms 8.76ms 0 load 11.01
lv-w8-text r3 mine 14854.73 4.61ms 6.24ms 0 load 11.97
# gate busy=3.6 load=10.48 waited=41s
http-w8-text r3 mine 551607.61 109.00us 208.00us 0 load 11.00
http-w8-close r3 mine 80166.19 195.00us 832.00us 0 load 11.40
# gate busy=1.6 load=11.40 waited=1s
lv-w4-db r4 bal 7809.28 6.81ms 13.06ms 0 load 11.13
lv-w4-text r4 bal 11327.25 4.41ms 10.44ms 0 load 10.88
# gate busy=0.5 load=10.88 waited=1s
http-w4-text r4 bal 397010.94 153.00us 224.00us 0 load 10.65
http-w4-close r4 bal 93346.51 210.00us 586.00us 0 load 10.59
# gate busy=1.6 load=10.59 waited=1s
lv-w8-db r4 bal 11143.56 4.63ms 10.55ms 0 load 11.11
lv-w8-text r4 bal 15264.62 3.68ms 9.04ms 0 load 10.86
# gate busy=0.9 load=10.86 waited=1s
http-w8-text r4 bal 512415.68 115.00us 717.00us 0 load 10.79
http-w8-close r4 bal 87427.71 177.00us 646.00us 0 load 10.79
# gate busy=1.5 load=10.01 waited=1s
lv-w4-db r4 mine 7774.07 7.30ms 11.59ms 0 load 10.01
lv-w4-text r4 mine 11171.42 5.56ms 6.80ms 0 load 10.01
# gate busy=0.4 load=10.01 waited=1s
http-w4-text r4 mine 353212.95 151.00us 350.00us 0 load 9.84
http-w4-close r4 mine 92303.92 203.00us 581.00us 0 load 9.30
# gate busy=0.5 load=9.30 waited=1s
lv-w8-db r4 mine 10966.35 5.76ms 8.39ms 0 load 9.35
lv-w8-text r4 mine 14920.74 4.00ms 6.59ms 0 load 9.32
# gate busy=1.1 load=9.32 waited=1s
http-w8-text r4 mine 418473.61 84.00us 305.00us 0 load 9.94
http-w8-close r4 mine 89886.46 167.00us 586.00us 0 load 9.38
# gate busy=2.5 load=9.38 waited=1s
lv-w4-db r4 rust 7461.50 8.14ms 15.52ms 0 load 8.95
lv-w4-text r4 rust 10310.17 5.85ms 11.02ms 0 load 8.56
# gate busy=1.5 load=8.56 waited=1s
http-w4-text r4 rust 251781.40 247.00us 598.00us 0 load 8.75
http-w4-close r4 rust 73340.58 539.00us 1.31ms 0 load 8.85
# gate busy=1.5 load=8.85 waited=1s
lv-w8-db r4 rust 10280.21 5.95ms 11.50ms 0 load 9.02
lv-w8-text r4 rust 13226.96 4.51ms 8.24ms 0 load 9.74
# gate busy=3.2 load=8.09 waited=26s
http-w8-text r4 rust 227055.40 237.00us 3.24ms 0 load 8.56
http-w8-close r4 rust 72752.63 386.00us 1.38ms 0 load 9.00
# gate busy=2.1 load=9.08 waited=6s
lv-w4-db r5 mine 6297.50 11.02ms 13.45ms 0 load 9.31
lv-w4-text r5 mine 9654.69 5.06ms 12.79ms 0 load 9.69
# gate busy=3.2 load=9.69 waited=1s
http-w4-text r5 mine 274372.52 219.00us 630.00us 0 load 10.51
http-w4-close r5 mine 47897.40 618.00us 2.83ms 0 load 10.51
# gate busy=1.8 load=12.02 waited=36s
lv-w8-db r5 mine 10936.11 6.09ms 8.04ms 0 load 11.86
lv-w8-text r5 mine 14913.62 4.94ms 6.51ms 0 load 11.86
# gate busy=3.5 load=11.23 waited=1s
http-w8-text r5 mine 443126.95 117.00us 653.00us 0 load 11.23
http-w8-close r5 mine 88692.02 171.00us 605.00us 0 load 10.89
# gate busy=2.2 load=10.26 waited=6s
lv-w4-db r5 rust 7025.99 8.36ms 16.86ms 0 load 9.68
lv-w4-text r5 rust 10234.50 5.78ms 11.10ms 0 load 9.38
# gate busy=1.6 load=9.38 waited=1s
http-w4-text r5 rust 257048.94 236.00us 466.00us 0 load 9.27
http-w4-close r5 rust 87761.95 376.00us 1.06ms 0 load 9.33
# gate busy=3.0 load=9.33 waited=1s
lv-w8-db r5 rust 10218.05 5.84ms 11.75ms 0 load 9.86
lv-w8-text r5 rust 13551.40 4.35ms 8.14ms 0 load 10.04
# gate busy=3.4 load=10.04 waited=1s
http-w8-text r5 rust 260980.77 238.00us 382.00us 0 load 10.11
http-w8-close r5 rust 85457.76 318.00us 0.86ms 0 load 10.42
# gate busy=2.6 load=9.83 waited=6s
lv-w4-db r5 bal 7674.16 6.03ms 12.49ms 0 load 9.60
lv-w4-text r5 bal 10303.69 5.36ms 9.29ms 0 load 9.88
# gate busy=4.9 load=7.97 waited=52s
http-w4-text r5 bal 384289.50 165.00us 297.00us 0 load 9.34
http-w4-close r5 bal 90662.98 222.00us 601.00us 0 load 10.27
# gate busy=3.5 load=8.62 waited=36s
lv-w8-db r5 bal 11390.57 5.52ms 7.04ms 0 load 8.97
lv-w8-text r5 bal 15331.33 3.21ms 7.58ms 0 load 9.37
# gate busy=3.6 load=9.37 waited=1s
http-w8-text r5 bal 501164.54 98.00us 216.00us 0 load 9.58
http-w8-close r5 bal 82984.77 182.00us 696.00us 0 load 9.70
```

</details>

<details><summary>Round 3 PHP settings for Laravel `db`, 8 workers (`base` default, `nojit`, `fnjit`, `rp` realpath cache, `nogc`)</summary>

```
[heavy] slot 2: /tmp/claude-1000/-home-davidbalbino/f0f3ea29-0781-4965-b74b-463c58e15081/scratchpad/ivbench.sh
# gate busy=4.3 load=5.38 waited=1s
lv-w8-db r1 base 11295.43 6.09ms 9.10ms 0 load 5.83
# gate busy=2.6 load=5.83 waited=1s
lv-w8-db r1 nojit 8802.06 7.52ms 12.00ms 0 load 6.41
# gate busy=5.5 load=6.41 waited=1s
lv-w8-db r1 fnjit 9058.30 6.72ms 14.15ms 0 load 7.06
# gate busy=3.4 load=7.06 waited=1s
lv-w8-db r1 rp 11152.66 5.04ms 9.43ms 0 load 7.46
# gate busy=3.2 load=7.46 waited=1s
lv-w8-db r1 nogc 11149.91 6.09ms 9.06ms 0 load 7.90
# gate busy=2.7 load=7.90 waited=1s
lv-w8-db r2 nojit 8707.36 7.09ms 13.17ms 0 load 8.31
# gate busy=2.5 load=8.20 waited=1s
lv-w8-db r2 fnjit 9029.32 7.06ms 10.16ms 0 load 8.35
# gate busy=1.6 load=8.35 waited=1s
lv-w8-db r2 rp 10902.04 5.70ms 8.79ms 0 load 8.48
# gate busy=3.8 load=8.17 waited=11s
lv-w8-db r2 nogc 11173.84 5.82ms 7.13ms 0 load 9.43
# gate busy=3.5 load=8.73 waited=11s
lv-w8-db r2 base 11314.92 6.26ms 8.42ms 0 load 9.16
# gate busy=3.6 load=9.16 waited=1s
lv-w8-db r3 fnjit 9112.88 6.05ms 11.93ms 0 load 9.46
# gate busy=3.3 load=9.46 waited=1s
lv-w8-db r3 rp 11091.32 6.00ms 7.92ms 0 load 9.73
# gate busy=3.4 load=8.85 waited=12s
lv-w8-db r3 nogc 11286.56 5.78ms 7.27ms 0 load 8.94
# gate busy=2.2 load=8.94 waited=1s
lv-w8-db r3 base 10882.70 5.27ms 8.88ms 0 load 9.26
# gate busy=2.1 load=9.26 waited=1s
lv-w8-db r3 nojit 8805.01 6.57ms 10.68ms 0 load 9.32
# gate busy=2.6 load=8.90 waited=1s
lv-w8-db r4 rp 10981.95 6.14ms 8.28ms 0 load 9.22
# gate busy=3.2 load=9.22 waited=1s
lv-w8-db r4 nogc 11010.87 4.85ms 8.69ms 0 load 9.29
# gate busy=1.7 load=9.29 waited=1s
lv-w8-db r4 base 11067.32 5.44ms 10.17ms 0 load 9.42
# gate busy=2.1 load=9.42 waited=1s
lv-w8-db r4 nojit 8758.09 6.98ms 13.03ms 0 load 9.39
# gate busy=3.7 load=10.81 waited=26s
lv-w8-db r4 fnjit 9093.15 6.93ms 12.14ms 0 load 10.74
# gate busy=3.8 load=10.74 waited=1s
lv-w8-db r5 nogc 11323.84 6.13ms 8.25ms 0 load 10.93
# gate busy=3.6 load=10.45 waited=1s
lv-w8-db r5 base 11076.31 5.96ms 9.47ms 0 load 10.66
# gate busy=2.2 load=9.83 waited=11s
lv-w8-db r5 nojit 8890.01 7.05ms 11.30ms 0 load 10.09
# gate busy=2.4 load=10.09 waited=1s
lv-w8-db r5 fnjit 8884.57 6.85ms 13.02ms 0 load 10.48
# gate busy=3.4 load=10.04 waited=1s
lv-w8-db r5 rp 11121.44 5.72ms 8.43ms 0 load 10.36
```

</details>

### Round 2

All 71 tooling commands, round 2 (C `build-pgo` against the bare Rust
binary, medians of 5; `**` below 1.0x):

| Command | C ms | Rust binary ms | C vs binary |
|---|---:|---:|---:|
| `--help` | 0.82 | 3.45 | 4.22x |
| `--json-errors info --bogus` | 3.39 | 4.13 | 1.22x |
| `--version` | 0.84 | 3.62 | 4.33x |
| `-V` | 0.82 | 3.58 | 4.34x |
| `apply pam.toml other.toml` | 3.61 | 3.62 | 1.00x |
| `benchmark` | 3.27 | 3.21 | 0.98x ** |
| `benchmark --help` | 3.58 | 3.75 | 1.05x |
| `benchmark http://127.0.0.1:9/ --requests 0` | 3.52 | 3.71 | 1.06x |
| `benchmark http://127.0.0.1:9/ --threads 4` | 3.54 | 3.69 | 1.04x |
| `catalog --compat base.json candidate.json` | 3.41 | 3.94 | 1.16x |
| `catalog --compat base.json candidate.json --json` | 3.56 | 3.51 | 0.98x ** |
| `catalog --compat-schema` | 0.92 | 3.82 | 4.16x |
| `catalog --json` | 0.87 | 3.65 | 4.21x |
| `catalog --json extra` | 3.12 | 3.58 | 1.15x |
| `catalog --schema` | 0.90 | 3.59 | 4.00x |
| `catalog --validate bad.json` | 3.62 | 3.85 | 1.06x |
| `catalog --validate base.json` | 3.40 | 3.57 | 1.05x |
| `catalog --validate base.json --json` | 3.55 | 3.89 | 1.09x |
| `clean --dry-run` | 3.90 | 3.52 | 0.90x ** |
| `commands` | 3.50 | 3.93 | 1.13x |
| `commands --json` | 3.51 | 3.68 | 1.05x |
| `commands --names` | 3.38 | 3.83 | 1.13x |
| `completion bash` | 0.90 | 3.46 | 3.85x |
| `completion tcsh` | 3.33 | 3.71 | 1.11x |
| `completion zsh` | 0.90 | 3.33 | 3.71x |
| `connections server.php` | 10.35 | 29.83 | 2.88x |
| `dev --help` | 3.40 | 3.52 | 1.04x |
| `dev app` | 3.42 | 3.51 | 1.02x |
| `doctor --bogus` | 3.38 | 3.49 | 1.03x |
| `doctor --schema` | 3.57 | 3.60 | 1.01x |
| `doctor --schema .` | 3.51 | 3.37 | 0.96x ** |
| `doctor --validate inconsistent.json` | 3.57 | 3.67 | 1.03x |
| `doctor --validate report.json` | 3.33 | 3.60 | 1.08x |
| `doctor app` | 3.16 | 3.68 | 1.17x |
| `extensions --json --toml` | 3.11 | 3.64 | 1.17x |
| `extensions --no-dev --json app` | 34.70 | 74.77 | 2.15x |
| `extensions --no-dev --toml app` | 36.20 | 73.78 | 2.04x |
| `extensions app` | 36.97 | 76.22 | 2.06x |
| `extensions stale` | 14.40 | 33.34 | 2.32x |
| `fibers server.php` | 10.38 | 30.85 | 2.97x |
| `frobnicate` | 0.85 | 3.46 | 4.05x |
| `frobnicate` | 3.76 | 4.00 | 1.06x |
| `help` | 0.81 | 3.82 | 4.70x |
| `help distribution:desktop-report` | 0.83 | 3.48 | 4.20x |
| `help distribution:sign` | 0.80 | 3.64 | 4.57x |
| `help distribution:verify` | 0.87 | 4.06 | 4.66x |
| `help self-update` | 0.82 | 3.83 | 4.65x |
| `help start` | 0.83 | 3.54 | 4.28x |
| `info` | 3.62 | 3.86 | 1.07x |
| `info` | 4.06 | 4.01 | 0.99x ** |
| `info --json` | 3.74 | 3.68 | 0.98x ** |
| `logs --help` | 3.17 | 3.62 | 1.14x |
| `logs ghost` | 3.72 | 4.07 | 1.09x |
| `packages --json` | 3.73 | 3.68 | 0.99x ** |
| `plan` | 4.16 | 3.68 | 0.88x ** |
| `plan` | 4.25 | 3.79 | 0.89x ** |
| `routes server.php` | 10.85 | 29.52 | 2.72x |
| `support --manager --bogus` | 3.35 | 3.92 | 1.17x |
| `support nosuch` | 3.37 | 3.28 | 0.97x ** |
| `timeline` | 3.70 | 3.57 | 0.96x ** |
| `timeline --help` | 3.40 | 3.66 | 1.08x |
| `timeline snapshot.json` | 3.35 | 3.67 | 1.10x |
| `timeline snapshot.json` | 3.64 | 3.81 | 1.05x |
| `timeline snapshot.json --output trace.json` | 3.36 | 3.48 | 1.03x |
| `top --frobnicate 1` | 3.35 | 3.85 | 1.15x |
| `top --help` | 3.63 | 3.72 | 1.02x |
| `top --iterations` | 3.61 | 3.53 | 0.98x ** |
| `top --iterations 0` | 3.40 | 3.65 | 1.07x |
| `top --lag-warn-ms 0` | 3.36 | 3.57 | 1.06x |
| `top ftp://127.0.0.1:1 --iterations 1` | 3.40 | 3.67 | 1.08x |
| `top http://127.0.0.1:1 http://127.0.0.1:2` | 3.49 | 3.56 | 1.02x |

Round 2 drivers (`allbench.sh`, `tlsbench.sh`, `lvbench.sh`, `sanity.sh`,
`membench.sh`, `toolbench.sh`) ran from a scratch directory. Every line
carries the load average; `# gate` lines show the busy CPUs when a row
started.

<details><summary>Round 2 battery (HTTP, h2c, WS, Laravel, memory, scripts, tooling; its TLS rows were superseded by the run below)</summary>

```
# gate busy=3.1 load=10.01 waited=147s
# start tls 2026-12-03T04:21:12Z load 10.01 13.18 12.72
# gate busy=3.9 load=10.01 waited=1s
tls r1 c w1 h1-keepalive 137937.18 436.00us 786.00us 0 cores 2.38 load 10.25 13.18 12.73
tls r1 c w1 h1-handshake 8828.84 3.90ms 14.11ms 0 cores 2.15 load 10.25 13.18 12.73
tls r1 c w1 h2-tls 124481 - - 0 cores 1.82 load 10.55 13.19 12.73
# gate busy=3.5 load=9.90 waited=11s
tls r1 rust w1 h1-keepalive 104559.00 598.00us 0.87ms 0 cores 1.90 load 9.99 12.94 12.66
tls r1 rust w1 h1-handshake 8144.51 5.12ms 7.39ms 0 cores 1.09 load 9.99 12.94 12.66
tls r1 rust w1 h2-tls 116261 - - 0 cores 1.94 load 9.83 12.85 12.63
# gate busy=2.7 load=9.83 waited=1s
tls r1 c0 w1 h1-keepalive 80514.05 783.00us 0.85ms 0 cores 0.98 load 9.52 12.74 12.60
tls r1 c0 w1 h1-handshake 4773.65 6.62ms 8.98ms 0 cores 0.98 load 9.32 12.64 12.57
tls r1 c0 w1 h2-tls 79437 - - 0 cores 0.99 load 9.32 12.64 12.57
# gate busy=2.2 load=8.57 waited=6s
tls r1 c w4 h1-keepalive 269846.40 173.00us 2.44ms 0 cores 6.09 load 9.08 12.42 12.49
tls r1 c w4 h1-handshake 9378.56 1.56ms 14.70ms 0 cores 3.18 load 9.08 12.42 12.49
tls r1 c w4 h2-tls 320232 - - 0 cores 6.77 load 10.12 12.58 12.54
# gate busy=3.4 load=8.41 waited=36s
tls r1 rust w4 h1-keepalive 220362.96 285.00us 1.05ms 0 cores 7.00 load 9.02 11.96 12.33
tls r1 rust w4 h1-handshake 4039.62 5.37ms 11.26ms 0 cores 0.93 load 8.93 11.90 12.31
tls r1 rust w4 h2-tls 226901 - - 0 cores 7.57 load 8.93 11.90 12.31
# gate busy=1.5 load=9.63 waited=86s
tls r1 c0 w4 h1-keepalive 277304.68 220.00us 374.00us 0 cores 3.84 load 9.66 11.46 12.12
tls r1 c0 w4 h1-handshake 10840.28 1.35ms 11.85ms 0 cores 2.91 load 9.53 11.40 12.10
tls r1 c0 w4 h2-tls 337980 - - 0 cores 3.88 load 9.73 11.41 12.10
# gate busy=3.8 load=9.73 waited=1s
tls r2 rust w1 h1-keepalive 107563.75 576.00us 816.00us 0 cores 1.91 load 9.67 11.37 12.08
tls r2 rust w1 h1-handshake 8017.09 5.01ms 7.49ms 0 cores 1.11 load 9.67 11.37 12.08
tls r2 rust w1 h2-tls 96419 - - 0 cores 1.94 load 9.53 11.32 12.06
# gate busy=3.4 load=8.41 waited=41s
tls r2 c0 w1 h1-keepalive 78226.51 805.00us 0.88ms 0 cores 0.98 load 7.97 10.69 11.81
tls r2 c0 w1 h1-handshake 4398.91 7.22ms 10.42ms 0 cores 0.98 load 8.06 10.66 11.80
tls r2 c0 w1 h2-tls 54129 - - 0 cores 0.98 load 8.06 10.66 11.80
# gate busy=3.8 load=7.89 waited=6s
tls r2 c w1 h1-keepalive 148157.12 408.00us 1.03ms 0 cores 2.46 load 8.46 10.66 11.78
tls r2 c w1 h1-handshake 6947.01 4.84ms 16.03ms 0 cores 2.02 load 8.50 10.63 11.77
tls r2 c w1 h2-tls 97583 - - 0 cores 1.88 load 8.50 10.63 11.77
# gate busy=3.6 load=8.06 waited=1s
tls r2 rust w4 h1-keepalive 214890.46 288.00us 466.00us 0 cores 7.19 load 8.30 10.51 11.72
tls r2 rust w4 h1-handshake 3876.49 5.34ms 11.66ms 0 cores 0.89 load 8.30 10.51 11.72
tls r2 rust w4 h2-tls 225382 - - 0 cores 7.60 load 8.91 10.60 11.74
# gate busy=3.0 load=12.20 waited=36s
tls r2 c0 w4 h1-keepalive 256258.17 190.00us 438.00us 0 cores 3.86 load 11.95 11.35 11.95
tls r2 c0 w4 h1-handshake 10057.08 1.47ms 14.35ms 0 cores 3.02 load 12.03 11.38 11.96
tls r2 c0 w4 h2-tls 270412 - - 0 cores 3.86 load 12.03 11.38 11.96
# gate busy=3.7 load=12.03 waited=1s
tls r2 c w4 h1-keepalive 257332.48 193.00us 3.19ms 0 cores 5.98 load 11.87 11.36 11.95
tls r2 c w4 h1-handshake 8754.46 1.90ms 11.34ms 0 cores 2.83 load 11.88 11.37 11.95
tls r2 c w4 h2-tls 324749 - - 0 cores 6.80 load 12.13 11.43 11.97
# gate busy=3.9 load=9.91 waited=241s
tls r3 c0 w1 h1-keepalive 86099.13 723.00us 1.22ms 0 cores 0.98 load 9.83 11.27 11.83
tls r3 c0 w1 h1-handshake 5332.49 6.12ms 11.31ms 0 cores 0.98 load 9.83 11.27 11.83
tls r3 c0 w1 h2-tls 82967 - - 0 cores 0.98 load 9.69 11.22 11.81
# gate busy=3.8 load=9.31 waited=6s
tls r3 c w1 h1-keepalive 142480.59 440.00us 658.00us 0 cores 2.32 load 9.45 11.11 11.77
tls r3 c w1 h1-handshake 8876.94 4.39ms 11.49ms 0 cores 2.13 load 9.57 11.11 11.77
tls r3 c w1 h2-tls 117548 - - 0 cores 1.86 load 9.57 11.11 11.77
# gate busy=2.7 load=9.10 waited=11s
tls r3 rust w1 h1-keepalive 99220.05 626.00us 1.14ms 0 cores 1.88 load 8.85 10.88 11.68
tls r3 rust w1 h1-handshake 7791.08 4.87ms 7.45ms 0 cores 1.11 load 8.70 10.81 11.65
tls r3 rust w1 h2-tls 114264 - - 0 cores 1.96 load 8.57 10.75 11.63
# gate busy=3.7 load=8.57 waited=1s
tls r3 c0 w4 h1-keepalive 314947.89 182.00us 303.00us 0 cores 3.83 load 9.00 10.80 11.64
tls r3 c0 w4 h1-handshake 10520.23 1.37ms 12.53ms 0 cores 2.67 load 9.00 10.80 11.64
tls r3 c0 w4 h2-tls 248922 - - 0 cores 3.89 load 9.32 10.84 11.65
# gate busy=2.7 load=9.32 waited=1s
tls r3 c w4 h1-keepalive 258042.19 209.00us 3.02ms 0 cores 6.11 load 10.02 10.96 11.68
tls r3 c w4 h1-handshake 9010.50 1.56ms 10.04ms 0 cores 2.92 load 10.10 10.96 11.68
tls r3 c w4 h2-tls 324537 - - 0 cores 7.05 load 10.10 10.96 11.68
# gate busy=2.9 load=7.96 waited=42s
tls r3 rust w4 h1-keepalive 201854.33 289.00us 2.58ms 0 cores 6.31 load 7.96 10.30 11.42
tls r3 rust w4 h1-handshake 4383.42 4.99ms 10.52ms 0 cores 0.81 load 8.04 10.28 11.41
tls r3 rust w4 h2-tls 237249 - - 0 cores 7.70 load 8.44 10.33 11.42
# gate busy=3.2 load=8.44 waited=1s
tls r4 c w1 h1-keepalive 135828.61 458.00us 772.00us 0 cores 2.39 load 8.32 10.27 11.40
tls r4 c w1 h1-handshake 8985.32 4.22ms 11.65ms 0 cores 2.06 load 8.32 10.27 11.40
tls r4 c w1 h2-tls 124902 - - 0 cores 1.86 load 8.86 10.35 11.42
# gate busy=4.3 load=7.93 waited=31s
tls r4 rust w1 h1-keepalive 106328.40 579.00us 0.93ms 0 cores 1.93 load 8.01 9.99 11.26
tls r4 rust w1 h1-handshake 8637.25 4.17ms 6.61ms 0 cores 1.13 load 8.01 9.96 11.24
tls r4 rust w1 h2-tls 98662 - - 0 cores 1.94 load 8.01 9.96 11.24
# gate busy=3.2 load=8.01 waited=1s
tls r4 c0 w1 h1-keepalive 75635.41 826.00us 0.97ms 0 cores 0.98 load 7.61 9.84 11.19
tls r4 c0 w1 h1-handshake 4540.47 6.92ms 9.40ms 0 cores 0.98 load 11.00 10.51 11.40
tls r4 c0 w1 h2-tls 74201 - - 0 cores 0.99 load 10.92 10.50 11.39
# gate busy=3.1 load=7.95 waited=61s
tls r4 c w4 h1-keepalive 278291.42 180.00us 3.12ms 0 cores 6.09 load 8.35 9.81 11.10
tls r4 c w4 h1-handshake 9940.04 1.43ms 9.81ms 0 cores 2.98 load 8.35 9.81 11.10
tls r4 c w4 h2-tls 319538 - - 0 cores 6.80 load 8.72 9.87 11.11
# gate busy=0.9 load=8.72 waited=1s
tls r4 rust w4 h1-keepalive 219839.08 302.00us 817.00us 0 cores 7.23 load 8.67 9.84 11.09
tls r4 rust w4 h1-handshake 4173.77 5.15ms 11.67ms 0 cores 0.80 load 8.29 9.74 11.05
tls r4 rust w4 h2-tls 216443 - - 0 cores 7.36 load 8.29 9.74 11.05
# gate busy=2.7 load=7.87 waited=1s
tls r4 c0 w4 h1-keepalive 259357.90 206.00us 372.00us 0 cores 3.83 load 7.87 9.63 11.01
tls r4 c0 w4 h1-handshake 10119.08 1.40ms 13.66ms 0 cores 2.86 load 7.64 9.55 10.97
tls r4 c0 w4 h2-tls 330635 - - 0 cores 3.86 load 7.59 9.51 10.95
# gate busy=2.3 load=7.59 waited=1s
tls r5 rust w1 h1-keepalive 96940.59 658.00us 795.00us 0 cores 1.87 load 7.30 9.41 10.91
tls r5 rust w1 h1-handshake 7729.64 5.25ms 7.54ms 0 cores 1.09 load 7.30 9.41 10.91
tls r5 rust w1 h2-tls 107499 - - 0 cores 1.95 load 7.20 9.36 10.89
# gate busy=2.0 load=7.20 waited=1s
tls r5 c0 w1 h1-keepalive 83490.60 743.00us 1.11ms 0 cores 0.98 load 7.18 9.32 10.87
tls r5 c0 w1 h1-handshake 5050.23 6.27ms 8.73ms 0 cores 0.98 load 6.84 9.21 10.82
tls r5 c0 w1 h2-tls 78161 - - 0 cores 0.98 load 6.84 9.21 10.82
# gate busy=2.3 load=6.38 waited=1s
tls r5 c w1 h1-keepalive 135577.05 457.00us 1.11ms 0 cores 2.39 load 6.38 9.08 10.77
tls r5 c w1 h1-handshake 8339.12 4.38ms 13.61ms 0 cores 2.08 load 6.83 9.13 10.78
tls r5 c w1 h2-tls 124819 - - 0 cores 1.86 load 6.68 9.06 10.75
# gate busy=1.7 load=6.68 waited=1s
tls r5 rust w4 h1-keepalive 211188.53 292.00us 1.16ms 0 cores 7.15 load 6.95 9.07 10.74
tls r5 rust w4 h1-handshake 4264.24 4.41ms 10.44ms 0 cores 0.91 load 6.95 9.07 10.74
tls r5 rust w4 h2-tls 212308 - - 0 cores 7.47 load 7.27 9.10 10.74
# gate busy=1.3 load=7.27 waited=1s
tls r5 c0 w4 h1-keepalive 259610.43 165.00us 459.00us 0 cores 3.87 load 7.33 9.09 10.73
tls r5 c0 w4 h1-handshake 10684.03 1.36ms 9.92ms 0 cores 2.73 load 7.30 9.05 10.71
tls r5 c0 w4 h2-tls 328198 - - 0 cores 3.88 load 7.30 9.05 10.71
# gate busy=4.1 load=6.88 waited=1s
tls r5 c w4 h1-keepalive 280470.53 188.00us 3.03ms 0 cores 6.39 load 6.88 8.93 10.66
tls r5 c w4 h1-handshake 7013.05 2.18ms 3.29ms 0 cores 2.08 load 7.29 8.99 10.67
tls r5 c w4 h2-tls 311434 - - 0 cores 6.95 load 7.43 8.99 10.66
# gate busy=1.7 load=7.43 waited=1s
# start laravel 2026-12-03T04:37:03Z load 7.43 8.99 10.66
# gate busy=3.5 load=7.43 waited=1s
laravel r1 c w8 db 10562.41 6.66ms 9.29ms 0 load 7.79 9.04 10.67
# gate busy=1.5 load=7.79 waited=1s
laravel r1 rust w8 db 9736.86 6.00ms 11.54ms 0 load 8.05 9.07 10.67
# gate busy=4.4 load=7.64 waited=6s
laravel r2 rust w8 db 9684.79 6.04ms 13.17ms 0 load 8.39 9.10 10.66
# gate busy=3.3 load=8.39 waited=1s
laravel r2 c w8 db 10464.44 6.14ms 12.64ms 0 load 8.44 9.10 10.65
# gate busy=2.5 load=8.44 waited=1s
laravel r3 c w8 db 10384.88 5.69ms 9.41ms 0 load 8.57 9.12 10.65
# gate busy=2.6 load=8.20 waited=1s
laravel r3 rust w8 db 9764.87 5.92ms 12.16ms 0 load 8.20 9.03 10.61
# gate busy=5.4 load=7.95 waited=1s
laravel r4 rust w8 db 9808.16 5.86ms 11.81ms 0 load 8.27 9.01 10.59
# gate busy=2.5 load=8.01 waited=6s
laravel r4 c w8 db 10714.42 7.37ms 8.98ms 0 load 8.33 9.00 10.57
# gate busy=2.9 load=8.33 waited=1s
laravel r5 c w8 db 10405.95 5.86ms 9.83ms 0 load 8.46 9.01 10.56
# gate busy=2.1 load=8.46 waited=1s
laravel r5 rust w8 db 9578.96 6.27ms 12.35ms 0 load 8.75 9.06 10.57
# gate busy=3.1 load=11.10 waited=217s
laravel r6 rust w8 db 10142.88 5.97ms 11.33ms 0 load 11.09 10.54 10.87
# gate busy=3.6 load=11.09 waited=1s
laravel r6 c w8 db 10805.67 6.49ms 9.05ms 0 load 11.33 10.60 10.89
# gate busy=2.4 load=11.30 waited=36s
laravel r7 c w8 db 11047.19 5.58ms 9.30ms 0 load 11.60 10.73 10.92
# gate busy=3.4 load=10.17 waited=61s
laravel r7 rust w8 db 10231.26 5.93ms 11.36ms 0 load 9.84 10.47 10.82
# gate busy=3.7 load=8.31 waited=61s
laravel r8 rust w8 db 10630.45 5.57ms 11.23ms 0 load 8.31 9.96 10.62
# gate busy=4.1 load=7.97 waited=1s
laravel r8 c w8 db 11220.28 6.20ms 9.00ms 0 load 8.45 9.93 10.61
# gate busy=3.4 load=8.06 waited=11s
laravel r9 c w8 db 11114.72 5.02ms 10.77ms 0 load 8.38 9.83 10.56
# gate busy=3.1 load=8.38 waited=1s
laravel r9 rust w8 db 10331.38 5.72ms 11.41ms 0 load 8.51 9.84 10.56
# gate busy=3.0 load=7.98 waited=6s
# start laravel4 2026-12-03T04:45:19Z load 7.98 9.71 10.52
# gate busy=3.7 load=7.98 waited=1s
laravel r1 c w4 text 11869.42 5.18ms 7.44ms 0 load 7.99 9.68 10.50
laravel r1 c w4 db 7771.28 8.17ms 9.50ms 0 load 7.99 9.65 10.49
# gate busy=2.9 load=7.99 waited=1s
laravel r1 rust w4 text 10625.67 5.68ms 10.93ms 0 load 8.15 9.65 10.48
laravel r1 rust w4 db 7276.66 8.26ms 15.95ms 0 load 8.06 9.61 10.47
# gate busy=3.7 load=8.06 waited=1s
laravel r2 rust w4 text 10455.00 5.67ms 11.00ms 0 load 8.05 9.58 10.45
laravel r2 rust w4 db 7138.09 9.07ms 18.74ms 0 load 7.97 9.54 10.43
# gate busy=6.1 load=7.97 waited=1s
laravel r2 c w4 text 12028.14 5.36ms 7.33ms 0 load 8.13 9.55 10.43
laravel r2 c w4 db 7704.69 8.47ms 9.99ms 0 load 8.84 9.67 10.47
# gate busy=3.9 load=8.75 waited=26s
laravel r3 c w4 text 12051.12 5.18ms 7.09ms 0 load 8.69 9.57 10.41
laravel r3 c w4 db 7719.43 8.34ms 11.24ms 0 load 8.48 9.51 10.38
# gate busy=1.0 load=8.48 waited=1s
laravel r3 rust w4 text 10683.82 5.67ms 10.61ms 0 load 8.60 9.52 10.38
laravel r3 rust w4 db 7140.37 8.29ms 15.81ms 0 load 8.60 9.52 10.38
# gate busy=0.4 load=7.91 waited=1s
laravel r4 rust w4 text 10598.88 5.62ms 10.77ms 0 load 7.92 9.34 10.31
laravel r4 rust w4 db 7147.13 8.41ms 16.06ms 0 load 7.92 9.34 10.31
# gate busy=0.1 load=7.28 waited=1s
laravel r4 c w4 text 11947.32 4.90ms 6.89ms 0 load 7.28 9.18 10.26
laravel r4 c w4 db 7559.91 7.95ms 16.20ms 0 load 7.26 9.15 10.24
# gate busy=0.4 load=7.26 waited=1s
laravel r5 c w4 text 11939.62 5.69ms 6.45ms 0 load 6.84 9.03 10.19
laravel r5 c w4 db 7758.86 9.05ms 10.05ms 0 load 6.69 8.96 10.17
# gate busy=0.6 load=6.69 waited=1s
laravel r5 rust w4 text 10583.81 5.63ms 10.47ms 0 load 6.47 8.88 10.13
laravel r5 rust w4 db 7391.14 8.20ms 15.81ms 0 load 6.52 8.85 10.12
# gate busy=0.4 load=6.52 waited=1s
# start sanity 2026-12-03T04:47:21Z load 6.52 8.85 10.12
# gate busy=0.3 load=6.00 waited=1s
http r1 c w1 text 104239.06 603.00us 699.00us 0 load 6.00 8.70 10.06
http r1 c w1 json 102269.85 623.00us 688.00us 0 load 5.68 8.59 10.02
h2c r1 c w1 text 101914 - - - load 5.62 8.53 9.99
# gate busy=1.2 load=5.62 waited=1s
http r1 c w4 text 384555.80 138.00us 344.00us 0 load 5.89 8.54 9.99
http r1 c w4 json 383730.32 149.00us 311.00us 0 load 5.90 8.50 9.96
h2c r1 c w4 text 418536 - - - load 5.91 8.45 9.94
# gate busy=1.5 load=5.91 waited=1s
http r1 c w8 text 524575.68 101.00us 212.00us 0 load 6.24 8.48 9.94
http r1 c w8 json 394545.76 76.00us 175.00us 0 load 6.70 8.54 9.95
# gate busy=2.3 load=6.70 waited=1s
ws r1 c w1 c1 79858 0.012 0.018 0 load 6.16 8.40 9.90
ws r1 c w1 c64 200928 0.317 0.352 0 load 6.16 8.40 9.90
# gate busy=2.5 load=5.99 waited=1s
http r1 rust w1 text 72926.44 827.00us 1.41ms 0 load 5.99 8.32 9.87
http r1 rust w1 json 64312.79 0.95ms 1.59ms 0 load 5.67 8.22 9.83
h2c r1 rust w1 text 84230 - - - load 5.45 8.13 9.79
# gate busy=0.4 load=5.45 waited=1s
http r1 rust w4 text 240925.52 245.00us 572.00us 0 load 5.42 8.08 9.76
http r1 rust w4 json 243444.50 249.00us 409.00us 0 load 5.38 8.03 9.74
h2c r1 rust w4 text 321187 - - - load 5.51 8.01 9.72
# gate busy=0.6 load=5.51 waited=1s
http r1 rust w8 text 260170.67 235.00us 357.00us 0 load 6.03 8.08 9.73
http r1 rust w8 json 236062.40 257.00us 1.74ms 0 load 6.43 8.13 9.74
# gate busy=2.2 load=6.43 waited=1s
ws r1 rust w1 c1 64001 0.015 0.025 0 load 6.40 8.09 9.72
ws r1 rust w1 c64 162210 0.389 0.483 0 load 6.77 8.14 9.73
# gate busy=2.9 load=6.77 waited=1s
http r2 rust w1 text 72164.94 848.00us 1.41ms 0 load 9.75 8.73 9.91
http r2 rust w1 json 69264.86 0.88ms 1.47ms 0 load 9.75 8.73 9.91
h2c r2 rust w1 text 84763 - - - load 10.81 8.97 9.98
# gate busy=3.9 load=10.28 waited=16s
http r2 rust w4 text 233621.49 245.00us 702.00us 0 load 10.34 8.99 9.97
http r2 rust w4 json 244442.70 249.00us 438.00us 0 load 11.03 9.15 10.02
h2c r2 rust w4 text 324692 - - - load 11.35 9.25 10.04
# gate busy=3.2 load=11.35 waited=1s
http r2 rust w8 text 258669.63 239.00us 372.00us 0 load 11.72 9.36 10.08
http r2 rust w8 json 239642.12 261.00us 410.00us 0 load 12.31 9.52 10.12
# gate busy=2.8 load=12.31 waited=1s
ws r2 rust w1 c1 70380 0.013 0.022 0 load 12.76 9.66 10.17
ws r2 rust w1 c64 161844 0.387 0.557 0 load 14.46 10.07 10.29
# gate busy=2.6 load=14.46 waited=1s
http r2 c w1 text 93667.42 678.00us 770.00us 0 load 14.35 10.12 10.31
http r2 c w1 json 90529.46 696.00us 808.00us 0 load 13.84 10.08 10.30
h2c r2 c w1 text 92885 - - - load 13.84 10.08 10.30
# gate busy=3.3 load=11.86 waited=11s
http r2 c w4 text 418712.23 155.00us 304.00us 0 load 11.63 9.82 10.20
http r2 c w4 json 340633.33 167.00us 364.00us 0 load 11.63 9.82 10.20
h2c r2 c w4 text 419584 - - - load 11.82 9.89 10.22
# gate busy=3.3 load=10.99 waited=11s
http r2 c w8 text 402301.78 119.00us 818.00us 0 load 11.31 9.86 10.21
http r2 c w8 json 520676.42 114.00us 188.00us 0 load 11.61 9.95 10.24
# gate busy=3.3 load=11.61 waited=1s
ws r2 c w1 c1 81760 0.012 0.020 0 load 11.40 9.93 10.23
ws r2 c w1 c64 185947 0.343 0.498 0 load 11.05 9.88 10.21
# gate busy=3.5 load=13.29 waited=6s
http r3 c w1 text 106222.67 596.00us 680.00us 0 load 14.06 10.58 10.43
http r3 c w1 json 102909.14 620.00us 652.00us 0 load 15.34 10.90 10.54
h2c r3 c w1 text 102548 - - - load 16.52 11.22 10.64
# gate busy=2.6 load=17.43 waited=6s
http r3 c w4 text 433750.85 152.00us 266.00us 0 load 18.84 11.89 10.87
http r3 c w4 json 406568.96 134.00us 262.00us 0 load 18.84 11.89 10.87
h2c r3 c w4 text 420976 - - - load 18.13 11.85 10.86
# gate busy=3.7 load=15.09 waited=16s
http r3 c w8 text 548984.37 104.00us 174.00us 0 load 14.37 11.39 10.73
http r3 c w8 json 474305.34 112.00us 1.09ms 0 load 14.58 11.49 10.77
# gate busy=2.9 load=14.58 waited=1s
ws r3 c w1 c1 85663 0.011 0.018 0 load 17.01 12.04 10.95
ws r3 c w1 c64 191827 0.332 0.439 0 load 16.37 11.99 10.94
# gate busy=3.6 load=16.37 waited=1s
http r3 rust w1 text 67008.62 0.91ms 1.56ms 0 load 20.51 12.92 11.25
http r3 rust w1 json 68479.85 0.89ms 1.49ms 0 load 23.75 13.72 11.51
h2c r3 rust w1 text 80593 - - - load 27.45 14.66 11.83
# gate busy=3.4 load=27.45 waited=1s
http r3 rust w4 text 260554.65 236.00us 388.00us 0 load 26.62 14.69 11.85
http r3 rust w4 json 243006.38 258.00us 420.00us 0 load 25.45 14.65 11.86
h2c r3 rust w4 text 318783 - - - load 25.45 14.65 11.86
# gate busy=2.3 load=28.77 waited=1s
http r3 rust w8 text 256098.99 240.00us 472.00us 0 load 28.77 15.52 12.15
http r3 rust w8 json 240586.10 256.00us 444.00us 0 load 32.56 16.52 12.50
# gate busy=2.3 load=30.83 waited=1s
ws r3 rust w1 c1 66541 0.014 0.023 0 load 30.83 16.43 12.49
ws r3 rust w1 c64 172721 0.360 0.454 0 load 30.92 16.69 12.59
# gate busy=2.4 load=30.92 waited=1s
http r4 rust w1 text 68248.95 0.90ms 1.49ms 0 load 28.93 16.51 12.56
http r4 rust w1 json 70038.20 0.87ms 1.46ms 0 load 30.61 17.07 12.76
h2c r4 rust w1 text 87590 - - - load 30.73 17.32 12.86
# gate busy=3.0 load=30.73 waited=1s
http r4 rust w4 text 251475.96 246.00us 411.00us 0 load 29.95 17.38 12.91
http r4 rust w4 json 231107.48 261.00us 508.00us 0 load 28.59 17.31 12.91
h2c r4 rust w4 text 306028 - - - load 27.18 17.20 12.90
# gate busy=3.9 load=27.57 waited=6s
http r4 rust w8 text 253958.81 237.00us 2.11ms 0 load 28.80 17.87 13.16
http r4 rust w8 json 243013.87 255.00us 401.00us 0 load 30.10 18.32 13.33
# gate busy=3.7 load=26.24 waited=11s
ws r4 rust w1 c1 65680 0.015 0.024 0 load 24.46 17.65 13.19
ws r4 rust w1 c64 156534 0.400 0.480 0 load 24.46 17.65 13.19
# gate busy=3.3 load=22.98 waited=1s
http r4 c w1 text 88602.74 663.00us 1.28ms 0 load 22.98 17.46 13.15
http r4 c w1 json 93836.37 671.00us 1.09ms 0 load 21.94 17.33 13.14
h2c r4 c w1 text 92571 - - - load 21.23 17.26 13.14
# gate busy=3.8 load=15.36 waited=36s
http r4 c w4 text 361889.33 163.00us 396.00us 0 load 15.01 16.16 12.94
http r4 c w4 json 304346.90 210.00us 326.00us 0 load 15.09 16.16 12.95
h2c r4 c w4 text 333934 - - - load 14.60 16.04 12.93
# gate busy=3.0 load=14.60 waited=1s
http r4 c w8 text 446945.74 124.00us 2.70ms 0 load 14.96 16.09 12.97
http r4 c w8 json 498448.33 119.00us 186.00us 0 load 15.68 16.22 13.02
# gate busy=2.7 load=15.68 waited=1s
ws r4 c w1 c1 84380 0.011 0.019 0 load 14.67 16.00 12.97
ws r4 c w1 c64 198922 0.319 0.368 0 load 14.67 16.00 12.97
# gate busy=2.9 load=13.81 waited=1s
http r5 c w1 text 97417.76 661.00us 765.00us 0 load 13.02 15.60 12.87
http r5 c w1 json 98360.81 638.00us 837.00us 0 load 13.02 15.60 12.87
h2c r5 c w1 text 100887 - - - load 12.46 15.44 12.84
# gate busy=2.7 load=12.46 waited=1s
http r5 c w4 text 403155.05 144.00us 302.00us 0 load 12.18 15.34 12.82
http r5 c w4 json 361829.74 174.00us 329.00us 0 load 12.17 15.28 12.81
h2c r5 c w4 text 396472 - - - load 11.84 15.16 12.79
# gate busy=3.2 load=11.13 waited=6s
http r5 c w8 text 527303.84 113.00us 171.00us 0 load 11.28 14.93 12.73
http r5 c w8 json 403970.52 106.00us 1.67ms 0 load 11.34 14.88 12.73
# gate busy=3.6 load=9.95 waited=16s
ws r5 c w1 c1 86903 0.011 0.018 0 load 9.71 14.27 12.58
ws r5 c w1 c64 194586 0.324 0.401 0 load 9.98 14.25 12.58
# gate busy=2.9 load=9.98 waited=1s
http r5 rust w1 text 64504.83 0.95ms 1.57ms 0 load 9.98 14.18 12.56
http r5 rust w1 json 57171.30 1.09ms 1.85ms 0 load 9.98 14.11 12.55
h2c r5 rust w1 text 74257 - - - load 9.98 14.11 12.55
# gate busy=5.3 load=7.87 waited=51s
http r5 rust w4 text 176052.26 353.00us 606.00us 0 load 7.87 12.87 12.22
http r5 rust w4 json 173490.96 323.00us 659.00us 0 load 8.76 12.97 12.25
h2c r5 rust w4 text 239985 - - - load 8.70 12.89 12.23
# gate busy=7.5 load=7.91 waited=21s
http r5 rust w8 text 250669.06 245.00us 405.00us 0 load 8.48 12.48 12.11
http r5 rust w8 json 216901.03 268.00us 3.09ms 0 load 8.84 12.49 12.12
# gate busy=6.3 load=7.99 waited=16s
ws r5 rust w1 c1 45441 0.022 0.031 0 load 7.99 12.05 11.98
ws r5 rust w1 c64 153391 0.407 0.576 0 load 8.07 12.00 11.96
# gate busy=2.5 load=8.07 waited=1s
# start memory 2026-12-03T04:58:35Z load 8.07 12.00 11.96
# gate busy=3.9 load=7.83 waited=6s
mem r1 c w1-idle 23.4 21.2 load 7.44
mem r1 c w1-loaded 24.6 22.4 load 7.44
# gate busy=3.2 load=7.24 waited=1s
mem r1 c w4-idle 102.0 27.3 load 7.24
mem r1 c w4-loaded 105.9 30.7 load 7.70
# gate busy=6.0 load=7.70 waited=1s
mem r1 rust w1-idle 48.0 45.8 load 7.70
mem r1 rust w1-loaded 50.5 48.2 load 7.49
# gate busy=3.0 load=7.49 waited=1s
mem r1 rust w4-idle 158.3 57.8 load 7.49
mem r1 rust w4-loaded 163.3 60.4 load 7.77
# gate busy=3.5 load=7.77 waited=1s
mem r2 rust w1-idle 48.1 45.8 load 7.47
mem r2 rust w1-loaded 50.5 48.3 load 7.47
# gate busy=8.8 load=7.83 waited=1s
mem r2 rust w4-idle 157.0 57.8 load 7.83
mem r2 rust w4-loaded 161.2 60.4 load 8.40
# gate busy=3.3 load=8.29 waited=6s
mem r2 c w1-idle 23.4 21.2 load 8.29
mem r2 c w1-loaded 24.6 22.4 load 8.03
# gate busy=4.3 load=7.95 waited=6s
mem r2 c w4-idle 101.9 27.3 load 7.95
mem r2 c w4-loaded 105.8 30.2 load 8.03
# gate busy=2.8 load=8.03 waited=1s
mem r3 c w1-idle 23.4 21.2 load 7.95
mem r3 c w1-loaded 24.6 22.4 load 7.95
# gate busy=4.2 load=7.79 waited=1s
mem r3 c w4-idle 102.7 27.6 load 7.79
mem r3 c w4-loaded 106.1 31.1 load 8.21
# gate busy=3.1 load=7.85 waited=16s
mem r3 rust w1-idle 48.2 46.1 load 7.85
mem r3 rust w1-loaded 50.7 48.6 load 7.62
# gate busy=1.8 load=7.62 waited=1s
mem r3 rust w4-idle 156.4 58.0 load 7.62
mem r3 rust w4-loaded 160.6 60.7 load 7.41
# gate busy=1.2 load=7.41 waited=1s
# start scripts 2026-12-03T05:00:21Z load 7.41 10.65 11.48
# gate busy=1.1 load=7.41 waited=1s
script r1 hello.php c 9.99
script r1 hello.php rust 28.42
script r1 -r_echo1 c 9.50
script r1 -r_echo1 rust 27.82
script r1 cpu.php_20 c 165.76
script r1 cpu.php_20 rust 193.84
# load 6.89 10.43 11.40
# gate busy=2.9 load=6.89 waited=1s
script r2 hello.php c 9.81
script r2 hello.php rust 31.11
script r2 -r_echo1 c 10.42
script r2 -r_echo1 rust 30.01
script r2 cpu.php_20 c 174.07
script r2 cpu.php_20 rust 208.76
# load 6.66 10.33 11.36
# gate busy=1.9 load=6.66 waited=1s
script r3 hello.php c 9.66
script r3 hello.php rust 29.28
script r3 -r_echo1 c 9.76
script r3 -r_echo1 rust 28.37
script r3 cpu.php_20 c 176.58
script r3 cpu.php_20 rust 207.16
# load 6.28 10.19 11.31
# gate busy=1.0 load=6.28 waited=1s
script r4 hello.php c 8.92
script r4 hello.php rust 30.27
script r4 -r_echo1 c 10.24
script r4 -r_echo1 rust 28.98
script r4 cpu.php_20 c 178.11
script r4 cpu.php_20 rust 210.96
# load 5.93 9.98 11.23
# gate busy=1.2 load=5.93 waited=1s
script r5 hello.php c 9.58
script r5 hello.php rust 27.96
script r5 -r_echo1 c 10.93
script r5 -r_echo1 rust 30.05
script r5 cpu.php_20 c 172.89
script r5 cpu.php_20 rust 211.54
# load 5.54 9.83 11.18
# gate busy=0.3 load=5.54 waited=1s
# start tooling 2026-12-03T05:00:55Z load 5.54 9.83 11.18
# gate busy=1.6 load=5.54 waited=1s
tool r1 cli-a-catalog-compat c 3.686 load 5.54
tool r1 cli-a-catalog-compat rust 4.250 load 5.54
# gate busy=1.8 load=5.25 waited=1s
tool r1 cli-a-catalog-compat-json c 3.771 load 5.25
tool r1 cli-a-catalog-compat-json rust 3.993 load 5.25
# gate busy=1.7 load=5.25 waited=1s
tool r1 cli-a-catalog-compat-schema c 0.918 load 5.25
tool r1 cli-a-catalog-compat-schema rust 3.818 load 5.25
# gate busy=0.6 load=5.25 waited=1s
tool r1 cli-a-catalog-json c 0.867 load 5.25
tool r1 cli-a-catalog-json rust 3.707 load 5.25
# gate busy=1.0 load=5.25 waited=1s
tool r1 cli-a-catalog-schema c 0.986 load 5.25
tool r1 cli-a-catalog-schema rust 3.767 load 5.25
# gate busy=2.1 load=5.25 waited=1s
tool r1 cli-a-catalog-usage c 2.866 load 5.07
tool r1 cli-a-catalog-usage rust 3.139 load 5.07
# gate busy=4.3 load=5.07 waited=1s
tool r1 cli-a-catalog-validate c 2.898 load 5.07
tool r1 cli-a-catalog-validate rust 3.521 load 5.07
# gate busy=2.1 load=5.07 waited=1s
tool r1 cli-a-catalog-validate-invalid c 3.479 load 5.07
tool r1 cli-a-catalog-validate-invalid rust 4.312 load 5.07
# gate busy=2.0 load=5.07 waited=1s
tool r1 cli-a-catalog-validate-json c 2.932 load 5.07
tool r1 cli-a-catalog-validate-json rust 3.642 load 5.07
# gate busy=2.2 load=5.07 waited=1s
tool r1 cli-a-clean-dry-run c 3.149 load 5.07
tool r1 cli-a-clean-dry-run rust 3.369 load 5.07
# gate busy=0.8 load=4.67 waited=1s
tool r1 cli-a-commands c 3.495 load 4.67
tool r1 cli-a-commands rust 3.670 load 4.67
# gate busy=0.9 load=4.67 waited=1s
tool r1 cli-a-commands-json c 3.561 load 4.67
tool r1 cli-a-commands-json rust 3.679 load 4.67
# gate busy=0.7 load=4.67 waited=1s
tool r1 cli-a-commands-names c 3.628 load 4.67
tool r1 cli-a-commands-names rust 3.826 load 4.67
# gate busy=1.2 load=4.67 waited=1s
tool r1 cli-a-completion-bash c 0.924 load 4.67
tool r1 cli-a-completion-bash rust 3.461 load 4.67
# gate busy=1.2 load=4.37 waited=1s
tool r1 cli-a-completion-error c 3.316 load 4.37
tool r1 cli-a-completion-error rust 3.713 load 4.37
# gate busy=0.7 load=4.37 waited=1s
tool r1 cli-a-completion-zsh c 0.869 load 4.37
tool r1 cli-a-completion-zsh rust 3.331 load 4.37
# gate busy=0.5 load=4.37 waited=1s
tool r1 cli-a-doctor-invalid-manifest c 3.152 load 4.37
tool r1 cli-a-doctor-invalid-manifest rust 3.536 load 4.37
# gate busy=0.8 load=4.37 waited=1s
tool r1 cli-a-doctor-schema c 3.633 load 4.37
tool r1 cli-a-doctor-schema rust 3.505 load 4.37
# gate busy=2.9 load=4.10 waited=1s
tool r1 cli-a-doctor-schema-alone c 3.202 load 4.10
tool r1 cli-a-doctor-schema-alone rust 3.369 load 4.10
# gate busy=1.0 load=4.10 waited=1s
tool r1 cli-a-doctor-unknown-option c 3.517 load 4.10
tool r1 cli-a-doctor-unknown-option rust 3.238 load 4.10
# gate busy=0.8 load=4.10 waited=1s
tool r1 cli-a-doctor-validate c 3.362 load 4.10
tool r1 cli-a-doctor-validate rust 2.945 load 4.10
# gate busy=3.3 load=4.10 waited=1s
tool r1 cli-a-doctor-validate-invalid c 3.574 load 4.10
tool r1 cli-a-doctor-validate-invalid rust 3.826 load 4.10
# gate busy=7.9 load=4.33 waited=1s
tool r1 cli-a-extensions c 38.116 load 4.33
tool r1 cli-a-extensions rust 84.841 load 4.33
# gate busy=9.7 load=4.33 waited=1s
tool r1 cli-a-extensions-exclusive c 3.976 load 4.33
tool r1 cli-a-extensions-exclusive rust 4.077 load 4.33
# gate busy=7.9 load=4.33 waited=1s
tool r1 cli-a-extensions-json c 39.755 load 4.95
tool r1 cli-a-extensions-json rust 79.658 load 4.95
# gate busy=7.9 load=4.95 waited=1s
tool r1 cli-a-extensions-stale c 16.594 load 4.95
tool r1 cli-a-extensions-stale rust 36.187 load 4.95
# gate busy=7.5 load=4.95 waited=1s
tool r1 cli-a-extensions-toml c 38.298 load 5.35
tool r1 cli-a-extensions-toml rust 87.314 load 5.35
# gate busy=1.4 load=5.35 waited=1s
tool r1 cli-a-info c 3.559 load 5.35
tool r1 cli-a-info rust 4.116 load 5.35
# gate busy=0.2 load=5.35 waited=1s
tool r1 cli-a-info-json c 3.197 load 5.35
tool r1 cli-a-info-json rust 3.684 load 5.35
# gate busy=1.6 load=5.08 waited=1s
tool r1 cli-a-info-outside c 3.617 load 5.08
tool r1 cli-a-info-outside rust 3.573 load 5.08
# gate busy=2.8 load=5.08 waited=1s
tool r1 cli-a-json-errors-tooling c 3.315 load 5.08
tool r1 cli-a-json-errors-tooling rust 4.126 load 5.08
# gate busy=0.5 load=5.08 waited=1s
tool r1 cli-a-packages-json c 3.581 load 5.08
tool r1 cli-a-packages-json rust 3.678 load 5.08
# gate busy=0.8 load=5.08 waited=1s
tool r1 cli-a-support-missing-target c 3.329 load 5.08
tool r1 cli-a-support-missing-target rust 3.134 load 5.08
# gate busy=2.5 load=4.92 waited=1s
tool r1 cli-a-support-unknown-option c 3.348 load 4.92
tool r1 cli-a-support-unknown-option rust 3.924 load 4.92
# gate busy=2.9 load=4.92 waited=1s
tool r1 cli-a-unknown-in-project c 3.404 load 4.92
tool r1 cli-a-unknown-in-project rust 3.885 load 4.92
# gate busy=3.1 load=4.92 waited=1s
tool r1 cli-b-apply-args c 2.919 load 4.92
tool r1 cli-b-apply-args rust 2.627 load 4.92
# gate busy=1.5 load=4.92 waited=1s
tool r1 cli-b-benchmark-bad-option c 2.496 load 4.92
tool r1 cli-b-benchmark-bad-option rust 3.348 load 4.92
# gate busy=1.0 load=4.68 waited=1s
tool r1 cli-b-benchmark-help c 3.438 load 4.68
tool r1 cli-b-benchmark-help rust 3.611 load 4.68
# gate busy=1.1 load=4.68 waited=1s
tool r1 cli-b-benchmark-missing-url c 3.419 load 4.68
tool r1 cli-b-benchmark-missing-url rust 3.604 load 4.68
# gate busy=1.3 load=4.68 waited=1s
tool r1 cli-b-benchmark-zero c 3.556 load 4.68
tool r1 cli-b-benchmark-zero rust 3.599 load 4.68
# gate busy=0.8 load=4.68 waited=1s
tool r1 cli-b-dev-directory c 3.422 load 4.68
tool r1 cli-b-dev-directory rust 3.579 load 4.68
# gate busy=1.0 load=4.68 waited=1s
tool r1 cli-b-dev-help c 3.396 load 4.39
tool r1 cli-b-dev-help rust 3.462 load 4.39
# gate busy=0.8 load=4.39 waited=1s
tool r1 cli-b-logs-help c 3.167 load 4.39
tool r1 cli-b-logs-help rust 3.321 load 4.39
# gate busy=0.9 load=4.39 waited=1s
tool r1 cli-b-logs-unknown c 3.977 load 4.39
tool r1 cli-b-logs-unknown rust 3.524 load 4.39
# gate busy=0.6 load=4.39 waited=1s
tool r1 cli-b-plan c 3.516 load 4.39
tool r1 cli-b-plan rust 3.682 load 4.39
# gate busy=1.5 load=4.39 waited=1s
tool r1 cli-b-plan-invalid c 4.252 load 4.39
tool r1 cli-b-plan-invalid rust 3.854 load 4.39
# gate busy=1.4 load=4.20 waited=1s
tool r1 cli-b-timeline-desktop-output c 3.719 load 4.20
tool r1 cli-b-timeline-desktop-output rust 3.625 load 4.20
# gate busy=1.5 load=4.20 waited=1s
tool r1 cli-b-timeline-invalid-contract c 3.636 load 4.20
tool r1 cli-b-timeline-invalid-contract rust 3.741 load 4.20
# gate busy=2.4 load=4.20 waited=1s
tool r1 cli-b-timeline-missing c 3.720 load 4.20
tool r1 cli-b-timeline-missing rust 2.980 load 4.20
# gate busy=2.8 load=4.20 waited=1s
tool r1 cli-b-timeline-server c 3.220 load 4.20
tool r1 cli-b-timeline-server rust 3.553 load 4.20
# gate busy=2.4 load=4.02 waited=1s
tool r1 cli-b-timeline-unknown-option c 3.299 load 4.02
tool r1 cli-b-timeline-unknown-option rust 3.374 load 4.02
# gate busy=3.3 load=4.02 waited=1s
tool r1 cli-b-top-help c 3.757 load 4.02
tool r1 cli-b-top-help rust 3.910 load 4.02
# gate busy=3.7 load=4.02 waited=1s
tool r1 cli-b-top-lag-warn-zero c 3.670 load 4.02
tool r1 cli-b-top-lag-warn-zero rust 3.648 load 4.02
# gate busy=6.1 load=4.02 waited=1s
tool r1 cli-b-top-missing-value c 3.614 load 4.02
tool r1 cli-b-top-missing-value rust 4.093 load 4.02
# gate busy=3.6 load=3.94 waited=1s
tool r1 cli-b-top-scheme c 3.312 load 3.94
tool r1 cli-b-top-scheme rust 2.928 load 3.94
# gate busy=1.3 load=3.94 waited=2s
tool r1 cli-b-top-two-urls c 3.299 load 3.94
tool r1 cli-b-top-two-urls rust 3.438 load 3.94
# gate busy=1.5 load=3.94 waited=1s
tool r1 cli-b-top-unknown-option c 3.346 load 3.94
tool r1 cli-b-top-unknown-option rust 3.471 load 3.94
# gate busy=1.6 load=3.94 waited=1s
tool r1 cli-b-top-zero-iterations c 3.303 load 3.94
tool r1 cli-b-top-zero-iterations rust 3.380 load 3.94
# gate busy=2.6 load=3.70 waited=1s
tool r1 cli-c-help-distribution-desktop-report c 0.893 load 3.70
tool r1 cli-c-help-distribution-desktop-report rust 3.480 load 3.70
# gate busy=1.0 load=3.70 waited=1s
tool r1 cli-c-help-distribution-sign c 0.779 load 3.70
tool r1 cli-c-help-distribution-sign rust 3.423 load 3.70
# gate busy=1.2 load=3.70 waited=1s
tool r1 cli-c-help-distribution-verify c 0.871 load 3.70
tool r1 cli-c-help-distribution-verify rust 4.128 load 3.70
# gate busy=1.7 load=3.70 waited=1s
tool r1 cli-c-help-self-update c 0.824 load 3.70
tool r1 cli-c-help-self-update rust 3.709 load 3.70
# gate busy=1.6 load=3.70 waited=1s
tool r1 cli-help c 0.817 load 3.70
tool r1 cli-help rust 3.412 load 3.70
# gate busy=1.3 load=3.49 waited=1s
tool r1 cli-help-command c 0.770 load 3.49
tool r1 cli-help-command rust 3.116 load 3.49
# gate busy=2.9 load=3.49 waited=1s
tool r1 cli-help-start c 0.866 load 3.49
tool r1 cli-help-start rust 3.664 load 3.49
# gate busy=1.9 load=3.49 waited=1s
tool r1 cli-unknown-command c 0.842 load 3.49
tool r1 cli-unknown-command rust 4.137 load 3.49
# gate busy=0.9 load=3.49 waited=1s
tool r1 cli-version c 0.831 load 3.49
tool r1 cli-version rust 3.617 load 3.49
# gate busy=2.9 load=3.21 waited=1s
tool r1 cli-version-short c 0.799 load 3.21
tool r1 cli-version-short rust 2.831 load 3.21
# gate busy=8.1 load=3.21 waited=1s
tool r1 cli-a-connections c 10.354 load 3.21
tool r1 cli-a-connections rust 32.887 load 3.21
# gate busy=5.3 load=3.21 waited=1s
tool r1 cli-a-fibers c 14.280 load 3.21
tool r1 cli-a-fibers rust 32.050 load 3.21
# gate busy=5.6 load=3.75 waited=1s
tool r1 cli-a-routes c 14.380 load 3.75
tool r1 cli-a-routes rust 28.478 load 3.75
# gate busy=2.4 load=3.75 waited=1s
tool r2 cli-a-catalog-compat rust 3.944 load 3.75
tool r2 cli-a-catalog-compat c 3.408 load 3.75
# gate busy=1.6 load=3.75 waited=1s
tool r2 cli-a-catalog-compat-json rust 3.122 load 3.75
tool r2 cli-a-catalog-compat-json c 3.113 load 3.75
# gate busy=8.3 load=3.75 waited=1s
tool r2 cli-a-catalog-compat-schema rust 4.448 load 3.75
tool r2 cli-a-catalog-compat-schema c 1.030 load 3.75
# gate busy=2.7 load=4.09 waited=1s
tool r2 cli-a-catalog-json rust 3.755 load 4.09
tool r2 cli-a-catalog-json c 0.830 load 4.09
# gate busy=1.3 load=4.09 waited=1s
tool r2 cli-a-catalog-schema rust 3.590 load 4.09
tool r2 cli-a-catalog-schema c 0.882 load 4.09
# gate busy=1.5 load=4.09 waited=1s
tool r2 cli-a-catalog-usage rust 3.583 load 4.09
tool r2 cli-a-catalog-usage c 2.478 load 4.09
# gate busy=2.1 load=4.09 waited=1s
tool r2 cli-a-catalog-validate rust 3.568 load 4.09
tool r2 cli-a-catalog-validate c 3.402 load 4.09
# gate busy=1.1 load=3.84 waited=1s
tool r2 cli-a-catalog-validate-invalid rust 3.527 load 3.84
tool r2 cli-a-catalog-validate-invalid c 3.148 load 3.84
# gate busy=2.7 load=3.84 waited=1s
tool r2 cli-a-catalog-validate-json rust 5.083 load 3.84
tool r2 cli-a-catalog-validate-json c 3.875 load 3.84
# gate busy=4.7 load=3.84 waited=1s
tool r2 cli-a-clean-dry-run rust 4.371 load 3.84
tool r2 cli-a-clean-dry-run c 3.900 load 3.84
# gate busy=14.4 load=3.84 waited=1s
tool r2 cli-a-commands rust 4.218 load 3.84
tool r2 cli-a-commands c 3.873 load 3.84
# gate busy=6.8 load=4.10 waited=1s
tool r2 cli-a-commands-json rust 3.675 load 4.10
tool r2 cli-a-commands-json c 3.290 load 4.10
# gate busy=0.7 load=4.10 waited=1s
tool r2 cli-a-commands-names rust 3.438 load 4.10
tool r2 cli-a-commands-names c 3.380 load 4.10
# gate busy=0.2 load=4.10 waited=1s
tool r2 cli-a-completion-bash rust 3.284 load 4.10
tool r2 cli-a-completion-bash c 0.868 load 4.10
# gate busy=0.8 load=4.10 waited=1s
tool r2 cli-a-completion-error rust 3.523 load 4.10
tool r2 cli-a-completion-error c 3.163 load 4.10
# gate busy=1.4 load=4.01 waited=1s
tool r2 cli-a-completion-zsh rust 3.616 load 4.01
tool r2 cli-a-completion-zsh c 0.942 load 4.01
# gate busy=2.6 load=4.01 waited=1s
tool r2 cli-a-doctor-invalid-manifest rust 3.960 load 4.01
tool r2 cli-a-doctor-invalid-manifest c 3.790 load 4.01
# gate busy=2.0 load=4.01 waited=1s
tool r2 cli-a-doctor-schema rust 3.601 load 4.01
tool r2 cli-a-doctor-schema c 3.101 load 4.01
# gate busy=0.6 load=4.01 waited=1s
tool r2 cli-a-doctor-schema-alone rust 3.474 load 4.01
tool r2 cli-a-doctor-schema-alone c 3.512 load 4.01
# gate busy=0.9 load=4.01 waited=1s
tool r2 cli-a-doctor-unknown-option rust 3.493 load 3.85
tool r2 cli-a-doctor-unknown-option c 3.330 load 3.85
# gate busy=2.0 load=3.85 waited=1s
tool r2 cli-a-doctor-validate rust 3.704 load 3.85
tool r2 cli-a-doctor-validate c 3.312 load 3.85
# gate busy=0.3 load=3.85 waited=1s
tool r2 cli-a-doctor-validate-invalid rust 2.872 load 3.85
tool r2 cli-a-doctor-validate-invalid c 3.248 load 3.85
# gate busy=0.7 load=3.85 waited=1s
tool r2 cli-a-extensions rust 77.020 load 3.78
tool r2 cli-a-extensions c 36.973 load 3.78
# gate busy=0.4 load=3.78 waited=1s
tool r2 cli-a-extensions-exclusive rust 3.228 load 3.78
tool r2 cli-a-extensions-exclusive c 2.784 load 3.78
# gate busy=1.2 load=3.78 waited=1s
tool r2 cli-a-extensions-json rust 77.390 load 3.78
tool r2 cli-a-extensions-json c 34.676 load 3.78
# gate busy=1.1 load=3.64 waited=1s
tool r2 cli-a-extensions-stale rust 32.123 load 3.64
tool r2 cli-a-extensions-stale c 12.939 load 3.64
# gate busy=0.6 load=3.64 waited=1s
tool r2 cli-a-extensions-toml rust 80.086 load 3.64
tool r2 cli-a-extensions-toml c 33.750 load 3.64
# gate busy=1.3 load=3.35 waited=1s
tool r2 cli-a-info rust 3.709 load 3.35
tool r2 cli-a-info c 3.782 load 3.35
# gate busy=1.0 load=3.35 waited=1s
tool r2 cli-a-info-json rust 3.310 load 3.35
tool r2 cli-a-info-json c 3.774 load 3.35
# gate busy=0.6 load=3.35 waited=1s
tool r2 cli-a-info-outside rust 3.857 load 3.35
tool r2 cli-a-info-outside c 3.531 load 3.35
# gate busy=1.3 load=3.35 waited=1s
tool r2 cli-a-json-errors-tooling rust 3.483 load 3.35
tool r2 cli-a-json-errors-tooling c 3.393 load 3.35
# gate busy=1.8 load=3.16 waited=1s
tool r2 cli-a-packages-json rust 3.571 load 3.16
tool r2 cli-a-packages-json c 3.727 load 3.16
# gate busy=0.9 load=3.16 waited=1s
tool r2 cli-a-support-missing-target rust 3.248 load 3.16
tool r2 cli-a-support-missing-target c 2.845 load 3.16
# gate busy=1.2 load=3.16 waited=1s
tool r2 cli-a-support-unknown-option rust 3.595 load 3.16
tool r2 cli-a-support-unknown-option c 3.282 load 3.16
# gate busy=1.6 load=3.16 waited=1s
tool r2 cli-a-unknown-in-project rust 3.995 load 3.16
tool r2 cli-a-unknown-in-project c 3.771 load 3.16
# gate busy=1.8 load=2.98 waited=1s
tool r2 cli-b-apply-args rust 3.620 load 2.98
tool r2 cli-b-apply-args c 3.607 load 2.98
# gate busy=0.8 load=2.98 waited=1s
tool r2 cli-b-benchmark-bad-option rust 3.454 load 2.98
tool r2 cli-b-benchmark-bad-option c 3.535 load 2.98
# gate busy=0.7 load=2.98 waited=1s
tool r2 cli-b-benchmark-help rust 3.658 load 2.98
tool r2 cli-b-benchmark-help c 3.082 load 2.98
# gate busy=0.2 load=2.98 waited=1s
tool r2 cli-b-benchmark-missing-url rust 2.988 load 2.98
tool r2 cli-b-benchmark-missing-url c 2.871 load 2.98
# gate busy=0.3 load=2.75 waited=1s
tool r2 cli-b-benchmark-zero rust 3.714 load 2.75
tool r2 cli-b-benchmark-zero c 3.239 load 2.75
# gate busy=0.7 load=2.75 waited=1s
tool r2 cli-b-dev-directory rust 3.203 load 2.75
tool r2 cli-b-dev-directory c 3.310 load 2.75
# gate busy=0.6 load=2.75 waited=1s
tool r2 cli-b-dev-help rust 3.469 load 2.75
tool r2 cli-b-dev-help c 3.219 load 2.75
# gate busy=0.3 load=2.75 waited=1s
tool r2 cli-b-logs-help rust 3.624 load 2.75
tool r2 cli-b-logs-help c 3.129 load 2.75
# gate busy=1.2 load=2.75 waited=1s
tool r2 cli-b-logs-unknown rust 3.488 load 2.68
tool r2 cli-b-logs-unknown c 3.557 load 2.68
# gate busy=1.7 load=2.68 waited=1s
tool r2 cli-b-plan rust 3.094 load 2.68
tool r2 cli-b-plan c 4.360 load 2.68
# gate busy=2.6 load=2.68 waited=1s
tool r2 cli-b-plan-invalid rust 3.792 load 2.68
tool r2 cli-b-plan-invalid c 4.065 load 2.68
# gate busy=0.6 load=2.68 waited=1s
tool r2 cli-b-timeline-desktop-output rust 3.479 load 2.68
tool r2 cli-b-timeline-desktop-output c 3.266 load 2.68
# gate busy=1.6 load=2.68 waited=1s
tool r2 cli-b-timeline-invalid-contract rust 3.846 load 2.68
tool r2 cli-b-timeline-invalid-contract c 3.385 load 2.68
# gate busy=0.8 load=2.63 waited=1s
tool r2 cli-b-timeline-missing rust 3.324 load 2.63
tool r2 cli-b-timeline-missing c 3.169 load 2.63
# gate busy=0.9 load=2.63 waited=1s
tool r2 cli-b-timeline-server rust 3.672 load 2.63
tool r2 cli-b-timeline-server c 3.177 load 2.63
# gate busy=0.2 load=2.63 waited=1s
tool r2 cli-b-timeline-unknown-option rust 3.876 load 2.63
tool r2 cli-b-timeline-unknown-option c 3.438 load 2.63
# gate busy=0.7 load=2.63 waited=1s
tool r2 cli-b-top-help rust 3.892 load 2.63
tool r2 cli-b-top-help c 3.631 load 2.63
# gate busy=2.1 load=2.58 waited=1s
tool r2 cli-b-top-lag-warn-zero rust 3.560 load 2.58
tool r2 cli-b-top-lag-warn-zero c 3.007 load 2.58
# gate busy=0.5 load=2.58 waited=1s
tool r2 cli-b-top-missing-value rust 3.533 load 2.58
tool r2 cli-b-top-missing-value c 3.257 load 2.58
# gate busy=0.4 load=2.58 waited=1s
tool r2 cli-b-top-scheme rust 3.485 load 2.58
tool r2 cli-b-top-scheme c 2.793 load 2.58
# gate busy=2.6 load=2.58 waited=1s
tool r2 cli-b-top-two-urls rust 4.051 load 2.58
tool r2 cli-b-top-two-urls c 3.624 load 2.58
# gate busy=2.5 load=2.61 waited=1s
tool r2 cli-b-top-unknown-option rust 4.041 load 2.61
tool r2 cli-b-top-unknown-option c 2.564 load 2.61
# gate busy=1.9 load=2.61 waited=1s
tool r2 cli-b-top-zero-iterations rust 3.688 load 2.61
tool r2 cli-b-top-zero-iterations c 3.502 load 2.61
# gate busy=0.7 load=2.61 waited=1s
tool r2 cli-c-help-distribution-desktop-report rust 3.431 load 2.61
tool r2 cli-c-help-distribution-desktop-report c 0.807 load 2.61
# gate busy=1.0 load=2.61 waited=1s
tool r2 cli-c-help-distribution-sign rust 3.758 load 2.61
tool r2 cli-c-help-distribution-sign c 0.849 load 2.61
# gate busy=1.2 load=2.48 waited=1s
tool r2 cli-c-help-distribution-verify rust 3.099 load 2.48
tool r2 cli-c-help-distribution-verify c 0.756 load 2.48
# gate busy=1.1 load=2.48 waited=1s
tool r2 cli-c-help-self-update rust 3.835 load 2.48
tool r2 cli-c-help-self-update c 0.802 load 2.48
# gate busy=0.8 load=2.48 waited=1s
tool r2 cli-help rust 3.517 load 2.48
tool r2 cli-help c 0.782 load 2.48
# gate busy=0.8 load=2.48 waited=1s
tool r2 cli-help-command rust 3.619 load 2.48
tool r2 cli-help-command c 0.863 load 2.48
# gate busy=0.7 load=2.48 waited=1s
tool r2 cli-help-start rust 3.512 load 2.48
tool r2 cli-help-start c 0.828 load 2.48
# gate busy=0.9 load=2.36 waited=1s
tool r2 cli-unknown-command rust 3.219 load 2.36
tool r2 cli-unknown-command c 0.910 load 2.36
# gate busy=0.9 load=2.36 waited=1s
tool r2 cli-version rust 3.401 load 2.36
tool r2 cli-version c 0.836 load 2.36
# gate busy=0.9 load=2.36 waited=1s
tool r2 cli-version-short rust 3.517 load 2.36
tool r2 cli-version-short c 0.817 load 2.36
# gate busy=1.1 load=2.36 waited=1s
tool r2 cli-a-connections rust 29.827 load 2.26
tool r2 cli-a-connections c 9.506 load 2.26
# gate busy=1.3 load=2.26 waited=1s
tool r2 cli-a-fibers rust 28.535 load 2.26
tool r2 cli-a-fibers c 9.254 load 2.26
# gate busy=0.9 load=2.26 waited=1s
tool r2 cli-a-routes rust 29.515 load 2.26
tool r2 cli-a-routes c 10.834 load 2.26
# gate busy=1.5 load=2.26 waited=1s
tool r3 cli-a-catalog-compat c 3.090 load 2.26
tool r3 cli-a-catalog-compat rust 2.713 load 2.26
# gate busy=0.6 load=2.15 waited=1s
tool r3 cli-a-catalog-compat-json c 3.562 load 2.15
tool r3 cli-a-catalog-compat-json rust 3.507 load 2.15
# gate busy=0.2 load=2.15 waited=1s
tool r3 cli-a-catalog-compat-schema c 0.944 load 2.15
tool r3 cli-a-catalog-compat-schema rust 3.386 load 2.15
# gate busy=0.6 load=2.15 waited=1s
tool r3 cli-a-catalog-json c 0.855 load 2.15
tool r3 cli-a-catalog-json rust 3.382 load 2.15
# gate busy=0.5 load=2.15 waited=1s
tool r3 cli-a-catalog-schema c 0.888 load 2.15
tool r3 cli-a-catalog-schema rust 2.956 load 2.15
# gate busy=0.4 load=2.06 waited=1s
tool r3 cli-a-catalog-usage c 3.169 load 2.06
tool r3 cli-a-catalog-usage rust 3.967 load 2.06
# gate busy=0.4 load=2.06 waited=1s
tool r3 cli-a-catalog-validate c 3.338 load 2.06
tool r3 cli-a-catalog-validate rust 3.383 load 2.06
# gate busy=2.2 load=2.06 waited=1s
tool r3 cli-a-catalog-validate-invalid c 3.636 load 2.06
tool r3 cli-a-catalog-validate-invalid rust 3.579 load 2.06
# gate busy=2.3 load=2.06 waited=1s
tool r3 cli-a-catalog-validate-json c 3.544 load 2.06
tool r3 cli-a-catalog-validate-json rust 3.458 load 2.06
# gate busy=0.2 load=1.90 waited=1s
tool r3 cli-a-clean-dry-run c 3.400 load 1.90
tool r3 cli-a-clean-dry-run rust 3.417 load 1.90
# gate busy=0.2 load=1.90 waited=1s
tool r3 cli-a-commands c 3.009 load 1.90
tool r3 cli-a-commands rust 2.971 load 1.90
# gate busy=0.2 load=1.90 waited=1s
tool r3 cli-a-commands-json c 3.123 load 1.90
tool r3 cli-a-commands-json rust 3.592 load 1.90
# gate busy=1.1 load=1.90 waited=1s
tool r3 cli-a-commands-names c 3.265 load 1.90
tool r3 cli-a-commands-names rust 3.425 load 1.90
# gate busy=0.3 load=1.90 waited=1s
tool r3 cli-a-completion-bash c 0.904 load 1.82
tool r3 cli-a-completion-bash rust 3.258 load 1.82
# gate busy=0.8 load=1.82 waited=1s
tool r3 cli-a-completion-error c 3.633 load 1.82
tool r3 cli-a-completion-error rust 3.842 load 1.82
# gate busy=2.7 load=1.82 waited=1s
tool r3 cli-a-completion-zsh c 0.867 load 1.82
tool r3 cli-a-completion-zsh rust 3.709 load 1.82
# gate busy=1.5 load=1.82 waited=1s
tool r3 cli-a-doctor-invalid-manifest c 2.888 load 1.82
tool r3 cli-a-doctor-invalid-manifest rust 3.260 load 1.82
# gate busy=0.3 load=1.82 waited=1s
tool r3 cli-a-doctor-schema c 3.566 load 1.82
tool r3 cli-a-doctor-schema rust 2.851 load 1.82
# gate busy=1.6 load=1.68 waited=1s
tool r3 cli-a-doctor-schema-alone c 3.724 load 1.68
tool r3 cli-a-doctor-schema-alone rust 3.935 load 1.68
# gate busy=1.4 load=1.68 waited=1s
tool r3 cli-a-doctor-unknown-option c 3.384 load 1.68
tool r3 cli-a-doctor-unknown-option rust 4.373 load 1.68
# gate busy=0.8 load=1.68 waited=1s
tool r3 cli-a-doctor-validate c 3.327 load 1.68
tool r3 cli-a-doctor-validate rust 3.600 load 1.68
# gate busy=0.6 load=1.68 waited=1s
tool r3 cli-a-doctor-validate-invalid c 3.594 load 1.68
tool r3 cli-a-doctor-validate-invalid rust 3.674 load 1.68
# gate busy=0.9 load=1.62 waited=1s
tool r3 cli-a-extensions c 37.317 load 1.62
tool r3 cli-a-extensions rust 76.222 load 1.62
# gate busy=1.0 load=1.62 waited=1s
tool r3 cli-a-extensions-exclusive c 3.107 load 1.62
tool r3 cli-a-extensions-exclusive rust 2.437 load 1.62
# gate busy=1.3 load=1.62 waited=1s
tool r3 cli-a-extensions-json c 31.784 load 1.73
tool r3 cli-a-extensions-json rust 74.772 load 1.73
# gate busy=1.9 load=1.73 waited=1s
tool r3 cli-a-extensions-stale c 14.397 load 1.73
tool r3 cli-a-extensions-stale rust 33.336 load 1.73
# gate busy=1.9 load=1.73 waited=1s
tool r3 cli-a-extensions-toml c 38.063 load 2.00
tool r3 cli-a-extensions-toml rust 72.850 load 2.00
# gate busy=3.4 load=2.00 waited=1s
tool r3 cli-a-info c 4.183 load 2.00
tool r3 cli-a-info rust 4.015 load 2.00
# gate busy=2.7 load=2.00 waited=1s
tool r3 cli-a-info-json c 3.742 load 2.00
tool r3 cli-a-info-json rust 3.419 load 2.00
# gate busy=1.9 load=2.00 waited=1s
tool r3 cli-a-info-outside c 3.420 load 2.00
tool r3 cli-a-info-outside rust 3.065 load 2.00
# gate busy=2.2 load=2.00 waited=1s
tool r3 cli-a-json-errors-tooling c 2.985 load 2.00
tool r3 cli-a-json-errors-tooling rust 2.856 load 2.00
# gate busy=1.2 load=2.00 waited=1s
tool r3 cli-a-packages-json c 3.391 load 2.00
tool r3 cli-a-packages-json rust 3.199 load 2.00
# gate busy=1.8 load=2.00 waited=1s
tool r3 cli-a-support-missing-target c 3.365 load 2.00
tool r3 cli-a-support-missing-target rust 3.279 load 2.00
# gate busy=0.4 load=1.92 waited=1s
tool r3 cli-a-support-unknown-option c 3.155 load 1.92
tool r3 cli-a-support-unknown-option rust 3.486 load 1.92
# gate busy=0.4 load=1.92 waited=1s
tool r3 cli-a-unknown-in-project c 3.249 load 1.92
tool r3 cli-a-unknown-in-project rust 3.472 load 1.92
# gate busy=1.1 load=1.92 waited=1s
tool r3 cli-b-apply-args c 3.550 load 1.92
tool r3 cli-b-apply-args rust 3.557 load 1.92
# gate busy=1.1 load=1.92 waited=1s
tool r3 cli-b-benchmark-bad-option c 3.589 load 1.92
tool r3 cli-b-benchmark-bad-option rust 3.685 load 1.92
# gate busy=2.3 load=1.92 waited=1s
tool r3 cli-b-benchmark-help c 3.575 load 1.92
tool r3 cli-b-benchmark-help rust 4.206 load 1.92
# gate busy=2.0 load=2.08 waited=1s
tool r3 cli-b-benchmark-missing-url c 3.268 load 2.08
tool r3 cli-b-benchmark-missing-url rust 3.000 load 2.08
# gate busy=0.4 load=2.08 waited=1s
tool r3 cli-b-benchmark-zero c 3.371 load 2.08
tool r3 cli-b-benchmark-zero rust 3.272 load 2.08
# gate busy=0.2 load=2.08 waited=1s
tool r3 cli-b-dev-directory c 3.141 load 2.08
tool r3 cli-b-dev-directory rust 2.965 load 2.08
# gate busy=0.2 load=2.08 waited=1s
tool r3 cli-b-dev-help c 3.366 load 2.08
tool r3 cli-b-dev-help rust 3.525 load 2.08
# gate busy=0.9 load=2.08 waited=1s
tool r3 cli-b-logs-help c 3.317 load 2.08
tool r3 cli-b-logs-help rust 3.048 load 2.08
# gate busy=0.3 load=2.08 waited=1s
tool r3 cli-b-logs-unknown c 3.715 load 2.08
tool r3 cli-b-logs-unknown rust 4.072 load 2.08
# gate busy=1.6 load=2.08 waited=1s
tool r3 cli-b-plan c 4.163 load 2.08
tool r3 cli-b-plan rust 4.074 load 2.08
# gate busy=1.3 load=2.08 waited=1s
tool r3 cli-b-plan-invalid c 4.562 load 2.08
tool r3 cli-b-plan-invalid rust 3.562 load 2.08
# gate busy=0.9 load=1.91 waited=1s
tool r3 cli-b-timeline-desktop-output c 3.363 load 1.91
tool r3 cli-b-timeline-desktop-output rust 3.362 load 1.91
# gate busy=1.0 load=1.91 waited=1s
tool r3 cli-b-timeline-invalid-contract c 3.772 load 1.91
tool r3 cli-b-timeline-invalid-contract rust 3.533 load 1.91
# gate busy=2.2 load=1.91 waited=1s
tool r3 cli-b-timeline-missing c 3.700 load 1.91
tool r3 cli-b-timeline-missing rust 4.115 load 1.91
# gate busy=1.1 load=1.91 waited=1s
tool r3 cli-b-timeline-server c 3.348 load 1.91
tool r3 cli-b-timeline-server rust 3.541 load 1.91
# gate busy=0.7 load=1.76 waited=1s
tool r3 cli-b-timeline-unknown-option c 3.397 load 1.76
tool r3 cli-b-timeline-unknown-option rust 3.664 load 1.76
# gate busy=0.6 load=1.76 waited=1s
tool r3 cli-b-top-help c 3.535 load 1.76
tool r3 cli-b-top-help rust 3.573 load 1.76
# gate busy=1.3 load=1.76 waited=1s
tool r3 cli-b-top-lag-warn-zero c 3.361 load 1.76
tool r3 cli-b-top-lag-warn-zero rust 3.571 load 1.76
# gate busy=1.2 load=1.76 waited=1s
tool r3 cli-b-top-missing-value c 3.654 load 1.76
tool r3 cli-b-top-missing-value rust 3.280 load 1.76
# gate busy=1.3 load=1.62 waited=1s
tool r3 cli-b-top-scheme c 3.586 load 1.62
tool r3 cli-b-top-scheme rust 3.904 load 1.62
# gate busy=1.2 load=1.62 waited=1s
tool r3 cli-b-top-two-urls c 3.263 load 1.62
tool r3 cli-b-top-two-urls rust 3.474 load 1.62
# gate busy=0.6 load=1.62 waited=1s
tool r3 cli-b-top-unknown-option c 2.819 load 1.62
tool r3 cli-b-top-unknown-option rust 3.166 load 1.62
# gate busy=0.6 load=1.62 waited=1s
tool r3 cli-b-top-zero-iterations c 3.404 load 1.62
tool r3 cli-b-top-zero-iterations rust 3.653 load 1.62
# gate busy=0.9 load=1.62 waited=1s
tool r3 cli-c-help-distribution-desktop-report c 0.804 load 1.62
tool r3 cli-c-help-distribution-desktop-report rust 3.739 load 1.62
# gate busy=0.8 load=1.49 waited=1s
tool r3 cli-c-help-distribution-sign c 0.787 load 1.49
tool r3 cli-c-help-distribution-sign rust 3.641 load 1.49
# gate busy=2.1 load=1.49 waited=1s
tool r3 cli-c-help-distribution-verify c 0.879 load 1.49
tool r3 cli-c-help-distribution-verify rust 4.061 load 1.49
# gate busy=1.8 load=1.49 waited=1s
tool r3 cli-c-help-self-update c 0.875 load 1.49
tool r3 cli-c-help-self-update rust 3.908 load 1.49
# gate busy=1.2 load=1.49 waited=1s
tool r3 cli-help c 0.787 load 1.49
tool r3 cli-help rust 3.346 load 1.49
# gate busy=0.9 load=1.37 waited=1s
tool r3 cli-help-command c 0.804 load 1.37
tool r3 cli-help-command rust 3.822 load 1.37
# gate busy=0.8 load=1.37 waited=1s
tool r3 cli-help-start c 0.818 load 1.37
tool r3 cli-help-start rust 3.345 load 1.37
# gate busy=0.2 load=1.37 waited=1s
tool r3 cli-unknown-command c 0.849 load 1.37
tool r3 cli-unknown-command rust 3.449 load 1.37
# gate busy=0.6 load=1.37 waited=1s
tool r3 cli-version c 0.817 load 1.37
tool r3 cli-version rust 3.330 load 1.37
# gate busy=0.5 load=1.34 waited=1s
tool r3 cli-version-short c 0.824 load 1.34
tool r3 cli-version-short rust 3.578 load 1.34
# gate busy=1.4 load=1.34 waited=1s
tool r3 cli-a-connections c 10.691 load 1.34
tool r3 cli-a-connections rust 28.545 load 1.34
# gate busy=0.7 load=1.34 waited=1s
tool r3 cli-a-fibers c 9.834 load 1.34
tool r3 cli-a-fibers rust 27.447 load 1.34
# gate busy=2.4 load=1.34 waited=1s
tool r3 cli-a-routes c 10.853 load 1.47
tool r3 cli-a-routes rust 32.330 load 1.47
# gate busy=1.6 load=1.47 waited=1s
tool r4 cli-a-catalog-compat rust 3.546 load 1.47
tool r4 cli-a-catalog-compat c 3.216 load 1.47
# gate busy=0.3 load=1.47 waited=1s
tool r4 cli-a-catalog-compat-json rust 2.986 load 1.47
tool r4 cli-a-catalog-compat-json c 3.319 load 1.47
# gate busy=1.0 load=1.47 waited=1s
tool r4 cli-a-catalog-compat-schema rust 3.472 load 1.47
tool r4 cli-a-catalog-compat-schema c 0.895 load 1.47
# gate busy=1.2 load=1.67 waited=1s
tool r4 cli-a-catalog-json rust 3.613 load 1.67
tool r4 cli-a-catalog-json c 0.894 load 1.67
# gate busy=0.3 load=1.67 waited=1s
tool r4 cli-a-catalog-schema rust 3.305 load 1.67
tool r4 cli-a-catalog-schema c 0.902 load 1.67
# gate busy=0.6 load=1.67 waited=1s
tool r4 cli-a-catalog-usage rust 3.254 load 1.67
tool r4 cli-a-catalog-usage c 3.122 load 1.67
# gate busy=2.2 load=1.67 waited=1s
tool r4 cli-a-catalog-validate rust 4.076 load 1.67
tool r4 cli-a-catalog-validate c 3.541 load 1.67
# gate busy=1.4 load=1.67 waited=1s
tool r4 cli-a-catalog-validate-invalid rust 3.849 load 1.70
tool r4 cli-a-catalog-validate-invalid c 3.620 load 1.70
# gate busy=1.8 load=1.70 waited=1s
tool r4 cli-a-catalog-validate-json rust 3.890 load 1.70
tool r4 cli-a-catalog-validate-json c 3.554 load 1.70
# gate busy=0.8 load=1.70 waited=1s
tool r4 cli-a-clean-dry-run rust 3.517 load 1.70
tool r4 cli-a-clean-dry-run c 3.959 load 1.70
# gate busy=2.5 load=1.70 waited=1s
tool r4 cli-a-commands rust 3.993 load 1.70
tool r4 cli-a-commands c 3.149 load 1.70
# gate busy=1.3 load=1.70 waited=1s
tool r4 cli-a-commands-json rust 3.760 load 1.70
tool r4 cli-a-commands-json c 3.512 load 1.70
# gate busy=0.9 load=1.64 waited=1s
tool r4 cli-a-commands-names rust 3.965 load 1.64
tool r4 cli-a-commands-names c 3.138 load 1.64
# gate busy=1.3 load=1.64 waited=1s
tool r4 cli-a-completion-bash rust 3.816 load 1.64
tool r4 cli-a-completion-bash c 0.900 load 1.64
# gate busy=2.6 load=1.64 waited=1s
tool r4 cli-a-completion-error rust 4.591 load 1.64
tool r4 cli-a-completion-error c 3.489 load 1.64
# gate busy=4.2 load=1.64 waited=1s
tool r4 cli-a-completion-zsh rust 3.320 load 1.64
tool r4 cli-a-completion-zsh c 0.898 load 1.64
# gate busy=3.9 load=1.91 waited=1s
tool r4 cli-a-doctor-invalid-manifest rust 3.871 load 1.91
tool r4 cli-a-doctor-invalid-manifest c 3.157 load 1.91
# gate busy=4.5 load=1.91 waited=1s
tool r4 cli-a-doctor-schema rust 4.267 load 1.91
tool r4 cli-a-doctor-schema c 4.098 load 1.91
# gate busy=2.3 load=1.91 waited=1s
tool r4 cli-a-doctor-schema-alone rust 3.147 load 1.91
tool r4 cli-a-doctor-schema-alone c 3.390 load 1.91
# gate busy=1.9 load=1.91 waited=1s
tool r4 cli-a-doctor-unknown-option rust 3.617 load 1.91
tool r4 cli-a-doctor-unknown-option c 3.738 load 1.91
# gate busy=1.9 load=2.00 waited=1s
tool r4 cli-a-doctor-validate rust 3.913 load 2.00
tool r4 cli-a-doctor-validate c 3.433 load 2.00
# gate busy=1.9 load=2.00 waited=1s
tool r4 cli-a-doctor-validate-invalid rust 3.575 load 2.00
tool r4 cli-a-doctor-validate-invalid c 3.632 load 2.00
# gate busy=2.3 load=2.00 waited=1s
tool r4 cli-a-extensions rust 76.016 load 2.00
tool r4 cli-a-extensions c 35.059 load 2.00
# gate busy=1.7 load=2.00 waited=1s
tool r4 cli-a-extensions-exclusive rust 3.763 load 2.00
tool r4 cli-a-extensions-exclusive c 3.036 load 2.00
# gate busy=2.0 load=2.00 waited=1s
tool r4 cli-a-extensions-json rust 72.279 load 2.00
tool r4 cli-a-extensions-json c 34.700 load 2.00
# gate busy=1.2 load=1.92 waited=1s
tool r4 cli-a-extensions-stale rust 35.657 load 1.92
tool r4 cli-a-extensions-stale c 14.547 load 1.92
# gate busy=1.7 load=1.92 waited=1s
tool r4 cli-a-extensions-toml rust 71.088 load 1.92
tool r4 cli-a-extensions-toml c 36.204 load 1.92
# gate busy=0.8 load=1.77 waited=1s
tool r4 cli-a-info rust 3.701 load 1.77
tool r4 cli-a-info c 4.112 load 1.77
# gate busy=5.4 load=1.77 waited=1s
tool r4 cli-a-info-json rust 5.872 load 1.77
tool r4 cli-a-info-json c 5.574 load 1.77
# gate busy=7.2 load=1.77 waited=1s
tool r4 cli-a-info-outside rust 4.593 load 1.77
tool r4 cli-a-info-outside c 4.140 load 1.77
# gate busy=5.0 load=1.77 waited=1s
tool r4 cli-a-json-errors-tooling rust 4.577 load 1.77
tool r4 cli-a-json-errors-tooling c 4.042 load 1.77
# gate busy=4.9 load=1.77 waited=1s
tool r4 cli-a-packages-json rust 4.414 load 2.11
tool r4 cli-a-packages-json c 4.333 load 2.11
# gate busy=4.6 load=2.11 waited=1s
tool r4 cli-a-support-missing-target rust 4.634 load 2.11
tool r4 cli-a-support-missing-target c 3.756 load 2.11
# gate busy=5.3 load=2.11 waited=1s
tool r4 cli-a-support-unknown-option rust 4.787 load 2.11
tool r4 cli-a-support-unknown-option c 3.696 load 2.11
# gate busy=4.5 load=2.11 waited=1s
tool r4 cli-a-unknown-in-project rust 4.705 load 2.11
tool r4 cli-a-unknown-in-project c 3.872 load 2.11
# gate busy=5.0 load=2.11 waited=1s
tool r4 cli-b-apply-args rust 4.704 load 2.50
tool r4 cli-b-apply-args c 4.888 load 2.50
# gate busy=6.0 load=2.50 waited=1s
tool r4 cli-b-benchmark-bad-option rust 4.352 load 2.50
tool r4 cli-b-benchmark-bad-option c 4.043 load 2.50
# gate busy=2.6 load=2.50 waited=1s
tool r4 cli-b-benchmark-help rust 3.750 load 2.50
tool r4 cli-b-benchmark-help c 3.713 load 2.50
# gate busy=0.3 load=2.50 waited=1s
tool r4 cli-b-benchmark-missing-url rust 3.215 load 2.50
tool r4 cli-b-benchmark-missing-url c 3.231 load 2.50
# gate busy=1.1 load=2.50 waited=1s
tool r4 cli-b-benchmark-zero rust 3.815 load 2.50
tool r4 cli-b-benchmark-zero c 3.516 load 2.50
# gate busy=2.0 load=2.54 waited=1s
tool r4 cli-b-dev-directory rust 3.507 load 2.54
tool r4 cli-b-dev-directory c 3.458 load 2.54
# gate busy=1.3 load=2.54 waited=1s
tool r4 cli-b-dev-help rust 4.075 load 2.54
tool r4 cli-b-dev-help c 3.410 load 2.54
# gate busy=0.9 load=2.54 waited=1s
tool r4 cli-b-logs-help rust 3.623 load 2.54
tool r4 cli-b-logs-help c 2.721 load 2.54
# gate busy=0.9 load=2.54 waited=1s
tool r4 cli-b-logs-unknown rust 4.112 load 2.54
tool r4 cli-b-logs-unknown c 3.724 load 2.54
# gate busy=1.0 load=2.33 waited=1s
tool r4 cli-b-plan rust 3.542 load 2.33
tool r4 cli-b-plan c 4.083 load 2.33
# gate busy=1.2 load=2.33 waited=1s
tool r4 cli-b-plan-invalid rust 2.312 load 2.33
tool r4 cli-b-plan-invalid c 2.165 load 2.33
# gate busy=1.2 load=2.33 waited=1s
tool r4 cli-b-timeline-desktop-output rust 2.423 load 2.33
tool r4 cli-b-timeline-desktop-output c 1.987 load 2.33
# gate busy=1.1 load=2.33 waited=1s
tool r4 cli-b-timeline-invalid-contract rust 3.813 load 2.33
tool r4 cli-b-timeline-invalid-contract c 3.556 load 2.33
# gate busy=0.9 load=2.15 waited=1s
tool r4 cli-b-timeline-missing rust 3.569 load 2.15
tool r4 cli-b-timeline-missing c 3.660 load 2.15
# gate busy=0.7 load=2.15 waited=1s
tool r4 cli-b-timeline-server rust 3.744 load 2.15
tool r4 cli-b-timeline-server c 3.428 load 2.15
# gate busy=0.8 load=2.15 waited=1s
tool r4 cli-b-timeline-unknown-option rust 3.516 load 2.15
tool r4 cli-b-timeline-unknown-option c 3.334 load 2.15
# gate busy=0.8 load=2.15 waited=1s
tool r4 cli-b-top-help rust 3.719 load 2.15
tool r4 cli-b-top-help c 3.381 load 2.15
# gate busy=1.3 load=1.97 waited=1s
tool r4 cli-b-top-lag-warn-zero rust 3.105 load 1.97
tool r4 cli-b-top-lag-warn-zero c 3.190 load 1.97
# gate busy=1.1 load=1.97 waited=1s
tool r4 cli-b-top-missing-value rust 2.655 load 1.97
tool r4 cli-b-top-missing-value c 2.090 load 1.97
# gate busy=1.6 load=1.97 waited=1s
tool r4 cli-b-top-scheme rust 3.666 load 1.97
tool r4 cli-b-top-scheme c 3.396 load 1.97
# gate busy=0.7 load=1.97 waited=1s
tool r4 cli-b-top-two-urls rust 3.560 load 1.97
tool r4 cli-b-top-two-urls c 3.487 load 1.97
# gate busy=0.9 load=1.97 waited=1s
tool r4 cli-b-top-unknown-option rust 3.847 load 1.98
tool r4 cli-b-top-unknown-option c 3.495 load 1.98
# gate busy=0.5 load=1.98 waited=1s
tool r4 cli-b-top-zero-iterations rust 3.292 load 1.98
tool r4 cli-b-top-zero-iterations c 3.379 load 1.98
# gate busy=0.7 load=1.98 waited=1s
tool r4 cli-c-help-distribution-desktop-report rust 3.044 load 1.98
tool r4 cli-c-help-distribution-desktop-report c 0.829 load 1.98
# gate busy=0.5 load=1.98 waited=1s
tool r4 cli-c-help-distribution-sign rust 3.212 load 1.98
tool r4 cli-c-help-distribution-sign c 0.797 load 1.98
# gate busy=0.2 load=1.98 waited=1s
tool r4 cli-c-help-distribution-verify rust 3.339 load 1.98
tool r4 cli-c-help-distribution-verify c 0.781 load 1.98
# gate busy=0.9 load=1.82 waited=1s
tool r4 cli-c-help-self-update rust 3.615 load 1.82
tool r4 cli-c-help-self-update c 0.808 load 1.82
# gate busy=1.0 load=1.82 waited=1s
tool r4 cli-help rust 3.451 load 1.82
tool r4 cli-help c 0.855 load 1.82
# gate busy=2.6 load=1.82 waited=1s
tool r4 cli-help-command rust 4.496 load 1.82
tool r4 cli-help-command c 0.880 load 1.82
# gate busy=2.2 load=1.82 waited=1s
tool r4 cli-help-start rust 3.545 load 1.82
tool r4 cli-help-start c 0.784 load 1.82
# gate busy=0.8 load=1.83 waited=1s
tool r4 cli-unknown-command rust 3.459 load 1.83
tool r4 cli-unknown-command c 0.855 load 1.83
# gate busy=0.9 load=1.83 waited=1s
tool r4 cli-version rust 3.694 load 1.83
tool r4 cli-version c 0.852 load 1.83
# gate busy=1.5 load=1.83 waited=1s
tool r4 cli-version-short rust 3.610 load 1.83
tool r4 cli-version-short c 0.878 load 1.83
# gate busy=1.7 load=1.83 waited=1s
tool r4 cli-a-connections rust 28.090 load 1.83
tool r4 cli-a-connections c 10.018 load 1.83
# gate busy=1.0 load=1.69 waited=1s
tool r4 cli-a-fibers rust 30.851 load 1.69
tool r4 cli-a-fibers c 10.375 load 1.69
# gate busy=1.7 load=1.69 waited=1s
tool r4 cli-a-routes rust 28.939 load 1.69
tool r4 cli-a-routes c 14.713 load 1.69
# gate busy=4.9 load=1.69 waited=1s
tool r5 cli-a-catalog-compat c 4.148 load 1.69
tool r5 cli-a-catalog-compat rust 4.358 load 1.69
# gate busy=4.5 load=1.87 waited=1s
tool r5 cli-a-catalog-compat-json c 4.428 load 1.87
tool r5 cli-a-catalog-compat-json rust 5.304 load 1.87
# gate busy=3.8 load=1.87 waited=1s
tool r5 cli-a-catalog-compat-schema c 0.894 load 1.87
tool r5 cli-a-catalog-compat-schema rust 4.084 load 1.87
# gate busy=2.2 load=1.87 waited=1s
tool r5 cli-a-catalog-json c 0.895 load 1.87
tool r5 cli-a-catalog-json rust 3.650 load 1.87
# gate busy=0.7 load=1.87 waited=1s
tool r5 cli-a-catalog-schema c 0.897 load 1.87
tool r5 cli-a-catalog-schema rust 3.671 load 1.87
# gate busy=1.1 load=1.72 waited=1s
tool r5 cli-a-catalog-usage c 3.208 load 1.72
tool r5 cli-a-catalog-usage rust 4.038 load 1.72
# gate busy=6.0 load=1.72 waited=1s
tool r5 cli-a-catalog-validate c 3.720 load 1.72
tool r5 cli-a-catalog-validate rust 4.181 load 1.72
# gate busy=5.1 load=1.72 waited=1s
tool r5 cli-a-catalog-validate-invalid c 4.118 load 1.72
tool r5 cli-a-catalog-validate-invalid rust 4.882 load 1.72
# gate busy=5.5 load=1.72 waited=1s
tool r5 cli-a-catalog-validate-json c 3.981 load 1.72
tool r5 cli-a-catalog-validate-json rust 4.167 load 1.72
# gate busy=5.7 load=1.72 waited=1s
tool r5 cli-a-clean-dry-run c 4.311 load 1.98
tool r5 cli-a-clean-dry-run rust 4.752 load 1.98
# gate busy=5.2 load=1.98 waited=1s
tool r5 cli-a-commands c 4.106 load 1.98
tool r5 cli-a-commands rust 3.934 load 1.98
# gate busy=5.4 load=1.98 waited=1s
tool r5 cli-a-commands-json c 4.615 load 1.98
tool r5 cli-a-commands-json rust 4.335 load 1.98
# gate busy=5.6 load=1.98 waited=1s
tool r5 cli-a-commands-names c 3.904 load 1.98
tool r5 cli-a-commands-names rust 4.486 load 1.98
# gate busy=1.1 load=1.98 waited=1s
tool r5 cli-a-completion-bash c 0.900 load 2.07
tool r5 cli-a-completion-bash rust 3.853 load 2.07
# gate busy=1.8 load=2.07 waited=1s
tool r5 cli-a-completion-error c 3.332 load 2.07
tool r5 cli-a-completion-error rust 3.335 load 2.07
# gate busy=1.4 load=2.07 waited=1s
tool r5 cli-a-completion-zsh c 0.926 load 2.07
tool r5 cli-a-completion-zsh rust 3.143 load 2.07
# gate busy=1.9 load=2.07 waited=1s
tool r5 cli-a-doctor-invalid-manifest c 3.317 load 2.07
tool r5 cli-a-doctor-invalid-manifest rust 3.679 load 2.07
# gate busy=1.8 load=2.07 waited=1s
tool r5 cli-a-doctor-schema c 3.515 load 2.07
tool r5 cli-a-doctor-schema rust 3.649 load 2.07
# gate busy=1.2 load=1.90 waited=1s
tool r5 cli-a-doctor-schema-alone c 3.653 load 1.90
tool r5 cli-a-doctor-schema-alone rust 2.726 load 1.90
# gate busy=0.3 load=1.90 waited=1s
tool r5 cli-a-doctor-unknown-option c 2.815 load 1.90
tool r5 cli-a-doctor-unknown-option rust 3.037 load 1.90
# gate busy=0.7 load=1.90 waited=1s
tool r5 cli-a-doctor-validate c 2.168 load 1.90
tool r5 cli-a-doctor-validate rust 2.466 load 1.90
# gate busy=0.7 load=1.90 waited=1s
tool r5 cli-a-doctor-validate-invalid c 3.264 load 1.90
tool r5 cli-a-doctor-validate-invalid rust 3.816 load 1.90
# gate busy=1.1 load=1.75 waited=1s
tool r5 cli-a-extensions c 31.342 load 1.75
tool r5 cli-a-extensions rust 74.279 load 1.75
# gate busy=1.9 load=1.75 waited=1s
tool r5 cli-a-extensions-exclusive c 3.729 load 1.75
tool r5 cli-a-extensions-exclusive rust 3.636 load 1.75
# gate busy=2.7 load=1.75 waited=1s
tool r5 cli-a-extensions-json c 36.979 load 1.93
tool r5 cli-a-extensions-json rust 68.410 load 1.93
# gate busy=0.9 load=1.93 waited=1s
tool r5 cli-a-extensions-stale c 13.007 load 1.93
tool r5 cli-a-extensions-stale rust 31.926 load 1.93
# gate busy=0.9 load=1.93 waited=1s
tool r5 cli-a-extensions-toml c 33.813 load 2.01
tool r5 cli-a-extensions-toml rust 73.782 load 2.01
# gate busy=2.1 load=2.01 waited=1s
tool r5 cli-a-info c 4.064 load 2.01
tool r5 cli-a-info rust 4.404 load 2.01
# gate busy=1.7 load=2.01 waited=1s
tool r5 cli-a-info-json c 3.580 load 2.01
tool r5 cli-a-info-json rust 3.683 load 2.01
# gate busy=4.2 load=2.33 waited=1s
tool r5 cli-a-info-outside c 4.148 load 2.33
tool r5 cli-a-info-outside rust 4.309 load 2.33
# gate busy=4.7 load=2.33 waited=1s
tool r5 cli-a-json-errors-tooling c 3.654 load 2.33
tool r5 cli-a-json-errors-tooling rust 4.544 load 2.33
# gate busy=6.4 load=2.33 waited=1s
tool r5 cli-a-packages-json c 4.686 load 2.33
tool r5 cli-a-packages-json rust 5.209 load 2.33
# gate busy=7.0 load=2.33 waited=1s
tool r5 cli-a-support-missing-target c 3.546 load 2.33
tool r5 cli-a-support-missing-target rust 4.603 load 2.33
# gate busy=6.2 load=2.33 waited=1s
tool r5 cli-a-support-unknown-option c 4.275 load 2.55
tool r5 cli-a-support-unknown-option rust 4.360 load 2.55
# gate busy=5.7 load=2.55 waited=1s
tool r5 cli-a-unknown-in-project c 3.764 load 2.55
tool r5 cli-a-unknown-in-project rust 4.311 load 2.55
# gate busy=6.0 load=2.55 waited=1s
tool r5 cli-b-apply-args c 4.236 load 2.55
tool r5 cli-b-apply-args rust 5.100 load 2.55
# gate busy=4.2 load=2.55 waited=1s
tool r5 cli-b-benchmark-bad-option c 3.369 load 2.55
tool r5 cli-b-benchmark-bad-option rust 4.106 load 2.55
# gate busy=5.1 load=2.55 waited=1s
tool r5 cli-b-benchmark-help c 4.478 load 2.82
tool r5 cli-b-benchmark-help rust 3.878 load 2.82
# gate busy=5.4 load=2.82 waited=1s
tool r5 cli-b-benchmark-missing-url c 3.975 load 2.82
tool r5 cli-b-benchmark-missing-url rust 4.428 load 2.82
# gate busy=5.4 load=2.82 waited=1s
tool r5 cli-b-benchmark-zero c 4.457 load 2.82
tool r5 cli-b-benchmark-zero rust 4.653 load 2.82
# gate busy=5.6 load=2.82 waited=1s
tool r5 cli-b-dev-directory c 3.892 load 2.82
tool r5 cli-b-dev-directory rust 4.466 load 2.82
# gate busy=5.2 load=2.82 waited=1s
tool r5 cli-b-dev-help c 4.376 load 2.82
tool r5 cli-b-dev-help rust 5.111 load 2.82
# gate busy=6.7 load=3.00 waited=1s
tool r5 cli-b-logs-help c 4.131 load 3.00
tool r5 cli-b-logs-help rust 5.173 load 3.00
# gate busy=6.2 load=3.00 waited=1s
tool r5 cli-b-logs-unknown c 4.475 load 3.00
tool r5 cli-b-logs-unknown rust 4.669 load 3.00
# gate busy=5.2 load=3.00 waited=1s
tool r5 cli-b-plan c 5.264 load 3.00
tool r5 cli-b-plan rust 5.144 load 3.00
# gate busy=7.2 load=3.00 waited=1s
tool r5 cli-b-plan-invalid c 5.014 load 3.00
tool r5 cli-b-plan-invalid rust 4.870 load 3.00
# gate busy=5.4 load=3.16 waited=1s
tool r5 cli-b-timeline-desktop-output c 4.366 load 3.16
tool r5 cli-b-timeline-desktop-output rust 5.116 load 3.16
# gate busy=6.6 load=3.16 waited=1s
tool r5 cli-b-timeline-invalid-contract c 3.823 load 3.16
tool r5 cli-b-timeline-invalid-contract rust 4.866 load 3.16
# gate busy=6.1 load=3.16 waited=1s
tool r5 cli-b-timeline-missing c 4.175 load 3.16
tool r5 cli-b-timeline-missing rust 4.256 load 3.16
# gate busy=5.8 load=3.16 waited=1s
tool r5 cli-b-timeline-server c 4.526 load 3.16
tool r5 cli-b-timeline-server rust 5.141 load 3.16
# gate busy=6.9 load=3.39 waited=1s
tool r5 cli-b-timeline-unknown-option c 4.522 load 3.39
tool r5 cli-b-timeline-unknown-option rust 5.324 load 3.39
# gate busy=6.5 load=3.39 waited=1s
tool r5 cli-b-top-help c 4.109 load 3.39
tool r5 cli-b-top-help rust 3.062 load 3.39
# gate busy=6.4 load=3.39 waited=1s
tool r5 cli-b-top-lag-warn-zero c 4.374 load 3.39
tool r5 cli-b-top-lag-warn-zero rust 4.863 load 3.39
# gate busy=6.6 load=3.39 waited=1s
tool r5 cli-b-top-missing-value c 4.402 load 3.39
tool r5 cli-b-top-missing-value rust 4.961 load 3.39
# gate busy=6.8 load=3.68 waited=1s
tool r5 cli-b-top-scheme c 4.443 load 3.68
tool r5 cli-b-top-scheme rust 4.951 load 3.68
# gate busy=6.8 load=3.68 waited=1s
tool r5 cli-b-top-two-urls c 4.539 load 3.68
tool r5 cli-b-top-two-urls rust 5.160 load 3.68
# gate busy=5.6 load=3.68 waited=1s
tool r5 cli-b-top-unknown-option c 3.722 load 3.68
tool r5 cli-b-top-unknown-option rust 4.000 load 3.68
# gate busy=4.5 load=3.68 waited=1s
tool r5 cli-b-top-zero-iterations c 3.812 load 3.68
tool r5 cli-b-top-zero-iterations rust 4.161 load 3.68
# gate busy=4.7 load=3.70 waited=1s
tool r5 cli-c-help-distribution-desktop-report c 0.925 load 3.70
tool r5 cli-c-help-distribution-desktop-report rust 4.746 load 3.70
# gate busy=4.6 load=3.70 waited=1s
tool r5 cli-c-help-distribution-sign c 0.956 load 3.70
tool r5 cli-c-help-distribution-sign rust 4.207 load 3.70
# gate busy=4.9 load=3.70 waited=1s
tool r5 cli-c-help-distribution-verify c 0.912 load 3.70
tool r5 cli-c-help-distribution-verify rust 4.507 load 3.70
# gate busy=4.6 load=3.70 waited=1s
tool r5 cli-c-help-self-update c 0.958 load 3.70
tool r5 cli-c-help-self-update rust 5.031 load 3.70
# gate busy=6.0 load=3.89 waited=1s
tool r5 cli-help c 1.005 load 3.89
tool r5 cli-help rust 5.018 load 3.89
# gate busy=5.8 load=3.89 waited=1s
tool r5 cli-help-command c 0.814 load 3.89
tool r5 cli-help-command rust 4.294 load 3.89
# gate busy=4.7 load=3.89 waited=1s
tool r5 cli-help-start c 0.852 load 3.89
tool r5 cli-help-start rust 4.219 load 3.89
# gate busy=4.6 load=3.89 waited=1s
tool r5 cli-unknown-command c 1.006 load 3.89
tool r5 cli-unknown-command rust 5.076 load 3.89
# gate busy=6.9 load=4.06 waited=1s
tool r5 cli-version c 0.930 load 4.06
tool r5 cli-version rust 4.895 load 4.06
# gate busy=6.0 load=4.06 waited=1s
tool r5 cli-version-short c 0.953 load 4.06
tool r5 cli-version-short rust 4.391 load 4.06
# gate busy=5.3 load=4.06 waited=1s
tool r5 cli-a-connections c 14.811 load 4.06
tool r5 cli-a-connections rust 37.227 load 4.06
# gate busy=5.0 load=4.06 waited=1s
tool r5 cli-a-fibers c 14.499 load 4.21
tool r5 cli-a-fibers rust 41.819 load 4.21
# gate busy=5.3 load=4.21 waited=1s
tool r5 cli-a-routes c 10.270 load 4.21
tool r5 cli-a-routes rust 33.192 load 4.21
# end 2026-12-03T05:08:39Z load 4.21 4.32 7.82
```

</details>

<details><summary>Round 2 TLS, after `9a6e6322`</summary>

```
[heavy] slot 1: /tmp/claude-1000/-home-davidbalbino-Documentos-Pushin/cbc95cc8-e834-4b66-a583-f6019e2df28b/scratchpad/bench/tlsbench.sh 5 1 4 ka,hs,h2 c=@/home/davidbalbino/Documentos/Pushin/phast-norust/c/build-pgo/bin/pam rust=@/home/davidbalbino/.local/share/pam/v2.2.27-linux-x86_64/bin/pam
# gate busy=2.0 load=6.03 waited=1s
tls r1 c w1 h1-keepalive 148063.40 424.00us 1.51ms 0 cores 2.54 load 6.11 7.64 8.57
tls r1 c w1 h1-handshake 8375.48 1.42ms 2.73ms 0 cores 2.15 load 6.34 7.66 8.57
tls r1 c w1 h2-tls 134235 - - 0 cores 1.86 load 6.34 7.66 8.57
# gate busy=2.0 load=6.34 waited=1s
tls r1 rust w1 h1-keepalive 102800.62 581.00us 1.72ms 0 cores 1.89 load 6.15 7.60 8.54
tls r1 rust w1 h1-handshake 8373.18 3.71ms 7.14ms 0 cores 1.14 load 6.06 7.56 8.53
tls r1 rust w1 h2-tls 107351 - - 0 cores 1.96 load 6.06 7.56 8.53
# gate busy=1.3 load=5.65 waited=1s
tls r1 c w4 h1-keepalive 274403.74 207.00us 358.00us 0 cores 3.83 load 5.76 7.44 8.48
tls r1 c w4 h1-handshake 10439.42 1.36ms 6.46ms 0 cores 2.86 load 5.76 7.44 8.48
tls r1 c w4 h2-tls 330948 - - 0 cores 3.85 load 5.78 7.42 8.46
# gate busy=1.2 load=5.78 waited=1s
tls r1 rust w4 h1-keepalive 226164.13 269.00us 627.00us 0 cores 7.27 load 6.20 7.48 8.48
tls r1 rust w4 h1-handshake 3948.40 5.34ms 12.99ms 0 cores 0.79 load 6.26 7.47 8.47
tls r1 rust w4 h2-tls 239449 - - 0 cores 7.64 load 6.26 7.47 8.47
# gate busy=1.2 load=6.26 waited=1s
tls r2 rust w1 h1-keepalive 106258.58 574.00us 1.02ms 0 cores 1.90 load 6.08 7.41 8.44
tls r2 rust w1 h1-handshake 7745.85 5.42ms 7.47ms 0 cores 1.11 load 6.00 7.37 8.43
tls r2 rust w1 h2-tls 105495 - - 0 cores 1.94 load 5.84 7.31 8.40
# gate busy=1.8 load=5.84 waited=1s
tls r2 c w1 h1-keepalive 150708.52 418.00us 615.00us 0 cores 2.52 load 5.77 7.28 8.38
tls r2 c w1 h1-handshake 8739.40 1.46ms 3.31ms 0 cores 2.15 load 5.77 7.28 8.38
tls r2 c w1 h2-tls 149876 - - 0 cores 1.87 load 5.87 7.27 8.38
# gate busy=1.2 load=5.87 waited=1s
tls r2 rust w4 h1-keepalive 214564.63 261.00us 1.26ms 0 cores 7.00 load 6.20 7.32 8.38
tls r2 rust w4 h1-handshake 4117.66 5.16ms 12.34ms 0 cores 0.80 load 6.18 7.29 8.37
tls r2 rust w4 h2-tls 231699 - - 0 cores 7.49 load 6.18 7.29 8.37
# gate busy=1.3 load=6.18 waited=1s
tls r2 c w4 h1-keepalive 272113.85 170.00us 429.00us 0 cores 3.85 load 6.17 7.27 8.36
tls r2 c w4 h1-handshake 10514.33 1.35ms 6.04ms 0 cores 2.91 load 6.15 7.25 8.35
tls r2 c w4 h2-tls 281273 - - 0 cores 3.86 load 6.30 7.26 8.34
# gate busy=3.1 load=6.30 waited=1s
tls r3 c w1 h1-keepalive 134470.63 420.00us 705.00us 0 cores 2.55 load 6.60 7.31 8.35
tls r3 c w1 h1-handshake 7581.61 1.76ms 4.38ms 0 cores 2.14 load 6.60 7.31 8.35
tls r3 c w1 h2-tls 143153 - - 0 cores 1.88 load 6.39 7.25 8.33
# gate busy=2.2 load=6.39 waited=1s
tls r3 rust w1 h1-keepalive 99996.56 635.00us 1.04ms 0 cores 1.88 load 6.36 7.23 8.32
tls r3 rust w1 h1-handshake 7663.25 4.83ms 8.14ms 0 cores 1.10 load 6.25 7.20 8.30
tls r3 rust w1 h2-tls 106759 - - 0 cores 1.95 load 6.25 7.20 8.30
# gate busy=1.2 load=6.25 waited=1s
tls r3 c w4 h1-keepalive 258722.71 232.00us 406.00us 0 cores 3.79 load 6.23 7.18 8.29
tls r3 c w4 h1-handshake 10422.13 1.34ms 5.91ms 0 cores 2.88 load 6.45 7.21 8.29
tls r3 c w4 h2-tls 348419 - - 0 cores 3.87 load 6.50 7.20 8.28
# gate busy=1.3 load=6.50 waited=1s
tls r3 rust w4 h1-keepalive 226867.83 277.00us 420.00us 0 cores 7.33 load 6.94 7.28 8.30
tls r3 rust w4 h1-handshake 4286.17 5.06ms 11.06ms 0 cores 0.84 load 6.94 7.28 8.30
tls r3 rust w4 h2-tls 237034 - - 0 cores 7.59 load 7.42 7.38 8.33
# gate busy=1.5 load=7.42 waited=1s
tls r4 rust w1 h1-keepalive 107167.01 580.00us 0.86ms 0 cores 1.93 load 7.15 7.32 8.30
tls r4 rust w1 h1-handshake 7709.06 5.07ms 7.76ms 0 cores 1.11 load 6.90 7.27 8.28
tls r4 rust w1 h2-tls 104570 - - 0 cores 1.95 load 6.90 7.27 8.28
# gate busy=1.3 load=6.42 waited=1s
tls r4 c w1 h1-keepalive 139239.24 455.00us 532.00us 0 cores 2.47 load 6.42 7.16 8.24
tls r4 c w1 h1-handshake 9238.11 1.41ms 2.88ms 0 cores 2.13 load 6.39 7.14 8.23
tls r4 c w1 h2-tls 149484 - - 0 cores 1.88 load 6.36 7.12 8.22
# gate busy=2.1 load=6.36 waited=1s
tls r4 rust w4 h1-keepalive 220299.83 272.00us 0.94ms 0 cores 7.08 load 6.73 7.19 8.23
tls r4 rust w4 h1-handshake 4010.16 5.28ms 12.84ms 0 cores 0.85 load 6.73 7.19 8.23
tls r4 rust w4 h2-tls 232975 - - 0 cores 7.46 load 7.39 7.32 8.27
# gate busy=4.1 load=7.39 waited=1s
tls r4 c w4 h1-keepalive 243656.96 237.00us 442.00us 0 cores 3.82 load 7.68 7.38 8.28
tls r4 c w4 h1-handshake 9487.72 1.45ms 5.87ms 0 cores 3.10 load 7.95 7.44 8.30
tls r4 c w4 h2-tls 320309 - - 0 cores 3.85 load 7.95 7.44 8.30
# gate busy=2.4 load=7.55 waited=1s
tls r5 c w1 h1-keepalive 153896.37 400.00us 663.00us 0 cores 2.56 load 7.55 7.37 8.27
tls r5 c w1 h1-handshake 8172.23 1.37ms 2.67ms 0 cores 2.11 load 7.83 7.43 8.28
tls r5 c w1 h2-tls 133026 - - 0 cores 1.86 load 7.60 7.39 8.27
# gate busy=2.2 load=7.60 waited=1s
tls r5 rust w1 h1-keepalive 104918.02 596.00us 744.00us 0 cores 1.92 load 7.47 7.36 8.25
tls r5 rust w1 h1-handshake 7856.59 4.83ms 7.76ms 0 cores 1.14 load 7.47 7.36 8.25
tls r5 rust w1 h2-tls 103102 - - 0 cores 1.95 load 7.35 7.34 8.24
# gate busy=2.3 load=7.35 waited=1s
tls r5 c w4 h1-keepalive 269480.33 204.00us 369.00us 0 cores 3.81 load 7.57 7.38 8.25
tls r5 c w4 h1-handshake 10029.67 1.39ms 5.22ms 0 cores 2.92 load 7.52 7.38 8.25
tls r5 c w4 h2-tls 286480 - - 0 cores 3.84 load 7.52 7.38 8.25
# gate busy=5.4 load=7.40 waited=1s
tls r5 rust w4 h1-keepalive 170705.57 308.00us 2.38ms 0 cores 5.30 load 7.45 7.37 8.23
tls r5 rust w4 h1-handshake 3635.38 4.71ms 11.32ms 0 cores 1.15 load 7.45 7.37 8.23
tls r5 rust w4 h2-tls 224468 - - 0 cores 7.54 load 8.05 7.49 8.27
```

</details>

<details><summary>Round 2 shared listener experiment (`shared`, not adopted) against per-worker `SO_REUSEPORT` listeners (`rp`, the default) and Rust; Laravel `lv-*` and `apps/http` `http-*` rows</summary>

```
[heavy] slot 1: /tmp/claude-1000/-home-davidbalbino/f0f3ea29-0781-4965-b74b-463c58e15081/scratchpad/shbench.sh
# gate busy=2.6 load=16.13 waited=86s
lv-w4-db r1 shared 7998.67 8.12ms 9.33ms 0 load 18.04
lv-w4-text r1 shared 11313.92 5.74ms 6.58ms 0 load 18.60
# gate busy=1.7 load=18.60 waited=1s
http-w4-text r1 shared 388370.98 163.00us 284.00us 0 load 18.39
http-w4-close r1 shared 68730.18 183.00us 0.95ms 0 load 19.80
# gate busy=2.3 load=20.74 waited=51s
lv-w8-db r1 shared 11236.06 5.55ms 6.79ms 0 load 24.45
lv-w8-text r1 shared 15298.55 4.08ms 5.25ms 0 load 24.45
# gate busy=2.4 load=31.43 waited=57s
http-w8-text r1 shared 414062.92 78.00us 437.00us 0 load 31.43
http-w8-close r1 shared 74721.47 177.00us 723.00us 0 load 30.19
# gate busy=3.2 load=21.33 waited=66s
lv-w4-db r1 rp 8127.18 7.57ms 11.31ms 0 load 21.33
lv-w4-text r1 rp 11228.44 6.53ms 7.70ms 0 load 20.42
# gate busy=2.6 load=24.17 waited=36s
http-w4-text r1 rp 396654.95 160.00us 232.00us 0 load 24.63
http-w4-close r1 rp 94298.16 206.00us 566.00us 0 load 24.82
# gate busy=3.3 load=20.21 waited=66s
lv-w8-db r1 rp 11506.07 5.70ms 7.63ms 0 load 22.60
lv-w8-text r1 rp 15485.87 4.43ms 6.14ms 0 load 23.75
# gate busy=3.3 load=9.80 waited=457s
http-w8-text r1 rp 507722.78 128.00us 2.50ms 0 load 10.22
http-w8-close r1 rp 87086.17 177.00us 737.00us 0 load 10.12
# gate busy=3.0 load=9.55 waited=6s
lv-w4-db r1 rust 7581.19 8.25ms 15.93ms 0 load 9.75
lv-w4-text r1 rust 10079.72 6.06ms 11.79ms 0 load 9.69
# gate busy=5.0 load=7.88 waited=31s
http-w4-text r1 rust 268553.88 230.00us 346.00us 0 load 8.13
http-w4-close r1 rust 89617.19 356.00us 1.01ms 0 load 8.36
# gate busy=3.4 load=7.93 waited=6s
lv-w8-db r1 rust 10280.40 5.87ms 10.92ms 0 load 8.34
lv-w8-text r1 rust 13626.69 4.42ms 8.10ms 0 load 8.63
# gate busy=2.8 load=8.68 waited=21s
http-w8-text r1 rust 273028.05 226.00us 0.85ms 0 load 9.11
http-w8-close r1 rust 83834.74 313.00us 0.86ms 0 load 9.98
# gate busy=2.6 load=9.44 waited=11s
lv-w4-db r2 rp 7965.26 8.85ms 12.34ms 0 load 9.25
lv-w4-text r2 rp 11025.68 5.60ms 7.10ms 0 load 9.23
# gate busy=3.4 load=9.23 waited=1s
http-w4-text r2 rp 331055.43 168.00us 272.00us 0 load 9.29
http-w4-close r2 rp 93133.51 211.00us 600.00us 0 load 9.27
# gate busy=3.2 load=9.27 waited=1s
lv-w8-db r2 rp 10582.83 5.45ms 11.55ms 0 load 9.40
lv-w8-text r2 rp 15193.63 4.19ms 5.59ms 0 load 10.01
# gate busy=2.9 load=10.01 waited=1s
http-w8-text r2 rp 518154.29 124.00us 219.00us 0 load 10.33
http-w8-close r2 rp 91595.99 167.00us 630.00us 0 load 10.33
# gate busy=3.8 load=9.99 waited=1s
lv-w4-db r2 rust 7480.08 8.81ms 17.74ms 0 load 9.99
lv-w4-text r2 rust 10396.95 5.70ms 11.03ms 0 load 9.83
# gate busy=3.9 load=9.83 waited=1s
http-w4-text r2 rust 194845.80 260.00us 720.00us 0 load 9.52
http-w4-close r2 rust 82419.23 439.00us 1.21ms 0 load 9.32
# gate busy=2.4 load=9.32 waited=1s
lv-w8-db r2 rust 9982.45 6.25ms 11.30ms 0 load 9.69
lv-w8-text r2 rust 13516.12 4.50ms 8.01ms 0 load 10.04
# gate busy=2.5 load=10.04 waited=1s
http-w8-text r2 rust 265298.00 234.00us 374.00us 0 load 10.35
http-w8-close r2 rust 85907.63 320.00us 1.14ms 0 load 10.01
# gate busy=3.6 load=10.01 waited=1s
lv-w4-db r2 shared 7737.09 8.27ms 9.27ms 0 load 9.93
lv-w4-text r2 shared 11060.07 6.35ms 7.64ms 0 load 9.77
# gate busy=3.4 load=9.77 waited=1s
http-w4-text r2 shared 324899.28 195.00us 249.00us 0 load 9.87
http-w4-close r2 shared 88631.55 206.00us 586.00us 0 load 9.96
# gate busy=2.6 load=9.96 waited=1s
lv-w8-db r2 shared 10587.30 7.21ms 8.85ms 0 load 10.04
lv-w8-text r2 shared 14149.32 4.61ms 5.58ms 0 load 15.49
# gate busy=2.4 load=13.79 waited=11s
http-w8-text r2 shared 467451.00 115.00us 380.00us 0 load 13.73
http-w8-close r2 shared 82205.23 163.00us 614.00us 0 load 13.51
# gate busy=2.8 load=13.51 waited=1s
lv-w4-db r3 rust 7522.44 7.84ms 14.83ms 0 load 13.15
lv-w4-text r3 rust 10323.15 6.00ms 11.80ms 0 load 12.74
# gate busy=2.5 load=12.74 waited=1s
http-w4-text r3 rust 264941.92 234.00us 344.00us 0 load 12.20
http-w4-close r3 rust 83711.90 440.00us 1.16ms 0 load 12.20
# gate busy=1.9 load=11.38 waited=1s
lv-w8-db r3 rust 10408.01 5.63ms 11.43ms 0 load 11.38
lv-w8-text r3 rust 12863.66 4.77ms 8.72ms 0 load 11.27
# gate busy=3.3 load=9.14 waited=36s
http-w8-text r3 rust 256042.71 235.00us 2.41ms 0 load 9.14
http-w8-close r3 rust 73212.74 360.00us 1.75ms 0 load 9.37
# gate busy=2.8 load=9.65 waited=61s
lv-w4-db r3 shared 7857.02 8.83ms 11.23ms 0 load 9.65
lv-w4-text r3 shared 11373.94 5.77ms 6.60ms 0 load 9.68
# gate busy=3.6 load=10.03 waited=71s
http-w4-text r3 shared 388793.16 171.00us 262.00us 0 load 10.10
http-w4-close r3 shared 92031.35 172.00us 540.00us 0 load 9.86
# gate busy=3.7 load=9.23 waited=6s
lv-w8-db r3 shared 11290.13 5.61ms 6.96ms 0 load 9.37
lv-w8-text r3 shared 15396.48 4.11ms 5.16ms 0 load 9.42
# gate busy=3.0 load=9.42 waited=1s
http-w8-text r3 shared 521910.25 114.00us 0.87ms 0 load 9.79
http-w8-close r3 shared 81526.25 167.00us 642.00us 0 load 9.88
# gate busy=3.2 load=9.88 waited=1s
lv-w4-db r3 rp 7299.97 7.87ms 20.85ms 0 load 9.89
lv-w4-text r3 rp 10213.59 4.91ms 12.47ms 0 load 10.06
# gate busy=3.7 load=8.26 waited=16s
http-w4-text r3 rp 280154.90 184.00us 519.00us 0 load 8.64
http-w4-close r3 rp 74052.77 268.00us 3.06ms 0 load 8.91
# gate busy=2.6 load=8.91 waited=1s
lv-w8-db r3 rp 10662.53 5.69ms 11.18ms 0 load 8.91
lv-w8-text r3 rp 14334.87 5.01ms 6.57ms 0 load 9.40
# gate busy=2.7 load=9.13 waited=6s
http-w8-text r3 rp 437487.84 134.00us 2.78ms 0 load 9.68
http-w8-close r3 rp 86190.55 181.00us 674.00us 0 load 9.63
# gate busy=1.7 load=9.63 waited=1s
lv-w4-db r4 shared 7872.68 8.07ms 13.38ms 0 load 9.41
lv-w4-text r4 shared 11163.86 6.01ms 6.95ms 0 load 9.41
# gate busy=3.1 load=8.98 waited=1s
http-w4-text r4 shared 377861.79 162.00us 264.00us 0 load 8.98
http-w4-close r4 shared 90012.94 170.00us 545.00us 0 load 8.90
# gate busy=3.2 load=8.43 waited=1s
lv-w8-db r4 shared 10639.30 5.95ms 7.43ms 0 load 8.43
lv-w8-text r4 shared 13956.29 4.40ms 5.80ms 0 load 9.20
# gate busy=2.9 load=9.02 waited=6s
http-w8-text r4 shared 455599.17 133.00us 364.00us 0 load 9.58
http-w8-close r4 shared 79124.89 160.00us 620.00us 0 load 9.45
# gate busy=2.2 load=8.68 waited=11s
lv-w4-db r4 rp 7668.73 7.94ms 17.73ms 0 load 8.55
lv-w4-text r4 rp 10327.56 5.66ms 10.92ms 0 load 8.50
# gate busy=3.8 load=8.14 waited=6s
http-w4-text r4 rp 350305.49 171.00us 304.00us 0 load 8.37
http-w4-close r4 rp 88432.69 237.00us 681.00us 0 load 8.34
# gate busy=3.6 load=8.34 waited=1s
lv-w8-db r4 rp 10998.82 5.82ms 8.09ms 0 load 8.63
lv-w8-text r4 rp 14888.97 3.77ms 8.14ms 0 load 9.06
# gate busy=2.5 load=8.90 waited=6s
http-w8-text r4 rp 418168.34 78.00us 200.00us 0 load 9.07
http-w8-close r4 rp 88811.90 169.00us 660.00us 0 load 8.82
# gate busy=3.1 load=8.82 waited=1s
lv-w4-db r4 rust 7513.74 7.88ms 15.58ms 0 load 8.68
lv-w4-text r4 rust 10313.48 5.97ms 11.39ms 0 load 8.78
# gate busy=3.1 load=8.16 waited=6s
http-w4-text r4 rust 257657.46 240.00us 453.00us 0 load 8.23
http-w4-close r4 rust 67895.21 506.00us 1.28ms 0 load 8.45
# gate busy=3.5 load=7.98 waited=16s
lv-w8-db r4 rust 10499.14 5.98ms 11.25ms 0 load 8.78
lv-w8-text r4 rust 12979.72 4.62ms 10.47ms 0 load 8.78
# gate busy=3.4 load=9.24 waited=21s
http-w8-text r4 rust 271509.78 226.00us 352.00us 0 load 9.54
http-w8-close r4 rust 84043.40 321.00us 1.26ms 0 load 9.54
# gate busy=3.3 load=9.10 waited=1s
lv-w4-db r5 rp 7433.52 8.60ms 14.58ms 0 load 9.10
lv-w4-text r5 rp 11193.75 5.71ms 7.64ms 0 load 9.09
# gate busy=2.2 load=9.09 waited=1s
http-w4-text r5 rp 385227.11 157.00us 339.00us 0 load 9.00
http-w4-close r5 rp 88609.02 238.00us 1.05ms 0 load 8.92
# gate busy=2.5 load=8.92 waited=1s
lv-w8-db r5 rp 10835.30 6.01ms 7.87ms 0 load 9.09
lv-w8-text r5 rp 14749.89 4.10ms 6.40ms 0 load 9.48
# gate busy=2.4 load=9.48 waited=1s
http-w8-text r5 rp 401249.12 79.00us 1.27ms 0 load 10.08
http-w8-close r5 rp 83207.83 188.00us 1.70ms 0 load 10.48
# gate busy=2.8 load=7.65 waited=46s
lv-w4-db r5 rust 7570.94 7.82ms 14.90ms 0 load 7.84
lv-w4-text r5 rust 10379.79 5.94ms 11.44ms 0 load 7.93
# gate busy=2.7 load=7.93 waited=1s
http-w4-text r5 rust 257961.49 236.00us 466.00us 0 load 7.94
http-w4-close r5 rust 72120.42 438.00us 1.21ms 0 load 7.70
# gate busy=5.1 load=7.70 waited=1s
lv-w8-db r5 rust 9873.39 6.14ms 11.90ms 0 load 8.13
lv-w8-text r5 rust 12897.79 4.77ms 9.08ms 0 load 8.52
# gate busy=3.9 load=8.52 waited=1s
http-w8-text r5 rust 242392.64 240.00us 2.76ms 0 load 9.28
http-w8-close r5 rust 81964.62 322.00us 1.09ms 0 load 9.82
# gate busy=2.5 load=9.59 waited=6s
lv-w4-db r5 shared 7946.02 9.27ms 10.95ms 0 load 9.54
lv-w4-text r5 shared 11340.23 5.80ms 6.68ms 0 load 9.54
# gate busy=1.5 load=8.94 waited=1s
http-w4-text r5 shared 322647.29 156.00us 435.00us 0 load 8.86
http-w4-close r5 shared 75082.95 327.00us 2.29ms 0 load 8.86
# gate busy=1.9 load=8.18 waited=6s
lv-w8-db r5 shared 11035.45 5.76ms 7.05ms 0 load 8.18
lv-w8-text r5 shared 14710.74 4.31ms 5.61ms 0 load 8.40
# gate busy=2.6 load=7.56 waited=6s
http-w8-text r5 shared 440914.72 109.00us 187.00us 0 load 7.56
http-w8-close r5 shared 83257.31 154.00us 589.00us 0 load 7.36
```

</details>

### Round 1

The driver scripts and the Laravel app lived in a throwaway scratch directory,
which was removed after the run. The drivers were `httpbench.sh`,
`tlsbench.sh`, `wsbench.sh` (with a small epoll C client), `scriptbench.sh`,
`toolbench.sh`, `opsbench.py`, `laravelbench.sh`, `cpuphase.sh` and
`report.py`. The lines below are their unprocessed output.

Phase times (local time, UTC-3) with the load average before and after:

```
== http before  19:53:12 up 11 days,  4:06,  2 users,  load average: 2,04, 2,65, 3,21
   after  20:09:56 up 11 days,  4:23,  2 users,  load average: 7,38, 6,16, 5,21
== tls before  20:09:56 up 11 days,  4:23,  2 users,  load average: 7,38, 6,16, 5,21
   after  20:29:22 up 11 days,  4:42,  2 users,  load average: 64,49, 77,27, 51,40
== ws before  20:29:22 up 11 days,  4:42,  2 users,  load average: 64,49, 77,27, 51,40
   after  20:32:30 up 11 days,  4:46,  2 users,  load average: 5,08, 42,08, 42,34
== scripts before  20:32:30 up 11 days,  4:46,  2 users,  load average: 5,08, 42,08, 42,34
   after  20:34:35 up 11 days,  4:48,  2 users,  load average: 2,31, 28,38, 37,26
== tools before  20:34:35 up 11 days,  4:48,  2 users,  load average: 2,31, 28,38, 37,26
   after  20:37:30 up 11 days,  4:51,  2 users,  load average: 2,71, 16,78, 31,22
== ops before  20:37:30 up 11 days,  4:51,  2 users,  load average: 2,71, 16,78, 31,22
   after  20:38:35 up 11 days,  4:52,  2 users,  load average: 2,24, 13,97, 29,27
== laravel before  20:38:35 up 11 days,  4:52,  2 users,  load average: 2,24, 13,97, 29,27
   after  20:45:52 up 11 days,  4:59,  2 users,  load average: 7,02, 8,65, 20,93
== ops before  20:50:55 up 11 days,  5:04,  2 users,  load average: 12,66, 26,21, 26,23
   after  20:52:00 up 11 days,  5:05,  2 users,  load average: 5,36, 21,41, 24,56
== laravel before  20:52:00 up 11 days,  5:05,  2 users,  load average: 5,36, 21,41, 24,56
   after  21:06:13 up 11 days,  5:19,  2 users,  load average: 10,04, 14,91, 21,95
== tls-extra before  21:06:13 up 11 days,  5:19,  2 users,  load average: 10,04, 14,91, 21,95
   after  21:08:17 up 11 days,  5:21,  2 users,  load average: 5,70, 11,52, 19,81
== cpu before  21:08:17 up 11 days,  5:21,  2 users,  load average: 5,70, 11,52, 19,81
   after  21:09:42 up 11 days,  5:23,  2 users,  load average: 4,39, 9,55, 18,38
== laravel-pam after  21:14:09 up 11 days,  5:27,  2 users,  load average: 6,77, 8,00, 15,49
```

### All 71 tooling commands

| Command | C ms | Rust (launcher) ms | Rust binary ms | C vs launcher | C vs binary |
|---|---:|---:|---:|---:|---:|
| `catalog --compat base.json candidate.json` | 4.49 | 5.29 | 3.27 | 1.18x | 0.73x |
| `catalog --compat base.json candidate.json --json` | 4.61 | 4.74 | 3.53 | 1.03x | 0.77x |
| `catalog --compat-schema` | 1.84 | 5.18 | 3.29 | 2.82x | 1.79x |
| `catalog --json` | 1.98 | 5.21 | 3.46 | 2.63x | 1.75x |
| `catalog --schema` | 1.89 | 4.72 | 2.97 | 2.49x | 1.57x |
| `catalog --json extra` | 4.44 | 5.27 | 3.13 | 1.19x | 0.70x |
| `catalog --validate base.json` | 4.48 | 5.22 | 3.41 | 1.17x | 0.76x |
| `catalog --validate bad.json` | 4.31 | 5.13 | 3.46 | 1.19x | 0.80x |
| `catalog --validate base.json --json` | 4.53 | 5.25 | 3.36 | 1.16x | 0.74x |
| `clean --dry-run` | 4.83 | 5.53 | 3.54 | 1.14x | 0.73x |
| `commands` | 4.55 | 5.56 | 3.45 | 1.22x | 0.76x |
| `commands --json` | 4.97 | 5.45 | 3.73 | 1.10x | 0.75x |
| `commands --names` | 4.75 | 5.58 | 3.55 | 1.18x | 0.75x |
| `completion bash` | 1.97 | 5.12 | 3.44 | 2.60x | 1.74x |
| `completion tcsh` | 4.55 | 5.09 | 3.35 | 1.12x | 0.74x |
| `completion zsh` | 1.90 | 5.12 | 3.31 | 2.70x | 1.74x |
| `doctor app` | 4.38 | 5.11 | 3.44 | 1.17x | 0.79x |
| `doctor --schema` | 4.68 | 5.21 | 3.42 | 1.11x | 0.73x |
| `doctor --schema .` | 4.32 | 4.94 | 3.19 | 1.14x | 0.74x |
| `doctor --bogus` | 4.66 | 4.73 | 3.36 | 1.01x | 0.72x |
| `doctor --validate report.json` | 4.57 | 5.25 | 3.42 | 1.15x | 0.75x |
| `doctor --validate inconsistent.json` | 4.21 | 4.92 | 3.45 | 1.17x | 0.82x |
| `extensions app` | 36.79 | 72.83 | 69.27 | 1.98x | 1.88x |
| `extensions --json --toml` | 4.42 | 5.29 | 3.33 | 1.20x | 0.75x |
| `extensions --no-dev --json app` | 39.98 | 72.50 | 74.76 | 1.81x | 1.87x |
| `extensions stale` | 15.96 | 34.79 | 32.62 | 2.18x | 2.04x |
| `extensions --no-dev --toml app` | 39.45 | 74.24 | 71.28 | 1.88x | 1.81x |
| `info` | 4.30 | 5.24 | 3.53 | 1.22x | 0.82x |
| `info --json` | 4.48 | 4.94 | 3.45 | 1.10x | 0.77x |
| `info` | 4.45 | 5.07 | 3.36 | 1.14x | 0.76x |
| `--json-errors info --bogus` | 3.99 | 4.78 | 2.86 | 1.20x | 0.72x |
| `packages --json` | 4.68 | 4.97 | 3.42 | 1.06x | 0.73x |
| `support nosuch` | 4.47 | 5.16 | 3.29 | 1.15x | 0.74x |
| `support --manager --bogus` | 4.28 | 4.81 | 3.30 | 1.12x | 0.77x |
| `frobnicate` | 4.25 | 5.20 | 3.64 | 1.23x | 0.86x |
| `apply pam.toml other.toml` | 4.62 | 4.85 | 3.55 | 1.05x | 0.77x |
| `benchmark http://127.0.0.1:9/ --threads 4` | 4.96 | 5.32 | 3.57 | 1.07x | 0.72x |
| `benchmark --help` | 4.60 | 4.79 | 3.30 | 1.04x | 0.72x |
| `benchmark` | 4.55 | 4.67 | 3.19 | 1.03x | 0.70x |
| `benchmark http://127.0.0.1:9/ --requests 0` | 4.30 | 5.07 | 3.30 | 1.18x | 0.77x |
| `dev app` | 4.51 | 5.49 | 3.66 | 1.22x | 0.81x |
| `dev --help` | 4.29 | 5.02 | 2.99 | 1.17x | 0.70x |
| `logs --help` | 4.64 | 5.22 | 3.36 | 1.12x | 0.72x |
| `logs ghost` | 4.68 | 5.20 | 3.54 | 1.11x | 0.76x |
| `plan` | 4.49 | 5.03 | 3.44 | 1.12x | 0.77x |
| `plan` | 4.64 | 5.21 | 3.50 | 1.12x | 0.75x |
| `timeline snapshot.json --output trace.json` | 4.46 | 5.25 | 3.52 | 1.18x | 0.79x |
| `timeline snapshot.json` | 4.24 | 5.19 | 3.27 | 1.23x | 0.77x |
| `timeline` | 4.07 | 5.09 | 3.07 | 1.25x | 0.75x |
| `timeline snapshot.json` | 4.56 | 5.27 | 3.33 | 1.16x | 0.73x |
| `timeline --help` | 4.47 | 5.10 | 3.32 | 1.14x | 0.74x |
| `top --help` | 4.53 | 5.12 | 3.36 | 1.13x | 0.74x |
| `top --lag-warn-ms 0` | 4.39 | 5.03 | 3.45 | 1.14x | 0.79x |
| `top --iterations` | 4.31 | 4.95 | 3.39 | 1.15x | 0.79x |
| `top ftp://127.0.0.1:1 --iterations 1` | 4.40 | 4.82 | 3.39 | 1.10x | 0.77x |
| `top http://127.0.0.1:1 http://127.0.0.1:2` | 4.63 | 5.17 | 3.47 | 1.12x | 0.75x |
| `top --frobnicate 1` | 4.17 | 5.05 | 3.33 | 1.21x | 0.80x |
| `top --iterations 0` | 4.37 | 5.07 | 3.34 | 1.16x | 0.76x |
| `help distribution:desktop-report` | 1.94 | 5.09 | 3.38 | 2.63x | 1.75x |
| `help distribution:sign` | 1.84 | 5.05 | 3.30 | 2.74x | 1.79x |
| `help distribution:verify` | 1.91 | 4.71 | 3.27 | 2.46x | 1.71x |
| `help self-update` | 2.09 | 5.31 | 3.56 | 2.53x | 1.70x |
| `--help` | 2.53 | 6.62 | 4.40 | 2.62x | 1.74x |
| `help` | 2.40 | 6.38 | 4.36 | 2.66x | 1.82x |
| `help start` | 2.41 | 6.18 | 4.28 | 2.57x | 1.78x |
| `frobnicate` | 2.49 | 6.31 | 4.41 | 2.53x | 1.77x |
| `--version` | 2.41 | 6.34 | 4.22 | 2.63x | 1.75x |
| `-V` | 2.34 | 6.22 | 4.32 | 2.66x | 1.84x |
| `connections server.php` | 14.45 | 35.20 | 35.38 | 2.44x | 2.45x |
| `fibers server.php` | 13.09 | 33.64 | 30.56 | 2.57x | 2.33x |
| `routes server.php` | 10.59 | 29.58 | 28.09 | 2.79x | 2.65x |

### TLS knobs experiment (static build with temporary `PAMX_*` OpenSSL knobs, 1 worker; not committed)

```
 19:28:57 up 11 days,  3:42,  2 users,  load average: 3,47, 5,12, 4,72
r1 base hs 4618.77 6.78ms 9.30ms 0 ka 71955.85 0.87ms 0.92ms 0
r1 tickets1 hs 4589.81 6.80ms 9.33ms 0 ka 72857.77 0.87ms 0.92ms 0
r1 tickets0 hs 3516.05 5.47ms 15.14ms 0 ka 72544.35 0.86ms 0.91ms 0
r1 aes128 hs 4764.64 6.57ms 9.01ms 0 ka 71904.02 0.87ms 0.92ms 0
r1 noticket hs 5041.01 6.27ms 8.80ms 0 ka 72144.50 0.87ms 0.96ms 0
r1 rust hs 8348.64 4.47ms 7.09ms 0 ka 108293.26 565.00us 0.96ms 0
r2 base hs 4516.03 6.94ms 10.03ms 0 ka 73457.51 0.86ms 0.91ms 0
r2 tickets1 hs 4626.82 7.10ms 12.98ms 0 ka 72201.07 0.85ms 0.90ms 0
r2 tickets0 hs 3659.83 5.26ms 14.56ms 0 ka 73040.21 0.86ms 0.93ms 0
r2 aes128 hs 4872.55 6.57ms 9.47ms 0 ka 77623.37 813.00us 0.87ms 0
r2 noticket hs 5093.07 6.19ms 8.80ms 0 ka 72254.96 0.87ms 0.93ms 0
r2 rust hs 8364.28 4.36ms 7.14ms 0 ka 109894.01 568.00us 704.00us 0
r3 base hs 4517.20 6.92ms 9.45ms 0 ka 72921.22 0.86ms 0.94ms 0
r3 tickets1 hs 4504.50 6.98ms 10.94ms 0 ka 73820.75 0.86ms 0.92ms 0
r3 tickets0 hs 3631.91 5.35ms 14.54ms 0 ka 72326.00 0.87ms 0.97ms 0
r3 aes128 hs 4710.99 6.63ms 9.08ms 0 ka 75106.87 833.00us 0.90ms 0
r3 noticket hs 4914.94 6.52ms 10.99ms 0 ka 72164.62 0.87ms 0.94ms 0
r3 rust hs 8574.01 4.25ms 7.00ms 0 ka 111732.84 559.00us 815.00us 0
 19:36:36 up 11 days,  3:50,  2 users,  load average: 3,80, 3,34, 3,89

[exited with code 0]
```

### Streaming fix A/B (1 worker; `old` = before `9fa57072`)

```
r1 old stream 382.01 161.12ms 163.34ms 0 json 96437.27 659.00us 716.00us 0
r1 new stream 464.56 134.26ms 172.54ms 0 json 75602.42 749.00us 1.21ms 0
r1 rust stream 351.24 176.43ms 229.82ms 0 json 56637.17 0.96ms 2.19ms 0
r2 old stream 339.57 177.43ms 187.13ms 0 json 90647.92 699.00us 0.91ms 0
r2 new stream 616.87 101.95ms 106.09ms 0 json 96770.60 647.00us 727.00us 0
r2 rust stream 507.85 121.94ms 146.56ms 0 json 64548.58 0.94ms 1.55ms 0
r3 old stream 361.19 170.89ms 190.09ms 0 json 91929.92 685.00us 772.00us 0
r3 new stream 615.12 102.73ms 105.73ms 0 json 91428.14 697.00us 736.00us 0
r3 rust stream 497.73 123.64ms 157.98ms 0 json 64683.09 0.95ms 1.56ms 0
```

### Raw benchmark lines

<details><summary>HTTP/1.1 (<code>http.out</code>)</summary>

```
# start 2026-12-02T22:53:12Z load 2.04 2.65 3.21
http r1 c w1 text 116977.38 544.00us 593.00us 0 load 1.95 2.62 3.20
http r1 c w1 json 106222.95 593.00us 0.90ms 0 load 1.96 2.61 3.19
http r1 c w1 route 101428.72 627.00us 682.00us 0 load 2.04 2.62 3.19
http r1 c w1 tpl 57693.03 1.11ms 1.16ms 0 load 2.04 2.61 3.18
http r1 c w1 upload 20495.25 3.09ms 3.39ms 0 load 2.11 2.62 3.18
http r1 c w1 large 1585.92 40.02ms 42.53ms 0 load 2.11 2.62 3.18
http r1 c w1 stream 658.76 94.22ms 95.11ms 0 load 2.03 2.59 3.17
http r1 c w1 close 59448.64 0.99ms 1.74ms 0 load 2.26 2.63 3.18
http r1 c w4 text 322751.18 190.00us 331.00us 0 load 2.96 2.77 3.22
http r1 c w4 json 326382.33 165.00us 327.00us 0 load 4.09 3.00 3.30
http r1 c w4 route 316825.96 182.00us 361.00us 0 load 4.40 3.09 3.32
http r1 c w4 tpl 199044.82 322.00us 590.00us 0 load 4.61 3.15 3.34
http r1 c w4 upload 66389.97 0.98ms 1.25ms 0 load 4.61 3.15 3.34
http r1 c w4 large 5225.44 12.96ms 17.93ms 0 load 4.64 3.18 3.35
http r1 c w4 stream 2393.68 24.81ms 35.49ms 0 load 4.67 3.21 3.36
http r1 c w4 close 94933.70 184.00us 537.00us 0 load 4.78 3.26 3.38
http r1 c w8 text 403613.80 75.00us 166.00us 0 load 4.87 3.31 3.39
http r1 c w8 json 507852.66 124.00us 235.00us 0 load 5.29 3.42 3.43
http r1 c w8 route 435792.40 105.00us 1.15ms 0 load 5.29 3.42 3.43
http r1 c w8 tpl 245954.38 269.00us 421.00us 0 load 5.50 3.49 3.45
http r1 c w8 upload 83560.19 736.00us 1.52ms 0 load 5.78 3.59 3.48
http r1 c w8 large 4863.19 9.83ms 26.52ms 0 load 5.96 3.66 3.51
http r1 c w8 stream 2534.44 26.63ms 36.39ms 0 load 6.12 3.73 3.53
http r1 c w8 close 93712.30 156.00us 523.00us 0 load 6.44 3.84 3.57
http r1 r w1 text 74812.90 825.00us 1.35ms 0 load 6.44 3.84 3.57
http r1 r w1 json 69507.97 0.89ms 1.47ms 0 load 6.00 3.79 3.55
http r1 r w1 route 66356.91 0.93ms 1.52ms 0 load 5.60 3.74 3.54
http r1 r w1 tpl 45494.49 1.35ms 2.35ms 0 load 5.39 3.73 3.53
http r1 r w1 upload 17329.97 3.58ms 4.57ms 0 load 5.04 3.68 3.52
http r1 r w1 large 956.83 62.43ms 112.70ms 0 load 4.80 3.66 3.51
http r1 r w1 stream 573.32 108.46ms 137.50ms 0 load 4.80 3.66 3.51
http r1 r w1 close 45236.41 1.29ms 1.87ms 0 load 4.65 3.64 3.51
http r1 r w4 text 249787.53 228.00us 558.00us 0 load 4.68 3.67 3.52
http r1 r w4 json 249300.52 251.00us 397.00us 0 load 4.71 3.69 3.53
http r1 r w4 route 235685.50 278.00us 462.00us 0 load 4.73 3.71 3.53
http r1 r w4 tpl 162201.95 362.00us 783.00us 0 load 4.83 3.75 3.55
http r1 r w4 upload 51156.62 1.25ms 1.95ms 0 load 4.83 3.75 3.55
http r1 r w4 large 3133.82 19.76ms 28.34ms 0 load 4.76 3.75 3.55
http r1 r w4 stream 2107.50 27.47ms 41.69ms 0 load 4.86 3.79 3.56
http r1 r w4 close 87912.00 325.00us 6.85ms 0 load 4.79 3.80 3.57
http r1 r w8 text 263405.37 229.00us 456.00us 0 load 5.21 3.90 3.60
http r1 r w8 json 242255.51 262.00us 461.00us 0 load 5.52 3.98 3.63
http r1 r w8 route 229765.23 239.00us 689.00us 0 load 5.87 4.08 3.66
http r1 r w8 tpl 165247.41 354.00us 770.00us 0 load 5.87 4.08 3.66
http r1 r w8 upload 54591.01 1.13ms 2.53ms 0 load 6.12 4.17 3.69
http r1 r w8 large 3618.36 17.10ms 27.28ms 0 load 6.28 4.23 3.72
http r1 r w8 stream 2307.66 22.23ms 46.90ms 0 load 6.41 4.29 3.74
http r1 r w8 close 87535.87 302.00us 727.00us 0 load 6.70 4.39 3.77
http r2 r w1 text 66983.74 0.92ms 1.50ms 0 load 6.32 4.35 3.76
http r2 r w1 json 62558.25 0.98ms 1.62ms 0 load 6.32 4.35 3.76
http r2 r w1 route 60681.80 1.02ms 1.69ms 0 load 5.98 4.31 3.75
http r2 r w1 tpl 42156.09 1.46ms 2.55ms 0 load 5.58 4.25 3.74
http r2 r w1 upload 17037.72 3.63ms 4.58ms 0 load 5.29 4.22 3.73
http r2 r w1 large 961.99 63.23ms 118.04ms 0 load 4.95 4.16 3.71
http r2 r w1 stream 544.99 113.14ms 143.42ms 0 load 4.95 4.16 3.71
http r2 r w1 close 42139.09 1.37ms 1.92ms 0 load 4.79 4.14 3.71
http r2 r w4 text 268998.93 229.00us 330.00us 0 load 5.05 4.21 3.73
http r2 r w4 json 243981.70 248.00us 446.00us 0 load 5.05 4.22 3.74
http r2 r w4 route 233236.44 265.00us 415.00us 0 load 5.20 4.27 3.76
http r2 r w4 tpl 161346.85 375.00us 654.00us 0 load 5.59 4.36 3.79
http r2 r w4 upload 51138.17 1.18ms 1.95ms 0 load 5.54 4.37 3.80
http r2 r w4 large 3168.13 19.77ms 25.57ms 0 load 5.54 4.37 3.80
http r2 r w4 stream 2129.35 28.95ms 38.80ms 0 load 5.50 4.38 3.81
http r2 r w4 close 89345.05 333.00us 1.54ms 0 load 5.54 4.41 3.82
http r2 r w8 text 264998.73 223.00us 530.00us 0 load 5.81 4.49 3.85
http r2 r w8 json 245189.24 256.00us 465.00us 0 load 6.07 4.56 3.87
http r2 r w8 route 235220.58 259.00us 530.00us 0 load 6.30 4.64 3.90
http r2 r w8 tpl 166303.03 356.00us 738.00us 0 load 6.30 4.64 3.90
http r2 r w8 upload 55191.25 1.14ms 2.22ms 0 load 6.84 4.78 3.95
http r2 r w8 large 3514.64 17.06ms 29.83ms 0 load 6.61 4.76 3.95
http r2 r w8 stream 2179.88 26.21ms 48.68ms 0 load 7.04 4.88 4.00
http r2 r w8 close 73666.39 435.00us 2.43ms 0 load 7.28 4.97 4.03
http r2 c w1 text 107967.46 585.00us 735.00us 0 load 7.42 5.04 4.05
http r2 c w1 json 99772.26 629.00us 718.00us 0 load 7.31 5.05 4.07
http r2 c w1 route 93578.43 675.00us 756.00us 0 load 7.31 5.05 4.07
http r2 c w1 tpl 54825.18 1.16ms 1.31ms 0 load 7.04 5.03 4.06
http r2 c w1 upload 19565.60 3.21ms 10.56ms 0 load 6.72 5.00 4.06
http r2 c w1 large 1505.90 41.25ms 49.46ms 0 load 6.42 4.97 4.05
http r2 c w1 stream 593.57 105.33ms 128.23ms 0 load 6.31 4.97 4.06
http r2 c w1 close 51951.20 1.12ms 2.18ms 0 load 6.31 4.97 4.06
http r2 c w4 text 381175.96 145.00us 312.00us 0 load 6.12 4.95 4.06
http r2 c w4 json 376862.94 179.00us 297.00us 0 load 6.19 4.99 4.07
http r2 c w4 route 308053.24 200.00us 308.00us 0 load 6.42 5.05 4.10
http r2 c w4 tpl 190313.26 317.00us 537.00us 0 load 6.30 5.05 4.11
http r2 c w4 upload 64474.08 1.00ms 1.45ms 0 load 6.44 5.10 4.13
http r2 c w4 large 5237.85 11.82ms 14.56ms 0 load 6.44 5.10 4.13
http r2 c w4 stream 2430.58 25.29ms 30.46ms 0 load 6.24 5.08 4.13
http r2 c w4 close 93305.77 183.00us 540.00us 0 load 6.14 5.08 4.13
http r2 c w8 text 492376.25 82.00us 213.00us 0 load 6.45 5.16 4.16
http r2 c w8 json 489859.66 125.00us 167.00us 0 load 6.74 5.24 4.19
http r2 c w8 route 475442.98 114.00us 215.00us 0 load 7.08 5.34 4.23
http r2 c w8 tpl 246286.98 238.00us 381.00us 0 load 7.31 5.42 4.26
http r2 c w8 upload 85462.41 752.00us 1.33ms 0 load 7.31 5.42 4.26
http r2 c w8 large 4785.95 12.26ms 18.67ms 0 load 7.45 5.48 4.29
http r2 c w8 stream 2557.42 24.01ms 33.22ms 0 load 7.57 5.54 4.31
http r2 c w8 close 92633.83 157.00us 525.00us 0 load 7.29 5.51 4.31
http r3 c w1 text 113504.62 562.00us 589.00us 0 load 6.86 5.45 4.30
http r3 c w1 json 103783.84 606.00us 1.08ms 0 load 6.47 5.39 4.29
http r3 c w1 route 99606.89 641.00us 671.00us 0 load 6.47 5.39 4.29
http r3 c w1 tpl 57126.26 1.12ms 1.16ms 0 load 6.11 5.34 4.27
http r3 c w1 upload 20648.85 3.09ms 3.28ms 0 load 5.79 5.28 4.26
http r3 c w1 large 1572.11 39.78ms 57.50ms 0 load 5.40 5.21 4.24
http r3 c w1 stream 659.07 95.94ms 98.36ms 0 load 5.05 5.14 4.23
http r3 c w1 close 61570.39 0.99ms 1.15ms 0 load 4.88 5.10 4.22
http r3 c w4 text 434142.67 134.00us 194.00us 0 load 4.88 5.10 4.22
http r3 c w4 json 386655.78 147.00us 252.00us 0 load 4.89 5.10 4.22
http r3 c w4 route 366073.62 167.00us 255.00us 0 load 4.98 5.12 4.23
http r3 c w4 tpl 207891.50 262.00us 462.00us 0 load 4.98 5.11 4.24
http r3 c w4 upload 67011.79 0.94ms 1.46ms 0 load 5.07 5.13 4.25
http r3 c w4 large 5280.52 12.77ms 15.44ms 0 load 5.14 5.14 4.26
http r3 c w4 stream 2419.96 22.12ms 40.81ms 0 load 5.14 5.14 4.26
http r3 c w4 close 93801.81 179.00us 538.00us 0 load 5.37 5.19 4.28
http r3 c w8 text 531139.94 94.00us 222.00us 0 load 5.42 5.21 4.29
http r3 c w8 json 503439.33 114.00us 179.00us 0 load 5.79 5.29 4.32
http r3 c w8 route 385900.47 77.00us 172.00us 0 load 6.04 5.35 4.34
http r3 c w8 tpl 247759.05 225.00us 442.00us 0 load 6.36 5.43 4.37
http r3 c w8 upload 84667.90 836.00us 1.07ms 0 load 6.57 5.48 4.40
http r3 c w8 large 4807.66 12.67ms 26.87ms 0 load 6.57 5.48 4.40
http r3 c w8 stream 2567.96 23.56ms 36.13ms 0 load 6.69 5.53 4.42
http r3 c w8 close 92893.73 158.00us 523.00us 0 load 6.31 5.47 4.40
http r3 r w1 text 67390.54 0.91ms 1.49ms 0 load 5.89 5.39 4.39
http r3 r w1 json 62423.23 0.99ms 1.62ms 0 load 5.57 5.34 4.37
http r3 r w1 route 60547.91 1.02ms 1.69ms 0 load 5.57 5.34 4.37
http r3 r w1 tpl 45146.72 1.36ms 2.34ms 0 load 5.21 5.27 4.35
http r3 r w1 upload 17701.68 3.49ms 4.45ms 0 load 5.03 5.23 4.35
http r3 r w1 large 1061.80 56.62ms 89.30ms 0 load 4.71 5.16 4.33
http r3 r w1 stream 572.00 108.67ms 137.37ms 0 load 4.41 5.09 4.31
http r3 r w1 close 44893.05 1.30ms 1.77ms 0 load 4.14 5.02 4.29
http r3 r w4 text 266056.85 225.00us 453.00us 0 load 4.13 5.00 4.29
http r3 r w4 json 247205.53 247.00us 414.00us 0 load 4.13 5.00 4.29
http r3 r w4 route 234760.69 262.00us 432.00us 0 load 4.36 5.04 4.31
http r3 r w4 tpl 161047.50 380.00us 629.00us 0 load 4.41 5.03 4.31
http r3 r w4 upload 48827.11 1.23ms 2.31ms 0 load 4.78 5.10 4.33
http r3 r w4 large 3078.51 21.65ms 24.60ms 0 load 4.87 5.12 4.34
http r3 r w4 stream 1993.56 39.19ms 72.01ms 0 load 4.87 5.12 4.34
http r3 r w4 close 81872.57 396.00us 1.58ms 0 load 4.88 5.11 4.35
http r3 r w8 text 258929.15 248.00us 416.00us 0 load 5.29 5.20 4.38
http r3 r w8 json 238756.66 241.00us 535.00us 0 load 5.75 5.29 4.41
http r3 r w8 route 220704.46 264.00us 2.85ms 0 load 5.93 5.34 4.43
http r3 r w8 tpl 163851.13 354.00us 811.00us 0 load 6.18 5.40 4.46
http r3 r w8 upload 46396.44 1.28ms 4.37ms 0 load 6.80 5.54 4.51
http r3 r w8 large 3286.96 19.22ms 28.76ms 0 load 6.80 5.54 4.51
http r3 r w8 stream 2123.73 28.33ms 49.94ms 0 load 7.54 5.72 4.57
http r3 r w8 close 65358.15 517.00us 2.19ms 0 load 8.14 5.87 4.63
http r4 r w1 text 65628.85 0.94ms 1.54ms 0 load 7.89 5.85 4.63
http r4 r w1 json 61423.87 1.00ms 1.64ms 0 load 7.66 5.84 4.63
http r4 r w1 route 59848.18 1.02ms 1.70ms 0 load 7.20 5.78 4.62
http r4 r w1 tpl 42559.20 1.44ms 2.49ms 0 load 7.20 5.78 4.62
http r4 r w1 upload 13235.60 4.67ms 6.25ms 0 load 7.03 5.76 4.62
http r4 r w1 large 825.92 72.68ms 134.25ms 0 load 6.94 5.77 4.63
http r4 r w1 stream 491.04 125.42ms 151.40ms 0 load 6.87 5.77 4.64
http r4 r w1 close 38361.15 1.47ms 2.40ms 0 load 6.96 5.81 4.66
http r4 r w4 text 220436.43 248.00us 0.92ms 0 load 6.88 5.81 4.66
http r4 r w4 json 234285.21 265.00us 417.00us 0 load 6.88 5.81 4.66
http r4 r w4 route 224613.95 273.00us 464.00us 0 load 6.73 5.80 4.66
http r4 r w4 tpl 156792.74 356.00us 0.89ms 0 load 6.67 5.80 4.67
http r4 r w4 upload 50188.05 1.22ms 2.09ms 0 load 6.46 5.77 4.67
http r4 r w4 large 3015.76 18.41ms 33.43ms 0 load 6.66 5.83 4.69
http r4 r w4 stream 2074.98 30.93ms 36.56ms 0 load 6.66 5.83 4.69
http r4 r w4 close 81844.43 446.00us 10.64ms 0 load 6.93 5.89 4.72
http r4 r w8 text 249051.67 238.00us 1.49ms 0 load 7.17 5.96 4.75
http r4 r w8 json 227028.96 243.00us 2.35ms 0 load 7.64 6.08 4.79
http r4 r w8 route 213523.56 287.00us 2.42ms 0 load 8.07 6.20 4.84
http r4 r w8 tpl 150159.55 381.00us 1.81ms 0 load 8.71 6.36 4.90
http r4 r w8 upload 50204.90 1.25ms 2.32ms 0 load 9.05 6.47 4.94
http r4 r w8 large 3381.49 17.71ms 25.29ms 0 load 9.05 6.47 4.94
http r4 r w8 stream 2253.07 25.62ms 45.71ms 0 load 9.21 6.54 4.97
http r4 r w8 close 83442.64 323.00us 808.00us 0 load 9.27 6.60 5.00
http r4 c w1 text 112257.12 569.00us 619.00us 0 load 8.77 6.54 4.99
http r4 c w1 json 104789.74 608.00us 638.00us 0 load 8.31 6.48 4.98
http r4 c w1 route 98701.77 644.00us 707.00us 0 load 8.12 6.47 4.99
http r4 c w1 tpl 51283.27 1.24ms 1.77ms 0 load 8.12 6.47 4.99
http r4 c w1 upload 17719.34 3.51ms 6.22ms 0 load 7.95 6.47 4.99
http r4 c w1 large 1487.27 42.94ms 45.53ms 0 load 7.47 6.39 4.98
http r4 c w1 stream 616.51 101.55ms 106.73ms 0 load 7.04 6.32 4.96
http r4 c w1 close 56561.71 1.08ms 1.25ms 0 load 6.71 6.26 4.95
http r4 c w4 text 386692.13 144.00us 286.00us 0 load 6.74 6.28 4.96
http r4 c w4 json 377647.31 181.00us 351.00us 0 load 6.74 6.28 4.96
http r4 c w4 route 321740.72 201.00us 356.00us 0 load 6.76 6.29 4.97
http r4 c w4 tpl 204773.41 289.00us 480.00us 0 load 6.70 6.28 4.98
http r4 c w4 upload 67128.29 0.88ms 1.29ms 0 load 6.56 6.26 4.98
http r4 c w4 large 5129.50 13.01ms 16.10ms 0 load 6.52 6.26 4.98
http r4 c w4 stream 2404.86 26.15ms 31.10ms 0 load 6.55 6.27 4.99
http r4 c w4 close 92314.85 186.00us 551.00us 0 load 6.55 6.27 4.99
http r4 c w8 text 424009.30 111.00us 2.49ms 0 load 6.91 6.35 5.03
http r4 c w8 json 379979.00 124.00us 2.96ms 0 load 7.32 6.44 5.06
http r4 c w8 route 410712.38 132.00us 1.51ms 0 load 7.53 6.50 5.09
http r4 c w8 tpl 241910.73 230.00us 446.00us 0 load 7.65 6.54 5.11
http r4 c w8 upload 81879.68 725.00us 1.68ms 0 load 8.00 6.63 5.15
http r4 c w8 large 4610.34 12.84ms 20.26ms 0 load 8.00 6.63 5.15
http r4 c w8 stream 2451.89 25.57ms 36.17ms 0 load 8.40 6.74 5.19
http r4 c w8 close 90161.12 172.00us 773.00us 0 load 7.89 6.66 5.17
http r5 c w1 text 113681.00 560.00us 598.00us 0 load 7.42 6.58 5.16
http r5 c w1 json 105296.80 606.00us 640.00us 0 load 6.90 6.49 5.14
http r5 c w1 route 99584.43 640.00us 678.00us 0 load 6.43 6.40 5.11
http r5 c w1 tpl 56767.25 1.12ms 1.17ms 0 load 5.99 6.31 5.09
http r5 c w1 upload 20319.94 3.14ms 3.34ms 0 load 5.99 6.31 5.09
http r5 c w1 large 1581.07 39.89ms 42.31ms 0 load 5.59 6.22 5.07
http r5 c w1 stream 650.39 96.09ms 99.74ms 0 load 5.31 6.15 5.05
http r5 c w1 close 61468.19 0.99ms 1.19ms 0 load 5.12 6.10 5.04
http r5 c w4 text 435892.59 136.00us 226.00us 0 load 5.19 6.10 5.05
http r5 c w4 json 407966.27 150.00us 228.00us 0 load 5.26 6.09 5.05
http r5 c w4 route 379311.64 167.00us 205.00us 0 load 5.26 6.09 5.05
http r5 c w4 tpl 208443.30 322.00us 383.00us 0 load 5.32 6.09 5.06
http r5 c w4 upload 65769.06 0.97ms 1.26ms 0 load 5.29 6.07 5.06
http r5 c w4 large 5141.90 12.02ms 18.08ms 0 load 5.35 6.07 5.06
http r5 c w4 stream 2436.43 27.30ms 37.19ms 0 load 5.32 6.05 5.06
http r5 c w4 close 94440.76 187.00us 544.00us 0 load 5.32 6.05 5.06
http r5 c w8 text 545249.98 110.00us 163.00us 0 load 4.89 5.95 5.03
http r5 c w8 json 417299.08 82.00us 198.00us 0 load 5.30 6.02 5.06
http r5 c w8 route 445418.94 126.00us 221.00us 0 load 5.60 6.07 5.08
http r5 c w8 tpl 246167.09 256.00us 397.00us 0 load 5.95 6.14 5.11
http r5 c w8 upload 84946.72 707.00us 1.24ms 0 load 6.12 6.17 5.12
http r5 c w8 large 4827.08 13.69ms 18.52ms 0 load 6.12 6.17 5.12
http r5 c w8 stream 2563.27 22.48ms 33.46ms 0 load 6.43 6.23 5.15
http r5 c w8 close 92965.68 156.00us 530.00us 0 load 5.99 6.14 5.13
http r5 r w1 text 71039.82 0.86ms 1.44ms 0 load 5.67 6.08 5.11
http r5 r w1 json 66823.53 0.91ms 1.54ms 0 load 5.30 5.99 5.09
http r5 r w1 route 59662.13 1.02ms 1.72ms 0 load 5.03 5.93 5.07
http r5 r w1 tpl 42691.08 1.44ms 2.50ms 0 load 4.71 5.84 5.05
http r5 r w1 upload 17031.05 3.63ms 4.63ms 0 load 4.71 5.84 5.05
http r5 r w1 large 949.31 62.58ms 112.74ms 0 load 4.49 5.78 5.03
http r5 r w1 stream 543.82 113.90ms 143.82ms 0 load 4.21 5.70 5.01
http r5 r w1 close 42358.77 1.37ms 1.89ms 0 load 3.96 5.62 4.99
http r5 r w4 text 270251.63 229.00us 365.00us 0 load 4.04 5.61 4.99
http r5 r w4 json 248380.83 254.00us 457.00us 0 load 4.20 5.62 5.00
http r5 r w4 route 236964.46 257.00us 415.00us 0 load 4.20 5.62 5.00
http r5 r w4 tpl 162828.88 360.00us 768.00us 0 load 4.26 5.61 5.00
http r5 r w4 upload 50488.38 1.23ms 2.10ms 0 load 4.32 5.60 5.00
http r5 r w4 large 3173.84 16.06ms 30.59ms 0 load 4.38 5.59 5.00
http r5 r w4 stream 2089.39 29.70ms 37.71ms 0 load 4.35 5.56 4.99
http r5 r w4 close 86843.06 333.00us 7.80ms 0 load 4.35 5.56 4.99
http r5 r w8 text 252419.63 240.00us 1.02ms 0 load 4.00 5.47 4.97
http r5 r w8 json 241513.16 251.00us 433.00us 0 load 4.80 5.61 5.01
http r5 r w8 route 226655.53 283.00us 532.00us 0 load 5.22 5.68 5.04
http r5 r w8 tpl 161176.71 390.00us 674.00us 0 load 5.84 5.80 5.08
http r5 r w8 upload 53394.75 1.09ms 2.56ms 0 load 6.89 6.02 5.16
http r5 r w8 large 3513.66 17.15ms 29.30ms 0 load 7.06 6.07 5.18
http r5 r w8 stream 2234.23 27.41ms 44.58ms 0 load 7.06 6.07 5.18
http r5 r w8 close 80628.12 339.00us 1.20ms 0 load 7.38 6.16 5.21
# end 2026-12-02T23:09:56Z load 7.38 6.16 5.21
```

</details>

<details><summary>TLS / HTTP/2 (<code>tls.out</code>)</summary>

```
# start 2026-12-02T23:09:56Z load 7.38 6.16 5.21
tls r1 c w1 h1-keepalive 80559.77 784.00us 847.00us 0 load 7.03 6.10 5.20
tls r1 c w1 h1-handshake 4456.22 7.34ms 13.45ms 0 load 6.86 6.08 5.20
tls r1 c w1 h2-tls 79617 - - 0 load 6.86 6.08 5.20
tls r1 c w1 h2c 104566 - - 0 load 6.47 6.02 5.18
tls r1 c w4 h1-keepalive 284960.35 207.00us 392.00us 0 load 6.76 6.08 5.21
tls r1 c w4 h1-handshake 3648.16 3.83ms 11.90ms 0 load 6.70 6.08 5.21
tls r1 c w4 h2-tls 286631 - - 0 load 6.72 6.10 5.22
tls r1 c w4 h2c 380917 - - 0 load 6.72 6.10 5.22
tls r1 r w1 h1-keepalive 110224.74 562.00us 1.03ms 0 load 6.66 6.09 5.23
tls r1 r w1 h1-handshake 9068.25 4.14ms 6.65ms 0 load 6.45 6.06 5.22
tls r1 r w1 h2-tls 115036 - - 0 load 6.25 6.02 5.21
tls r1 r w1 h2c 84114 - - 0 load 5.83 5.94 5.19
tls r1 r w4 h1-keepalive 217328.06 255.00us 2.30ms 0 load 5.83 5.94 5.19
tls r1 r w4 h1-handshake 3885.38 3.86ms 10.38ms 0 load 5.93 5.96 5.20
tls r1 r w4 h2-tls 245187 - - 0 load 6.33 6.04 5.23
tls r1 r w4 h2c 325745 - - 0 load 6.23 6.03 5.23
tls r2 r w1 h1-keepalive 114604.41 540.00us 0.86ms 0 load 6.05 5.99 5.22
tls r2 r w1 h1-handshake 8522.59 4.68ms 6.91ms 0 load 6.05 5.99 5.22
tls r2 r w1 h2-tls 111975 - - 0 load 6.36 6.06 5.25
tls r2 r w1 h2c 89346 - - 0 load 6.01 5.99 5.23
tls r2 r w4 h1-keepalive 246972.90 233.00us 752.00us 0 load 6.49 6.09 5.27
tls r2 r w4 h1-handshake 4302.89 5.17ms 10.85ms 0 load 6.49 6.09 5.27
tls r2 r w4 h2-tls 247608 - - 0 load 6.77 6.16 5.29
tls r2 r w4 h2c 329684 - - 0 load 6.55 6.12 5.29
tls r2 c w1 h1-keepalive 78341.40 810.00us 0.90ms 0 load 6.19 6.05 5.27
tls r2 c w1 h1-handshake 4107.78 7.67ms 10.62ms 0 load 6.19 6.05 5.27
tls r2 c w1 h2-tls 78747 - - 0 load 5.85 5.98 5.25
tls r2 c w1 h2c 110470 - - 0 load 5.54 5.92 5.23
tls r2 c w4 h1-keepalive 291971.05 201.00us 398.00us 0 load 5.58 5.92 5.24
tls r2 c w4 h1-handshake 4324.03 3.46ms 6.61ms 0 load 5.61 5.92 5.24
tls r2 c w4 h2-tls 343053 - - 0 load 5.61 5.92 5.24
tls r2 c w4 h2c 404947 - - 0 load 5.72 5.94 5.25
tls r3 c w1 h1-keepalive 79231.19 793.00us 0.90ms 0 load 5.51 5.89 5.24
tls r3 c w1 h1-handshake 4761.07 6.62ms 9.55ms 0 load 5.39 5.86 5.23
tls r3 c w1 h2-tls 83969 - - 0 load 5.39 5.86 5.23
tls r3 c w1 h2c 111449 - - 0 load 5.11 5.79 5.21
tls r3 c w4 h1-keepalive 272743.43 213.00us 303.00us 0 load 5.27 5.81 5.22
tls r3 c w4 h1-handshake 4339.18 3.43ms 6.65ms 0 load 5.16 5.78 5.22
tls r3 c w4 h2-tls 323258 - - 0 load 5.15 5.77 5.22
tls r3 c w4 h2c 410965 - - 0 load 5.15 5.77 5.22
tls r3 r w1 h1-keepalive 116198.64 544.00us 596.00us 0 load 5.06 5.74 5.21
tls r3 r w1 h1-handshake 8623.01 4.52ms 6.85ms 0 load 4.89 5.69 5.20
tls r3 r w1 h2-tls 117681 - - 0 load 4.74 5.65 5.18
tls r3 r w1 h2c 86400 - - 0 load 4.74 5.65 5.18
tls r3 r w4 h1-keepalive 188409.05 292.00us 2.30ms 0 load 4.76 5.64 5.18
tls r3 r w4 h1-handshake 4155.31 5.19ms 10.84ms 0 load 4.78 5.63 5.18
tls r3 r w4 h2-tls 247089 - - 0 load 5.28 5.72 5.21
tls r3 r w4 h2c 325030 - - 0 load 5.18 5.69 5.21
tls r4 r w1 h1-keepalive 110392.96 572.00us 623.00us 0 load 5.18 5.69 5.21
tls r4 r w1 h1-handshake 9248.70 4.28ms 6.31ms 0 load 5.00 5.64 5.19
tls r4 r w1 h2-tls 117502 - - 0 load 4.92 5.62 5.19
tls r4 r w1 h2c 89524 - - 0 load 4.61 5.54 5.16
tls r4 r w4 h1-keepalive 238289.57 271.00us 594.00us 0 load 4.96 5.60 5.18
tls r4 r w4 h1-handshake 4386.53 4.98ms 10.64ms 0 load 4.96 5.60 5.18
tls r4 r w4 h2-tls 249665 - - 0 load 5.36 5.67 5.21
tls r4 r w4 h2c 327767 - - 0 load 5.25 5.64 5.20
tls r4 c w1 h1-keepalive 78579.74 804.00us 0.88ms 0 load 5.15 5.62 5.20
tls r4 c w1 h1-handshake 4285.38 8.14ms 14.75ms 0 load 5.15 5.62 5.20
tls r4 c w1 h2-tls 81307 - - 0 load 4.90 5.56 5.18
tls r4 c w1 h2c 105023 - - 0 load 4.83 5.53 5.17
tls r4 c w4 h1-keepalive 314672.48 184.00us 345.00us 0 load 4.84 5.52 5.17
tls r4 c w4 h1-handshake 4201.28 3.56ms 6.57ms 0 load 4.84 5.52 5.17
tls r4 c w4 h2-tls 265870 - - 0 load 5.02 5.55 5.18
tls r4 c w4 h2c 334463 - - 0 load 5.33 5.60 5.20
tls r5 c w1 h1-keepalive 80134.18 782.00us 848.00us 0 load 5.15 5.56 5.19
tls r5 c w1 h1-handshake 3987.51 8.17ms 20.18ms 0 load 4.97 5.52 5.18
tls r5 c w1 h2-tls 79771 - - 0 load 4.97 5.52 5.18
tls r5 c w1 h2c 105374 - - 0 load 4.74 5.46 5.16
tls r5 c w4 h1-keepalive 276744.23 211.00us 358.00us 0 load 4.84 5.47 5.17
tls r5 c w4 h1-handshake 4104.19 3.60ms 8.13ms 0 load 4.77 5.44 5.16
tls r5 c w4 h2-tls 295 - - 0 load 77.83 56.69 29.19
FAIL h2c c w4
tls r5 r w1 h1-keepalive 95475.47 662.00us 787.00us 0 load 94.73 83.48 52.63
tls r5 r w1 h1-handshake 9007.13 3.78ms 6.49ms 0 load 94.73 83.48 52.63
tls r5 r w1 h2-tls 113382 - - 0 load 87.78 82.23 52.39
tls r5 r w1 h2c 79159 - - 0 load 80.99 80.91 52.13
tls r5 r w4 h1-keepalive 229091.65 289.00us 507.00us 0 load 75.47 79.77 51.91
tls r5 r w4 h1-handshake 4124.21 5.51ms 11.45ms 0 load 69.66 78.49 51.65
tls r5 r w4 h2-tls 243999 - - 0 load 69.66 78.49 51.65
tls r5 r w4 h2c 318620 - - 0 load 64.49 77.27 51.40
# end 2026-12-02T23:29:22Z load 64.49 77.27 51.40
```

</details>

<details><summary>TLS / HTTP/2, extra rounds (<code>tls-extra.out</code>)</summary>

```
# start 2026-12-03T00:06:13Z load 10.04 14.91 21.95
tls r1 c w1 h1-keepalive 74812.85 835.00us 0.96ms 0 load 9.47 14.71 21.85
tls r1 c w1 h1-handshake 4168.49 7.59ms 10.97ms 0 load 9.19 14.56 21.77
tls r1 c w1 h2-tls 84969 - - 0 load 8.70 14.37 21.67
tls r1 c w1 h2c 103976 - - 0 load 8.70 14.37 21.67
tls r1 c w4 h1-keepalive 261546.21 221.00us 382.00us 0 load 8.56 14.25 21.59
tls r1 c w4 h1-handshake 4267.01 3.48ms 6.29ms 0 load 8.20 14.08 21.49
tls r1 c w4 h2-tls 342717 - - 0 load 8.10 13.96 21.41
tls r1 c w4 h2c 402030 - - 0 load 7.85 13.81 21.33
tls r1 r w1 h1-keepalive 104166.67 601.00us 697.00us 0 load 7.85 13.81 21.33
tls r1 r w1 h1-handshake 9152.20 4.16ms 6.45ms 0 load 7.46 13.63 21.23
tls r1 r w1 h2-tls 115523 - - 0 load 7.11 13.45 21.13
tls r1 r w1 h2c 84627 - - 0 load 6.62 13.25 21.02
tls r1 r w4 h1-keepalive 242223.10 241.00us 391.00us 0 load 6.62 13.25 21.02
tls r1 r w4 h1-handshake 4313.45 4.64ms 10.40ms 0 load 6.33 13.08 20.92
tls r1 r w4 h2-tls 246474 - - 0 load 6.62 13.03 20.86
tls r1 r w4 h2c 330494 - - 0 load 6.57 12.91 20.78
tls r2 r w1 h1-keepalive 103609.69 605.00us 731.00us 0 load 6.37 12.76 20.69
tls r2 r w1 h1-handshake 8998.23 4.39ms 6.54ms 0 load 6.37 12.76 20.69
tls r2 r w1 h2-tls 108699 - - 0 load 6.26 12.63 20.61
tls r2 r w1 h2c 85911 - - 0 load 5.91 12.46 20.51
tls r2 r w4 h1-keepalive 211920.93 262.00us 1.70ms 0 load 6.40 12.45 20.46
tls r2 r w4 h1-handshake 4226.28 4.95ms 10.63ms 0 load 6.40 12.45 20.46
tls r2 r w4 h2-tls 250916 - - 0 load 6.61 12.39 20.40
tls r2 r w4 h2c 319955 - - 0 load 6.64 12.30 20.33
tls r2 c w1 h1-keepalive 86439.17 730.00us 765.00us 0 load 6.51 12.18 20.25
tls r2 c w1 h1-handshake 4904.68 6.46ms 8.93ms 0 load 6.23 12.03 20.15
tls r2 c w1 h2-tls 85977 - - 0 load 6.23 12.03 20.15
tls r2 c w1 h2c 111764 - - 0 load 5.89 11.86 20.06
tls r2 c w4 h1-keepalive 282784.40 182.00us 338.00us 0 load 5.90 11.76 19.98
tls r2 c w4 h1-handshake 4352.15 3.41ms 6.87ms 0 load 5.59 11.60 19.88
tls r2 c w4 h2-tls 341497 - - 0 load 5.59 11.60 19.88
tls r2 c w4 h2c 412607 - - 0 load 5.70 11.52 19.81
# end 2026-12-03T00:08:17Z load 5.70 11.52 19.81
```

</details>

<details><summary>CPU per server tree (<code>cpu.out</code>)</summary>

```
# before  21:08:17 up 11 days,  5:21,  2 users,  load average: 5,70, 11,52, 19,81
r1 c h1-keepalive pam w1 tls1 :: Requests/sec: 79574.53 :: cpu=0,99 cores
r1 c h1-handshake pam w1 tls1 :: Requests/sec: 4855.16 :: cpu=0,99 cores
r1 c h2-tls pam w1 tls1 :: requests: 258308 in 3.00s, 86086 req/s, 0.95 MB/s body, failed 0, non-2xx 0 :: cpu=1,00 cores
r1 c h1-plain pam w1 tls0 :: Requests/sec: 115979.34 :: cpu=1,00 cores
r1 r h1-keepalive pam w1 tls1 :: Requests/sec: 115131.19 :: cpu=1,95 cores
r1 r h1-handshake pam w1 tls1 :: Requests/sec: 8324.04 :: cpu=1,08 cores
r1 r h2-tls pam w1 tls1 :: requests: 344595 in 3.00s, 114847 req/s, 1.26 MB/s body, failed 0, non-2xx 0 :: cpu=1,97 cores
r1 r h1-plain pam w1 tls0 :: Requests/sec: 68064.07 :: cpu=0,99 cores
r2 c h1-keepalive pam w1 tls1 :: Requests/sec: 80675.08 :: cpu=0,99 cores
r2 c h1-handshake pam w1 tls1 :: Requests/sec: 4447.22 :: cpu=0,99 cores
r2 c h2-tls pam w1 tls1 :: requests: 258528 in 3.00s, 86163 req/s, 0.95 MB/s body, failed 0, non-2xx 0 :: cpu=1,00 cores
r2 c h1-plain pam w1 tls0 :: Requests/sec: 115627.57 :: cpu=0,99 cores
r2 r h1-keepalive pam w1 tls1 :: Requests/sec: 104955.72 :: cpu=1,90 cores
r2 r h1-handshake pam w1 tls1 :: Requests/sec: 8513.51 :: cpu=1,15 cores
r2 r h2-tls pam w1 tls1 :: requests: 360543 in 3.00s, 120158 req/s, 1.32 MB/s body, failed 0, non-2xx 0 :: cpu=1,96 cores
r2 r h1-plain pam w1 tls0 :: Requests/sec: 68409.38 :: cpu=0,99 cores
r3 c h1-keepalive pam w1 tls1 :: Requests/sec: 86899.06 :: cpu=0,99 cores
r3 c h1-handshake pam w1 tls1 :: Requests/sec: 4507.49 :: cpu=0,99 cores
r3 c h2-tls pam w1 tls1 :: requests: 232387 in 3.00s, 77443 req/s, 0.85 MB/s body, failed 0, non-2xx 0 :: cpu=1,00 cores
r3 c h1-plain pam w1 tls0 :: Requests/sec: 99677.74 :: cpu=0,99 cores
r3 r h1-keepalive pam w1 tls1 :: Requests/sec: 107014.89 :: cpu=1,93 cores
r3 r h1-handshake pam w1 tls1 :: Requests/sec: 8270.74 :: cpu=1,12 cores
r3 r h2-tls pam w1 tls1 :: requests: 309370 in 3.00s, 103098 req/s, 1.13 MB/s body, failed 0, non-2xx 0 :: cpu=1,97 cores
r3 r h1-plain pam w1 tls0 :: Requests/sec: 72426.13 :: cpu=1,00 cores
# after  21:09:42 up 11 days,  5:23,  2 users,  load average: 4,39, 9,55, 18,38
```

</details>

<details><summary>WebSocket (<code>ws.out</code>)</summary>

```
# start 2026-12-02T23:29:22Z load 64.49 77.27 51.40 nofile 1048576
ws r1 c w1 c64 msgs/s 182567 p50_ms 0.348 p99_ms 0.411 errors 0 conns 64 load 59.56 76.04 51.14
ws r1 c w1 c1 msgs/s 87286 p50_ms 0.010 p99_ms 0.017 errors 0 conns 1 load 59.56 76.04 51.14
wsidle r1 c w1 base 35972 2 held 93556 2 READY 5000 open 0 errors 0.161 s
ws r1 c w4 c64 msgs/s 703107 p50_ms 0.079 p99_ms 0.205 errors 0 conns 64 load 50.56 73.57 50.60
ws r1 c w4 c1 msgs/s 91698 p50_ms 0.009 p99_ms 0.016 errors 0 conns 1 load 46.67 72.38 50.34
ws r1 r w1 c64 msgs/s 159104 p50_ms 0.390 p99_ms 0.481 errors 0 conns 64 load 43.25 71.24 50.09
ws r1 r w1 c1 msgs/s 69336 p50_ms 0.013 p99_ms 0.020 errors 0 conns 1 load 43.25 71.24 50.09
wsidle r1 r w1 base 65412 2 held 207112 2 READY 5000 open 0 errors 2.272 s
ws r1 r w4 c64 msgs/s 534660 p50_ms 0.113 p99_ms 0.244 errors 0 conns 64 load 36.92 68.96 49.57
ws r1 r w4 c1 msgs/s 69298 p50_ms 0.013 p99_ms 0.020 errors 0 conns 1 load 34.12 67.85 49.32
ws r2 r w1 c64 msgs/s 148699 p50_ms 0.420 p99_ms 0.500 errors 0 conns 64 load 31.87 66.82 49.08
ws r2 r w1 c1 msgs/s 68748 p50_ms 0.013 p99_ms 0.020 errors 0 conns 1 load 31.87 66.82 49.08
wsidle r2 r w1 base 64812 2 held 206964 2 READY 5000 open 0 errors 2.252 s
ws r2 r w4 c64 msgs/s 546844 p50_ms 0.105 p99_ms 0.278 errors 0 conns 64 load 27.12 64.66 48.57
ws r2 r w4 c1 msgs/s 68522 p50_ms 0.013 p99_ms 0.020 errors 0 conns 1 load 25.11 63.62 48.32
ws r2 c w1 c64 msgs/s 200679 p50_ms 0.317 p99_ms 0.352 errors 0 conns 64 load 23.34 62.61 48.07
ws r2 c w1 c1 msgs/s 87368 p50_ms 0.010 p99_ms 0.016 errors 0 conns 1 load 23.34 62.61 48.07
wsidle r2 c w1 base 36500 2 held 94144 2 READY 5000 open 0 errors 0.141 s
ws r2 c w4 c64 msgs/s 720815 p50_ms 0.078 p99_ms 0.171 errors 0 conns 64 load 20.23 60.65 47.59
ws r2 c w4 c1 msgs/s 85610 p50_ms 0.011 p99_ms 0.017 errors 0 conns 1 load 20.23 60.65 47.59
ws r3 c w1 c64 msgs/s 220767 p50_ms 0.283 p99_ms 0.347 errors 0 conns 64 load 18.77 59.67 47.35
ws r3 c w1 c1 msgs/s 89016 p50_ms 0.011 p99_ms 0.016 errors 0 conns 1 load 17.43 58.72 47.10
wsidle r3 c w1 base 36480 2 held 94172 2 READY 5000 open 0 errors 0.141 s
ws r3 c w4 c64 msgs/s 706924 p50_ms 0.078 p99_ms 0.216 errors 0 conns 64 load 16.11 57.76 46.85
ws r3 c w4 c1 msgs/s 89532 p50_ms 0.009 p99_ms 0.018 errors 0 conns 1 load 14.98 56.83 46.61
ws r3 r w1 c64 msgs/s 161116 p50_ms 0.383 p99_ms 0.579 errors 0 conns 64 load 14.10 55.95 46.38
ws r3 r w1 c1 msgs/s 71910 p50_ms 0.012 p99_ms 0.020 errors 0 conns 1 load 14.10 55.95 46.38
wsidle r3 r w1 base 64896 2 held 206436 2 READY 5000 open 0 errors 2.302 s
ws r3 r w4 c64 msgs/s 510021 p50_ms 0.117 p99_ms 0.248 errors 0 conns 64 load 12.23 54.18 45.91
ws r3 r w4 c1 msgs/s 71395 p50_ms 0.012 p99_ms 0.020 errors 0 conns 1 load 11.57 53.34 45.68
ws r4 r w1 c64 msgs/s 145879 p50_ms 0.427 p99_ms 0.522 errors 0 conns 64 load 10.88 52.51 45.45
ws r4 r w1 c1 msgs/s 70925 p50_ms 0.012 p99_ms 0.020 errors 0 conns 1 load 10.88 52.51 45.45
wsidle r4 r w1 base 64848 2 held 206208 2 READY 5000 open 0 errors 2.243 s
ws r4 r w4 c64 msgs/s 491134 p50_ms 0.102 p99_ms 0.265 errors 0 conns 64 load 9.52 50.84 44.99
ws r4 r w4 c1 msgs/s 75828 p50_ms 0.012 p99_ms 0.018 errors 0 conns 1 load 8.99 50.05 44.76
ws r4 c w1 c64 msgs/s 209994 p50_ms 0.302 p99_ms 0.341 errors 0 conns 64 load 8.51 49.27 44.54
ws r4 c w1 c1 msgs/s 90030 p50_ms 0.009 p99_ms 0.016 errors 0 conns 1 load 8.51 49.27 44.54
wsidle r4 c w1 base 36588 2 held 94152 2 READY 5000 open 0 errors 0.131 s
ws r4 c w4 c64 msgs/s 663849 p50_ms 0.079 p99_ms 0.203 errors 0 conns 64 load 7.99 47.81 44.11
ws r4 c w4 c1 msgs/s 86844 p50_ms 0.010 p99_ms 0.018 errors 0 conns 1 load 7.99 47.81 44.11
ws r5 c w1 c64 msgs/s 220911 p50_ms 0.286 p99_ms 0.331 errors 0 conns 64 load 7.75 47.10 43.90
ws r5 c w1 c1 msgs/s 91492 p50_ms 0.009 p99_ms 0.017 errors 0 conns 1 load 7.29 46.35 43.68
wsidle r5 c w1 base 36572 2 held 94160 2 READY 5000 open 0 errors 0.141 s
ws r5 c w4 c64 msgs/s 564376 p50_ms 0.097 p99_ms 0.213 errors 0 conns 64 load 6.79 45.60 43.45
ws r5 c w4 c1 msgs/s 90358 p50_ms 0.009 p99_ms 0.017 errors 0 conns 1 load 6.40 44.87 43.23
ws r5 r w1 c64 msgs/s 156497 p50_ms 0.395 p99_ms 0.504 errors 0 conns 64 load 6.05 44.16 43.00
ws r5 r w1 c1 msgs/s 70896 p50_ms 0.012 p99_ms 0.020 errors 0 conns 1 load 6.05 44.16 43.00
wsidle r5 r w1 base 64892 2 held 206528 2 READY 5000 open 0 errors 2.312 s
ws r5 r w4 c64 msgs/s 508931 p50_ms 0.117 p99_ms 0.263 errors 0 conns 64 load 5.43 42.77 42.56
ws r5 r w4 c1 msgs/s 66945 p50_ms 0.013 p99_ms 0.021 errors 0 conns 1 load 5.08 42.08 42.34
# end 2026-12-02T23:32:30Z load 5.08 42.08 42.34
```

</details>

<details><summary>Script runs (ms per round) (<code>scripts.out</code>)</summary>

```
# start 2026-12-02T23:32:30Z load 5.08 42.08 42.34
hello|hello.php|c: 9.993 10.512 11.509 9.646 9.665|rl: 29.888 30.720 29.932 29.275 31.996|rr: 28.495 28.407 29.809 27.259 28.149
eval|-r 'echo 1;'|c: 9.843 10.218 9.641 10.157 12.523|rl: 32.294 29.470 33.351 30.267 30.322|rr: 27.272 27.253 27.653 30.494 26.749
cpu|cpu.php 20|c: 163.108 166.698 172.831 174.463 170.927|rl: 199.511 196.218 204.108 195.313 206.054|rr: 196.596 205.185 204.824 197.728 203.189
untrained|untrained.php|c: 210.471 202.370 205.232 205.152 200.217|rl: 228.552 225.574 226.276 231.942 237.066|rr: 223.295 223.178 223.855 222.512 222.543
extensions|extensions.php|c: 9.600 10.147 9.765 10.112 10.905|rl: 30.962 31.109 30.724 30.708 29.843|rr: 28.347 29.002 28.150 29.899 30.119
laravel-boot|boot.php|c: 29.802 28.918 27.625 28.196 28.126|rl: 141.980 140.951 141.315 138.678 144.579|rr: 141.415 138.325 137.069 138.071 135.548
artisan-version|artisan --version|c: 42.669 34.179 36.657 33.776 36.438|rl: 91.085 89.424 93.248 91.872 92.426|rr: 90.996 88.332 89.669 91.967 88.364
# end 2026-12-02T23:34:35Z load 2.31 28.38 37.26
```

</details>

<details><summary>Tooling (ms per round) (<code>tools.out</code>)</summary>

```
# start 2026-12-02T23:34:35Z load 2.31 28.38 37.26
cli-a-catalog-compat|catalog --compat base.json candidate.json|c: 4.945 4.301 4.732 4.446 4.488|rl: 5.339 5.251 4.920 5.313 5.286|rr: 3.206 3.540 3.733 3.273 3.260
cli-a-catalog-compat-json|catalog --compat base.json candidate.json --json|c: 4.480 4.238 4.749 4.608 5.107|rl: 4.742 5.156 4.686 5.060 4.644|rr: 3.592 3.546 3.453 3.450 3.526
cli-a-catalog-compat-schema|catalog --compat-schema|c: 2.004 1.949 1.777 1.835 1.838|rl: 5.596 5.070 5.215 5.178 5.019|rr: 3.085 3.293 3.293 3.246 3.464
cli-a-catalog-json|catalog --json|c: 1.832 1.979 1.845 2.050 2.043|rl: 5.283 5.367 5.210 5.071 5.096|rr: 3.366 3.528 3.582 3.443 3.459
cli-a-catalog-schema|catalog --schema|c: 1.871 2.063 2.020 1.864 1.893|rl: 4.967 4.519 4.716 4.787 4.463|rr: 3.362 2.945 3.008 2.967 2.901
cli-a-catalog-usage|catalog --json extra|c: 4.442 4.445 4.394 4.581 4.250|rl: 5.224 4.798 5.299 5.271 5.299|rr: 3.130 2.905 3.474 3.459 2.798
cli-a-catalog-validate|catalog --validate base.json|c: 4.545 4.551 4.478 4.216 4.241|rl: 5.528 5.200 5.194 5.224 5.290|rr: 4.004 3.384 3.459 3.411 2.801
cli-a-catalog-validate-invalid|catalog --validate bad.json|c: 4.312 3.916 4.369 4.572 4.037|rl: 5.844 5.227 5.127 4.822 4.891|rr: 3.463 3.389 3.537 3.502 3.390
cli-a-catalog-validate-json|catalog --validate base.json --json|c: 4.587 4.529 4.728 4.352 4.378|rl: 5.455 5.211 5.218 5.278 5.254|rr: 3.312 3.361 3.406 3.316 3.404
cli-a-clean-dry-run|clean --dry-run|c: 4.768 4.414 4.829 5.254 5.031|rl: 6.203 5.480 5.859 5.529 5.493|rr: 3.412 3.999 3.539 3.387 3.730
cli-a-commands|commands|c: 5.041 4.546 4.175 5.613 4.455|rl: 4.457 5.634 5.409 5.564 5.746|rr: 4.369 4.076 3.359 3.345 3.454
cli-a-commands-json|commands --json|c: 4.424 5.084 5.143 4.970 4.748|rl: 5.842 5.368 5.445 5.623 4.868|rr: 3.740 3.867 3.674 3.519 3.735
cli-a-commands-names|commands --names|c: 4.874 4.613 4.749 4.816 4.571|rl: 5.672 5.718 5.055 5.584 5.471|rr: 3.449 3.680 3.716 3.546 2.954
cli-a-completion-bash|completion bash|c: 2.107 1.971 2.100 1.949 1.892|rl: 5.206 5.173 4.896 5.121 5.019|rr: 3.437 3.266 3.707 3.455 3.281
cli-a-completion-error|completion tcsh|c: 4.683 4.429 4.548 4.636 4.080|rl: 5.105 4.794 5.087 4.846 5.324|rr: 3.298 3.350 3.706 3.491 3.341
cli-a-completion-zsh|completion zsh|c: 2.059 1.899 1.868 1.890 2.233|rl: 5.121 4.463 5.202 4.809 5.475|rr: 3.295 2.930 3.405 3.378 3.307
cli-a-doctor-invalid-manifest|doctor app|c: 4.541 4.314 4.375 4.517 4.054|rl: 5.354 5.900 5.111 5.073 4.967|rr: 3.546 3.435 3.665 2.958 3.250
cli-a-doctor-schema|doctor --schema|c: 4.171 4.638 4.869 4.679 4.940|rl: 4.470 5.238 5.209 5.281 4.557|rr: 3.369 3.421 3.427 3.352 3.563
cli-a-doctor-schema-alone|doctor --schema .|c: 3.928 4.939 4.189 4.440 4.321|rl: 5.205 5.560 4.607 4.538 4.938|rr: 3.185 4.054 3.121 3.189 3.145
cli-a-doctor-unknown-option|doctor --bogus|c: 5.168 4.042 4.717 4.382 4.659|rl: 5.269 5.435 4.553 4.727 4.621|rr: 3.470 3.534 3.298 3.360 2.929
cli-a-doctor-validate|doctor --validate report.json|c: 4.844 5.233 3.955 4.217 4.571|rl: 5.250 5.272 4.400 4.425 5.267|rr: 3.466 3.579 3.418 3.376 3.219
cli-a-doctor-validate-invalid|doctor --validate inconsistent.json|c: 4.205 3.992 4.991 4.052 4.729|rl: 5.207 4.916 5.623 4.779 4.729|rr: 3.466 3.516 3.451 3.237 3.326
cli-a-extensions|extensions app|c: 36.794 35.992 35.464 39.344 39.638|rl: 72.951 71.413 71.989 76.288 72.833|rr: 67.791 72.136 71.850 66.597 69.269
cli-a-extensions-exclusive|extensions --json --toml|c: 4.961 4.057 4.418 4.893 4.042|rl: 5.292 5.475 5.056 5.388 5.236|rr: 3.623 3.289 3.171 3.370 3.335
cli-a-extensions-json|extensions --no-dev --json app|c: 40.067 36.080 41.108 39.129 39.979|rl: 71.766 71.143 72.501 72.845 76.887|rr: 75.375 74.902 71.350 74.759 73.167
cli-a-extensions-stale|extensions stale|c: 15.958 18.040 17.906 15.420 15.585|rl: 37.736 37.268 33.459 34.787 34.720|rr: 34.930 31.610 35.450 32.619 31.779
cli-a-extensions-toml|extensions --no-dev --toml app|c: 37.928 41.102 39.446 35.730 39.639|rl: 77.291 74.241 69.164 69.647 78.737|rr: 71.278 72.725 75.198 70.485 69.199
cli-a-info|info|c: 4.829 4.184 4.269 4.312 4.297|rl: 5.382 5.244 5.007 5.484 5.231|rr: 3.712 3.452 3.994 3.529 3.340
cli-a-info-json|info --json|c: 4.327 4.935 4.481 4.480 5.191|rl: 5.502 4.934 4.846 5.373 4.943|rr: 3.451 3.269 3.616 3.624 2.942
cli-a-info-outside|info|c: 4.174 4.419 4.512 4.445 4.518|rl: 5.147 5.154 4.595 5.073 4.884|rr: 3.360 3.341 3.462 3.387 3.328
cli-a-json-errors-tooling|--json-errors info --bogus|c: 4.476 3.992 3.770 4.043 3.741|rl: 4.776 5.213 4.610 4.791 4.476|rr: 3.276 2.789 2.858 3.402 2.823
cli-a-packages-json|packages --json|c: 4.814 4.626 5.128 4.348 4.682|rl: 5.209 4.831 5.645 4.603 4.969|rr: 3.162 3.455 3.693 3.415 3.313
cli-a-support-missing-target|support nosuch|c: 4.475 4.688 3.989 4.548 4.316|rl: 4.723 5.261 5.315 4.395 5.163|rr: 3.270 3.291 3.192 3.365 3.511
cli-a-support-unknown-option|support --manager --bogus|c: 4.282 3.725 4.244 4.435 4.530|rl: 5.316 4.625 4.546 4.810 4.854|rr: 3.575 3.246 3.301 3.223 3.438
cli-a-unknown-in-project|frobnicate|c: 4.560 4.656 4.246 4.227 4.196|rl: 5.169 5.204 5.429 5.472 5.053|rr: 3.493 3.304 3.675 3.684 3.644
cli-b-apply-args|apply pam.toml other.toml|c: 4.123 4.957 4.524 4.622 5.610|rl: 4.846 4.827 4.831 5.318 5.397|rr: 3.366 3.549 3.606 3.598 3.526
cli-b-benchmark-bad-option|benchmark http://127.0.0.1:9/ --threads 4|c: 4.979 4.957 4.123 4.955 4.225|rl: 5.280 5.321 5.463 5.223 5.712|rr: 3.661 3.550 3.574 3.440 3.737
cli-b-benchmark-help|benchmark --help|c: 4.810 3.755 4.671 4.199 4.597|rl: 5.834 4.794 5.169 4.487 4.730|rr: 3.587 3.398 2.810 3.299 3.089
cli-b-benchmark-missing-url|benchmark|c: 4.570 4.711 4.462 4.049 4.554|rl: 4.987 5.116 4.589 4.388 4.669|rr: 3.171 3.501 2.650 3.185 3.338
cli-b-benchmark-zero|benchmark http://127.0.0.1:9/ --requests 0|c: 4.477 4.064 4.125 4.299 4.512|rl: 5.073 4.819 4.791 5.976 5.099|rr: 3.073 3.361 3.092 3.649 3.296
cli-b-dev-directory|dev app|c: 4.508 5.604 4.633 4.367 4.361|rl: 5.493 6.555 5.648 5.203 5.102|rr: 4.131 4.631 3.658 2.808 3.465
cli-b-dev-help|dev --help|c: 4.411 4.295 4.916 4.165 3.905|rl: 4.930 5.017 5.034 5.140 4.698|rr: 3.262 2.862 3.443 2.798 2.993
cli-b-logs-help|logs --help|c: 3.982 5.244 4.701 4.642 4.601|rl: 4.958 5.083 5.245 5.221 5.632|rr: 3.552 2.855 3.278 3.474 3.362
cli-b-logs-unknown|logs ghost|c: 4.678 4.928 4.294 4.680 4.638|rl: 5.290 4.661 4.657 5.313 5.197|rr: 3.552 3.172 2.703 3.539 3.580
cli-b-plan|plan|c: 4.493 4.232 4.546 4.568 4.335|rl: 5.658 5.034 4.662 5.217 4.975|rr: 3.269 3.445 3.805 3.078 3.532
cli-b-plan-invalid|plan|c: 4.644 4.849 4.581 4.497 5.442|rl: 5.015 5.634 4.801 5.211 5.338|rr: 3.498 3.304 3.163 3.601 3.755
cli-b-timeline-desktop-output|timeline snapshot.json --output trace.json|c: 4.535 4.432 4.704 4.460 4.395|rl: 5.250 5.291 5.661 4.954 5.028|rr: 3.521 3.571 3.657 3.424 3.511
cli-b-timeline-invalid-contract|timeline snapshot.json|c: 4.238 4.019 4.237 3.954 4.589|rl: 5.155 5.191 5.240 5.195 5.100|rr: 2.694 3.267 2.878 3.685 3.939
cli-b-timeline-missing|timeline|c: 4.788 3.934 4.074 4.006 4.259|rl: 4.853 5.135 5.049 5.321 5.093|rr: 2.804 3.069 3.011 3.195 3.283
cli-b-timeline-server|timeline snapshot.json|c: 4.415 4.656 4.559 4.455 4.704|rl: 5.268 5.280 5.015 5.187 5.347|rr: 3.588 3.154 3.334 3.192 3.402
cli-b-timeline-unknown-option|timeline --help|c: 4.505 4.056 4.475 4.693 3.702|rl: 5.038 5.265 5.244 5.096 4.361|rr: 3.651 3.329 3.320 2.894 2.949
cli-b-top-help|top --help|c: 3.982 4.465 4.548 4.587 4.526|rl: 5.882 4.784 5.457 5.123 5.073|rr: 3.265 3.354 3.435 3.400 3.358
cli-b-top-lag-warn-zero|top --lag-warn-ms 0|c: 4.293 4.631 4.240 4.475 4.393|rl: 5.264 5.029 5.170 4.924 5.027|rr: 3.452 3.494 3.570 3.082 3.438
cli-b-top-missing-value|top --iterations|c: 4.103 4.312 4.895 3.506 4.308|rl: 5.115 4.949 4.554 4.793 5.150|rr: 3.392 3.624 3.530 3.328 3.184
cli-b-top-scheme|top ftp://127.0.0.1:1 --iterations 1|c: 4.906 4.400 4.376 3.458 4.454|rl: 5.726 4.630 4.989 4.406 4.822|rr: 3.394 3.722 3.199 3.282 3.519
cli-b-top-two-urls|top http://127.0.0.1:1 http://127.0.0.1:2|c: 4.941 4.783 4.585 4.405 4.626|rl: 5.166 5.348 4.835 5.418 4.708|rr: 3.607 3.474 3.612 3.338 3.268
cli-b-top-unknown-option|top --frobnicate 1|c: 3.680 4.167 4.364 4.809 3.915|rl: 4.711 5.052 5.158 5.215 4.839|rr: 2.895 3.186 3.439 3.399 3.326
cli-b-top-zero-iterations|top --iterations 0|c: 4.239 4.261 4.896 4.560 4.372|rl: 4.810 5.196 5.453 4.446 5.070|rr: 3.409 3.145 3.552 3.300 3.343
cli-c-help-distribution-desktop-report|help distribution:desktop-report|c: 1.812 2.074 2.084 1.813 1.935|rl: 5.182 5.065 5.199 5.090 4.764|rr: 3.382 3.924 3.558 3.224 3.275
cli-c-help-distribution-sign|help distribution:sign|c: 1.844 1.843 1.936 1.816 1.951|rl: 5.128 4.528 5.105 4.882 5.049|rr: 3.228 2.891 3.344 3.296 3.453
cli-c-help-distribution-verify|help distribution:verify|c: 1.912 1.860 1.951 1.874 2.014|rl: 4.643 4.901 4.972 4.712 4.707|rr: 3.311 3.249 3.086 3.415 3.273
cli-c-help-self-update|help self-update|c: 2.038 2.094 2.361 2.090 2.125|rl: 4.830 5.180 5.816 5.307 5.991|rr: 3.334 3.414 3.701 3.568 3.556
cli-help|--help|c: 2.655 2.539 2.510 2.528 2.431|rl: 6.906 6.435 6.488 6.730 6.620|rr: 4.029 4.664 4.302 4.574 4.397
cli-help-command|help|c: 2.481 2.372 2.606 2.301 2.398|rl: 6.728 6.035 6.384 6.158 6.588|rr: 4.421 4.235 4.394 4.292 4.357
cli-help-start|help start|c: 2.566 2.219 2.407 2.416 2.399|rl: 6.467 5.888 6.264 6.047 6.177|rr: 4.306 4.333 4.194 3.963 4.282
cli-unknown-command|frobnicate|c: 2.491 2.735 2.515 2.412 2.468|rl: 6.509 6.440 5.910 6.312 5.982|rr: 4.768 4.301 4.532 4.406 3.882
cli-version|--version|c: 2.283 2.375 2.514 2.553 2.411|rl: 6.342 6.399 6.297 6.212 6.567|rr: 3.307 4.395 4.224 4.401 3.564
cli-version-short|-V|c: 2.237 2.507 2.401 2.339 2.340|rl: 6.223 5.858 6.255 6.463 6.093|rr: 4.186 4.380 4.278 4.316 4.357
cli-a-connections|connections server.php|c: 14.452 14.885 12.815 14.285 15.822|rl: 36.463 36.135 34.938 34.271 35.202|rr: 31.754 35.996 35.376 30.169 35.622
cli-a-fibers|fibers server.php|c: 11.691 13.096 13.793 13.094 9.561|rl: 37.103 37.696 33.640 31.298 30.171|rr: 30.812 32.053 30.564 25.744 28.128
cli-a-routes|routes server.php|c: 9.792 10.588 9.596 12.580 11.146|rl: 28.954 31.899 32.581 29.584 28.282|rr: 30.999 30.131 26.141 28.090 27.031
# end 2026-12-02T23:37:30Z load 2.71 16.78 31.22
```

</details>

<details><summary>pam start operations and memory (<code>ops.out</code>)</summary>

```
# start 2026-12-02T23:50:55Z load 12.66 26.21 26.23 2/2517 209120
ops r1 c w4 ready_ms 59.1 reload_ms 54.6 70.4 52.9 stop_ms 31.4
rss r1 c single idle_kb 26316 procs 1 pss_kb 24153
rss r1 c w1 idle_kb 34948 procs 2 pss_kb 27247 conns 2000 held_kb 70688 per_conn_kb 17.87
rss r1 c w4 idle_kb 99612 procs 6 pss_kb 28910
ops r1 r w4 ready_ms 115.6 reload_ms 199.5 200.5 203.5 stop_ms 164.1
rss r1 r single idle_kb 48004 procs 1 pss_kb 45854
rss r1 r w1 idle_kb 61736 procs 2 pss_kb 49378 conns 2000 held_kb 101752 per_conn_kb 20.01
rss r1 r w4 idle_kb 157756 procs 6 pss_kb 60741
ops r2 r w4 ready_ms 33.3 reload_ms 200.3 199.2 200.3 stop_ms 164.2
rss r2 r single idle_kb 47712 procs 1 pss_kb 45536
rss r2 r w1 idle_kb 61532 procs 2 pss_kb 49060 conns 2000 held_kb 101244 per_conn_kb 19.86
rss r2 r w4 idle_kb 158444 procs 6 pss_kb 60623
ops r2 c w4 ready_ms 24.7 reload_ms 53.3 70.7 53.5 stop_ms 31.4
rss r2 c single idle_kb 26348 procs 1 pss_kb 24172
rss r2 c w1 idle_kb 35024 procs 2 pss_kb 27245 conns 2000 held_kb 70724 per_conn_kb 17.85
rss r2 c w4 idle_kb 99600 procs 6 pss_kb 28795
ops r3 c w4 ready_ms 22.7 reload_ms 54.2 72.0 52.7 stop_ms 31.5
rss r3 c single idle_kb 26328 procs 1 pss_kb 24099
rss r3 c w1 idle_kb 35076 procs 2 pss_kb 27277 conns 2000 held_kb 70776 per_conn_kb 17.85
rss r3 c w4 idle_kb 99604 procs 6 pss_kb 28829
ops r3 r w4 ready_ms 32.1 reload_ms 196.6 195.0 197.4 stop_ms 164.0
rss r3 r single idle_kb 47728 procs 1 pss_kb 45446
rss r3 r w1 idle_kb 61508 procs 2 pss_kb 49031 conns 2000 held_kb 101412 per_conn_kb 19.95
rss r3 r w4 idle_kb 155268 procs 6 pss_kb 60409
ops r4 r w4 ready_ms 33.2 reload_ms 197.5 197.1 196.8 stop_ms 164.3
rss r4 r single idle_kb 47684 procs 1 pss_kb 45475
rss r4 r w1 idle_kb 61420 procs 2 pss_kb 49070 conns 2000 held_kb 101136 per_conn_kb 19.86
rss r4 r w4 idle_kb 156028 procs 6 pss_kb 60704
ops r4 c w4 ready_ms 22.1 reload_ms 54.4 69.1 54.4 stop_ms 31.4
rss r4 c single idle_kb 26332 procs 1 pss_kb 24156
rss r4 c w1 idle_kb 35040 procs 2 pss_kb 27248 conns 2000 held_kb 70740 per_conn_kb 17.85
rss r4 c w4 idle_kb 99588 procs 6 pss_kb 28825
ops r5 c w4 ready_ms 23.1 reload_ms 53.7 70.3 53.4 stop_ms 31.3
rss r5 c single idle_kb 26360 procs 1 pss_kb 24178
rss r5 c w1 idle_kb 35040 procs 2 pss_kb 27268 conns 2000 held_kb 70740 per_conn_kb 17.85
rss r5 c w4 idle_kb 97628 procs 6 pss_kb 28646
ops r5 r w4 ready_ms 31.9 reload_ms 198.6 197.2 196.8 stop_ms 163.6
rss r5 r single idle_kb 47924 procs 1 pss_kb 45758
rss r5 r w1 idle_kb 61336 procs 2 pss_kb 48895 conns 2000 held_kb 101028 per_conn_kb 19.85
rss r5 r w4 idle_kb 155808 procs 6 pss_kb 60599
# end 2026-12-02T23:52:00Z load 5.36 21.41 24.56 6/2475 248397
```

</details>

<details><summary>Laravel, all stacks (<code>laravel.out</code>)</summary>

```
# start 2026-12-02T23:52:00Z load 5.36 21.41 24.56
laravel r1 fpm w4 text 3013.29 20.47ms 25.66ms 0 load 5.33 21.14 24.46
laravel r1 fpm w4 json 2553.97 25.10ms 32.03ms 0 load 5.63 20.94 24.37
laravel r1 fpm w4 db 1715.26 36.69ms 43.94ms 0 load 5.63 20.94 24.37
rss r1 fpm w4 79.51MiB / 30.86GiB 13.28MiB / 30.86GiB 
laravel r1 fpm w8 text 4181.47 15.12ms 17.35ms 0 load 5.87 20.48 24.19
laravel r1 fpm w8 json 4179.18 15.19ms 16.37ms 0 load 6.20 20.31 24.11
laravel r1 fpm w8 db 2548.17 24.82ms 27.29ms 0 load 6.42 20.12 24.03
rss r1 fpm w8 62.86MiB / 30.86GiB 6.312MiB / 30.86GiB 
laravel r1 fpmka w4 text 3246.58 1.20ms 970.73ms 4 load 6.31 19.87 23.93
laravel r1 fpmka w4 json 3173.53 1.23ms 645.37ms 4 load 6.20 19.62 23.83
laravel r1 fpmka w4 db 1807.05 2.17ms 2.67ms 4 load 6.27 19.41 23.73
rss r1 fpmka w4 50.54MiB / 30.86GiB 6.262MiB / 30.86GiB 
laravel r1 fpmka w8 text 4055.84 1.88ms 815.29ms 5 load 6.48 19.02 23.56
laravel r1 fpmka w8 json 4065.19 1.92ms 717.53ms 5 load 6.48 19.02 23.56
laravel r1 fpmka w8 db 2172.75 3.57ms 7.04ms 0 load 6.85 18.89 23.49
rss r1 fpmka w8 62.1MiB / 30.86GiB 4.965MiB / 30.86GiB 
laravel r1 octane w4 text 7193.45 8.86ms 10.54ms 0 load 9.70 18.92 23.43
laravel r1 octane w4 json 6742.22 9.25ms 11.54ms 0 load 9.48 18.73 23.34
laravel r1 octane w4 db 4415.86 14.32ms 17.08ms 0 load 9.52 18.58 23.27
rss r1 octane w4 255.7MiB / 30.86GiB 
laravel r1 octane w8 text 9505.78 6.46ms 12.64ms 0 load 10.20 18.57 23.24
laravel r1 octane w8 json 9131.72 6.88ms 12.58ms 0 load 10.51 18.50 23.19
laravel r1 octane w8 db 6347.02 9.82ms 14.81ms 0 load 10.51 18.50 23.19
rss r1 octane w8 204MiB / 30.86GiB 
laravel r1 rust w4 text 8424.31 7.09ms 14.98ms 0 load 9.82 18.08 23.01
laravel r1 rust w4 json 9533.28 6.45ms 14.58ms 0 load 9.59 17.90 22.92
laravel r1 rust w4 db 466.90 10.43ms 32.32ms 1 load 105.14 49.06 33.57
rss r1 rust w4 373248 9 pss 110146
laravel r1 rust w8 text 11374.72 4.77ms 18.92ms 0 load 97.60 48.43 33.45
laravel r1 rust w8 json 12681.63 4.67ms 12.80ms 0 load 90.59 47.79 33.33
laravel r1 rust w8 db 8359.34 7.38ms 18.03ms 0 load 84.21 47.18 33.21
rss r1 rust w8 459868 10 pss 121025
laravel r1 c w4 text 10115.37 6.12ms 11.48ms 0 load 81.52 47.82 33.56
laravel r1 c w4 json 10827.00 6.26ms 8.04ms 0 load 75.48 47.12 33.42
laravel r1 c w4 db 4872.76 13.06ms 18.78ms 0 load 69.99 46.46 33.27
rss r1 c w4 268440 6 pss 86704
laravel r1 c w8 text 13272.81 4.36ms 11.50ms 0 load 65.19 45.85 33.15
laravel r1 c w8 json 14125.18 5.07ms 7.49ms 0 load 60.69 45.24 33.02
laravel r1 c w8 db 9249.10 6.12ms 11.14ms 0 load 56.55 44.64 32.89
rss r1 c w8 481012 10 pss 107943
laravel r2 fpmka w4 text 3227.33 1.22ms 979.28ms 4 load 52.34 43.96 32.73
laravel r2 fpmka w4 json 3100.95 1.27ms 847.01ms 4 load 48.55 43.32 32.58
laravel r2 fpmka w4 db 1870.51 2.06ms 49.57ms 3 load 44.98 42.66 32.43
rss r2 fpmka w4 78.92MiB / 30.86GiB 13.36MiB / 30.86GiB 
laravel r2 fpmka w8 text 4381.92 1.81ms 567.45ms 8 load 42.10 42.10 32.30
laravel r2 fpmka w8 json 4311.03 1.84ms 1.19s 5 load 39.61 41.59 32.19
laravel r2 fpmka w8 db 2129.28 3.38ms 612.79ms 0 load 37.16 41.05 32.06
rss r2 fpmka w8 62.66MiB / 30.86GiB 6.172MiB / 30.86GiB 
laravel r2 octane w4 text 7776.69 8.05ms 9.47ms 0 load 31.92 39.79 31.75
laravel r2 octane w4 json 7578.59 8.21ms 9.72ms 0 load 31.92 39.79 31.75
laravel r2 octane w4 db 5153.32 12.14ms 14.21ms 0 load 29.76 39.22 31.61
rss r2 octane w4 251.6MiB / 30.86GiB 
laravel r2 octane w8 text 10718.87 5.79ms 10.57ms 0 load 27.46 38.58 31.44
laravel r2 octane w8 json 10591.46 5.88ms 10.70ms 0 load 26.06 38.11 31.33
laravel r2 octane w8 db 7124.58 8.84ms 12.68ms 0 load 24.13 37.51 31.17
rss r2 octane w8 210.3MiB / 30.86GiB 
laravel r2 rust w4 text 10611.64 5.38ms 14.94ms 0 load 22.60 36.97 31.03
laravel r2 rust w4 json 10505.88 5.82ms 12.15ms 0 load 21.19 36.44 30.89
laravel r2 rust w4 db 6357.41 10.01ms 24.87ms 0 load 19.81 35.90 30.75
rss r2 rust w4 318756 6 pss 129733
laravel r2 rust w8 text 13858.48 4.74ms 10.48ms 0 load 18.95 35.45 30.63
laravel r2 rust w8 json 13685.93 4.51ms 10.22ms 0 load 18.07 35.00 30.51
laravel r2 rust w8 db 8745.79 7.20ms 18.09ms 0 load 17.27 34.55 30.39
rss r2 rust w8 571064 10 pss 172749
laravel r2 c w4 text 9968.43 6.61ms 9.07ms 0 load 17.27 34.55 30.39
laravel r2 c w4 json 9621.62 6.58ms 9.48ms 0 load 16.28 34.06 30.25
laravel r2 c w4 db 5325.84 8.73ms 22.73ms 0 load 15.38 33.57 30.11
rss r2 c w4 289012 6 pss 93215
laravel r2 c w8 text 14436.38 4.78ms 11.23ms 0 load 15.03 33.20 30.01
laravel r2 c w8 json 15136.93 4.13ms 6.31ms 0 load 14.62 32.81 29.90
laravel r2 c w8 db 8900.55 7.51ms 12.78ms 0 load 14.17 32.42 29.79
rss r2 c w8 506624 10 pss 115050
laravel r2 fpm w4 text 2610.27 24.29ms 27.02ms 0 load 13.44 31.96 29.66
laravel r2 fpm w4 json 2635.58 23.85ms 26.68ms 0 load 13.44 31.96 29.66
laravel r2 fpm w4 db 1628.08 39.21ms 42.33ms 0 load 12.84 31.53 29.53
rss r2 fpm w4 59.29MiB / 30.86GiB 6.391MiB / 30.86GiB 
laravel r2 fpm w8 text 3796.83 16.61ms 19.28ms 0 load 11.82 30.69 29.28
laravel r2 fpm w8 json 3956.70 15.96ms 18.66ms 0 load 11.68 30.35 29.17
laravel r2 fpm w8 db 2352.46 26.56ms 32.09ms 0 load 11.62 30.03 29.08
rss r2 fpm w8 63.36MiB / 30.86GiB 6.84MiB / 30.86GiB 
laravel r3 octane w4 text 7087.95 9.00ms 10.09ms 0 load 11.41 29.68 28.97
laravel r3 octane w4 json 7102.40 9.00ms 10.36ms 0 load 10.98 29.28 28.84
laravel r3 octane w4 db 4524.15 14.02ms 15.69ms 0 load 10.66 28.91 28.73
rss r3 octane w4 173.7MiB / 30.86GiB 
laravel r3 octane w8 text 10258.88 6.05ms 11.17ms 0 load 10.85 28.65 28.64
laravel r3 octane w8 json 10292.48 6.05ms 11.16ms 0 load 10.94 28.37 28.55
laravel r3 octane w8 db 6674.42 9.34ms 13.76ms 0 load 11.18 28.13 28.47
rss r3 octane w8 207.2MiB / 30.86GiB 
laravel r3 rust w4 text 9173.81 6.98ms 13.71ms 0 load 10.77 27.77 28.35
laravel r3 rust w4 json 8293.25 7.53ms 14.94ms 0 load 10.39 27.40 28.23
laravel r3 rust w4 db 4967.04 11.85ms 32.29ms 0 load 9.96 27.03 28.11
rss r3 rust w4 317804 6 pss 128011
laravel r3 rust w8 text 11965.76 5.01ms 13.71ms 0 load 9.96 27.03 28.11
laravel r3 rust w8 json 11728.98 5.36ms 11.33ms 0 load 9.96 26.75 28.01
laravel r3 rust w8 db 7320.01 6.88ms 27.54ms 0 load 9.88 26.45 27.91
rss r3 rust w8 571180 10 pss 171925
laravel r3 c w4 text 9567.54 6.61ms 8.81ms 0 load 9.73 26.15 27.80
laravel r3 c w4 json 11487.50 5.41ms 9.41ms 0 load 9.35 25.80 27.68
laravel r3 c w4 db 6631.79 9.92ms 12.16ms 0 load 9.08 25.47 27.56
rss r3 c w4 290404 6 pss 95414
laravel r3 c w8 text 15287.47 4.50ms 6.78ms 0 load 9.16 25.21 27.47
laravel r3 c w8 json 15155.57 4.37ms 6.00ms 0 load 9.16 25.21 27.47
laravel r3 c w8 db 9066.74 7.21ms 9.51ms 0 load 9.31 24.97 27.38
rss r3 c w8 503848 10 pss 115479
laravel r3 fpm w4 text 2620.33 24.28ms 28.61ms 0 load 8.96 24.64 27.26
laravel r3 fpm w4 json 2807.53 22.00ms 26.43ms 0 load 8.64 24.32 27.14
laravel r3 fpm w4 db 1785.28 35.22ms 40.62ms 0 load 8.43 24.01 27.02
rss r3 fpm w4 50.99MiB / 30.86GiB 6.52MiB / 30.86GiB 
laravel r3 fpm w8 text 3817.08 16.30ms 19.64ms 0 load 8.16 23.70 26.90
laravel r3 fpm w8 json 3558.73 17.93ms 20.12ms 0 load 8.22 23.45 26.81
laravel r3 fpm w8 db 2131.47 29.45ms 33.98ms 0 load 8.45 23.24 26.72
rss r3 fpm w8 62.7MiB / 30.86GiB 6.402MiB / 30.86GiB 
laravel r3 fpmka w4 text 2994.09 1.28ms 991.75ms 3 load 7.86 22.63 26.49
laravel r3 fpmka w4 json 2796.00 1.31ms 676.45ms 3 load 7.86 22.63 26.49
laravel r3 fpmka w4 db 1573.67 2.31ms 528.25ms 1 load 7.71 22.35 26.37
rss r3 fpmka w4 50.52MiB / 30.86GiB 6.625MiB / 30.86GiB 
laravel r3 fpmka w8 text 4057.99 1.80ms 722.03ms 5 load 7.32 21.78 26.15
laravel r3 fpmka w8 json 4254.06 1.83ms 670.56ms 8 load 7.54 21.58 26.06
laravel r3 fpmka w8 db 2415.90 3.25ms 1.48s 3 load 7.65 21.38 25.97
rss r3 fpmka w8 62.4MiB / 30.86GiB 6.426MiB / 30.86GiB 
laravel r4 rust w4 text 10824.10 5.65ms 11.37ms 0 load 7.52 21.12 25.86
laravel r4 rust w4 json 10778.83 6.28ms 12.31ms 0 load 9.00 21.20 25.86
laravel r4 rust w4 db 6474.13 9.19ms 21.94ms 0 load 8.60 20.92 25.74
rss r4 rust w4 320468 6 pss 128515
laravel r4 rust w8 text 13850.45 4.18ms 10.66ms 0 load 8.71 20.73 25.66
laravel r4 rust w8 json 13649.59 4.29ms 10.57ms 0 load 8.71 20.73 25.66
laravel r4 rust w8 db 8619.99 6.75ms 17.18ms 0 load 8.66 20.52 25.56
rss r4 rust w8 572104 10 pss 174082
laravel r4 c w4 text 11520.73 4.69ms 8.98ms 0 load 8.28 20.25 25.45
laravel r4 c w4 json 11106.31 5.46ms 9.91ms 0 load 8.10 20.01 25.34
laravel r4 c w4 db 6563.62 9.18ms 13.76ms 0 load 7.85 19.76 25.23
rss r4 c w4 288768 6 pss 94561
laravel r4 c w8 text 15826.12 4.13ms 5.92ms 0 load 8.02 19.60 25.15
laravel r4 c w8 json 15150.82 3.75ms 7.26ms 0 load 8.10 19.42 25.06
laravel r4 c w8 db 9069.13 5.71ms 13.86ms 0 load 8.10 19.42 25.06
rss r4 c w8 505032 10 pss 115566
laravel r4 fpm w4 text 2816.29 22.56ms 26.40ms 0 load 7.53 19.12 24.93
laravel r4 fpm w4 json 2907.35 21.35ms 24.75ms 0 load 7.25 18.87 24.82
laravel r4 fpm w4 db 1759.80 35.42ms 41.48ms 0 load 7.39 18.70 24.74
rss r4 fpm w4 50.64MiB / 30.86GiB 5.855MiB / 30.86GiB 
laravel r4 fpm w8 text 3944.48 16.03ms 18.37ms 0 load 8.12 18.48 24.60
laravel r4 fpm w8 json 3903.67 16.24ms 17.93ms 0 load 8.12 18.48 24.60
laravel r4 fpm w8 db 2336.17 27.03ms 30.64ms 0 load 8.84 18.46 24.56
rss r4 fpm w8 62.41MiB / 30.86GiB 5.891MiB / 30.86GiB 
laravel r4 fpmka w4 text 3195.57 1.22ms 964.96ms 4 load 9.19 18.21 24.41
laravel r4 fpmka w4 json 3190.24 1.23ms 508.13ms 4 load 9.66 18.16 24.36
laravel r4 fpmka w4 db 1946.86 2.00ms 999.81ms 1 load 9.66 18.16 24.36
rss r4 fpmka w4 50.51MiB / 30.86GiB 6.637MiB / 30.86GiB 
laravel r4 fpmka w8 text 4350.01 1.83ms 589.07ms 8 load 10.28 18.01 24.24
laravel r4 fpmka w8 json 3875.59 1.85ms 117.97ms 7 load 10.82 17.99 24.20
laravel r4 fpmka w8 db 2353.26 3.09ms 866.98ms 2 load 11.23 17.96 24.16
rss r4 fpmka w8 63.06MiB / 30.86GiB 6.926MiB / 30.86GiB 
laravel r4 octane w4 text 7162.44 8.81ms 10.14ms 0 load 11.21 17.84 24.09
laravel r4 octane w4 json 7195.68 8.88ms 10.27ms 0 load 11.52 17.79 24.04
laravel r4 octane w4 db 4899.59 12.57ms 15.72ms 0 load 11.80 17.75 23.99
rss r4 octane w4 196.4MiB / 30.86GiB 
laravel r4 octane w8 text 10493.04 5.89ms 10.95ms 0 load 12.37 17.77 23.97
laravel r4 octane w8 json 10438.77 5.96ms 11.11ms 0 load 12.74 17.75 23.93
laravel r4 octane w8 db 6999.21 9.01ms 12.72ms 0 load 13.25 17.77 23.90
rss r4 octane w8 210.2MiB / 30.86GiB 
laravel r5 c w4 text 11664.64 5.44ms 8.52ms 0 load 13.14 17.68 23.84
laravel r5 c w4 json 11446.44 4.62ms 7.82ms 0 load 12.97 17.57 23.77
laravel r5 c w4 db 6673.91 9.84ms 13.03ms 0 load 13.06 17.51 23.71
rss r5 c w4 289900 6 pss 94346
laravel r5 c w8 text 15345.47 4.05ms 5.65ms 0 load 13.21 17.47 23.67
laravel r5 c w8 json 15157.04 3.98ms 6.98ms 0 load 14.88 17.74 23.72
laravel r5 c w8 db 9246.52 6.38ms 12.39ms 0 load 14.88 17.74 23.72
rss r5 c w8 505724 10 pss 115710
laravel r5 fpm w4 text 2781.90 22.95ms 28.04ms 0 load 14.33 17.58 23.64
laravel r5 fpm w4 json 2846.21 21.84ms 25.88ms 0 load 14.30 17.52 23.59
laravel r5 fpm w4 db 1805.47 34.42ms 44.34ms 0 load 14.11 17.43 23.52
rss r5 fpm w4 51.63MiB / 30.86GiB 7.289MiB / 30.86GiB 
laravel r5 fpm w8 text 4051.45 15.62ms 17.58ms 0 load 13.57 17.20 23.38
laravel r5 fpm w8 json 4021.40 15.74ms 17.28ms 0 load 13.57 17.20 23.38
laravel r5 fpm w8 db 2474.33 25.64ms 28.42ms 0 load 13.36 17.10 23.32
rss r5 fpm w8 62.58MiB / 30.86GiB 6.031MiB / 30.86GiB 
laravel r5 fpmka w4 text 3105.03 1.24ms 1.11s 4 load 11.79 16.63 23.10
laravel r5 fpmka w4 json 3151.13 1.25ms 850.08ms 4 load 11.32 16.46 23.01
laravel r5 fpmka w4 db 1734.22 2.04ms 3.04ms 2 load 11.32 16.46 23.01
rss r5 fpmka w4 50.43MiB / 30.86GiB 6.578MiB / 30.86GiB 
laravel r5 fpmka w8 text 4257.95 1.83ms 694.08ms 8 load 10.61 16.13 22.83
laravel r5 fpmka w8 json 4263.56 1.85ms 410.93ms 8 load 10.72 16.06 22.77
laravel r5 fpmka w8 db 2357.15 3.27ms 1.18s 0 load 10.75 15.97 22.71
rss r5 fpmka w8 62.89MiB / 30.86GiB 6.691MiB / 30.86GiB 
laravel r5 octane w4 text 7365.85 8.68ms 10.30ms 0 load 10.12 15.76 22.60
laravel r5 octane w4 json 7249.26 8.86ms 10.48ms 0 load 9.95 15.63 22.52
laravel r5 octane w4 db 4950.81 12.56ms 14.46ms 0 load 9.96 15.54 22.46
rss r5 octane w4 171.6MiB / 30.86GiB 
laravel r5 octane w8 text 10180.50 6.06ms 11.11ms 0 load 10.68 15.59 22.44
laravel r5 octane w8 json 10148.89 6.09ms 11.45ms 0 load 10.95 15.57 22.39
laravel r5 octane w8 db 6275.57 9.92ms 14.90ms 0 load 11.27 15.56 22.35
rss r5 octane w8 208.6MiB / 30.86GiB 
laravel r5 rust w4 text 10543.65 5.86ms 15.73ms 0 load 10.77 15.38 22.26
laravel r5 rust w4 json 10213.25 6.31ms 16.10ms 0 load 10.39 15.23 22.17
laravel r5 rust w4 db 6313.56 9.25ms 24.14ms 0 load 9.96 15.06 22.08
rss r5 rust w4 320892 6 pss 130605
laravel r5 rust w8 text 13567.32 4.29ms 11.98ms 0 load 10.04 14.99 22.02
laravel r5 rust w8 json 13471.77 4.46ms 12.72ms 0 load 10.04 14.99 22.02
laravel r5 rust w8 db 8507.57 7.13ms 17.36ms 0 load 10.04 14.91 21.95
rss r5 rust w8 570196 10 pss 171872
# end 2026-12-03T00:06:13Z load 10.04 14.91 21.95
```

</details>

<details><summary>Laravel, Rust and C pam (quieter rerun) (<code>laravel-pam.out</code>)</summary>

```
# start 2026-12-03T00:09:55Z load 4.04 9.21 18.13
laravel r1 rust w4 text 10342.87 5.65ms 13.83ms 0 load 4.52 9.22 18.09
laravel r1 rust w4 json 10168.07 6.43ms 14.60ms 0 load 4.87 9.22 18.04
laravel r1 rust w4 db 6110.39 10.56ms 23.76ms 0 load 4.87 9.22 18.04
rss r1 rust w4 319056 6 pss 127536
laravel r1 rust w8 text 13267.62 4.45ms 12.20ms 0 load 5.21 9.22 17.99
laravel r1 rust w8 json 13091.22 4.99ms 10.05ms 0 load 5.83 9.28 17.96
laravel r1 rust w8 db 8137.44 7.79ms 18.03ms 0 load 6.24 9.31 17.92
rss r1 rust w8 572148 10 pss 172307
laravel r1 c w4 text 11611.26 5.29ms 7.14ms 0 load 6.22 9.25 17.86
laravel r1 c w4 json 11192.33 5.65ms 9.86ms 0 load 6.13 9.18 17.79
laravel r1 c w4 db 6553.04 8.49ms 14.90ms 0 load 6.13 9.18 17.79
rss r1 c w4 290124 6 pss 95143
laravel r1 c w8 text 15673.40 4.22ms 7.58ms 0 load 5.80 9.06 17.70
laravel r1 c w8 json 14657.67 4.55ms 6.11ms 0 load 6.05 9.06 17.66
laravel r1 c w8 db 8655.98 8.64ms 11.85ms 0 load 6.61 9.13 17.63
rss r1 c w8 504236 10 pss 115954
laravel r2 c w4 text 9663.57 5.74ms 11.63ms 0 load 6.72 9.11 17.58
laravel r2 c w4 json 11030.22 6.24ms 7.13ms 0 load 6.74 9.07 17.52
laravel r2 c w4 db 6542.84 9.71ms 11.77ms 0 load 6.52 8.99 17.45
rss r2 c w4 287480 6 pss 92783
laravel r2 c w8 text 15840.05 4.03ms 6.35ms 0 load 6.52 8.99 17.45
laravel r2 c w8 json 15142.29 4.01ms 7.07ms 0 load 6.64 8.97 17.40
laravel r2 c w8 db 8753.91 7.32ms 11.71ms 0 load 6.67 8.94 17.34
rss r2 c w8 506748 10 pss 116306
laravel r2 rust w4 text 10642.13 6.11ms 11.91ms 0 load 6.46 8.86 17.27
laravel r2 rust w4 json 10303.18 6.12ms 12.06ms 0 load 6.42 8.81 17.21
laravel r2 rust w4 db 6253.42 10.97ms 21.70ms 0 load 6.71 8.83 17.17
rss r2 rust w4 323604 6 pss 131649
laravel r2 rust w8 text 13951.63 4.34ms 11.82ms 0 load 6.71 8.83 17.17
laravel r2 rust w8 json 13847.51 4.72ms 9.68ms 0 load 6.89 8.83 17.13
laravel r2 rust w8 db 8554.70 6.77ms 19.10ms 0 load 6.98 8.82 17.08
rss r2 rust w8 574412 10 pss 174748
laravel r3 rust w4 text 10712.06 5.65ms 15.95ms 0 load 6.74 8.74 17.01
laravel r3 rust w4 json 10439.10 5.91ms 16.26ms 0 load 6.60 8.67 16.94
laravel r3 rust w4 db 6267.33 9.84ms 19.41ms 0 load 6.47 8.61 16.88
rss r3 rust w4 323992 6 pss 131290
laravel r3 rust w8 text 13899.53 4.30ms 12.06ms 0 load 6.68 8.62 16.84
laravel r3 rust w8 json 13888.64 4.53ms 10.72ms 0 load 6.68 8.62 16.84
laravel r3 rust w8 db 8595.12 7.66ms 15.55ms 0 load 6.78 8.61 16.79
rss r3 rust w8 574660 10 pss 174653
laravel r3 c w4 text 11946.77 5.43ms 6.73ms 0 load 6.56 8.53 16.72
laravel r3 c w4 json 11531.23 6.43ms 7.25ms 0 load 6.35 8.46 16.65
laravel r3 c w4 db 6646.92 10.36ms 13.80ms 0 load 6.33 8.42 16.59
rss r3 c w4 289516 6 pss 94668
laravel r3 c w8 text 15869.39 4.00ms 5.82ms 0 load 6.54 8.43 16.55
laravel r3 c w8 json 15229.49 4.13ms 8.15ms 0 load 6.54 8.43 16.55
laravel r3 c w8 db 9185.71 6.71ms 10.84ms 0 load 6.66 8.42 16.51
rss r3 c w8 504556 10 pss 115460
laravel r4 c w4 text 11917.39 5.30ms 6.28ms 0 load 6.44 8.34 16.44
laravel r4 c w4 json 11274.12 5.62ms 7.79ms 0 load 6.41 8.31 16.38
laravel r4 c w4 db 6689.04 9.11ms 11.68ms 0 load 6.22 8.23 16.32
rss r4 c w4 288848 6 pss 93118
laravel r4 c w8 text 14824.19 4.25ms 7.70ms 0 load 6.76 8.31 16.30
laravel r4 c w8 json 14253.60 4.21ms 6.56ms 0 load 7.34 8.41 16.29
laravel r4 c w8 db 8689.04 5.64ms 13.56ms 0 load 7.34 8.41 16.29
rss r4 c w8 509648 10 pss 116772
laravel r4 rust w4 text 9956.49 6.56ms 13.05ms 0 load 7.39 8.40 16.24
laravel r4 rust w4 json 8405.86 7.06ms 17.32ms 0 load 7.52 8.41 16.20
laravel r4 rust w4 db 5178.42 12.32ms 26.51ms 0 load 7.56 8.40 16.16
rss r4 rust w4 321636 6 pss 129605
laravel r4 rust w8 text 13200.29 4.56ms 11.22ms 0 load 8.00 8.48 16.14
laravel r4 rust w8 json 13723.12 4.43ms 10.89ms 0 load 8.16 8.51 16.11
laravel r4 rust w8 db 8587.02 7.12ms 18.59ms 0 load 8.16 8.51 16.11
rss r4 rust w8 572844 10 pss 171950
laravel r5 rust w4 text 10708.66 5.61ms 15.12ms 0 load 7.66 8.40 16.03
laravel r5 rust w4 json 10266.63 6.30ms 12.10ms 0 load 7.37 8.32 15.97
laravel r5 rust w4 db 6286.41 9.69ms 23.21ms 0 load 7.10 8.25 15.90
rss r5 rust w4 325080 6 pss 131325
laravel r5 rust w8 text 14034.38 4.16ms 11.53ms 0 load 7.17 8.25 15.86
laravel r5 rust w8 json 13988.43 4.18ms 10.70ms 0 load 7.24 8.24 15.82
laravel r5 rust w8 db 8698.95 6.57ms 17.50ms 0 load 7.24 8.24 15.82
rss r5 rust w8 574488 10 pss 174383
laravel r5 c w4 text 11844.50 5.57ms 7.02ms 0 load 6.74 8.12 15.74
laravel r5 c w4 json 11415.15 5.78ms 6.95ms 0 load 6.52 8.05 15.67
laravel r5 c w4 db 6588.08 10.44ms 11.57ms 0 load 6.32 7.99 15.61
rss r5 c w4 290652 6 pss 94063
laravel r5 c w8 text 15811.84 3.85ms 6.26ms 0 load 6.45 7.99 15.57
laravel r5 c w8 json 15119.42 4.16ms 7.69ms 0 load 6.58 7.99 15.53
laravel r5 c w8 db 9158.35 7.19ms 12.67ms 0 load 6.77 8.00 15.49
rss r5 c w8 509768 10 pss 117545
# end 2026-12-03T00:14:09Z load 6.77 8.00 15.49
```

</details>

<details><summary>Laravel, first run (Rust failed to start: missing TMPDIR; FPM with upstream keep-alive; not used in the tables) (<code>laravel-run1.out</code>)</summary>

```
# start 2026-12-02T23:38:35Z load 2.24 13.97 29.27
laravel r1 fpm w4 text 3258.01 1.18ms 775.57ms 4 load 2.54 13.83 29.15
laravel r1 fpm w4 json 3340.12 1.19ms 473.48ms 4 load 2.66 13.67 29.01
laravel r1 fpm w4 db 1924.25 2.04ms 1.19s 0 load 2.66 13.67 29.01
rss r1 fpm w4 70.61MiB / 30.86GiB 11.69MiB / 30.86GiB 
laravel r1 fpm w8 text 4577.81 1.73ms 511.06ms 8 load 3.21 13.42 28.77
laravel r1 fpm w8 json 4503.86 1.75ms 1.51s 2 load 3.83 13.38 28.67
laravel r1 fpm w8 db 2453.86 3.17ms 3.78ms 0 load 4.33 13.32 28.57
rss r1 fpm w8 62.39MiB / 30.86GiB 6.793MiB / 30.86GiB 
laravel r1 octane w4 text 7798.16 8.06ms 9.46ms 0 load 4.14 13.13 28.43
laravel r1 octane w4 json 7495.54 8.52ms 9.89ms 0 load 4.29 13.02 28.31
laravel r1 octane w4 db 5165.12 12.05ms 14.66ms 0 load 4.35 12.88 28.18
rss r1 octane w4 250.9MiB / 30.86GiB 
laravel r1 octane w8 text 10529.59 5.89ms 10.93ms 0 load 4.08 12.68 28.04
laravel r1 octane w8 json 10430.94 5.97ms 10.90ms 0 load 4.87 12.71 27.96
laravel r1 octane w8 db 7156.94 8.78ms 12.74ms 0 load 5.44 12.69 27.87
rss r1 octane w8 211.8MiB / 30.86GiB 
FAIL start rust w4
FAIL start rust w8
laravel r1 c w4 text 11936.60 5.20ms 7.10ms 0 load 5.33 12.55 27.75
laravel r1 c w4 json 11719.20 5.34ms 7.54ms 0 load 5.22 12.41 27.62
laravel r1 c w4 db 6842.84 9.66ms 11.18ms 0 load 5.12 12.27 27.49
rss r1 c w4 288540 6
laravel r1 c w8 text 16132.95 3.34ms 7.68ms 0 load 5.52 12.23 27.40
laravel r1 c w8 json 15773.22 3.31ms 7.18ms 0 load 5.79 12.18 27.30
laravel r1 c w8 db 9444.08 7.23ms 8.52ms 0 load 5.79 12.18 27.30
rss r1 c w8 506360 10
laravel r2 octane w4 text 7815.40 7.99ms 9.35ms 0 load 5.65 12.04 27.17
laravel r2 octane w4 json 7541.68 8.33ms 9.60ms 0 load 5.68 11.94 27.06
laravel r2 octane w4 db 5031.47 12.44ms 14.36ms 0 load 5.54 11.81 26.93
rss r2 octane w4 175.5MiB / 30.86GiB 
laravel r2 octane w8 text 10525.01 5.88ms 11.14ms 0 load 5.98 11.79 26.85
laravel r2 octane w8 json 10340.59 5.97ms 11.25ms 0 load 6.46 11.80 26.77
laravel r2 octane w8 db 7150.01 8.82ms 12.68ms 0 load 6.75 11.77 26.68
rss r2 octane w8 209.3MiB / 30.86GiB 
FAIL start rust w4
FAIL start rust w8
laravel r2 c w4 text 11963.96 5.44ms 6.71ms 0 load 6.53 11.64 26.56
laravel r2 c w4 json 11779.59 5.14ms 7.72ms 0 load 6.48 11.54 26.44
laravel r2 c w4 db 6819.32 8.76ms 13.63ms 0 load 6.29 11.42 26.32
rss r2 c w4 290544 6
laravel r2 c w8 text 16015.39 3.53ms 8.08ms 0 load 6.50 11.38 26.23
laravel r2 c w8 json 15587.43 3.62ms 6.43ms 0 load 6.50 11.38 26.23
laravel r2 c w8 db 9354.26 7.14ms 14.32ms 0 load 6.62 11.32 26.13
rss r2 c w8 504896 10
laravel r2 fpm w4 text 3201.93 1.23ms 959.41ms 4 load 6.49 11.22 26.02
laravel r2 fpm w4 json 3184.63 1.24ms 756.37ms 4 load 6.45 11.13 25.91
laravel r2 fpm w4 db 1871.44 2.10ms 2.46ms 4 load 6.34 11.03 25.80
rss r2 fpm w4 50.64MiB / 30.86GiB 7.008MiB / 30.86GiB 
laravel r2 fpm w8 text 4387.29 1.81ms 657.13ms 7 load 5.99 10.88 25.67
laravel r2 fpm w8 json 4329.82 1.82ms 827.46ms 6 load 6.47 10.90 25.60
laravel r2 fpm w8 db 2512.94 3.11ms 67.74ms 0 load 6.91 10.92 25.52
rss r2 fpm w8 62.85MiB / 30.86GiB 6.363MiB / 30.86GiB 
FAIL start rust w4
FAIL start rust w8
laravel r3 c w4 text 11971.78 5.14ms 7.57ms 0 load 6.32 10.65 25.28
laravel r3 c w4 json 11694.89 5.31ms 7.78ms 0 load 6.13 10.54 25.17
laravel r3 c w4 db 6831.66 9.72ms 11.19ms 0 load 6.13 10.54 25.17
rss r3 c w4 289920 6
laravel r3 c w8 text 15802.92 4.23ms 6.99ms 0 load 6.28 10.50 25.07
laravel r3 c w8 json 15315.40 2.93ms 7.64ms 0 load 6.42 10.46 24.98
laravel r3 c w8 db 8791.34 7.00ms 12.51ms 0 load 6.63 10.43 24.90
rss r3 c w8 504076 10
laravel r3 fpm w4 text 3275.12 1.20ms 969.77ms 4 load 6.50 10.34 24.79
laravel r3 fpm w4 json 3232.00 1.22ms 650.14ms 4 load 6.38 10.26 24.68
laravel r3 fpm w4 db 1948.71 2.02ms 873.30ms 2 load 6.38 10.26 24.68
rss r3 fpm w4 50.71MiB / 30.86GiB 6.613MiB / 30.86GiB 
laravel r3 fpm w8 text 4485.71 1.77ms 545.27ms 8 load 6.04 10.05 24.46
laravel r3 fpm w8 json 4384.64 1.80ms 147.10ms 8 load 6.35 10.05 24.38
laravel r3 fpm w8 db 2565.82 3.09ms 294.70ms 0 load 6.57 10.03 24.30
rss r3 fpm w8 62.61MiB / 30.86GiB 6.637MiB / 30.86GiB 
laravel r3 octane w4 text 7176.19 8.83ms 10.97ms 0 load 6.12 9.88 24.17
laravel r3 octane w4 json 6444.02 9.92ms 11.53ms 0 load 6.51 9.90 24.10
laravel r3 octane w4 db 4555.37 13.78ms 18.45ms 0 load 6.71 9.89 24.02
rss r3 octane w4 176.4MiB / 30.86GiB 
laravel r3 octane w8 text 10109.60 6.08ms 11.33ms 0 load 7.62 10.02 23.99
laravel r3 octane w8 json 9772.19 6.35ms 11.76ms 0 load 8.37 10.14 23.95
laravel r3 octane w8 db 6657.39 9.44ms 13.57ms 0 load 8.82 10.20 23.90
rss r3 octane w8 203.2MiB / 30.86GiB 
laravel r4 c w4 text 11453.29 5.60ms 7.35ms 0 load 8.51 10.11 23.80
laravel r4 c w4 json 11000.31 5.61ms 7.23ms 0 load 8.39 10.06 23.71
laravel r4 c w4 db 6411.67 9.29ms 17.80ms 0 load 8.20 10.00 23.61
rss r4 c w4 289372 6
laravel r4 c w8 text 15803.65 4.02ms 6.79ms 0 load 8.42 10.01 23.54
laravel r4 c w8 json 15127.79 4.15ms 6.01ms 0 load 8.42 10.01 23.54
laravel r4 c w8 db 9139.11 7.02ms 10.30ms 0 load 8.55 10.01 23.47
rss r4 c w8 506856 10
laravel r4 fpm w4 text 3249.35 1.22ms 1.02s 4 load 8.35 9.94 23.38
laravel r4 fpm w4 json 3173.77 1.24ms 673.02ms 4 load 8.40 9.93 23.30
laravel r4 fpm w4 db 1899.29 2.08ms 211.42ms 3 load 8.13 9.85 23.20
rss r4 fpm w4 51.03MiB / 30.86GiB 6.527MiB / 30.86GiB 
laravel r4 fpm w8 text 4448.74 1.80ms 1.30s 4 load 7.87 9.77 23.10
laravel r4 fpm w8 json 4346.30 1.83ms 850.42ms 4 load 7.97 9.75 23.03
laravel r4 fpm w8 db 2520.55 3.11ms 6.36ms 4 load 7.97 9.72 22.94
rss r4 fpm w8 62.34MiB / 30.86GiB 6.309MiB / 30.86GiB 
laravel r4 octane w4 text 7582.30 8.32ms 9.95ms 0 load 7.29 9.52 22.74
laravel r4 octane w4 json 7580.11 8.19ms 9.90ms 0 load 7.27 9.48 22.65
laravel r4 octane w4 db 5135.37 12.18ms 14.23ms 0 load 7.27 9.48 22.65
rss r4 octane w4 174.6MiB / 30.86GiB 
laravel r4 octane w8 text 10544.00 5.89ms 10.70ms 0 load 7.10 9.36 22.47
laravel r4 octane w8 json 10295.05 6.03ms 11.12ms 0 load 7.10 9.36 22.47
laravel r4 octane w8 db 6937.29 9.05ms 12.99ms 0 load 7.65 9.44 22.43
rss r4 octane w8 208.4MiB / 30.86GiB 
FAIL start rust w4
FAIL start rust w8
laravel r5 fpm w4 text 3209.64 1.23ms 1.01s 4 load 7.03 9.25 22.22
laravel r5 fpm w4 json 3207.21 1.23ms 661.33ms 4 load 7.03 9.25 22.22
laravel r5 fpm w4 db 1940.95 2.02ms 602.24ms 2 load 6.79 9.16 22.12
rss r5 fpm w4 50.66MiB / 30.86GiB 6.438MiB / 30.86GiB 
laravel r5 fpm w8 text 4404.57 1.80ms 583.42ms 8 load 6.60 9.04 21.95
laravel r5 fpm w8 json 4328.51 1.81ms 920.77ms 6 load 6.72 9.02 21.87
laravel r5 fpm w8 db 2601.83 3.05ms 3.66ms 1 load 6.72 9.02 21.87
rss r5 fpm w8 62.33MiB / 30.86GiB 6.828MiB / 30.86GiB 
laravel r5 octane w4 text 7904.48 7.91ms 9.25ms 0 load 6.08 8.81 21.66
laravel r5 octane w4 json 7665.71 8.13ms 9.83ms 0 load 5.99 8.74 21.57
laravel r5 octane w4 db 5191.11 12.03ms 14.35ms 0 load 5.99 8.70 21.49
rss r5 octane w4 175.3MiB / 30.86GiB 
laravel r5 octane w8 text 10319.11 6.03ms 11.14ms 0 load 6.39 8.73 21.43
laravel r5 octane w8 json 10151.98 6.12ms 11.32ms 0 load 6.84 8.79 21.38
laravel r5 octane w8 db 6865.39 9.12ms 17.28ms 0 load 7.33 8.86 21.34
rss r5 octane w8 212.1MiB / 30.86GiB 
FAIL start rust w4
FAIL start rust w8
laravel r5 c w4 text 11745.03 4.76ms 7.39ms 0 load 7.15 8.79 21.25
laravel r5 c w4 json 11454.88 5.70ms 6.93ms 0 load 6.90 8.71 21.16
laravel r5 c w4 db 6739.72 8.69ms 12.85ms 0 load 6.66 8.64 21.06
rss r5 c w4 291088 6
laravel r5 c w8 text 15683.11 3.76ms 6.61ms 0 load 6.66 8.64 21.06
laravel r5 c w8 json 15476.57 4.14ms 5.49ms 0 load 6.85 8.64 21.00
laravel r5 c w8 db 9122.54 5.43ms 10.33ms 0 load 7.02 8.65 20.93
rss r5 c w8 506708 10
# end 2026-12-02T23:45:52Z load 7.02 8.65 20.93
```

</details>
