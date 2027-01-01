#!/usr/bin/env bash
# Layer 0 of the benchmarks: PAM's core against HTTP servers without PHP
# (axum on hyper/Tokio, actix-web, may-minihttp, nginx, Caddy), HTTP/1.1 only,
# over http or, with SCHEME=https, TLS 1.3.
#
#   benchmarks/core/run.sh <server|all>
#
# Servers: pam, pam-cache, axum, actix, may-minihttp, nginx, caddy (all = every
# one but caddy over http, the servers with TLS over https). See README.md for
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
# shellcheck source=lib/servers.sh
. "$CORE/lib/servers.sh"
# shellcheck source=lib/cpu.sh
. "$CORE/lib/cpu.sh"
KNOWN_SERVERS="pam pam-cache axum actix may-minihttp nginx caddy"
ALL_CORE_SERVERS="pam pam-cache axum actix may-minihttp nginx"
[ "$SCHEME" = https ] && ALL_CORE_SERVERS="pam pam-cache nginx caddy"
# with https, the handshake sets after the keep-alive ones: "new" (openssl
# s_time -new, a full handshake per connection, no request) and "resumed" (wrk
# with Connection: close, a resumed handshake and one request per connection)
HANDSHAKES=${HANDSHAKES-new resumed}
[ "$SCHEME" = https ] || HANDSHAKES=""
HANDSHAKE_CLIENTS=${HANDSHAKE_CLIENTS:-16}
# a TLS client works more per handshake than the server (it verifies the
# signature), so with the servers on as many CPUs as wrk the clients are the
# bottleneck: the handshake sets move every server to fewer CPUs
HANDSHAKE_SERVER_CPUS=${HANDSHAKE_SERVER_CPUS:-${SERVER_CPUS%%[-,]*}}

die() { echo "core: $*" >&2; exit 1; }
note() { echo "core: $*" >&2; }

usage() { echo "usage: $0 <server|all>" >&2; exit 2; }
[ $# -eq 1 ] || usage
if [ "$1" = all ]; then
    read -r -a servers <<<"$ALL_CORE_SERVERS"
else
    case " $KNOWN_SERVERS " in *" $1 "*) ;; *) die "unknown server '$1' (one of: $KNOWN_SERVERS)" ;; esac
    servers=("$1")
fi
if [ "$SCHEME" = https ]; then
    for server in "${servers[@]}"; do
        tls_server "$server" || die "$server has no https listener (servers with TLS: pam, pam-cache, nginx, caddy)"
    done
    command -v "$OPENSSL_BIN" >/dev/null || die "cannot run openssl ('$OPENSSL_BIN')"
    for handshake in $HANDSHAKES; do
        case $handshake in new | resumed) ;; *) die "HANDSHAKES: '$handshake' is neither new nor resumed" ;; esac
    done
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
            if [ "$SCHEME" = https ] && ! "$NGINX_BIN" -V 2>&1 | grep -q -- --with-http_ssl_module; then
                die "nginx: '$NGINX_BIN' has no ssl module (build it --with-http_ssl_module)"
            fi
            ;;
        caddy)
            if [ -z "$CADDY_BIN" ] || ! command -v "$CADDY_BIN" >/dev/null; then
                die "caddy: set CADDY_BIN (caddy, or frankenphp, which is Caddy)"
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
if [ "$SCHEME" = https ]; then
    tls_setup || die "cannot make the certificate in $TLS_DIR"
fi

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
        caddy) command -v "$CADDY_BIN" ;;
        *) rust_binary "$1" ;;
    esac
}

version_of() {
    case $1 in
        pam | pam-cache) "$PAM_BIN" --version 2>&1 | head -1 ;;
        nginx) "$NGINX_BIN" -V 2>&1 | grep -E 'nginx version|built with' | paste -sd ';' ;;
        caddy) "$CADDY_BIN" version 2>&1 | head -1 ;;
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
    core_command "$server" "$port" "$WORKERS" "$run" taskset -c "$SERVER_CPUS"
    spawn "${CMD[@]}" >"$run/server.log" 2>&1
    SERVER_PID=$!
    if ! wait_port "$port" "$SERVER_PID"; then
        note "$server did not start: $(tail -5 "$run/server.log" 2>/dev/null)"
        stop_tree "$SERVER_PID"
        return 1
    fi
    local _
    for _ in $(seq 1 50); do
        curl -s "${CURL_TLS[@]}" -o /dev/null -w '%{http_code}' "$(core_url "$port" /plaintext)" | grep -q 200 && return 0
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

