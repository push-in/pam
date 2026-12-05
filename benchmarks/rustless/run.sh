#!/usr/bin/env bash
# C vs Rust `pam` benchmark: every scenario of docs/benchmarks-rustless.md in
# N alternated rounds (C then Rust on odd rounds, Rust then C on even ones).
# Writes raw lines (one measurement each, with the 1-minute load average) to
# OUT/raw.txt and a Markdown table of medians to OUT/report.md (report.py drops
# lines taken with a load above MAX_LOAD, default 15).
#
#   benchmarks/rustless/run.sh --c c/build-pgo/bin/pam [options]
#
# Options:
#   --c PATH         candidate C binary (required), e.g. c/build-pgo/bin/pam
#   --rust PATH      Rust binary (default ~/.local/share/pam/v2.2.27-linux-x86_64/bin/pam)
#   --launcher PATH  Rust launcher, used for the Rust servers (default ~/.local/bin/pam)
#   --rounds N       rounds (default 5)
#   --phases LIST    comma list (default all): size,http,h2c,h3,tls,ws,wsidle,admin,
#                    ingress,laravel,stacks,script,tool,ops,mem (stacks: Laravel on
#                    PHP-FPM + nginx and Octane/FrankenPHP in Docker against Rust and C)
#   --duration S     wrk/h2bench/wsbench seconds per measurement (default 3)
#   --quick          validation pass: 1 s runs, short hyperfine, fewer idle connections
#   --out DIR        output directory (default ~/.cache/pam-rustless-bench/results/<UTC time>)
#
# Run it through the heavy runner. Servers are pinned to SERVER_CPUS (1-4,6-9,
# the P-cores) and every load generator to CLIENT_CPUS (0,5,10,11); both run
# under `nice -n BENCH_NICE` (default 0, on top of the runner's niceness).
# Before each measurement a gate waits up to GATE_WAIT s (default 300) for the
# 1-minute load to drop under GATE_LOAD (default 10). Servers are stopped by
# their exact PID (TERM, then KILL after 10 s).
#
# Other knobs (environment): HTTP_WORKERS="1 4 8" H2C_WORKERS="1 4" TLS_WORKERS="1 4"
# WS_WORKERS="1" ADMIN_WORKERS="1 4" ADMIN_WRK_THREADS=4 INGRESS_WORKERS="1 4" LARAVEL_WORKERS="4 8"
# LARAVEL_ROUTES="text db" OPS_WORKERS=4 WS_IDLE_CONNS=5000 HTTP_IDLE_CONNS=2000
# HF_WARMUP=3 HF_RUNS=12 TOOL_WARMUP=2 TOOL_RUNS=10 BENCH_PORT=19180 H3=auto|0
# LARAVEL_APP=DIR (default ~/.cache/pam-rustless-bench/laravel, built by laravel/setup.sh).
# STACKS_APP=DIR (default ~/.cache/pam-rustless-bench/laravel-stacks, setup.sh --octane)
# STACKS_CPUS=1,3,6,8 FPM_IMAGE=php:8.5.13-fpm NGINX_IMAGE=nginx:1-alpine
# OCTANE_IMAGE=pam-bench-frankenphp:1.14.0-php8.5.13 (laravel/stacks/frankenphp.Dockerfile).
set -uo pipefail

HERE=$(cd "$(dirname "$0")" && pwd -P)
REPO=$(cd "$HERE/../.." && pwd -P)
BENCH_CACHE=${BENCH_CACHE:-$HOME/.cache/pam-rustless-bench}

C_BIN=""
RUST_BIN=$HOME/.local/share/pam/v2.2.27-linux-x86_64/bin/pam
LAUNCHER=$HOME/.local/bin/pam
ROUNDS=5
PHASES=size,http,h2c,h3,tls,ws,wsidle,admin,ingress,laravel,stacks,script,tool,ops,mem
DUR=3
QUICK=0
OUT=""

while [ $# -gt 0 ]; do
    case $1 in
        --c) C_BIN=$2; shift ;;
        --rust) RUST_BIN=$2; shift ;;
        --launcher) LAUNCHER=$2; shift ;;
        --rounds) ROUNDS=$2; shift ;;
        --phases) PHASES=$2; shift ;;
        --duration) DUR=$2; shift ;;
        --quick) QUICK=1 ;;
        --out) OUT=$2; shift ;;
        -h | --help) sed -n '2,38p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "unknown option: $1" >&2; exit 2 ;;
    esac
    shift
done
[ -n "$C_BIN" ] || { echo "--c PATH is required" >&2; exit 2; }
C_BIN=$(readlink -f "$C_BIN")
RUST_BIN=$(readlink -f "$RUST_BIN")
for b in "$C_BIN" "$RUST_BIN" "$LAUNCHER"; do
    [ -x "$b" ] || { echo "not executable: $b" >&2; exit 2; }
done
RUST_ROOT=$(dirname "$(dirname "$RUST_BIN")")
C_ROOT=$(dirname "$(dirname "$C_BIN")")

if [ "$QUICK" = 1 ]; then
    DUR=1
    : "${HF_WARMUP:=1}" "${HF_RUNS:=3}" "${TOOL_WARMUP:=1}" "${TOOL_RUNS:=3}"
    : "${WS_IDLE_CONNS:=1000}" "${HTTP_IDLE_CONNS:=500}"
