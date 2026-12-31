#!/usr/bin/env bash
# Layer 0 of the benchmarks: PAM's core against HTTP servers without PHP
# (axum on hyper/Tokio, actix-web, may-minihttp, nginx), HTTP/1.1 only.
#
#   benchmarks/core/run.sh <server|all>
#
# Servers: pam, pam-cache, axum, actix, may-minihttp, nginx. See README.md for
# the environment (binaries, CPUs, rounds) and what each server runs.
#
# Every server runs at once, each on its own port, idle while another is timed,
# with the same number of workers on the same CPUs. A round goes connection set
# by connection set and route by route, and within a route server by server, in
# an order that rotates from round to round, like benchmarks/matrix/run.sh. The
# helpers and the report are the matrix's: a connection set is the "framework"
# column of the CSV, so report.php prints one table for each.
# shellcheck source-path=SCRIPTDIR
set -euo pipefail

CORE=$(cd "$(dirname "$0")" && pwd)
# defaults of this harness; the rest are benchmarks/matrix/lib/common.sh's
: "${ROUNDS:=3}" "${DURATION:=15s}" "${WARMUP:=5s}" "${PORT:=18597}"
core_routes=${ROUTES:-/plaintext /static/16k.bin}
# shellcheck source=../matrix/lib/common.sh
. "$CORE/../matrix/lib/common.sh"
ROUTES=$core_routes
RESULTS=${CORE_RESULTS:-$CORE/results}
CONNECTION_SETS=${CONNECTION_SETS:-64 512}
PIPELINES=${PIPELINES:-1 16}
CARGO_BIN=${CARGO_BIN:-cargo}
BUILD=${CORE_BUILD:-$CORE/.build}
ALL_CORE_SERVERS="pam pam-cache axum actix may-minihttp nginx"

die() { echo "core: $*" >&2; exit 1; }
note() { echo "core: $*" >&2; }

usage() { echo "usage: $0 <server|all>" >&2; exit 2; }
[ $# -eq 1 ] || usage
if [ "$1" = all ]; then
    read -r -a servers <<<"$ALL_CORE_SERVERS"
else
    case " $ALL_CORE_SERVERS " in *" $1 "*) ;; *) die "unknown server '$1' (one of: $ALL_CORE_SERVERS)" ;; esac
    servers=("$1")
fi

command -v "$WRK_BIN" >/dev/null || die "cannot run wrk ('$WRK_BIN')"
command -v "$PHP_BIN" >/dev/null || die "cannot run PHP ('$PHP_BIN')"
command -v taskset >/dev/null || die "taskset is needed (util-linux)"
command -v sha256sum >/dev/null || die "sha256sum is needed (coreutils)"

rust_binary() { echo "$BUILD/target/release/core-$1"; }

# the Rust servers, from the pinned Cargo.lock, when one of them runs
needs_rust=""
for server in "${servers[@]}"; do
    case $server in axum | actix | may-minihttp) needs_rust=1 ;; esac
done
if [ -n "$needs_rust" ]; then
    command -v "$CARGO_BIN" >/dev/null || die "cannot run cargo ('$CARGO_BIN'): install Rust (see README.md)"
    note "building the reference servers (Cargo.lock, release profile)"
    CARGO_TARGET_DIR="$BUILD/target" "$CARGO_BIN" build --release --locked \
        --manifest-path "$CORE/servers/Cargo.toml" >&2 || die "cargo build failed"
fi
for server in "${servers[@]}"; do
    case $server in
        pam | pam-cache) command -v "$PAM_BIN" >/dev/null || die "$server: cannot run '$PAM_BIN'" ;;
        nginx)
            if [ -z "$NGINX_BIN" ] || ! command -v "$NGINX_BIN" >/dev/null; then
                die "nginx: set NGINX_BIN (an nginx with the rewrite module, for \`return\`)"
            fi
            ;;
    esac
done

# the bytes of /static/16k.bin: 16 KiB that do not depend on the machine
mkdir -p "$BUILD/static"
STATIC_FILE=$BUILD/static/16k.bin
# shellcheck disable=SC2016 # PHP code
"$PHP_BIN" -r '$s = ""; for ($i = 0; strlen($s) < 16384; $i++) { $s .= hash("sha256", "pam core $i", true); } echo substr($s, 0, 16384);' >"$STATIC_FILE"
[ "$(wc -c <"$STATIC_FILE")" -eq 16384 ] || die "cannot write $STATIC_FILE"

WORK=$(mktemp -d)
declare -A PIDS=() PORTS=()
cleanup() {
    local server pid
    for server in "${!PIDS[@]}"; do stop_tree "${PIDS[$server]}"; done
    for pid in $(tree $$); do
        [ "$pid" = $$ ] || kill -TERM "$pid" 2>/dev/null || true
    done
    rm -rf "$WORK"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

binary_of() {
    case $1 in
        pam | pam-cache) command -v "$PAM_BIN" ;;
        nginx) command -v "$NGINX_BIN" ;;
        *) rust_binary "$1" ;;
    esac
}

