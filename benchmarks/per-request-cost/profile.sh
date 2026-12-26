#!/usr/bin/env bash
# Where PAM's worker spends its instructions per request: `pam start
# app-pam.php --workers 1` under callgrind, instrumentation switched on only
# for the timed requests (after a warm-up), then the hottest functions by self
# and inclusive instruction count, divided by the requests served.
#
#   benchmarks/per-request-cost/profile.sh [route] [connections]
#
# Environment, with defaults:
#   PAM_BIN=pam  VALGRIND_DIR=  (the directory with bin/valgrind and bin/callgrind_control)
#   WRK_BIN=wrk  REQUESTS=3000 WARMUP=1000 PORT=18530 RESULTS=benchmarks/per-request-cost/results
#
# Instruction counts do not include the kernel side of syscalls, and code the
# JIT generated shows up as unnamed (???) addresses.
set -euo pipefail

bench=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)
route=${1:-/}
conns=${2:-1}
PAM_BIN=${PAM_BIN:-pam}
VALGRIND_DIR=${VALGRIND_DIR:-}
WRK_BIN=${WRK_BIN:-wrk}
REQUESTS=${REQUESTS:-3000}
WARMUP=${WARMUP:-1000}
PORT=${PORT:-18530}
RESULTS=${RESULTS:-$bench/results}
valgrind=${VALGRIND_DIR:+$VALGRIND_DIR/bin/}valgrind
control=${VALGRIND_DIR:+$VALGRIND_DIR/bin/}callgrind_control
annotate=${VALGRIND_DIR:+$VALGRIND_DIR/bin/}callgrind_annotate

work=$(mktemp -d)
server=
tree() {
    local pid=$1 child
    echo "$pid"
    # shellcheck disable=SC2013 # one PID per word
    for child in $(cat /proc/"$pid"/task/*/children 2>/dev/null); do tree "$child"; done
}
cleanup() {
    # shellcheck disable=SC2046 # one PID per word
    [ -z "$server" ] || { kill -TERM $(tree "$server") 2>/dev/null || true; wait "$server" 2>/dev/null || true; }
    rm -rf "$work"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

served() { curl -fs "http://127.0.0.1:$PORT/count" | python3 -c 'import json,sys; print(json.load(sys.stdin)["served"])'; }

load() { # requests
    local threads=$(( conns < 2 ? 1 : 2 )) start wrk_pid
    start=$(served)
    BENCH_PATH=$route BENCH_HEADERS=$([ "$route" = / ] && echo 0 || echo 1) REQS_PER_THREAD=$(( $1 / threads )) \
        "$WRK_BIN" -t "$threads" -c "$conns" -d 3600s -s "$bench/load.lua" "http://127.0.0.1:$PORT" > "$work/wrk.out" 2>&1 &
    wrk_pid=$!
    while [ $(( $(served) - start )) -lt "$1" ]; do sleep 0.5; done
    kill -INT "$wrk_pid"
    wait "$wrk_pid" || true
}

mkdir -p "$RESULTS"
name=${route#/}; name=${name:-plain}
out="$RESULTS/callgrind-$(date -u +%Y%m%dT%H%M%SZ)-$name-c$conns"
mkdir -p "$out"
(cd "$work" && PAM_PORT=$PORT exec "$valgrind" --tool=callgrind --trace-children=yes --instr-atstart=no \
    --callgrind-out-file="$work/cg.%p" "$PAM_BIN" start "$bench/app-pam.php" --workers 1) > "$work/pam.log" 2>&1 &
server=$!
for _ in $(seq 1 600); do curl -fs -o /dev/null "http://127.0.0.1:$PORT/count" && break; sleep 0.5; done
load "$WARMUP"
before=$(served)
(cd "$work" && "$control" -i on > /dev/null)
load "$REQUESTS"
(cd "$work" && "$control" -i off > /dev/null && "$control" -d > /dev/null)
after=$(served)
requests=$(( after - before - 1 ))
# shellcheck disable=SC2046 # one PID per word
kill -TERM $(tree "$server") 2>/dev/null || true
wait "$server" 2>/dev/null || true
server=

# the dump with the most instructions is the process that served the requests
best=$(for f in "$work"/cg.*; do printf '%s %s\n' "$(awk '/^(summary|totals):/ { print $2; exit }' "$f")" "$f"; done | sort -n | tail -1 | cut -d' ' -f2)
cp "$best" "$out/callgrind.out"
{
    total=$(awk '/^(summary|totals):/ && $2 > 0 { print $2; exit }' "$best")
    echo "route=$route connections=$conns requests=$requests pam=$("$PAM_BIN" --version 2>&1 | awk 'NR == 1')"
    echo "instructions per request: $(( total / requests ))"
    for mode in self inclusive; do
        echo
        echo "## $mode (instructions per request, function)"
        "$annotate" --inclusive="$([ $mode = self ] && echo no || echo yes)" --threshold=99 "$best" \
            | awk -v n="$requests" 'shown < 25 && /^ *[0-9,]+ \(/ && !/PROGRAM TOTALS/ {
                ir = $1; gsub(",", "", ir); line = $0
                sub(/^ *[0-9,]+ +\( *[0-9.]+%\) +/, "", line); sub(/ \[[^]]*\]$/, "", line)
                sub(/^.*\/php-[0-9.]+\//, "php-src/", line); sub(/^.*\/c\/(src|\.\.)\//, "c/", line); sub(/^\.\/[a-z]+\/.*\//, "glibc/", line)
                printf "%8d  %s\n", ir / n, line
                shown++
            }'
    done
} > "$out/report.txt"
cat "$out/report.txt"