fi
HTTP_WORKERS=${HTTP_WORKERS:-1 4 8}
H2C_WORKERS=${H2C_WORKERS:-1 4}
TLS_WORKERS=${TLS_WORKERS:-1 4}
WS_WORKERS=${WS_WORKERS:-1}
ADMIN_WORKERS=${ADMIN_WORKERS:-1 4}
ADMIN_WRK_THREADS=${ADMIN_WRK_THREADS:-4}
INGRESS_WORKERS=${INGRESS_WORKERS:-1 4}
LARAVEL_WORKERS=${LARAVEL_WORKERS:-4 8}
LARAVEL_ROUTES=${LARAVEL_ROUTES:-text db}
OPS_WORKERS=${OPS_WORKERS:-4}
WS_IDLE_CONNS=${WS_IDLE_CONNS:-5000}
HTTP_IDLE_CONNS=${HTTP_IDLE_CONNS:-2000}
HF_WARMUP=${HF_WARMUP:-3}
HF_RUNS=${HF_RUNS:-12}
TOOL_WARMUP=${TOOL_WARMUP:-2}
TOOL_RUNS=${TOOL_RUNS:-10}
PORT=${BENCH_PORT:-19180}
ADMIN_PORT=$((PORT + 1))
INGRESS_PORT=$((PORT + 2))
SERVER_CPUS=${SERVER_CPUS:-1-4,6-9}
CLIENT_CPUS=${CLIENT_CPUS:-0,5,10,11}
NICE=${BENCH_NICE:-0}
GATE_LOAD=${GATE_LOAD:-10}
GATE_WAIT=${GATE_WAIT:-300}
LARAVEL_APP=${LARAVEL_APP:-$BENCH_CACHE/laravel}
STACKS_APP=${STACKS_APP:-$BENCH_CACHE/laravel-stacks}
STACKS_CPUS=${STACKS_CPUS:-1,3,6,8}
FPM_IMAGE=${FPM_IMAGE:-php:8.5.13-fpm}
NGINX_IMAGE=${NGINX_IMAGE:-nginx:1-alpine}
OCTANE_IMAGE=${OCTANE_IMAGE:-pam-bench-frankenphp:1.14.0-php8.5.13}
FPM_PORT=$((PORT + 4))
H3=${H3:-auto}
H3_IMAGE=${H3_IMAGE:-pam-h2load-h3:local}

OUT=${OUT:-$BENCH_CACHE/results/$(date -u +%Y%m%dT%H%M%SZ)}
mkdir -p "$OUT"
OUT=$(cd "$OUT" && pwd -P)
RAW=$OUT/raw.txt
WORK=$OUT/work
LOGS=$OUT/logs
mkdir -p "$WORK" "$LOGS" "$BENCH_CACHE/bin"
ulimit -n "$(ulimit -Hn)" 2> /dev/null || true

export NO_COLOR=1 PAM_COLOR=never LC_ALL=C
unset PAM_WORKERS PAM_PORT

say() { echo "$*" | tee -a "$RAW"; }
note() { echo "# $*" | tee -a "$RAW"; }
loadavg() { cut -d' ' -f1-3 /proc/loadavg; }
# emit PHASE IMPL WORKERS SCENARIO VALUE P50 P99 ERRORS
emit() { say "$1 r$ROUND $2 w$3 $4 $5 $6 $7 $8 load $(loadavg)"; }

gate() {
    local waited=0 l
    while :; do
        l=$(cut -d' ' -f1 /proc/loadavg)
        awk -v l="$l" -v m="$GATE_LOAD" 'BEGIN{exit !(l < m)}' && break
        [ "$waited" -ge "$GATE_WAIT" ] && break
        sleep 5
        waited=$((waited + 5))
    done
    [ "$waited" -gt 0 ] && note "gate load=$l waited=${waited}s"
    return 0
}

client() { taskset -c "$CLIENT_CPUS" nice -n "$NICE" "$@"; }

# ---- tools --------------------------------------------------------------

WSBENCH=$BENCH_CACHE/bin/wsbench
H2BENCH=$BENCH_CACHE/bin/h2bench
build_tools() {
    if [ ! -x "$WSBENCH" ] || [ "$HERE/tools/wsbench.c" -nt "$WSBENCH" ]; then
        cc -O2 -pthread -o "$WSBENCH" "$HERE/tools/wsbench.c" || { echo "wsbench build failed" >&2; exit 1; }
    fi
    if [ ! -x "$H2BENCH" ] || [ "$REPO/c/tools/h2bench.c" -nt "$H2BENCH" ]; then
        cc -O2 -I"$REPO/c/third_party/nghttp2" -o "$H2BENCH" "$REPO/c/tools/h2bench.c" \
            -L"$RUST_ROOT/lib" -l:libssl.so.3 -l:libcrypto.so.3 -l:libnghttp2.so.14 -lpthread \
            -Wl,-rpath,"$RUST_ROOT/lib" || { echo "h2bench build failed" >&2; exit 1; }
    fi
}

# ---- servers ------------------------------------------------------------

SERVER_PID=""
server_bin() { [ "$1" = c ] && echo "$C_BIN" || echo "$LAUNCHER"; }

port_busy() { ss -Hltn "sport = :$1" 2> /dev/null | grep -q .; }

