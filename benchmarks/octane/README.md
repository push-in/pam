# PAM Octane benchmark lab

This lab runs the same Laravel fixture with one application worker on PAM,
FrankenPHP and OpenSwoole, all on PHP 8.5.14 (the release PAM embeds). Base
images are pinned by digest. `wrk` receives identical thread, connection,
duration and route settings.

FrankenPHP runs twice:

- `frankenphp`: `php artisan octane:frankenphp`, the command and Caddyfile
  Laravel Octane gives its users (`try_files` in `php_server`, FrankenPHP's
  default thread count), in `Dockerfile.frankenphp` (the image plus `pcntl`,
  which Octane needs);
- `frankenphp-match`: `Caddyfile`, the worker inside `php_server` with
  `match *`, so every request goes straight to the worker without a file
  lookup (FrankenPHP's performance guide).

FrankenPHP and OpenSwoole read OPcache and JIT from `opcache.ini`; PAM's
workers set the same values. The fixture's `/api/runtime` route reports what
each worker actually runs with, and the measurement gate requires the same PHP
version and the same `opcache.enable`, `opcache.validate_timestamps`,
`opcache.jit` and `opcache.jit_buffer_size` in all four.

A run that supports a published number is exported to
`results/published/<stamp>.csv` (every round) and `<stamp>.env` (host, images,
each worker's settings, gate outcome), which Git keeps:

```bash
PAM_BENCH_RUN_URL=<run url> php benchmarks/octane/export-results.php <results dir>
```

```bash
PAM_BENCH_ROUNDS=3 PAM_BENCH_DURATION=15s benchmarks/octane/run.sh
```

The release matrix runs the same suite with several equal worker counts. It
requires PAM to retain at least 80% of FrankenPHP's median dynamic throughput, in
both configurations,
at every point while keeping dynamic p99 below 100 ms:

```bash
PAM_BENCH_ROUNDS=5 \
PAM_BENCH_DURATION=30s \
PAM_BENCH_WORKER_MATRIX="1 4 8" \
benchmarks/octane/matrix.sh
```

Release evidence requires at least five rounds per scenario. Each round rotates
the scenario order, performs a fresh warmup, and retains the raw output. The
gate also rejects a relative median absolute deviation above 5%, any transport
or HTTP error, or a PAM dynamic p99 above 100 ms. A one-round run is calibration
only and can never pass the measurement gate. Override the two release floors
only for stricter private environments with `PAM_BENCH_MIN_DYNAMIC_RATIO` and
`PAM_BENCH_MAX_DYNAMIC_P99_US`; published PAM evidence uses the defaults.

`metadata.json` records the exact source commit and dirty state, PAM binary
hash, pinned container digest, host CPU/kernel/governor, load and every workload
parameter. Results from a dirty tree are useful during development but are not
publishable release evidence.

The soak runner records the measured duration, worker/thread/connection counts,
binary hash, runtime order, and RSS-growth limit before it creates the evidence
manifest. This keeps a passing memory result attributable to the exact Linux
binary and workload that produced it.

The report deliberately separates two claims:

- `uncached`, `blade`, `database` and `large-json`: every request executes the
  Laravel Kernel, covering minimal JSON, compiled Blade, SQLite through the
  query builder and a larger serialization workload;
- `edge-cache`: PAM's explicitly configured native public-response cache is
  compared with full Laravel execution on runtimes without that feature.

The 5x gate applies only to the named edge-cache scenario. It must never be
reported as a 5x improvement for arbitrary dynamic Laravel requests. Raw `wrk`
output, latency percentiles, errors, server logs and the aggregate JSON are kept
under `benchmarks/octane/results` locally and ignored by Git.

The runner also samples the complete process tree for RSS, CPU and process
count. `resources.json` is evidence alongside throughput, not a replacement for
it. Any socket error, timeout or non-2xx response fails the zero-error gate.

Each measured round also records the server's CPU time: user plus system time
of its whole process tree (or container), read before and after the round.
The round JSON carries `server_cores` (CPU seconds over wall seconds) and
`cpu_us_per_request`; `report.json` has their medians per scenario and a
`*_cpu_per_request_ratio` (PAM over the other runtime, below 1 when PAM spends
less CPU per request). With one PHP worker, FrankenPHP serves HTTP from Go
threads that can run on a second CPU, while PAM serves HTTP and PHP on the
worker's thread, so throughput alone hides how many cores each server used.

For the same reason, `run.sh` runs the four dynamic scenarios a second time
with every server on one CPU, the first CPU of the server cpuset by default.
That pass writes to `results/one-cpu/`, appears as `one_cpu` in `report.json`
and as rows with its `server_cpuset` in the exported CSV, and counts for the
measurement gate like the main pass. Set `PAM_BENCH_ONE_CPU_CPUSET` to choose
the CPU, or `PAM_BENCH_ONE_CPU_PASS=0` to skip it; the worker matrix skips it,
and so does a server cpuset of one CPU.

Every comparison, worker matrix, and soak run also creates an
`evidence-manifest.json`. The manifest records the sequential integer suite ID,
source metadata, parameters, gate outcome, byte size, and SHA-256 digest of every
JSON, CSV, log, and raw text artifact. The runner verifies the manifest before a
run can finish successfully:

```bash
php benchmarks/octane/evidence-manifest.php \
  benchmarks/octane/results 1 --verify
```

Suite IDs are `1` for a comparison, `2` for a worker matrix, `3` for a soak,
and `4` for controlled overload.

The overload suite proves bounded failure behavior independently from happy-path
throughput. It fixes PAM at one worker and a queue capacity of one, sends one
concurrent burst to the 50 ms fixture, and passes only when useful work returns
`200`, excess work returns `503` with `Retry-After`, no other status appears,
and a subsequent health request returns `200`:

```bash
PAM_OVERLOAD_CONCURRENCY=32 benchmarks/octane/overload.sh
```

The `Performance evidence` GitHub Actions workflow runs suite 1 weekly and lets
maintainers dispatch any suite by its integer ID. It builds the exact checked-out
commit, verifies the generated manifest in a separate step, and retains raw
results for 30 days even when a gate fails. A failed run is diagnostic evidence,
not publishable benchmark evidence; only an artifact containing a verified
manifest and passing report gates may support a performance claim.
