#!/usr/bin/env bash
# The benchmark matrix: every app of apps/ on every server, the same routes,
# the same PHP settings (checked in a live worker before timing), PostgreSQL
# with the same rows for all.
#
#   benchmarks/matrix/run.sh <framework|all> <server|all>
#
# Servers: pam, frankenphp, fpm (nginx + PHP-FPM). See README.md for the
# environment (binaries, CPUs, rounds) and the contract of an app.
#
# All the servers of a framework run at once, each on its own port, idle while
# another is timed. Each round goes route by route, and within a route server
# by server, in an order that rotates from round to round: a busy moment of the
# machine lands on every server alike instead of on one block of numbers.
set -euo pipefail

# shellcheck source=lib/common.sh
. "$(dirname "$0")/lib/common.sh"
# shellcheck source=lib/servers.sh
. "$MATRIX/lib/servers.sh"

usage() { echo "usage: $0 <framework|all> <server|all>" >&2; exit 2; }
[ $# -eq 2 ] || usage

frameworks=()
if [ "$1" = all ]; then
    for dir in "$MATRIX"/apps/*/; do
        name=$(basename "$dir")
        [ "$name" = shared ] || frameworks+=("$name")
    done
else
    [ -d "$MATRIX/apps/$1" ] && [ "$1" != shared ] || die "no app '$1' in $MATRIX/apps"
    frameworks=("$1")
fi
if [ "$2" = all ]; then
    read -r -a servers <<<"$ALL_SERVERS"
else
    case " $ALL_SERVERS " in *" $2 "*) ;; *) die "unknown server '$2' (one of: $ALL_SERVERS)" ;; esac
    servers=("$2")
fi

# binaries: a server whose binary is not set is skipped; one that is set but does not run stops here
active=()
for server in "${servers[@]}"; do
    bin=$(server_binary "$server")
    if [ -z "$bin" ]; then
        note "$server: binary not set, skipped (see README.md)"
        continue
    fi
    command -v "$bin" >/dev/null || die "$server: cannot run '$bin'"
    if [ "$server" = fpm ]; then
        [ -n "$NGINX_BIN" ] || die "fpm: NGINX_BIN is not set"
        command -v "$NGINX_BIN" >/dev/null || die "fpm: cannot run '$NGINX_BIN'"
    fi
    active+=("$server")
done
[ ${#active[@]} -gt 0 ] || die "no server to run"
command -v "$WRK_BIN" >/dev/null || die "cannot run wrk ('$WRK_BIN')"
command -v "$PHP_BIN" >/dev/null || die "cannot run PHP ('$PHP_BIN')"
command -v taskset >/dev/null || die "taskset is needed (util-linux)"

WORK=$(mktemp -d)
declare -A PIDS=() PORTS=()
cleanup() {
    local server pid
    for server in "${!PIDS[@]}"; do stop_tree "${PIDS[$server]}"; done
    stop_postgres
    # what is still running under this script, such as a wrk interrupted mid-run
    for pid in $(tree $$); do
        [ "$pid" = $$ ] || kill -TERM "$pid" 2>/dev/null || true
    done
    rm -rf "$WORK"
}
trap cleanup EXIT
# a signal (Ctrl-C, a timeout) exits through the EXIT trap too: no server, wrk or postgres is left behind
trap 'exit 130' INT TERM

mkdir -p "$RESULTS"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
csv="$RESULTS/$stamp.csv"
env_file="$RESULTS/$stamp.env"
echo "round,framework,server,route,rps,p50_ms,p99_ms,errors,non2xx,pss_mib,load_start,load_end" >"$csv"

{
    echo "date: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "command: $0 $*"
    echo "machine: $(uname -srm); $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ //'); $(nproc) CPUs"
    echo "pam commit: $(git -C "$MATRIX" rev-parse HEAD 2>/dev/null || echo unknown)"
    echo "workers: $WORKERS; connections: $CONNECTIONS; wrk threads: $THREADS; duration: $DURATION; warm-up: $WARMUP; rounds: $ROUNDS"
    echo "cpus: servers $SERVER_CPUS, wrk and postgres $CLIENT_CPUS; max load for the report: $MAX_LOAD"
    echo "routes: $ROUTES"
    echo "wrk: $("$WRK_BIN" -v 2>&1 | head -1)"
    for server in "${active[@]}"; do echo "$server: $(server_version "$server")"; done
} >"$env_file"

start_postgres
BENCH_DSN="pgsql:host=127.0.0.1;port=$PG_PORT;dbname=bench"
export BENCH_DSN
echo "postgres: $("$PG_BIN/postgres" -V)" >>"$env_file"

# a 16 KiB JSON document for /upload
upload_body="$WORK/upload.json"
"$PHP_BIN" -r '$rows = []; for ($i = 0; strlen(json_encode($rows)) < 16384 - 64; $i++) { $rows[] = ["id" => $i, "name" => "item $i", "tags" => ["a", "b"]]; } echo json_encode(["items" => $rows]);' >"$upload_body"
export BODY_FILE=$upload_body

# GET (or POST, for /upload) of a route: writes the body to $3 and prints "status content-type"
fetch() {
    local port=$1 route=$2 out=$3
    if [ "$route" = /upload ]; then
        curl -s -o "$out" -w '%{http_code} %{content_type}' -H 'Content-Type: application/json' \
            --data-binary "@$upload_body" "http://127.0.0.1:$port$route"
    else
        curl -s -o "$out" -w '%{http_code} %{content_type}' "http://127.0.0.1:$port$route"
    fi
}

# one wrk run, its numbers as "rps p50_ms p99_ms errors non2xx"
measure() {
    local port=$1 route=$2 duration=$3 out script=()
    [ "$route" = /upload ] && script=(-s "$MATRIX/conf/post.lua")
    out=$(taskset -c "$CLIENT_CPUS" "$WRK_BIN" -t"$THREADS" -c"$CONNECTIONS" -d"$duration" --latency "${script[@]}" \
        "http://127.0.0.1:$port$route" 2>&1) || { echo "wrk failed: $out" >&2; return 1; }
    awk '
        function ms(v) { if (v ~ /us$/) return v / 1000; if (v ~ /ms$/) return v + 0; if (v ~ /s$/) return v * 1000; return v }
        /^Requests\/sec:/ { rps = $2 }
        /^ +50%/ { p50 = ms($2) }
        /^ +99%/ { p99 = ms($2) }
        /Socket errors:/ { gsub(/,/, ""); errors = $4 + $6 + $8 + $10 }
        /Non-2xx or 3xx responses:/ { non2xx = $5 }
        END { printf "%s %.2f %.2f %d %d\n", rps, p50, p99, errors, non2xx }
    ' <<<"$out"
}

for framework in "${frameworks[@]}"; do
    app="$MATRIX/apps/$framework"
    note "$framework: installing (composer.lock)"
    if [ -x "$app/setup.sh" ]; then
        (cd "$app" && PHP_BIN=$PHP_BIN "$app/setup.sh") >&2
    else
        (cd "$app" && composer_run install --no-dev --no-interaction --no-progress --classmap-authoritative -q) >&2
    fi

    PIDS=() PORTS=()
    port=$PORT
    runtimes=()
    for server in "${active[@]}"; do
        port=$((port + 1))
        if start_server "$server" "$app" "$port"; then
            PIDS[$server]=$SERVER_PID
            PORTS[$server]=$port
            curl -s "http://127.0.0.1:$port/_runtime" >"$WORK/runtime.$framework.$server.json"
            runtimes+=("$server=$WORK/runtime.$framework.$server.json")
            echo "runtime $framework $server: $(cat "$WORK/runtime.$framework.$server.json")" >>"$env_file"
        else
            status=$?
            [ $status -eq 2 ] && note "$framework has no entry for $server: skipped" \
                || echo "excluded $framework $server: did not start" >>"$env_file"
        fi
    done
    [ ${#PIDS[@]} -gt 0 ] || { note "$framework: no server started"; continue; }
    "$PHP_BIN" "$MATRIX/gate.php" "${runtimes[@]}" 2>>"$env_file" || {
        tail -n 20 "$env_file" | grep '^gate:' >&2
        die "$framework: the gate refused the run (OPcache/JIT settings differ)"
    }

    # every route answers right on every server before anything is timed
    declare -A fingerprint=()
    for route in $ROUTES; do
        for server in "${!PIDS[@]}"; do
            answer=$(fetch "${PORTS[$server]}" "$route" "$WORK/body")
            if ! print=$("$PHP_BIN" "$MATRIX/check.php" "$route" "${answer%% *}" "${answer#* }" "$WORK/body" "$upload_body"); then
                echo "excluded $framework $server: wrong answer on $route" >>"$env_file"
                die "$framework on $server answers $route wrong (see above): fix it before timing"
            fi
            if [ -n "${fingerprint[$route]:-}" ] && [ "${fingerprint[$route]}" != "$print" ]; then
                die "$framework: $server answers $route with other bytes than the first server ($print)"
            fi
            fingerprint[$route]=$print
        done
    done
    unset fingerprint

    order=("${!PIDS[@]}")
    for round in $(seq 1 "$ROUNDS"); do
        for route in $ROUTES; do
            for server in "${order[@]}"; do
                port=${PORTS[$server]}
                measure "$port" "$route" "$WARMUP" >/dev/null
                start_load=$(load1)
                read -r rps p50 p99 errors non2xx < <(measure "$port" "$route" "$DURATION")
                end_load=$(load1)
                pss=$(pss_mib "${PIDS[$server]}")
                echo "$round,$framework,$server,\"$route\",$rps,$p50,$p99,$errors,$non2xx,$pss,$start_load,$end_load" >>"$csv"
                note "round $round $framework $server $route: $rps req/s, p99 $p99 ms, load $start_load-$end_load"
            done
        done
        # the next round starts with the next server
        order=("${order[@]:1}" "${order[0]}")
    done

    for server in "${!PIDS[@]}"; do stop_tree "${PIDS[$server]}"; done
    PIDS=()
done

note "results: $csv"
"$PHP_BIN" "$MATRIX/report.php" "$csv"
