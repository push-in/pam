# PAM e2e benchmark

- Date: 2026-12-02 17:48 UTC
- Reference: `/home/davidbalbino/.local/bin/pam` (pam 2.2.27)
- Candidate: `/home/davidbalbino/.local/bin/pam` (pam 2.2.27)
- CLI: hyperfine --warmup 3 --runs 30 (nice -n 10); HTTP: wrk -t2 -c64 -d5s (nice -n 10)

## CLI startup

| Command | Mean [ms] | Min [ms] | Max [ms] | Relative |
|:---|---:|---:|---:|---:|
| `reference script-hello` | 30.3 ± 3.0 | 25.6 | 39.1 | 1.02 ± 0.16 |
| `candidate script-hello` | 29.7 ± 3.4 | 25.9 | 38.6 | 1.00 |

| Command | Mean [ms] | Min [ms] | Max [ms] | Relative |
|:---|---:|---:|---:|---:|
| `reference inline-code` | 31.0 ± 4.2 | 26.3 | 40.5 | 1.00 |
| `candidate inline-code` | 31.4 ± 4.4 | 26.5 | 40.1 | 1.01 ± 0.20 |

| Command | Mean [ms] | Min [ms] | Max [ms] | Relative |
|:---|---:|---:|---:|---:|
| `reference cli-version` | 5.1 ± 0.5 | 3.8 | 6.0 | 1.06 ± 0.14 |
| `candidate cli-version` | 4.8 ± 0.4 | 3.9 | 5.5 | 1.00 |

## HTTP (http/basic)

| Path | Reference req/s | Candidate req/s | Cand/Ref | Reference p99 | Candidate p99 |
|---|---:|---:|---:|---:|---:|
| /text | 73991.49 | 72792.12 | 0.98x | 1.37ms | 1.40ms |
| /json | 70116.20 | 69817.96 | 1.00x | 1.44ms | 1.45ms |
