#!/usr/bin/env bash
# Fixed cost per request of one long-lived PHP worker: PAM (`pam start
# --workers 1`) against FrankenPHP's worker mode (one thread), same app, same
# OPcache and JIT settings. For each runtime, route and concurrency it sends a
# fixed number of keep-alive requests and reports, per request:
#   - CPU time of the whole server (every process and thread), user and system,
#     from /proc/<pid>/task/*/stat;
#   - syscalls by name, from `strace -c -f` (two traced runs that differ only in
#     the number of requests; strace slows the server down, counts stay valid).
#
#   benchmarks/per-request-cost/run.sh
#
# Environment, with defaults:
#   PAM_BIN=pam  FRANKENPHP_BIN=  WRK_BIN=wrk  STRACE_BIN=strace
#   SYSCALLS=1 (0 skips the strace passes)
#   REQUESTS=20000 STRACE_REQUESTS=4000 WARMUP=3000 ROUNDS=3 CONCURRENCY="1 16"
#   SERVER_CPUS=2 CLIENT_CPUS=4-5   (taskset lists; server and wrk never share a core)
#   PORT=18520 RESULTS=benchmarks/per-request-cost/results
#
# The server gets one core in both runtimes, so its threads compete the same
# way. Rounds go runtime after runtime so that a slow moment of the machine
# does not land on one runtime only; summarize.py prints medians and spread.
set -euo pipefail

bench=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)

PAM_BIN=${PAM_BIN:-pam}
FRANKENPHP_BIN=${FRANKENPHP_BIN:-}
WRK_BIN=${WRK_BIN:-wrk}
STRACE_BIN=${STRACE_BIN:-strace}
REQUESTS=${REQUESTS:-20000}
STRACE_REQUESTS=${STRACE_REQUESTS:-4000}
SYSCALLS=${SYSCALLS:-1}
WARMUP=${WARMUP:-3000}
ROUNDS=${ROUNDS:-3}
CONCURRENCY=${CONCURRENCY:-1 16}
SERVER_CPUS=${SERVER_CPUS:-2}
CLIENT_CPUS=${CLIENT_CPUS:-4-5}
PORT=${PORT:-18520}
RESULTS=${RESULTS:-$bench/results}

work=$(mktemp -d)
server=