version_of() {
    case $1 in
        pam | pam-cache) "$PAM_BIN" --version 2>&1 | head -1 ;;
        nginx) "$NGINX_BIN" -v 2>&1 | head -1 ;;
        axum) crate_versions axum hyper tokio tower-http ;;
        actix) crate_versions actix-web actix-files actix-http ;;
        may-minihttp) crate_versions may_minihttp may ;;
    esac
}

# "name version" of crates in Cargo.lock
crate_versions() {
    local crate out=()
    for crate in "$@"; do
        out+=("$crate $(awk -v n="$crate" '$1 == "name" && $3 == "\"" n "\"" { getline; gsub(/"/, "", $3); print $3; exit }' "$CORE/servers/Cargo.lock")")
    done
    (IFS=,; echo "${out[*]}")
}

# serves the routes on 127.0.0.1:<port> with $WORKERS workers on $SERVER_CPUS, sets SERVER_PID
start_core_server() {
    local server=$1 port=$2 run="$WORK/run/$1"
    rm -rf "$run"
    mkdir -p "$run"
    port_free "$port" || die "port $port is taken (another run?): set PORT"
    case $server in
        pam | pam-cache)
            local cache=0
            [ "$server" = pam-cache ] && cache=1
            spawn env -C "$CORE/apps/pam" PAM_PORT="$port" PAM_HOST=127.0.0.1 CORE_STATIC_DIR="$BUILD/static" CORE_CACHE=$cache \
                taskset -c "$SERVER_CPUS" "$PAM_BIN" start server.php --workers "$WORKERS" >"$run/server.log" 2>&1
            ;;
        nginx)
            sed -e "s#@WORKERS@#$WORKERS#g" -e "s#@RUN@#$run#g" -e "s#@PORT@#$port#g" -e "s#@ROOT@#$BUILD#g" \
                "$CORE/conf/nginx.conf" >"$run/nginx.conf"
            spawn taskset -c "$SERVER_CPUS" "$NGINX_BIN" -c "$run/nginx.conf" -p "$run" >"$run/server.log" 2>&1
            ;;
        *)
            spawn taskset -c "$SERVER_CPUS" "$(rust_binary "$server")" "$port" "$WORKERS" "$BUILD/static" >"$run/server.log" 2>&1
            ;;
    esac
    SERVER_PID=$!
    if ! wait_port "$port" "$SERVER_PID"; then
        note "$server did not start: $(tail -5 "$run/server.log" 2>/dev/null)"
        stop_tree "$SERVER_PID"
        return 1
    fi
    local _
    for _ in $(seq 1 50); do
        curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/plaintext" | grep -q 200 && return 0
        sleep 0.1
    done
    note "$server answers no 200 on /plaintext: $(tail -5 "$run/server.log" 2>/dev/null)"
    stop_tree "$SERVER_PID"
    return 1
}

# the expected answer of a route: "<content-type prefix> <sha256 of the body>"
expected() {
    case $1 in
        /plaintext) echo "text/plain $(printf 'Hello, World!' | sha256sum | cut -d' ' -f1)" ;;
        /static/16k.bin) echo "application/octet-stream $(sha256sum <"$STATIC_FILE" | cut -d' ' -f1)" ;;
        *) die "no expected answer for $1" ;;
    esac
}

# one wrk run, its numbers as "rps p50_ms p99_ms errors non2xx"
measure() {
    local port=$1 route=$2 connections=$3 pipeline=$4 duration=$5 out threads=$THREADS
    # wrk needs a connection per thread at least
    [ "$connections" -lt "$threads" ] && threads=$connections
    out=$(PIPELINE=$pipeline taskset -c "$CLIENT_CPUS" "$WRK_BIN" -t"$threads" -c"$connections" -d"$duration" --latency \
        -s "$CORE/conf/pipeline.lua" "http://127.0.0.1:$port$route" 2>&1) || { echo "wrk failed: $out" >&2; return 1; }
    awk '
        function ms(v) { if (v ~ /us$/) return v / 1000; if (v ~ /ms$/) return v + 0; if (v ~ /s$/) return v * 1000; return v }
        /^Requests\/sec:/ { rps = $2 }
        /^ +50%/ { p50 = ms($2) }
        /^ +99%/ { p99 = ms($2) }
        /Socket errors:/ { gsub(/,/, ""); errors = $4 + $6 + $8 + $10 }
        /Non-2xx or 3xx responses:/ { non2xx = $5 }
        END { printf "%s %.3f %.3f %d %d\n", rps, p50, p99, errors, non2xx }
    ' <<<"$out"
}