# start_server IMPL DIR LOGNAME ARGS... (PAM_PORT=$PORT)
start_server() {
    local impl=$1 dir=$2 log=$LOGS/$3-$1.log bin
    shift 3
    bin=$(server_bin "$impl")
    local p
    for p in $PORT $ADMIN_PORT $INGRESS_PORT; do
        local i=0
        while port_busy "$p" && [ $i -lt 100 ]; do sleep 0.1; i=$((i + 1)); done
        port_busy "$p" && { note "port $p busy, skipping"; return 1; }
    done
    (cd "$dir" && exec env PAM_PORT="$PORT" taskset -c "$SERVER_CPUS" nice -n "$NICE" "$bin" "$@" \
        > "$log" 2>&1 < /dev/null) &
    SERVER_PID=$!
}

# wait_url URL [curl args]: up to 20 s for a 2xx
wait_url() {
    local url=$1 i
    shift
    for i in $(seq 1 200); do
        curl -sk -o /dev/null --max-time 1 -f "$@" "$url" && return 0
        kill -0 "$SERVER_PID" 2> /dev/null || return 1
        sleep 0.1
    done
    return 1
}

# Stops only the PID start_server spawned.
stop_server() {
    local pid=$SERVER_PID i
    [ -n "$pid" ] || return 0
    SERVER_PID=""
    kill -TERM "$pid" 2> /dev/null
    for i in $(seq 1 100); do
        kill -0 "$pid" 2> /dev/null || break
        sleep 0.1
    done
    kill -0 "$pid" 2> /dev/null && kill -KILL "$pid" 2> /dev/null
    wait "$pid" 2> /dev/null
    return 0
}
trap 'stop_server; stack_down' EXIT
trap 'stop_server; stack_down; exit 130' INT TERM

app_copy() { # app name -> fresh copy in WORK
    local d=$WORK/apps/$1
    rm -rf "$d"
    mkdir -p "$d"
    cp -a "$HERE/apps/$1/." "$d/"
    echo "$d"
}

# ---- load generators ------------------------------------------------------

# wrk_run [wrk args] URL -> "RPS P50MS P99MS ERRORS"
to_ms() { awk -v v="$1" 'BEGIN{ if (v ~ /us$/) printf "%.3f", v/1000; else if (v ~ /ms$/) printf "%.3f", v+0; else if (v ~ /s$/) printf "%.3f", v*1000; else print "-" }'; }
wrk_run() {
    local out rps p50 p99 err
    out=$(client wrk -t"${WRK_T:-2}" -c64 -d"${DUR}s" --latency "$@" 2>&1)
    echo "$out" >> "$LOGS/wrk.log"
    rps=$(awk '/^Requests\/sec:/ {print $2}' <<< "$out")
    p50=$(awk '$1 == "50%" {print $2}' <<< "$out")
    p99=$(awk '$1 == "99%" {print $2}' <<< "$out")
    err=$(awk '/Socket errors:/ {gsub(",", ""); s += $4 + $6 + $8 + $10} /Non-2xx or 3xx/ {s += $5} END {print s + 0}' <<< "$out")
    echo "${rps:--} $(to_ms "${p50:-x}") $(to_ms "${p99:-x}") $err"
}
wrk_warm() { client wrk -t"${WRK_T:-2}" -c64 -d1s "$@" > /dev/null 2>&1; }

# h2_run [h2bench args] URL -> "RPS FAILED NON2XX"
h2_run() {
    local out
    out=$(client "$H2BENCH" -t2 -c16 -m16 -d "$DUR" "$@" 2>&1)
    echo "$out" >> "$LOGS/h2bench.log"
    awk '/^requests:/ {gsub(",", ""); for (i = 1; i <= NF; i++) { if ($i == "req/s") r = $(i-1); if ($i == "failed") f = $(i+1); if ($i == "non-2xx") n = $(i+1) } } END {print (r == "" ? "-" : r), f + 0, n + 0}' <<< "$out"
}

# ---- phases ----------------------------------------------------------------

phase_http() {
    local impl=$1 w dir r sc
    dir=$(app_copy http)
    for w in $HTTP_WORKERS; do
        start_server "$impl" "$dir" "http-w$w" start server.php --workers "$w" || continue
        if ! wait_url "http://127.0.0.1:$PORT/"; then note "http $impl w$w did not start"; stop_server; continue; fi
        for sc in text json close; do
            local path=/ extra=()
            [ $sc = json ] && path=/json
            [ $sc = close ] && extra=(-H "Connection: close")
            gate
            wrk_warm "${extra[@]}" "http://127.0.0.1:$PORT$path"
            r=$(wrk_run "${extra[@]}" "http://127.0.0.1:$PORT$path")
            emit http "$impl" "$w" "$sc" $r
        done
        stop_server
    done
}

phase_h2c() {
    local impl=$1 w dir r
    dir=$(app_copy http)
    for w in $H2C_WORKERS; do
        start_server "$impl" "$dir" "h2c-w$w" start server.php --workers "$w" || continue
        if ! wait_url "http://127.0.0.1:$PORT/"; then note "h2c $impl w$w did not start"; stop_server; continue; fi
        gate
        client "$H2BENCH" -t2 -c16 -m16 -d 1 "http://127.0.0.1:$PORT/" > /dev/null 2>&1
        r=$(h2_run "http://127.0.0.1:$PORT/")
        set -- $r
        emit h2c "$impl" "$w" text "$1" - - $(($2 + $3))
        set -- "$impl"
        stop_server
    done
}

tls_app() {
    local dir
    dir=$(app_copy tls)
    if [ ! -f "$BENCH_CACHE/tls/cert.pem" ]; then
        mkdir -p "$BENCH_CACHE/tls"
        openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3650 \
            -subj /CN=localhost -addext subjectAltName=DNS:localhost,IP:127.0.0.1 \
            -keyout "$BENCH_CACHE/tls/key.pem" -out "$BENCH_CACHE/tls/cert.pem" > /dev/null 2>&1
    fi
    cp "$BENCH_CACHE/tls/cert.pem" "$BENCH_CACHE/tls/key.pem" "$dir/"
    echo "$dir"
}

