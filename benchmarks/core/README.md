# Core benchmark (layer 0)

PAM's HTTP core against HTTP servers without PHP, on the same machine, the
same CPUs and the same number of workers:

```bash
benchmarks/core/run.sh <server|all>
```

This first delivery is HTTP/1.1 only, with two routes:

- `GET /plaintext`: the 13 bytes `Hello, World!`, `text/plain`;
- `GET /static/16k.bin`: a 16 KiB file from the disk, `application/octet-stream`.

Each route is timed with 64 and 512 connections, with and without HTTP/1.1
pipelining of 16 requests (the TechEmpower plaintext test), so a run has four
tables: `c64`, `c512`, `c64-p16` and `c512-p16`.

## Servers

| Server | What answers | Workers |
| --- | --- | --- |
| `pam` | `pam start apps/pam/server.php`: a `Pam\Http\Server` PHP handler answers both routes; the file is read on every request | `--workers 4` |
| `pam-cache` | the same app with the core's response cache on (`responseCache`, `Cache-Control: public, s-maxage=3600`): after the first request each worker answers from C, without PHP (`X-Pam-Cache: HIT`) | `--workers 4` |
| `axum` | axum 0.8 on hyper/Tokio, `ServeDir` of tower-http for the file | 4 Tokio worker threads |
| `actix` | actix-web 4, actix-files for the file | 4 workers |
| `may-minihttp` | may_minihttp on the may coroutines; the crate has no file server, so the file is read on every request | 4 may workers |
| `nginx` | `return 200` for `/plaintext`, `sendfile` for the file (`conf/nginx.conf`) | 4 worker processes |

PAM's core has no file server of its own: a file is the response of a PHP
handler. The response cache is the one path of the core that answers a fixed
response without PHP. It is the path a production app takes for cacheable
pages, so `pam-cache` stands for the core's ceiling and `pam` for a PHP
handler. Neither row adds anything to PAM for this benchmark. Each worker has
a cache of its own, so before timing `run.sh` asks until the answer is a
`HIT`.

The Rust servers are in `servers/` (one Cargo workspace, `Cargo.lock`
pinned), built with the release profile of the TechEmpower Rust entries
(`opt-level = 3`, fat LTO, one codegen unit, `panic = "abort"`) and without
`target-cpu=native`, since the PAM release is built for generic x86-64 too.
Every server sets `TCP_NODELAY`. axum's `serve` leaves it off by default, and
Nagle's algorithm then holds the body behind the headers for the delayed ACK
(40 ms), so the axum server turns it on as axum documents.

## Quick start

```bash
export PAM_BIN=pam                     # or the bin/pam of a local build
export NGINX_BIN=/path/to/sbin/nginx   # built with the rewrite module (`return`)
export WRK_BIN=wrk
benchmarks/core/run.sh all
```

`run.sh` builds the Rust servers with `cargo build --release --locked` into
`.build/target` (about a minute on 4 cores; `CORE_BUILD` moves `.build`).
Rust comes from rustup:

```bash
curl -sSfO https://static.rust-lang.org/rustup/dist/x86_64-unknown-linux-gnu/rustup-init
curl -sSfO https://static.rust-lang.org/rustup/dist/x86_64-unknown-linux-gnu/rustup-init.sha256
sha256sum -c rustup-init.sha256 && chmod +x rustup-init
./rustup-init -y --no-modify-path --profile minimal --default-toolchain stable
```

The first results were measured with rustc 1.101.0.

## Settings

| Variable | Default | |
| --- | --- | --- |
| `PAM_BIN`, `NGINX_BIN`, `WRK_BIN`, `CARGO_BIN` | `pam`, unset, `wrk`, `cargo` | binaries; a server whose binary is missing stops the run |
| `WORKERS` | `4` | workers or threads of every server |
| `SERVER_CPUS` / `CLIENT_CPUS` | `0-3` / `8-11` | `taskset` CPUs of the servers and of wrk |
| `CONNECTION_SETS` / `PIPELINES` | `64 512` / `1 16` | wrk connections, and requests written at once per connection |
| `THREADS` | `4` | wrk threads |
| `DURATION` / `WARMUP` / `ROUNDS` | `15s` / `5s` / `3` | each measurement is preceded by a warm-up of the same server and route |
| `MAX_LOAD` | `12` | a measurement that starts or ends with a higher 1-minute load is left out of the report |
| `PORT` | `18597` | the servers listen on the next ports |
| `CORE_RESULTS` | `results/` | where the CSV and the `.env` go |

