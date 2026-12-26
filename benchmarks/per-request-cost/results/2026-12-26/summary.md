# Per-request cost, 20261226T123340Z

    date=20261226T123340Z
    host=Linux 7.0.0-42-generic x86_64
    cpu=12th Gen Intel(R) Core(TM) i7-1255U
    server_cpus=2 client_cpus=4-5 clk_tck=100
    requests=20000 strace_requests=4000 warmup=3000 rounds=3 concurrency=1 16
    pam=pam 2.2.43 (c/build/bin/pam)
    frankenphp=FrankenPHP v1.14.2 PHP 8.6.1 Caddy v2.11.9 h1:bhZtcRKQOq0fuLvEgCdPYvUxXyGn9kzjG4lh2332DTE= sha256=241f2c595e7fb1b4
    wrk=wrk debian/4.1.0-4build3 [epoll] Copyright (C) 2012 Will Glozer
    strace=strace -- version 6.19

- frankenphp: `{"php": "8.6.1", "sapi": "frankenphp", "opcache": true, "jit": "tracing", "jit_on": true, "jit_buffer_size": 134217712, "validate_timestamps": false, "memory_limit": "128M", "extensions": 79}`
- pam: `{"php": "8.5.13", "sapi": "embed", "opcache": true, "jit": "tracing", "jit_on": true, "jit_buffer_size": 134217712, "validate_timestamps": false, "memory_limit": "128M", "extensions": 53}`

| route | conns | runtime | CPU µs/req (median) | min–max | user | sys |
|---|---:|---|---:|---:|---:|---:|
| headers | 1 | frankenphp | **88.3** | 88.0–90.2 | 58.5 | 31.2 |
| headers | 1 | pam | **29.0** | 23.3–30.6 | 20.6 | 8.4 |
| headers | 16 | frankenphp | **80.6** | 76.2–82.3 | 57.8 | 22.8 |
| headers | 16 | pam | **22.4** | 19.1–30.2 | 16.1 | 6.3 |
| plain | 1 | frankenphp | **71.2** | 59.9–112.7 | 42.7 | 28.5 |
| plain | 1 | pam | **17.8** | 17.2–18.8 | 10.7 | 7.1 |
| plain | 16 | frankenphp | **68.0** | 55.9–69.2 | 42.2 | 25.0 |
| plain | 16 | pam | **14.0** | 13.8–14.5 | 9.0 | 5.0 |

Syscalls per request, route `headers`, 1 connection(s); requests in the difference: frankenphp 4011, pam 4002

| syscall | frankenphp | pam |
|---|---:|---:|
| fcntl | 8.00 | 0.00 |
| futex | 4.18 (0.01 err) | 0.00 |
| read | 2.78 (1.77 err) | -0.00 |
| epoll_ctl | 2.01 (2.00 err) | 0.00 |
| close | 2.00 | 0.00 |
| fstat | 2.00 | 0.00 |
| openat | 2.00 | 0.00 |
| timer_settime | 2.00 | 0.00 |
| epoll_pwait | 1.20 | 0.00 |
| nanosleep | 1.17 | 0.00 |
| epoll_wait | 0.00 | 1.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| sched_yield | 0.02 | 0.00 |
| accept4 | 0.01 | 0.00 |
| setsockopt | 0.01 | 0.00 |
| **total** | **30.37** | **3.01** |

Syscalls per request, route `headers`, 16 connection(s); requests in the difference: frankenphp 4008, pam 4008

| syscall | frankenphp | pam |
|---|---:|---:|
| fcntl | 8.00 | 0.00 |
| futex | 3.95 | 0.00 |
| read | 2.87 (1.86 err) | 0.00 |
| close | 2.00 | 0.00 |
| epoll_ctl | 2.00 (2.00 err) | 0.00 |
| fstat | 2.00 | 0.00 |
| openat | 2.00 | 0.00 |
| timer_settime | 2.00 | 0.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| epoll_pwait | 0.09 | 0.00 |
| epoll_wait | 0.00 | 0.06 |
| nanosleep | 0.01 | 0.00 |
| setsockopt | 0.01 | 0.00 |
| **total** | **27.95** | **2.06** |

Syscalls per request, route `plain`, 1 connection(s); requests in the difference: frankenphp 4010, pam 4001

| syscall | frankenphp | pam |
|---|---:|---:|
| fcntl | 8.00 | 0.00 |
| futex | 4.24 (0.01 err) | 0.00 |
| read | 2.94 (1.93 err) | 0.00 |
| close | 2.00 | 0.00 |
| epoll_ctl | 2.00 (2.00 err) | 0.00 |
| fstat | 2.00 | 0.00 |
| openat | 2.00 | 0.00 |
| timer_settime | 2.00 | 0.00 |
| nanosleep | 1.57 | 0.00 |
| epoll_pwait | 1.48 | 0.00 |
| epoll_wait | 0.00 | 1.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| accept4 | 0.01 | 0.00 |
| sched_yield | 0.01 | 0.00 |
| setsockopt | 0.01 | 0.00 |
| **total** | **31.27** | **3.01** |

Syscalls per request, route `plain`, 16 connection(s); requests in the difference: frankenphp 4008, pam 4001

| syscall | frankenphp | pam |
|---|---:|---:|
| fcntl | 8.00 | 0.00 |
| futex | 3.97 | 0.00 |
| read | 2.91 (1.90 err) | 0.00 |
| close | 2.00 | 0.00 |
| epoll_ctl | 2.00 (2.00 err) | 0.00 |
| fstat | 2.00 | 0.00 |
| openat | 2.00 | 0.00 |
| timer_settime | 2.00 | 0.00 |
| recvfrom | 0.00 | 1.00 |
| rt_sigaction | 1.00 | 0.00 |
| rt_sigprocmask | 1.00 | 0.00 |
| sendmsg | 0.00 | 1.00 |
| write | 1.00 | 0.00 |
| epoll_pwait | 0.10 | 0.00 |
| epoll_wait | 0.00 | 0.08 |
| nanosleep | 0.07 | 0.00 |
| setsockopt | 0.01 | 0.00 |
| **total** | **28.07** | **2.09** |