phase_tls() {
    local impl=$1 w dir r u
    dir=$(tls_app)
    u="https://127.0.0.1:$PORT/"
    for w in $TLS_WORKERS; do
        start_server "$impl" "$dir" "tls-w$w" start server.php --workers "$w" || continue
        if ! wait_url "$u"; then note "tls $impl w$w did not start"; stop_server; continue; fi
        gate
        wrk_warm "$u"
        r=$(wrk_run "$u")
        emit tls "$impl" "$w" h1-keepalive $r
        gate
        wrk_warm -H "Connection: close" "$u"
        r=$(wrk_run -H "Connection: close" "$u")
        emit tls "$impl" "$w" h1-handshake $r
        gate
        client "$H2BENCH" -t2 -c16 -m16 -d 1 "$u" > /dev/null 2>&1
        r=$(h2_run "$u")
        set -- $r
        emit tls "$impl" "$w" h2-tls "$1" - - $(($2 + $3))
        set -- "$impl"
        stop_server
    done
}

H3_OK=""
h3_check() { # decides once whether HTTP/3 can be measured
    [ -n "$H3_OK" ] && return
    H3_OK=0
    if [ "$H3" = 0 ]; then note "h3 not measured: H3=0"; return; fi
    if ! timeout 10 docker image inspect "$H3_IMAGE" > /dev/null 2>&1; then
        note "h3 not measured: docker image $H3_IMAGE unavailable (tests/e2e/docker/h2load-h3.Dockerfile)"
        return
    fi
    local dir impl alt
    dir=$(tls_app)
    for impl in c rust; do
        start_server "$impl" "$dir" "h3-probe" start server.php --workers 1 || return
        if wait_url "https://127.0.0.1:$PORT/"; then
            alt=$(curl -sk -o /dev/null -D - "https://127.0.0.1:$PORT/" | tr -d '\r' | awk -F': ' 'tolower($1) == "alt-svc" {print $2}')
        else
            alt=""
        fi
        stop_server
        if [ -z "$alt" ]; then note "h3 not measured: $impl advertises no HTTP/3 (no Alt-Svc)"; return; fi
    done
    H3_OK=1
}

