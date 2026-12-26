# Per-request cost, 2026-12-26 (run 20261226T141433Z)

    date=20261226T141433Z
    host=Linux 7.0.0-42-generic x86_64
    cpu=12th Gen Intel(R) Core(TM) i7-1255U
    server_cpus=2 client_cpus=4-5 clk_tck=100
    requests=20000 strace_requests=4000 warmup=3000 rounds=3 concurrency=1 16
    pam=pam 2.2.43 (/home/tars/pam-team/ws/dev3/pam-1252/c/build/bin/pam)
    frankenphp=FrankenPHP v1.14.2 PHP 8.6.1 Caddy v2.11.9 h1:bhZtcRKQOq0fuLvEgCdPYvUxXyGn9kzjG4lh2332DTE= sha256=241f2c595e7fb1b4
    wrk=wrk debian/4.1.0-4build3 [epoll] Copyright (C) 2012 Will Glozer
    strace=strace -- version 6.19

- frankenphp: `{"php": "8.6.1", "sapi": "frankenphp", "opcache": true, "jit": "tracing", "jit_on": true, "jit_buffer_size": 134217712, "validate_timestamps": false, "memory_limit": "128M", "extensions": 79}`
- pam: `{"php": "8.5.13", "sapi": "embed", "opcache": true, "jit": "tracing", "jit_on": true, "jit_buffer_size": 134217712, "validate_timestamps": false, "memory_limit": "128M", "extensions": 53}`

| route | conns | runtime | CPU µs/req (median) | min–max | user | sys |
|---|---:|---|---:|---:|---:|---:|
| headers | 1 | frankenphp | **93.8** | 77.9–99.9 | 67.1 | 26.7 |
| headers | 1 | pam | **40.9** | 33.8–41.2 | 29.3 | 11.5 |
| headers | 16 | frankenphp | **77.7** | 64.2–82.2 | 57.3 | 20.4 |
| headers | 16 | pam | **31.4** | 28.6–42.0 | 22.4 | 9.0 |
| plain | 1 | frankenphp | **62.4** | 62.4–89.7 | 38.6 | 24.0 |
| plain | 1 | pam | **25.5** | 22.5–28.3 | 15.0 | 10.5 |
| plain | 16 | frankenphp | **53.3** | 52.3–56.7 | 35.7 | 18.4 |
| plain | 16 | pam | **18.6** | 14.7–26.9 | 11.3 | 7.4 |

Syscalls per request, route `headers`, 1 connection(s); requests in the difference: frankenphp 4012, pam 4002

| syscall | frankenphp | pam |
|---|---:|---:|
| futex | 4.12 (0.01 err) | 0.00 |
| read | 2.60 (1.60 err) | -0.00 |
| timer_settime | 2.00 | 0.00 |
| epoll_wait | 0.00 | 1.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| nanosleep | 0.90 | 0.00 |
| epoll_pwait | 0.89 | 0.00 |
| accept4 | 0.01 | 0.00 |
| epoll_ctl | 0.01 | 0.00 |
| sched_yield | 0.01 | 0.00 |
| setsockopt | 0.01 | 0.00 |
| **total** | **13.55** | **3.01** |

Syscalls per request, route `headers`, 16 connection(s); requests in the difference: frankenphp 4002, pam 4001

| syscall | frankenphp | pam |
|---|---:|---:|
| futex | 3.96 (0.01 err) | 0.00 |
| read | 2.81 (1.81 err) | 0.00 |
| timer_settime | 2.00 | 0.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| epoll_pwait | 0.07 | 0.00 |
| epoll_wait | 0.00 | 0.07 |
| **total** | **11.85** | **2.07** |

Syscalls per request, route `plain`, 1 connection(s); requests in the difference: frankenphp 4006, pam 4002

| syscall | frankenphp | pam |
|---|---:|---:|
| futex | 4.07 | 0.00 |
| read | 2.63 (1.63 err) | 0.00 |
| timer_settime | 2.00 | 0.00 |
| epoll_wait | 0.00 | 1.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| epoll_pwait | 0.78 | 0.00 |
| nanosleep | 0.39 | 0.00 |
| sched_yield | 0.01 | 0.00 |
| setsockopt | 0.01 | 0.00 |
| **total** | **12.91** | **3.01** |

Syscalls per request, route `plain`, 16 connection(s); requests in the difference: frankenphp 4006, pam 4002

| syscall | frankenphp | pam |
|---|---:|---:|
| futex | 3.95 | 0.00 |
| read | 2.80 (1.80 err) | 0.00 |
| timer_settime | 2.00 | 0.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| epoll_pwait | 0.07 | 0.00 |
| epoll_wait | 0.00 | 0.07 |
| nanosleep | 0.01 | 0.00 |
| **total** | **11.85** | **2.08** |
