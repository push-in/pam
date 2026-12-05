# C vs Rust `pam`: medians

- pam rustless benchmark 2026-12-05T04:46:40Z
- c: /home/davidbalbino/Documentos/Pushin/phast-norust-rm/c/build-pgo/bin/pam (pam 3.0.0-dev)
- rust: /home/davidbalbino/.local/share/pam/v2.2.27-linux-x86_64/bin/pam (pam 2.2.27), launcher /home/davidbalbino/.local/bin/pam
- git: 64bacb2d rounds=5 duration=3s quick=0 phases=stacks
- cpus: server 1-4,6-9 client 0,5,10,11 nice +0; 22 threads; governor powersave
- tools: wrk debian/4.1.0-3build1, hyperfine 1.12.0
- Lines dropped for a 1-minute load above 15: 0

## Laravel stacks (same app with laravel/octane, every stack on the same 4 CPUs, wrk -t2 -c64)

| Workers | Route | C pam req/s | Rust pam req/s | PHP-FPM + nginx req/s | Octane + FrankenPHP req/s | C/Rust | C/Octane | C/FPM | n |
|---:|---|---:|---:|---:|---:|---:|---:|---:|---:|
| 4 | text | 8,203 | 7,483 | 2,210 | 5,451 | 1.10x | 1.50x | 3.71x | 5/5/5/5 |
| 4 | db | 5,671 | 5,270 | 1,656 | 4,089 | 1.08x | 1.39x | 3.42x | 5/5/5/5 |
| 8 | text | 8,057 | 7,294 | 2,208 | 5,578 | 1.10x | 1.44x | 3.65x | 5/5/5/5 |
| 8 | db | 5,656 | 5,154 | 1,648 | 4,355 | 1.10x | 1.30x | 3.43x | 5/5/5/5 |

| Workers | Route | C pam p50 / p99 ms | Rust pam p50 / p99 ms | PHP-FPM + nginx p50 / p99 ms | Octane + FrankenPHP p50 / p99 ms | errors C/R/FPM/Oct |
|---:|---|---:|---:|---:|---:|---:|
| 4 | text | 7.220 / 9.280 | 7.810 / 14.110 | 28.640 / 31.290 | 11.640 / 16.310 | 0/0/0/0 |
| 4 | db | 10.870 / 13.660 | 10.920 / 20.810 | 38.170 / 40.450 | 15.400 / 19.810 | 0/0/0/0 |
| 8 | text | 6.820 / 14.600 | 8.130 / 16.710 | 28.660 / 31.950 | 11.110 / 23.360 | 0/0/0/0 |
| 8 | db | 11.160 / 18.810 | 12.290 / 23.010 | 38.230 / 43.070 | 14.350 / 26.090 | 0/0/0/0 |

Idle memory after the routes (PSS of the `pam` process tree; cgroup usage from `docker stats`, summed over nginx and PHP-FPM):

| Workers | C pam MB | Rust pam MB | PHP-FPM + nginx MB | Octane + FrankenPHP MB |
|---:|---:|---:|---:|---:|
| 4 | 87.8 | 125.2 | 54.8 | 131.7 |
| 8 | 106.4 | 153.0 | 66.0 | 140.0 |

## Where C is not better

- Nothing: every row is better for C by at least 2%.