# h3_run SECONDS URL -> "RPS P50 P99 FAILED"
h3_run() {
    local secs=$1 url=$2 out
    mkdir -p "$WORK/h3logs"
    rm -f "$WORK/h3logs/req.log"
    out=$(timeout 60 docker run --rm --user "$(id -u):$(id -g)" --network host --cpuset-cpus="$CLIENT_CPUS" \
        --cpus=4 --cpu-shares=256 --memory=1g -v "$WORK/h3logs:/logs" "$H3_IMAGE" \
        --h3 -t2 -c16 -m16 -D "$secs" --log-file=/logs/req.log "$url" 2>&1)
    echo "$out" >> "$LOGS/h2load.log"
    local rps failed lat
    rps=$(awk '/^finished in/ {gsub(",", "", $4); print $4}' <<< "$out")
    failed=$(awk '/^requests:/ {for (i = 1; i < NF; i++) if ($(i+1) ~ /^failed/) print $i}' <<< "$out")
    lat=$(python3 -I -c '
import sys
try:
    d = sorted(int(l.split("\t")[2]) for l in open(sys.argv[1]) if l.strip())
except OSError:
    d = []
print("%.3f %.3f" % (d[len(d) // 2] / 1000, d[min(len(d) - 1, int(len(d) * 0.99))] / 1000) if d else "- -")
' "$WORK/h3logs/req.log")
    echo "${rps:--} $lat ${failed:-0}"
}

phase_h3() {
    local impl=$1 w dir r u
    h3_check
    [ "$H3_OK" = 1 ] || return 0
    dir=$(tls_app)
    u="https://127.0.0.1:$PORT/"
    for w in $TLS_WORKERS; do
        start_server "$impl" "$dir" "h3-w$w" start server.php --workers "$w" || continue
        if ! wait_url "$u"; then note "h3 $impl w$w did not start"; stop_server; continue; fi
        gate
        h3_run 1 "$u" > /dev/null
        r=$(h3_run "$DUR" "$u")
        emit h3 "$impl" "$w" text $r
        stop_server
    done
}

phase_ws() {
    local impl=$1 w dir out c
    dir=$(app_copy ws)
    for w in $WS_WORKERS; do
        start_server "$impl" "$dir" "ws-w$w" start server.php --workers "$w" || continue
        if ! wait_url "http://127.0.0.1:$PORT/"; then note "ws $impl w$w did not start"; stop_server; continue; fi
        for c in 1 64; do
            gate
            out=$(client "$WSBENCH" echo -t $((c > 1 ? 2 : 1)) -c "$c" -d "$DUR" -w 1 127.0.0.1 "$PORT" /ws 2>&1)
            echo "$out" >> "$LOGS/wsbench.log"
            set -- $out
            if [ "${1:-}" = msgs ]; then
                emit ws "$impl" "$w" "c$c" "$4" "$6" "$8" "${10}"
            else
                note "ws $impl w$w c$c failed: $out"
            fi
        done
        set -- "$impl"
        stop_server
    done
}

tree_kb() { python3 "$HERE/opsbench.py" tree "$1"; }

# hold_conns IMPL WORKERS SCENARIO CONNS PHASE [--http] PATH: idle-connection memory
hold_conns() {
    local impl=$1 w=$2 sc=$3 n=$4 phase=$5
    shift 5
    local base held out i
    sleep 0.5
    base=$(tree_kb "$SERVER_PID")
    gate
    out=$WORK/hold.out
    rm -f "$out"
    local path=${*: -1}
    local -a opts=("${@:1:$#-1}")
    client "$WSBENCH" hold -c "$n" -s 3 "${opts[@]}" 127.0.0.1 "$PORT" "$path" > "$out" 2>&1 &
    local cpid=$!
    for i in $(seq 1 300); do
        grep -q READY "$out" 2> /dev/null && break
        kill -0 "$cpid" 2> /dev/null || break
        sleep 0.1
    done
    sleep 0.5
    held=$(tree_kb "$SERVER_PID")
    wait "$cpid"
    local ready
    ready=$(head -n 1 "$out")
    set -- $ready
    if [ "${1:-}" = READY ]; then
        local b=${base%% *} h=${held%% *}
        emit "$phase" "$impl" "$w" "$sc-kb-per-conn" "$(awk -v b="$b" -v h="$h" -v n="$2" 'BEGIN{printf "%.2f", (h - b) / n}')" - - "$4"
        emit "$phase" "$impl" "$w" "$sc-base-mb" "$(awk -v b="$b" 'BEGIN{printf "%.1f", b / 1024}')" - - 0
        emit "$phase" "$impl" "$w" "$sc-held-mb" "$(awk -v h="$h" 'BEGIN{printf "%.1f", h / 1024}')" - - "$4"
    else
        note "$phase $impl $sc hold failed: $(cat "$out")"
    fi
}

phase_wsidle() {
    local impl=$1 dir
    dir=$(app_copy ws)
    start_server "$impl" "$dir" "wsidle" start server.php --workers 1 || return 0
    if ! wait_url "http://127.0.0.1:$PORT/"; then note "wsidle $impl did not start"; stop_server; return 0; fi
    hold_conns "$impl" 1 "ws$WS_IDLE_CONNS" "$WS_IDLE_CONNS" wsidle /ws
    stop_server
}

phase_admin() {
    local impl=$1 dir r ep w
    # one connection per request (the admin plane closes after each answer):
    # wrk -t2 tops out near 74k connections/s here, so the client gets 4 threads
    local WRK_T=$ADMIN_WRK_THREADS
    dir=$(app_copy http)
    for w in $ADMIN_WORKERS; do
        start_server "$impl" "$dir" "admin-w$w" start server.php --workers "$w" --admin-address "127.0.0.1:$ADMIN_PORT" || continue
        if ! wait_url "http://127.0.0.1:$ADMIN_PORT/ready"; then note "admin $impl w$w did not start"; stop_server; continue; fi
        wait_url "http://127.0.0.1:$PORT/" > /dev/null
        for ep in live ready metrics diagnostics; do
            gate
            wrk_warm "http://127.0.0.1:$ADMIN_PORT/$ep"
            r=$(wrk_run "http://127.0.0.1:$ADMIN_PORT/$ep")
            emit admin "$impl" "$w" "$ep" $r
        done
        stop_server
    done
}

phase_ingress() {
    local impl=$1 dir r w u
    dir=$(app_copy http)
    u="http://127.0.0.1:$INGRESS_PORT/"
    for w in $INGRESS_WORKERS; do
        start_server "$impl" "$dir" "ingress-w$w" start server.php --ingress-address "127.0.0.1:$INGRESS_PORT" \
            --pool "web=$w@*" || continue
        if ! wait_url "$u"; then note "ingress $impl w$w did not start"; stop_server; continue; fi
        gate
        wrk_warm "$u"
        r=$(wrk_run "$u")
        emit ingress "$impl" "$w" h1-text $r
        gate
        wrk_warm "${u}json"
        r=$(wrk_run "${u}json")
        emit ingress "$impl" "$w" h1-json $r
        # h2c: the C ingress proxies each stream to the pool (200 from PHP); the Rust
        # ingress answers every routed h2c request 503 without reaching the pool
        # (hyper's legacy client refuses HTTP/2 to the pools), so its number is
        # that local error path, not served traffic.
        gate
        client "$H2BENCH" -t2 -c16 -m16 -d 1 "$u" > /dev/null 2>&1
        r=$(h2_run "$u")
        set -- $r
        emit ingress "$impl" "$w" h2c "$1" - - "$2"
        set -- "$impl"
        stop_server
    done
}

LARAVEL_STATE=""
laravel_check() {
    [ -n "$LARAVEL_STATE" ] && return
    LARAVEL_STATE=0
    if [ ! -f "$LARAVEL_APP/.bench-ready" ]; then
        if ! "$HERE/laravel/setup.sh" "$LARAVEL_APP" >> "$LOGS/laravel-setup.log" 2>&1; then
            note "laravel not measured: setup failed (see logs/laravel-setup.log)"
            return
        fi
    fi
    LARAVEL_STATE=1
    note "laravel: PHP-FPM+nginx and Octane/FrankenPHP not measured (not installed outside Docker)"
}

phase_laravel() {
    local impl=$1 w r route
    laravel_check
    [ "$LARAVEL_STATE" = 1 ] || return 0
    for w in $LARAVEL_WORKERS; do
        start_server "$impl" "$LARAVEL_APP" "laravel-w$w" start pam.php --workers "$w" || continue
        if ! wait_url "http://127.0.0.1:$PORT/api/text"; then note "laravel $impl w$w did not start"; stop_server; continue; fi
        for route in $LARAVEL_ROUTES; do
            gate
            wrk_warm "http://127.0.0.1:$PORT/api/$route"
            r=$(wrk_run "http://127.0.0.1:$PORT/api/$route")
            emit laravel "$impl" "$w" "$route" $r
        done
        stop_server
    done
}

# ---- Laravel stacks: PHP-FPM + nginx and Octane/FrankenPHP (Docker) against
# Rust and C `pam`, on one app (laravel/setup.sh --octane) and one CPU budget:
# every stack is pinned to STACKS_CPUS (default 1,3,6,8: four physical cores);
# the containers also get --cpus=4 --cpu-shares=256 --memory=4g. Memory is
# measured with the server idle after the routes: PSS of the process tree for
# `pam`, `docker stats` (cgroup usage) summed over the containers otherwise.

STACKS_STATE=""
STACK_CONTAINERS=()
stacks_check() {
    [ -n "$STACKS_STATE" ] && return
    STACKS_STATE=0
    if ! timeout 10 docker info > /dev/null 2>&1; then
        note "stacks not measured: docker unavailable"
        return
    fi
    local img
    for img in "$FPM_IMAGE" "$NGINX_IMAGE" "$OCTANE_IMAGE"; do
        if ! timeout 10 docker image inspect "$img" > /dev/null 2>&1; then
            note "stacks not measured: docker image $img unavailable (laravel/stacks/frankenphp.Dockerfile builds the Octane one)"
            return
        fi
    done
    if [ ! -f "$STACKS_APP/.bench-ready" ]; then
        if ! "$HERE/laravel/setup.sh" --octane "$STACKS_APP" >> "$LOGS/laravel-setup.log" 2>&1; then
            note "stacks not measured: setup failed (see logs/laravel-setup.log)"
            return
        fi
    fi
    STACKS_STATE=1
}

# docker_up NAME ARGS...: one container of a stack, removed by stack_down.
docker_up() {
    local name=$1
    shift
    timeout 10 docker rm -f "$name" > /dev/null 2>&1
    STACK_CONTAINERS+=("$name")
    timeout 60 docker run -d --name "$name" --network host --user "$(id -u):$(id -g)" \
        --cpuset-cpus="$STACKS_CPUS" --cpus=4 --cpu-shares=256 --memory=4g --memory-swap=4g \
        -v "$STACKS_APP:$STACKS_APP" -v "$HERE/laravel/stacks/php.ini:/usr/local/etc/php/conf.d/zz-bench.ini:ro" \
        "$@" > /dev/null 2>> "$LOGS/docker.log"
}

stack_down() {
    local name
    for name in "${STACK_CONTAINERS[@]}"; do
        timeout 10 docker logs "$name" >> "$LOGS/stack-$name.log" 2>&1
        timeout 30 docker rm -f "$name" > /dev/null 2>&1
    done
    STACK_CONTAINERS=()
    stop_server
}

# stack_up IMPL WORKERS: c and rust as in phase_laravel; fpm and octane in Docker.
stack_up() {
    local impl=$1 w=$2 conf=$WORK/stacks
    case $impl in
        c | rust)
            SERVER_CPUS=$STACKS_CPUS start_server "$impl" "$STACKS_APP" "stacks-w$w" start pam.php --workers "$w"
            ;;
        fpm)
            mkdir -p "$conf/fpm.d"
            sed -e "s#@APP@#$STACKS_APP#g" -e "s#@PORT@#$PORT#g" -e "s#@FPM_PORT@#$FPM_PORT#g" \
                "$HERE/laravel/stacks/nginx.conf" > "$conf/nginx.conf"
            printf '[global]\nerror_log = /proc/self/fd/2\ndaemonize = no\n[www]\nlisten = 127.0.0.1:%s\npm = static\npm.max_children = %s\nclear_env = no\ncatch_workers_output = yes\n' \
                "$FPM_PORT" "$w" > "$conf/fpm.d/www.conf"
            docker_up pam-bench-fpm -v "$conf/fpm.d:/usr/local/etc/php-fpm.d:ro" "$FPM_IMAGE" php-fpm &&
                docker_up pam-bench-nginx -v "$conf/nginx.conf:/etc/nginx/nginx.conf:ro" --entrypoint nginx \
                    "$NGINX_IMAGE" -g 'daemon off;'
            ;;
        octane)
            docker_up pam-bench-octane -w "$STACKS_APP" -e XDG_CONFIG_HOME=/tmp/caddy -e XDG_DATA_HOME=/tmp/caddy \
                "$OCTANE_IMAGE" php artisan octane:frankenphp --host=127.0.0.1 --port="$PORT" \
                --admin-port="$((PORT + 3))" --workers="$w"
            ;;
    esac
}

# stack_wait URL: up to 30 s for a 2xx (containers have no SERVER_PID)
stack_wait() {
    local i
    for i in $(seq 1 300); do
        curl -s -o /dev/null --max-time 1 -f "$1" && return 0
        sleep 0.1
    done
    return 1
}

stack_mem_mb() {
    local impl=$1 name total=0 v
    case $impl in
        c | rust)
            v=$(tree_kb "$SERVER_PID")
            awk -v k="${v##* }" 'BEGIN{printf "%.1f", k/1024}'
            ;;
        *)
            for name in "${STACK_CONTAINERS[@]}"; do
                v=$(timeout 30 docker stats --no-stream --format '{{.MemUsage}}' "$name" | awk '{
                    v = $1; m = 1
                    if (v ~ /GiB$/) m = 1024; else if (v ~ /KiB$/) m = 1 / 1024; else if (v ~ /B$/ && v !~ /iB$/) m = 1 / 1048576
                    gsub(/[A-Za-z]+$/, "", v); printf "%.3f", v * m }')
                total=$(awk -v a="$total" -v b="${v:-0}" 'BEGIN{print a + b}')
            done
            awk -v t="$total" 'BEGIN{printf "%.1f", t}'
            ;;
    esac
}

