# Performance offensive

PAM's persistent worker path is intentionally small. Request bodies transfer
ownership into the PHP executor instead of being copied; worker generations,
bounded queues and backpressure preserve predictable latency under load.

## Optimized builds

```bash
scripts/build-release-linux.sh shared v<version> linux-x86_64 dist   # c/build
scripts/build-release-linux.sh static v<version> linux-x86_64 dist   # c/build-static
scripts/build-release-linux.sh pgo v<version> linux-x86_64 dist      # c/build-pgo
```

`shared` links the C core to the bundled `libphp.so`. `static` links PHP and
every bundled extension into `pam` (c/tools/build-static-php.sh), which
removes the dlopen and relocation work of each start. `pgo` builds PHP and the
core instrumented, trains them with c/tools/pgo-train.sh (tooling commands,
scripts, HTTP, WebSocket and the e2e suite), then rebuilds both with the
profile and link-time optimization; it is the Linux x86_64 release build. The
recipe and its measurements are in c/mk/pgo.mk and
docs/benchmarks-rustless.md.

## Regression evidence

The checked-in benchmark suites report p50, p95, p99, throughput, error rate,
startup/recovery latency, and memory. Run the HTTP matrix and soak protocol from
[`benchmarks/README.md`](../benchmarks/README.md); process-manager recovery has
its own reproducible harness under `benchmarks/process-manager`.

Compare identical hardware, PHP runtime, worker count, connection policy,
payload, warmup, sample count, and thermal state. Never accept an average-only
win that makes p99, errors, or resident memory worse. Pull requests retain the
functional contracts; evidence workflows run the heavier load and soak gates
and publish their raw artifacts.