# one wrk run, its numbers as "rps p50_ms p99_ms errors non2xx"; a 6th
# argument "close" sends Connection: close (a new connection per request)
measure() {
    local port=$1 route=$2 connections=$3 pipeline=$4 duration=$5 out threads=$THREADS headers=()
    [ "${6:-}" = close ] && headers=(-H "Connection: close")
    # wrk needs a connection per thread at least
    [ "$connections" -lt "$threads" ] && threads=$connections
    out=$(PIPELINE=$pipeline client taskset -c "$CLIENT_CPUS" "$WRK_BIN" -t"$threads" -c"$connections" -d"$duration" --latency \
        "${headers[@]}" -s "$CORE/conf/pipeline.lua" "$(core_url "$port" "$route")" 2>&1) || { echo "wrk failed: $out" >&2; return 1; }
    awk -f "$CORE/conf/wrk.awk" <<<"$out"
}

# full TLS handshakes: $HANDSHAKE_CLIENTS openssl s_time -new at once, each
# connecting, finishing a handshake and closing, over and over. Prints
# "handshakes/s - - 0 0" in measure()'s format (s_time has no latency or errors)
handshakes() {
    local port=$1 seconds=$2 dir="$WORK/s_time" i pids=() total
    rm -rf "$dir"
    mkdir -p "$dir"
    for i in $(seq 1 "$HANDSHAKE_CLIENTS"); do
        client taskset -c "$CLIENT_CPUS" "$OPENSSL_BIN" s_time -connect "127.0.0.1:$port" -new -time "$seconds" >"$dir/$i" 2>&1 &
        pids+=($!)
    done
    wait "${pids[@]}" || { echo "s_time failed: $(cat "$dir"/* | sort | uniq -c | head -5)" >&2; return 1; }
    total=$(awk '/connections in .* real seconds/ { n += $1 } END { print n + 0 }' "$dir"/*)
    awk -v n="$total" -v s="$seconds" 'BEGIN { printf "%.2f - - 0 0\n", n / s }'
}

mkdir -p "$RESULTS"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
csv="$RESULTS/$stamp.csv"
env_file="$RESULTS/$stamp.env"
echo "round,framework,server,route,rps,p50_ms,p99_ms,errors,non2xx,pss_mib,anon_mib,load_start,load_end,server_cpu_us,server_busy" >"$csv"
{
    echo "date: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "command: $0 $*"
    echo "machine: $(uname -srm); $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ //'); $(nproc) CPUs"
    echo "pam commit: $(git -C "$CORE" rev-parse HEAD 2>/dev/null || echo unknown)"
    echo "workers: $WORKERS; connection sets: $CONNECTION_SETS; pipelines: $PIPELINES; wrk threads: $THREADS; duration: $DURATION; warm-up: $WARMUP; rounds: $ROUNDS"
    echo "cpus: servers $SERVER_CPUS, wrk $CLIENT_CPUS; max load for the report: $MAX_LOAD"
    echo "routes: $ROUTES"
    echo "scheme: $SCHEME"
    if [ "$SCHEME" = https ]; then
        echo "tls: certificate ECDSA P-256 sha256 $(sha256sum <"$TLS_DIR/cert.pem" | cut -d' ' -f1); clients offer $(grep -E '^(MinProtocol|Ciphersuites|Groups)' "$CLIENT_OPENSSL_CONF" | paste -sd ' ')"
        echo "handshakes: ${HANDSHAKES:-none}; s_time clients: $HANDSHAKE_CLIENTS; servers on CPUs $HANDSHAKE_SERVER_CPUS for them"
        echo "openssl (clients): $("$OPENSSL_BIN" version)"
        case " ${servers[*]} " in
            *" pam "* | *" pam-cache "*)
                # shellcheck disable=SC2016 # PHP code
                echo '<?php echo OPENSSL_VERSION_TEXT;' >"$WORK/openssl.php"
                echo "openssl (pam, linked into the binary): $("$PAM_BIN" "$WORK/openssl.php" 2>&1)"
                ;;
        esac
    fi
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
            answer=$(curl -s "${CURL_TLS[@]}" -D "$WORK/headers" -o "$WORK/body" -w '%{http_code} %{size_header} %{size_download} %{content_type}' \
                "$(core_url "${PORTS[$server]}" "$route")")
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

# with https, what every server negotiates with the clients' settings: the
# same protocol, cipher and group, or the run stops
if [ "$SCHEME" = https ]; then
    for server in "${!PIDS[@]}"; do
        brief=$(client "$OPENSSL_BIN" s_client -brief -connect "127.0.0.1:${PORTS[$server]}" </dev/null 2>&1 \
            | grep -E '^(Protocol version|Ciphersuite|Signature type|Peer Temp Key|Negotiated TLS1.3 group):' | paste -sd ';' | tr -s ' ')
        [[ $brief == *"Protocol version: TLSv1.3"* && $brief == *"TLS_AES_128_GCM_SHA256"* && $brief =~ (Temp Key|group):\ X25519 ]] \
            || die "$server negotiates something else than TLS 1.3, TLS_AES_128_GCM_SHA256 and X25519: $brief"
        # a second connection with the session ticket of the first: resumed or not
        rm -f "$WORK/session"
        # (a request, so the client reads the tickets TLS 1.3 sends after the handshake)
        printf 'GET /plaintext HTTP/1.1\r\nHost: 127.0.0.1\r\nConnection: close\r\n\r\n' \
            | client "$OPENSSL_BIN" s_client -quiet -connect "127.0.0.1:${PORTS[$server]}" -sess_out "$WORK/session" >/dev/null 2>&1 || true
        resumed=no
        [ -s "$WORK/session" ] && client "$OPENSSL_BIN" s_client -connect "127.0.0.1:${PORTS[$server]}" -sess_in "$WORK/session" </dev/null 2>/dev/null \
            | grep -q '^Reused, TLSv1.3' && resumed=yes
        echo "tls $server: $brief; resumes a session: $resumed" >>"$env_file"
    done
fi

# one timed run of a server, appended to the CSV: record <round> <set> <server> <route> <kind> <connections> <pipeline>
# (kind: keep-alive, close or new)
record() {
    local round=$1 set_name=$2 server=$3 route=$4 kind=$5 connections=$6 pipeline=$7 port ticks rps p50 p99 errors non2xx cpus
    port=${PORTS[$server]}
    cpus=$(cpu_count "$SERVER_CPUS")
    [ "$kind" = keep-alive ] || cpus=$(cpu_count "$HANDSHAKE_SERVER_CPUS")
    run_once() { # <duration>
        case $kind in
            new) handshakes "$port" "$(seconds_of "$1")" ;;
            close) measure "$port" "$route" "$connections" 1 "$1" close ;;
            *) measure "$port" "$route" "$connections" "$pipeline" "$1" ;;
        esac
    }
    run_once "$WARMUP" >/dev/null
    start_load=$(load1)
    ticks=$(cpu_ticks "${PIDS[$server]}")
    read -r rps p50 p99 errors non2xx < <(run_once "$DURATION")
    ticks=$(($(cpu_ticks "${PIDS[$server]}") - ticks))
    end_load=$(load1)
    # an empty CSV field when wrk gave no percentile (measure)
    [ "$p50" = - ] && p50=""
    [ "$p99" = - ] && p99=""
    read -r pss anon < <(memory_mib "${PIDS[$server]}")
    read -r cpu_us busy < <(server_cpu "$ticks" "$rps" "$(seconds_of "$DURATION")" "$cpus")
    echo "$round,$set_name,$server,\"$route\",$rps,$p50,$p99,$errors,$non2xx,$pss,$anon,$start_load,$end_load,$cpu_us,$busy" >>"$csv"
    note "round $round $set_name $server $route: $rps req/s, p99 ${p99:-none} ms, $cpu_us µs CPU/request, servers ${busy} busy, load $start_load-$end_load"
}

order=("${!PIDS[@]}")
for round in $(seq 1 "$ROUNDS"); do
    for connections in $CONNECTION_SETS; do
        for pipeline in $PIPELINES; do
            set_name="c$connections"
            [ "$pipeline" -gt 1 ] && set_name="c$connections-p$pipeline"
            for route in $ROUTES; do
                for server in "${order[@]}"; do
                    record "$round" "$set_name" "$server" "$route" keep-alive "$connections" "$pipeline"
                done
            done
        done
    done
    for handshake in $HANDSHAKES; do
        for server in "${order[@]}"; do
            pin_tree "${PIDS[$server]}" "$HANDSHAKE_SERVER_CPUS"
            if [ "$handshake" = new ]; then
                # no request: the route column says what is timed
                record "$round" hs-new "$server" handshake new "$HANDSHAKE_CLIENTS" 1
            else
                record "$round" "hs-resumed-c${CONNECTION_SETS%% *}" "$server" /plaintext close "${CONNECTION_SETS%% *}" 1
            fi
            pin_tree "${PIDS[$server]}" "$SERVER_CPUS"
        done
    done
    order=("${order[@]:1}" "${order[0]}")
done

note "results: $csv"
"$PHP_BIN" "$MATRIX/report.php" "$csv"