phase_stacks() {
    local impl=$1 w r route
    stacks_check
    [ "$STACKS_STATE" = 1 ] || return 0
    for w in $LARAVEL_WORKERS; do
        if ! stack_up "$impl" "$w" || ! stack_wait "http://127.0.0.1:$PORT/api/text"; then
            note "stacks $impl w$w did not start"
            stack_down
            continue
        fi
        for route in $LARAVEL_ROUTES; do
            gate
            wrk_warm "http://127.0.0.1:$PORT/api/$route"
            r=$(wrk_run "http://127.0.0.1:$PORT/api/$route")
            emit stacks "$impl" "$w" "$route" $r
        done
        sleep 2
        emit stacks "$impl" "$w" mem-mb "$(stack_mem_mb "$impl")" - - 0
        stack_down
    done
}

# Rust bare binary with the launcher's environment, as shell assignments.
RUST_ENV="PAM_HOME=$(printf %q "$RUST_ROOT/share/pam") PAM_EXTENSION_DIR=$(printf %q "$RUST_ROOT/lib/php/extensions") PHPRC=$(printf %q "$RUST_ROOT/etc/php.ini") PHP_INI_SCAN_DIR=$(printf %q "$RUST_ROOT/etc/conf.d") PATH=$(printf %q "$RUST_ROOT/bin:$PATH")"