stop_server() {
    [ -n "$server" ] || return 0
    kill -TERM "$server" 2>/dev/null || true
    wait "$server" 2>/dev/null || true
    server=
    for _ in $(seq 1 100); do
        port_busy || return 0
        sleep 0.1
    done
    echo "run.sh: port $PORT still in use after stopping the server" >&2
    exit 1
}
# on errors the server may run under strace, which detaches on SIGTERM: stop the whole tree
cleanup() {
    # shellcheck disable=SC2046 # one PID per word
    [ -z "$server" ] || kill -TERM $(tree "$server") 2>/dev/null || true
    stop_server
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

port_busy() { ss -Htln "sport = :$PORT" | grep -q .; }

# every process under a PID, the PID included
tree() {
    local pid=$1 child
    echo "$pid"
    # shellcheck disable=SC2013 # one PID per word
    for child in $(cat /proc/"$pid"/task/*/children 2>/dev/null); do
        tree "$child"
    done
}

# "utime stime oncpu" summed over every thread of the server tree: utime and
# stime in clock ticks (fields 14 and 15 of /proc/<pid>/task/<tid>/stat; the
# command name in field 2 can hold spaces, so fields are counted after its
# closing parenthesis) and the time on CPU in ns (/proc/<pid>/task/<tid>/schedstat,
# the precise total; ticks only split it into user and system)
cpu_ticks() {
    local pid u s
    read -r u s < <(for pid in $(tree "$server"); do
        cat /proc/"$pid"/task/*/stat 2>/dev/null || true
    done | awk '{ sub(/^.*\) /, ""); u += $12; s += $13 } END { printf "%d %d\n", u, s }')
    echo "$u $s $(for pid in $(tree "$server"); do
        cat /proc/"$pid"/task/*/schedstat 2>/dev/null || true
    done | awk '{ n += $1 } END { printf "%d", n }')"
}

served() { # requests the worker served so far, from the app's own counter
    curl -fs "http://127.0.0.1:$PORT/count" | python3 -c 'import json,sys; d=json.load(sys.stdin); print(d["pid"], d["served"])'
}

# Sends `requests` requests to `path` and returns once the worker served them.
# wrk always runs for its whole -d, so load.lua stops sending at the limit and
# the script interrupts wrk (SIGINT: wrk prints its summary and exits) as soon
# as the app's counter shows the requests. The few /count polls land in the
# window too (5 per second); run.sh subtracts the polls from the request count.
polls=0
load() { # path headers(0|1) connections requests
    local threads=$(( $3 < 2 ? 1 : 2 )) start now wrk_pid
    read -r _ start < <(served)
    polls=1
    BENCH_PATH=$1 BENCH_HEADERS=$2 REQS_PER_THREAD=$(( $4 / threads )) \
        taskset -c "$CLIENT_CPUS" "$WRK_BIN" -t "$threads" -c "$3" -d 600s -s "$bench/load.lua" \
        "http://127.0.0.1:$PORT" > "$work/wrk.out" 2>&1 &
    wrk_pid=$!
    while :; do
        sleep 0.2
        read -r _ now < <(served)
        polls=$((polls + 1))
        [ $(( now - start - polls + 1 )) -lt "$4" ] || break
        kill -0 "$wrk_pid" 2>/dev/null || { cat "$work/wrk.out" >&2; echo "run.sh: wrk exited early" >&2; exit 1; }
    done
    kill -INT "$wrk_pid"
    wait "$wrk_pid" || { cat "$work/wrk.out" >&2; exit 1; }
    if grep -q 'Non-2xx\|Socket errors' "$work/wrk.out"; then
        echo "run.sh: wrk saw errors:" >&2; cat "$work/wrk.out" >&2; exit 1
    fi
    return 0
}

wait_ready() {
    for _ in $(seq 1 200); do
        curl -fs -o /dev/null "http://127.0.0.1:$PORT/count" && return 0
        kill -0 "$server" 2>/dev/null || { echo "run.sh: the $1 server exited; log:" >&2; cat "$work/$1.log" >&2; exit 1; }
        sleep 0.1
    done
    echo "run.sh: the $1 server did not answer in 20 s" >&2
    exit 1
}

# WRAP: a command the server runs under (strace for the syscall pass)
WRAP=()
start_pam() {
    (cd "$bench" && PAM_PORT=$PORT exec "${WRAP[@]}" taskset -c "$SERVER_CPUS" "$PAM_BIN" start app-pam.php \
        --workers 1) > "$work/pam.log" 2>&1 &
    server=$!
}

start_frankenphp() {
    sed -e "s#@DIR@#$bench#g" -e "s#@PORT@#$PORT#g" "$bench/Caddyfile" > "$work/Caddyfile"
    (cd "$bench" && exec "${WRAP[@]}" taskset -c "$SERVER_CPUS" "$FRANKENPHP_BIN" run \
        --config "$work/Caddyfile" --adapter caddyfile) > "$work/frankenphp.log" 2>&1 &
    server=$!
}

# Syscalls of `requests` requests: strace may only trace its own children here
# (Yama ptrace_scope 1), so the server runs under `strace -c -f` from start to
# exit. Two passes that differ only in the number of timed requests cancel out
# start-up, warm-up and shutdown; summarize.py divides the difference by the
# difference in requests served (the /count polls included: they cost the same
# reads and writes as any small response).
strace_pass() { # runtime route headers(0|1) connections requests output
    local traced
    WRAP=("$STRACE_BIN" -c -f -U "name,calls,errors" -o "$6.raw")
    "start_$1"
    WRAP=()
    wait_ready "$1"
    load "$2" "$3" "$4" 500
    load "$2" "$3" "$4" "$5"
    read -r _ total < <(served)
    # stop the traced server, not strace (strace would detach and leave it running)
    traced=$(cat /proc/"$server"/task/*/children)
    kill -TERM "$traced"
    wait "$server" || true
    server=
    { echo "# served=$total"; cat "$6.raw"; } > "$6"
    rm -f "$6.raw"
    for _ in $(seq 1 100); do port_busy || return 0; sleep 0.1; done
    echo "run.sh: port $PORT still in use after the traced $1 server" >&2
    exit 1
}

for bin in PAM_BIN FRANKENPHP_BIN WRK_BIN STRACE_BIN; do
    [ -z "${!bin}" ] || command -v "${!bin}" > /dev/null || {
        echo "run.sh: $bin=${!bin} is not an executable file or command" >&2
        exit 1
    }
