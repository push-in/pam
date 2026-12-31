# Starts one server of benchmarks/core with a single worker on 127.0.0.1:$PORT
# (over $SCHEME, lib/servers.sh), run by the command prefix in $WRAP (valgrind,
# strace), in the background: sets SERVER_PID.
# shellcheck shell=bash
start_one() {
    local server=$1 run=$2
    core_command "$server" "$PORT" 1 "$run" "${WRAP[@]}"
    PAM_PREFORK=0 setsid "${CMD[@]}" >"$run/log" 2>&1 &
    SERVER_PID=$!
}

# Stops what start_one started. Under valgrind every process is its own (valgrind
# runs in place and writes its profile on TERM): TERM them all, by their output
# path ($1). Under strace the server processes are strace's children: TERM them,
# then KILL them, never strace itself, which writes its report when they are gone.
stop_one() {
    local p _
    if [ -n "${1:-}" ]; then
        pkill -TERM -f -- "$1" 2>/dev/null
        for _ in $(seq 1 600); do pgrep -f -- "$1" >/dev/null || break; sleep 0.1; done
        pkill -KILL -f -- "$1" 2>/dev/null
        wait "$SERVER_PID" 2>/dev/null
        return
    fi
    pkill -TERM -P "$SERVER_PID" 2>/dev/null
    for _ in $(seq 1 100); do kill -0 "$SERVER_PID" 2>/dev/null || break; sleep 0.1; done
    if kill -0 "$SERVER_PID" 2>/dev/null; then
        for p in $(pgrep -P "$SERVER_PID"); do pkill -KILL -P "$p" 2>/dev/null; kill -KILL "$p" 2>/dev/null; done
    fi
    for _ in $(seq 1 300); do kill -0 "$SERVER_PID" 2>/dev/null || break; sleep 0.1; done
    wait "$SERVER_PID" 2>/dev/null
}

# wrk -t1 -c8 on $PORT for $1 seconds with pipelining $2: prints the request count
load_one() {
    PIPELINE=$2 client "$WRK_BIN" -t1 -c8 -d"$1s" -s "$CORE/conf/pipeline.lua" "$(core_url "$PORT" "$ROUTE")" \
        | awk '/requests in/ { print $1 }'
}

wait_one() {
    local _
    for _ in $(seq 1 600); do curl -s "${CURL_TLS[@]}" -o /dev/null "$(core_url "$PORT" /plaintext)" && break; sleep 0.2; done
    # pam-cache: the one worker caches the route
    for _ in 1 2 3 4 5; do curl -s "${CURL_TLS[@]}" -o /dev/null "$(core_url "$PORT" "$ROUTE")"; done
}