# hf PHASE SCENARIO WARMUP RUNS PREFIX ARGS: one hyperfine with C, Rust binary and
# launcher (order rotating by round); emits one line per variant (median ms).
hf() {
    local phase=$1 sc=$2 warm=$3 runs=$4 prefix=$5 args=$6 json=$WORK/hf.json
    local -a names=(c rust launcher) cmds order=()
    cmds=("$prefix$(printf %q "$C_BIN") $args"
          "$prefix$RUST_ENV $(printf %q "$RUST_BIN") $args"
          "$prefix$(printf %q "$LAUNCHER") $args")
    local k=$(((ROUND - 1) % 3)) i
    for i in 0 1 2; do order+=($(((i + k) % 3))); done
    local -a hargs=()
    for i in "${order[@]}"; do hargs+=(--command-name "${names[$i]}" "${cmds[$i]} > /dev/null 2>&1 < /dev/null"); done
    gate
    rm -f "$json"
    if ! client hyperfine -i --style none -w "$warm" -r "$runs" --export-json "$json" "${hargs[@]}" > /dev/null 2>> "$LOGS/hyperfine.log"; then
        note "$phase $sc: hyperfine failed"
        return
    fi
    python3 -I -c '
import json, sys
for r in json.load(open(sys.argv[1]))["results"]:
    print(r["command"], "%.3f" % (r["median"] * 1000))
' "$json" | while read -r name ms; do
        emit "$phase" "$name" 0 "$sc" "$ms" - - 0
    done
}

phase_script() {
    local dir
    dir=$(app_copy scripts)
    hf script hello.php "$HF_WARMUP" "$HF_RUNS" "cd $(printf %q "$dir") && " "hello.php"
    hf script -r_echo1 "$HF_WARMUP" "$HF_RUNS" "cd $(printf %q "$dir") && " "-r 'echo 1;'"
    hf script cpu.php_20 "$HF_WARMUP" "$HF_RUNS" "cd $(printf %q "$dir") && " "cpu.php 20"
}

phase_tool() {
    local name src dir cmdline prefix line
    while read -r name; do
        [ -n "$name" ] || continue
        src=$REPO/tests/e2e/cases/$name
        dir=$WORK/tool/$name
        rm -rf "$dir"
        mkdir -p "$dir"
        cp -a "$src/." "$dir/"
        rm -f "$dir"/expected.* "$dir/cmd" "$dir/env" "$dir/platforms"
        cmdline=$(head -n 1 "$src/cmd")
        prefix="cd $(printf %q "$dir") && "
        if [ -f "$src/env" ]; then
            while IFS= read -r line || [ -n "$line" ]; do
                case $line in '' | '#'*) continue ;; esac
                prefix+="export $(printf %q "$line"); "
            done < "$src/env"
        fi
        hf tool "$name" "$TOOL_WARMUP" "$TOOL_RUNS" "$prefix" "$cmdline"
    done < "$HERE/tooling-cases.txt"
}

phase_ops() {
    local impl=$1 dir out w=$OPS_WORKERS
    dir=$(app_copy http)
    gate
    out=$(python3 "$HERE/opsbench.py" ops --bin "$(server_bin "$impl")" --app "$dir" --port "$PORT" \
        --workers "$w" --cpus "$SERVER_CPUS" --nice "$NICE" --reloads 3 2>&1)
    echo "$impl $out" >> "$LOGS/ops.log"
    set -- $out
    if [ "${1:-}" = ready_ms ]; then
        emit ops "$impl" "$w" ready_ms "$2" - - 0
        emit ops "$impl" "$w" reload_ms "$(printf '%s\n' "$4" "$5" "$6" | sort -n | sed -n 2p)" - - 0
        emit ops "$impl" "$w" stop_ms "$8" - - 0
    else
        note "ops $impl failed: $out"
    fi
}