done
runtimes=(pam)
if [ -n "$FRANKENPHP_BIN" ]; then runtimes+=(frankenphp); else echo "run.sh: FRANKENPHP_BIN is not set, FrankenPHP is skipped" >&2; fi

mkdir -p "$RESULTS"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
out="$RESULTS/$stamp"
mkdir -p "$out"
ticks=$(getconf CLK_TCK)
{
    echo "date=$stamp"
    echo "host=$(uname -srm)"
    echo "cpu=$(lscpu | sed -n 's/^Model name: *//p')"
    echo "server_cpus=$SERVER_CPUS client_cpus=$CLIENT_CPUS clk_tck=$ticks"
    echo "requests=$REQUESTS strace_requests=$STRACE_REQUESTS warmup=$WARMUP rounds=$ROUNDS concurrency=$CONCURRENCY"
    # Record where the binary came from without the absolute path of this machine.
    pam_path=$(realpath "$(command -v "$PAM_BIN")")
    repo=$(git -C "$bench" rev-parse --show-toplevel 2>/dev/null || true)
    case "$pam_path" in
        "$repo"/*) pam_from="local build of commit $(git -C "$repo" rev-parse --short=12 HEAD), ${pam_path#"$repo"/}" ;;
        *) pam_from="binary $(basename "$pam_path")" ;;
    esac
    echo "pam=$("$PAM_BIN" --version 2>&1 | head -1) ($pam_from)"
    [ -z "$FRANKENPHP_BIN" ] || echo "frankenphp=$("$FRANKENPHP_BIN" version 2>&1 | head -1) sha256=$(sha256sum "$(command -v "$FRANKENPHP_BIN")" | cut -c1-16)"
    echo "wrk=$("$WRK_BIN" -v 2>&1 | head -1)"
    echo "strace=$("$STRACE_BIN" -V | head -1)"
} > "$out/env"

echo "runtime route concurrency round requests utime_ticks stime_ticks oncpu_ns" > "$out/cpu.tsv"

for round in $(seq 1 "$ROUNDS"); do
    for runtime in "${runtimes[@]}"; do
        port_busy && { echo "run.sh: port $PORT is taken before $runtime starts" >&2; exit 1; }
        "start_$runtime"
        wait_ready "$runtime"
        if [ "$round" = 1 ]; then
            curl -fs "http://127.0.0.1:$PORT/settings" > "$out/settings-$runtime.json"
        fi
        read -r pid0 _ < <(served)
        for route in / /headers; do
            heavy=0; [ "$route" = / ] || heavy=1
            name=${route#/}; name=${name:-plain}
            for conc in $CONCURRENCY; do
                load "$route" "$heavy" "$conc" "$WARMUP"
                read -r pid1 before < <(served)
                read -r u0 s0 n0 < <(cpu_ticks)
                load "$route" "$heavy" "$conc" "$REQUESTS"
                read -r u1 s1 n1 < <(cpu_ticks)
                read -r pid2 after < <(served)
                [ "$pid0" = "$pid1" ] && [ "$pid1" = "$pid2" ] || { echo "run.sh: $runtime: the worker changed ($pid0 $pid1 $pid2)" >&2; exit 1; }
                # the /count polls inside the window are served too
                echo "$runtime $name $conc $round $(( after - before - polls - 1 )) $(( u1 - u0 )) $(( s1 - s0 )) $(( n1 - n0 ))" >> "$out/cpu.tsv"

            done
        done
        stop_server
    done
done

for runtime in "${runtimes[@]}"; do
    [ "$SYSCALLS" = 1 ] || break
    for route in / /headers; do
        heavy=0; [ "$route" = / ] || heavy=1
        name=${route#/}; name=${name:-plain}
        for conc in $CONCURRENCY; do
            strace_pass "$runtime" "$route" "$heavy" "$conc" 1000 "$out/strace-$runtime-$name-c$conc-a.txt"
            strace_pass "$runtime" "$route" "$heavy" "$conc" $(( 1000 + STRACE_REQUESTS )) "$out/strace-$runtime-$name-c$conc-b.txt"
        done
    done
done

python3 "$bench/summarize.py" "$out" | tee "$out/summary.md"