Like `benchmarks/matrix/run.sh`, whose helpers and `report.php` it uses, the
script starts every server at once, checks that every server answers every
route with the same body (SHA-256) and content type, and then goes connection
set by connection set, route by route and server by server, in an order that
rotates every round. Each measurement goes to `results/<stamp>.csv` with req/s,
p50, p99, errors, the memory of the server's process tree (PSS, and the anon
part the kernel cannot drop) and the load before and after. The `.env` beside
it has the machine, the versions (crates from `Cargo.lock`), the SHA-256 of
every binary and the header and body bytes of every answer. At the end
`report.php` prints the medians of the rounds, with `pam` and `pam-cache` over
each other server.

With pipelining, wrk measures the latency of a batch of 16 requests, not of
each one; the p99 of the `-p16` tables is not comparable with the others.
wrk 4.1 is also not a reliable source of percentiles there: it sometimes
prints `99%  0.00us` (in one run, next to a p50 of 344 ms). `run.sh` records
no percentile then (an empty `p50_ms`/`p99_ms`), and `report.php` takes the
median of the rounds that have one, or prints `-`. Read the `-p16` p99 as an
indication only; a latency verdict needs a generator that measures every
request.

## Results

`results/` keeps the CSV and the `.env` of every published run.
`20261231T022553Z` (3 rounds of 10 s, pam 2.2.45) is the first full run. The
machine's 1-minute load was 19.9 to 40.2 throughout, so every measurement is
above `MAX_LOAD` and the run does not count as a result: it checks the harness
end to end (`MAX_LOAD=999 php ../matrix/report.php <csv>` prints it anyway).
Its 22 percentiles of `0.000` (all in `-p16` sets) are wrk's missing ones, not
measurements, and are empty in the CSV.
The instruction and system call counts of "Cost of a request" do not depend
on the load.

`tests/results_test.sh` checks what the harness records and reports (no
server needed): the missing percentiles, the medians, and the refusals of
`cost.sh`.

## Cost of a request

Throughput moves with the load of the machine; the work a request costs does
not. `profile/cost.sh` measures it on one worker of any server:

```bash
benchmarks/core/profile/cost.sh ir pam /plaintext              # user-space instructions (callgrind)
benchmarks/core/profile/cost.sh syscalls nginx /plaintext 16   # system calls (strace), pipelining 16
```

Each mode loads the server twice (`wrk -t1 -c8`, `SHORT` and `LONG` seconds,
3 and 12 by default) and divides the difference by the difference in requests,
so the boot does not count. When the long run did not serve at least half
of `LONG/SHORT` times the requests of the short one (a loaded machine slowed
one of them), the difference is not the cost of a request: `cost.sh` says so
and exits with 1 instead of printing it. `ir` groups the instructions into PHP, PAM's core,
libc and the rest (`profile/cgself.py`) and lists the functions that cost the
most. It needs valgrind (`VALGRIND_BIN`) and strace, and a `run.sh` run before
it, which builds the Rust servers and the 16 KiB file.

## Evaluated packages

These crates are only built for this benchmark. Nothing from `servers/` goes
into the pam binary, its runtime or any package. Checked on 2026-12-31:

| Crate | Version | License | Maintainer | Downloads (all / 90 days) | Last release | Advisories |
| --- | --- | --- | --- | --- | --- | --- |
| axum | 0.8.9 | MIT | tokio-rs | 722 M / 223 M | 2026-04 | none for 0.8.9 |
| tokio | 1.55.1 | MIT | tokio-rs | 1,436 M / 413 M | 2026-12 | none for 1.55.1 |
| hyper | 1.13.1 | MIT | hyperium | 1,348 M / 379 M | 2026-12 | none for 1.13.1 |
| tower-http | 0.7.1 | MIT | tower-rs | 796 M / 303 M | 2026-08 | none for 0.7.1 |
| actix-web | 4.25.2 | MIT OR Apache-2.0 | actix | 98 M / 15 M | 2026-12 | none for 4.25.2 |
| actix-files | 0.7.11 | MIT OR Apache-2.0 | actix | 14 M / 2 M | 2026-12 | none for 0.7.11 |
| may | 0.3.54 | MIT OR Apache-2.0 | Xudong-Huang | 210 k / 22 k | 2026-12 | none for 0.3.54 |
| may_minihttp | 0.1.11 | MIT OR Apache-2.0 | Xudong-Huang | 35 k / 2 k | 2024-09 | none |

may_minihttp is small and has had no release since 2024-09. It is here because
it is among the fastest plaintext servers of the TechEmpower rounds, not as a
dependency to rely on. The advisories are the RustSec database
(`rustsec/advisory-db`) for all 162 packages of `Cargo.lock`. Every advisory
of a locked crate has a patched range that includes the locked version.
