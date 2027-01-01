# Core benchmark (layer 0)

PAM's HTTP core against HTTP servers without PHP, on the same machine, the
same CPUs and the same number of workers:

```bash
benchmarks/core/run.sh <server|all>
```

It is HTTP/1.1 only, over plain TCP or, with `SCHEME=https`, TLS 1.3
([HTTPS](#https)), with two routes:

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
| `caddy` | `respond` for `/plaintext`, `file_server` for the file (`conf/Caddyfile`); `CADDY_BIN` is Caddy or FrankenPHP, which is Caddy with PHP (unused here) | `GOMAXPROCS=4` |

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

`all` is every server but `caddy`, which runs when named
(`benchmarks/core/run.sh caddy`, with `CADDY_BIN`) and with `SCHEME=https`.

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
| `PAM_BIN`, `NGINX_BIN`, `CADDY_BIN`, `WRK_BIN`, `CARGO_BIN`, `OPENSSL_BIN` | `pam`, unset, unset, `wrk`, `cargo`, `openssl` | binaries; a server whose binary is missing stops the run |
| `SCHEME` | `http` | `https`: TLS 1.3 ([HTTPS](#https)) |
| `WORKERS` | `4` | workers or threads of every server |
| `SERVER_CPUS` / `CLIENT_CPUS` | `0-3` / `8-11` | `taskset` CPUs of the servers and of wrk |
| `CONNECTION_SETS` / `PIPELINES` | `64 512` / `1 16` | wrk connections, and requests written at once per connection |
| `THREADS` | `4` | wrk threads |
| `DURATION` / `WARMUP` / `ROUNDS` | `15s` / `5s` / `3` | each measurement is preceded by a warm-up of the same server and route |
| `MAX_LOAD` | `12` | a measurement that starts or ends with a higher 1-minute load is left out of the report |
| `PORT` | `18597` | the servers listen on the next ports |
| `CORE_RESULTS` | `results/` | where the CSV and the `.env` go |
| `HANDSHAKES` | `new resumed` | with `https`, the handshake sets after the others; empty for none |
| `HANDSHAKE_CLIENTS` | `16` | `openssl s_time` processes at once in the `hs-new` set |
| `HANDSHAKE_SERVER_CPUS` | the first CPU of `SERVER_CPUS` | the CPUs of the server under test during the handshake sets |

Like `benchmarks/matrix/run.sh`, whose helpers and `report.php` it uses, the
script starts every server at once, checks that every server answers every
route with the same body (SHA-256) and content type, and then goes connection
set by connection set, route by route and server by server, in an order that
rotates every round. Each measurement goes to `results/<stamp>.csv` with req/s,
p50, p99, errors, the memory of the server's process tree (PSS, and the anon
part the kernel cannot drop), the load before and after, and the CPU time of
the server's process tree: per request in µs (`server_cpu_us`) and as a share of
its CPUs (`server_busy`). A `server_busy` well under 1 says the server waited
for the clients: the req/s of that measurement is wrk's limit, not the
server's. CSVs recorded before these two columns have none. The `.env` beside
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

## HTTPS

With `SCHEME=https` every server listens with TLS 1.3 and the same ECDSA P-256
certificate, which `run.sh` makes once in `.build/tls` (`CORE_TLS_DIR`):

| Server | TLS |
| --- | --- |
| `pam`, `pam-cache` | the core's TLS (`tlsCert`/`tlsKey` of `listen()`), OpenSSL linked into the pam binary |
| `nginx` | `conf/nginx-tls.conf`; an nginx built `--with-http_ssl_module` |
| `caddy` | `conf/caddy-https.conf` (Go's `crypto/tls`) |

The Rust servers of `servers/` have no TLS listener yet, so `all` is `pam`,
`pam-cache`, `nginx` and `caddy`, and naming another one stops the run.

The clients (wrk, `openssl s_time`, `openssl s_client`) run with
`OPENSSL_CONF=conf/client-openssl.cnf`: they offer only TLS 1.3, only
`TLS_AES_128_GCM_SHA256` and only the X25519 group. Without it OpenSSL 3.5
offers the hybrid X25519MLKEM768 first, which costs a server about 10% more per
handshake and which some servers take and others do not. Before anything is
timed, `run.sh` checks that every server negotiates exactly that, and records
in the `.env` what each negotiated and whether it resumes a session from its
own ticket.

After the keep-alive sets come the handshake sets (`HANDSHAKES`), on
`/plaintext`:

- `hs-new`: `HANDSHAKE_CLIENTS` processes of `openssl s_time -new`, each
  connecting, finishing a full handshake and closing, over and over, without a
  request. The `rps` column is handshakes per second (`route` is `handshake`).
- `hs-resumed-c64`: wrk with `Connection: close` on the first connection set
  (64): a new connection per request, which wrk resumes with the session of the
  previous one (a TLS 1.3 PSK handshake, still with an X25519 exchange, and one
  request).

A client does more work per handshake than the server (it verifies the
signature), so with the server on as many CPUs as wrk, the clients run out of
CPU first: on the machine of the first runs, the 4 server CPUs were 43% to 49%
busy. During the handshake sets `run.sh` therefore moves the server under test
to `HANDSHAKE_SERVER_CPUS` (one CPU by default) and back after. Check
`server_busy`: it has to be about 1 for the handshake rate to be the server's.

The cost of the crypto is OpenSSL's in PAM and nginx, and in a full TLS 1.3
handshake it is nearly all of the work: under callgrind, 97% of the
instructions of PAM's `SSL_do_handshake` are libcrypto and libssl (the X25519
key exchange 43%, the TLS 1.3 key schedule 16%, two session tickets 11%, the
ECDSA signature 11%). A server on the same library cannot be much faster per
handshake than another; the `.env` records the OpenSSL of PAM (the one linked into
the pam binary), of nginx (`built with`) and of the clients.

PAM's TLS has two modes. When a worker has at least 3 CPUs (its affinity
divided by the workers), two helper threads per worker run the handshakes and
the record crypto, and the worker reads plaintext from a socketpair; otherwise
the worker does the TLS itself. With `WORKERS=4` on 4 CPUs, as by default, the
workers do it themselves. The helper threads cost more system calls per
request: over a keep-alive connection, `cost.sh syscalls pam-cache /plaintext`
counted 11.5 per request with them (a worker unpinned on 12 CPUs) against 3.1
without (pinned to one CPU), the same as nginx's 3.1. `cost.sh` pins every
server to one CPU (`COST_CPU`), so it measures the worker doing its own TLS.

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
SCHEME=https benchmarks/core/profile/cost.sh ir pam-cache /plaintext   # over TLS 1.3 keep-alive connections
```

Each mode loads the server twice (`wrk -t1 -c8`, `SHORT` and `LONG` seconds,
3 and 12 by default) and divides the difference by the difference in requests,
so the boot does not count. The server runs on one CPU
(`COST_CPU`, 0 by default), like a worker of the others. When the long run did not serve at least half
of `LONG/SHORT` times the requests of the short one (a loaded machine slowed
one of them), the difference is not the cost of a request: `cost.sh` says so
and exits with 1 instead of printing it. `ir` groups the instructions into PHP, PAM's core,
libc and the rest (`profile/cgself.py`) and lists the functions that cost the
most. It needs valgrind (`VALGRIND_BIN`) and strace, and a `run.sh` run before
it, which builds the Rust servers and the 16 KiB file.

### TLS modes

`profile/tls-modes.sh` compares PAM's TLS modes on the same CPUs (3 by
default): one worker with helper threads that run the handshakes and the
record crypto (`relay`, the default), one worker with helpers that run only
the handshakes (`handshake`, `PAM_TLS_OFFLOAD=handshake`), and one worker per
CPU without helpers (`inline`). It interleaves the modes over `ROUNDS` rounds
of `SCHEME=https run.sh`, prints the medians and, unless `SYSCALLS=0`, the
system calls per keep-alive request of each mode:

```bash
benchmarks/core/profile/tls-modes.sh                  # pam-cache, all three modes
SERVER=pam benchmarks/core/profile/tls-modes.sh relay handshake
```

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