mkdir -p "$RESULTS"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
csv="$RESULTS/$stamp.csv"
env_file="$RESULTS/$stamp.env"
echo "round,framework,server,route,rps,p50_ms,p99_ms,errors,non2xx,pss_mib,anon_mib,load_start,load_end" >"$csv"
{
    echo "date: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "command: $0 $*"
    echo "machine: $(uname -srm); $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ //'); $(nproc) CPUs"
    echo "pam commit: $(git -C "$CORE" rev-parse HEAD 2>/dev/null || echo unknown)"
    echo "workers: $WORKERS; connection sets: $CONNECTION_SETS; pipelines: $PIPELINES; wrk threads: $THREADS; duration: $DURATION; warm-up: $WARMUP; rounds: $ROUNDS"
    echo "cpus: servers $SERVER_CPUS, wrk $CLIENT_CPUS; max load for the report: $MAX_LOAD"
    echo "routes: $ROUTES"
    echo "wrk: $("$WRK_BIN" -v 2>&1 | head -1)"
    [ -n "$needs_rust" ] && echo "rustc: $(rustc --version 2>/dev/null || echo unknown); Cargo.lock sha256 $(sha256sum <"$CORE/servers/Cargo.lock" | cut -d' ' -f1)"
    for server in "${servers[@]}"; do
        echo "$server: $(version_of "$server"); binary $(basename "$(binary_of "$server")") sha256 $(sha256sum <"$(binary_of "$server")" | cut -d' ' -f1)"
    done
} >"$env_file"

port=$PORT
for server in "${servers[@]}"; do
    port=$((port + 1))
    if start_core_server "$server" "$port"; then
        PIDS[$server]=$SERVER_PID
        PORTS[$server]=$port
    else
        echo "excluded $server: did not start" >>"$env_file"
    fi
done
[ ${#PIDS[@]} -gt 0 ] || die "no server started"

# every route answers the same bytes on every server before anything is timed;
# the size of the whole answer (headers included) goes to the .env
for route in $ROUTES; do
    read -r want_type want_sum < <(expected "$route")
    for server in "${!PIDS[@]}"; do
        # each pam worker has a cache of its own, so pam-cache misses until the
        # worker that answers has seen the route once: ask until a hit
        for attempt in $(seq 1 100); do
            answer=$(curl -s -D "$WORK/headers" -o "$WORK/body" -w '%{http_code} %{size_header} %{size_download} %{content_type}' \
                "http://127.0.0.1:${PORTS[$server]}$route")
            read -r status header_bytes body_bytes type <<<"$answer"
            sum=$(sha256sum <"$WORK/body" | cut -d' ' -f1)
            [ "$status" = 200 ] && [[ $type == "$want_type"* ]] && [ "$sum" = "$want_sum" ] \
                || die "$server answers $route wrong: status $status, type $type, body sha256 $sum"
            cache=$(tr -d '\r' <"$WORK/headers" | sed -n 's/^[Xx]-[Pp]am-[Cc]ache: //p')
            [ "$server" != pam-cache ] || [ "$cache" = HIT ] && break
        done
        if [ "$server" = pam-cache ] && [ "$cache" != HIT ]; then
            die "pam-cache answers $route without a cache hit after $attempt requests (X-Pam-Cache: ${cache:-none})"
        fi
        echo "answer $server $route: $header_bytes header bytes, $body_bytes body bytes, $type${cache:+, X-Pam-Cache $cache}" >>"$env_file"
    done
done

order=("${!PIDS[@]}")
for round in $(seq 1 "$ROUNDS"); do
    for connections in $CONNECTION_SETS; do
        for pipeline in $PIPELINES; do
            set_name="c$connections"
            [ "$pipeline" -gt 1 ] && set_name="c$connections-p$pipeline"
            for route in $ROUTES; do
                for server in "${order[@]}"; do
                    port=${PORTS[$server]}
                    measure "$port" "$route" "$connections" "$pipeline" "$WARMUP" >/dev/null
                    start_load=$(load1)
                    read -r rps p50 p99 errors non2xx < <(measure "$port" "$route" "$connections" "$pipeline" "$DURATION")
                    end_load=$(load1)
                    read -r pss anon < <(memory_mib "${PIDS[$server]}")
                    echo "$round,$set_name,$server,\"$route\",$rps,$p50,$p99,$errors,$non2xx,$pss,$anon,$start_load,$end_load" >>"$csv"
                    note "round $round $set_name $server $route: $rps req/s, p99 $p99 ms, load $start_load-$end_load"
                done
            done
        done
    done
    order=("${order[@]:1}" "${order[0]}")
done

note "results: $csv"
"$PHP_BIN" "$MATRIX/report.php" "$csv"