# mem_state IMPL WORKERS LABEL: RSS/PSS (MB) of the server tree, idle then after a load run
mem_state() {
    local impl=$1 w=$2 label=$3 m
    sleep 1
    m=$(tree_kb "$SERVER_PID")
    emit mem "$impl" "$w" "$label-idle-rss" "$(awk -v k="${m%% *}" 'BEGIN{printf "%.1f", k/1024}')" - - 0
    emit mem "$impl" "$w" "$label-idle-pss" "$(awk -v k="${m##* }" 'BEGIN{printf "%.1f", k/1024}')" - - 0
    gate
    wrk_run "http://127.0.0.1:$PORT/" > /dev/null
    sleep 0.5
    m=$(tree_kb "$SERVER_PID")
    emit mem "$impl" "$w" "$label-loaded-rss" "$(awk -v k="${m%% *}" 'BEGIN{printf "%.1f", k/1024}')" - - 0
    emit mem "$impl" "$w" "$label-loaded-pss" "$(awk -v k="${m##* }" 'BEGIN{printf "%.1f", k/1024}')" - - 0
}

phase_mem() {
    local impl=$1 dir w
    dir=$(app_copy http)
    start_server "$impl" "$dir" "mem-direct" server.php || return 0
    if wait_url "http://127.0.0.1:$PORT/"; then mem_state "$impl" 1 direct; else note "mem $impl direct did not start"; fi
    stop_server
    for w in 1 4; do
        start_server "$impl" "$dir" "mem-w$w" start server.php --workers "$w" || continue
        if wait_url "http://127.0.0.1:$PORT/"; then mem_state "$impl" "$w" "w$w"; else note "mem $impl w$w did not start"; fi
        stop_server
    done
    start_server "$impl" "$dir" "mem-conn" start server.php --workers 1 || return 0
    if wait_url "http://127.0.0.1:$PORT/"; then
        hold_conns "$impl" 1 "http$HTTP_IDLE_CONNS" "$HTTP_IDLE_CONNS" mem --http /
    fi
    stop_server
}

phase_size() {
    local impl root line
    for impl in c rust; do
        [ $impl = c ] && root=$C_ROOT || root=$RUST_ROOT
        python3 "$HERE/opsbench.py" size "$root" | while read -r line; do
            set -- $line
            emit size "$impl" 0 "$1" "$2" - - 0
        done
    done
}

# ---- main --------------------------------------------------------------------

has_phase() { [[ ",$PHASES," == *",$1,"* ]]; }
build_tools
{
    echo "# pam rustless benchmark $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "# c: $C_BIN ($("$C_BIN" --version 2>&1 | head -n 1))"
    echo "# rust: $RUST_BIN ($("$LAUNCHER" --version 2>&1 | head -n 1)), launcher $LAUNCHER"
    echo "# git: $(git -C "$REPO" rev-parse --short HEAD 2> /dev/null) rounds=$ROUNDS duration=${DUR}s quick=$QUICK phases=$PHASES"
    echo "# cpus: server $SERVER_CPUS (stacks $STACKS_CPUS) client $CLIENT_CPUS nice +$NICE; $(nproc) threads; governor $(cat /sys/devices/system/cpu/cpu1/cpufreq/scaling_governor 2> /dev/null) epp $(cat /sys/devices/system/cpu/cpu1/cpufreq/energy_performance_preference 2> /dev/null)"
    has_phase stacks && echo "# stacks: $FPM_IMAGE, $NGINX_IMAGE, $OCTANE_IMAGE (Octane --max-requests default 500), app $STACKS_APP"
    echo "# tools: $(wrk --version 2>&1 | head -n 1 | cut -d' ' -f1-2), $(hyperfine --version)"
} | tee -a "$RAW"

ROUND=0
if has_phase size; then phase_size; fi
for ROUND in $(seq 1 "$ROUNDS"); do
    if [ $((ROUND % 2)) = 1 ]; then order=(c rust); else order=(rust c); fi
    for phase in http h2c h3 tls ws wsidle admin ingress laravel ops mem; do
        has_phase "$phase" || continue
        note "start $phase round $ROUND $(date -u +%H:%M:%S) load $(loadavg)"
        for impl in "${order[@]}"; do
            "phase_$phase" "$impl"
        done
    done
    # Laravel stacks: C, Rust, FPM and Octane, the first one rotating by round
    if has_phase stacks; then
        note "start stacks round $ROUND $(date -u +%H:%M:%S) load $(loadavg)"
        stacks=(c rust fpm octane)
        for i in 0 1 2 3; do phase_stacks "${stacks[$(((i + ROUND - 1) % 4))]}"; done
    fi
    # one-shot phases rotate C, Rust binary and launcher inside hyperfine
    for phase in script tool; do
        has_phase "$phase" || continue
        note "start $phase round $ROUND $(date -u +%H:%M:%S) load $(loadavg)"
        "phase_$phase"
    done
done
note "end $(date -u +%Y-%m-%dT%H:%M:%SZ)"
python3 "$HERE/report.py" "$RAW" > "$OUT/report.md"
echo "raw: $RAW"
echo "report: $OUT/report.md"
