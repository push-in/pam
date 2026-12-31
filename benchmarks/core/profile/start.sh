# Starts one server of benchmarks/core with a single worker on 127.0.0.1:$PORT, run
# by the command prefix in $WRAP (valgrind, strace), in the background: sets SERVER_PID.
# shellcheck shell=bash
start_one() {
    local server=$1 run=$2
    case $server in
        pam | pam-cache)
            local cache=0
            [ "$server" = pam-cache ] && cache=1
            cd "$CORE/apps/pam" || return 1
            PAM_PORT=$PORT PAM_HOST=127.0.0.1 PAM_PREFORK=0 CORE_STATIC_DIR="$BUILD/static" CORE_CACHE=$cache \
                setsid "${WRAP[@]}" "$PAM_BIN" start server.php --workers 1 >"$run/log" 2>&1 &
            ;;
        nginx)
            sed -e "s#@WORKERS@#1#g" -e "s#@RUN@#$run#g" -e "s#@PORT@#$PORT#g" -e "s#@ROOT@#$BUILD#g" \
                "$CORE/conf/nginx.conf" >"$run/nginx.conf"
            setsid "${WRAP[@]}" "$NGINX_BIN" -c "$run/nginx.conf" -p "$run" >"$run/log" 2>&1 &
            ;;
        *)
            setsid "${WRAP[@]}" "$BUILD/target/release/core-$server" "$PORT" 1 "$BUILD/static" >"$run/log" 2>&1 &
            ;;
    esac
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
    PIPELINE=$2 "$WRK_BIN" -t1 -c8 -d"$1s" -s "$CORE/conf/pipeline.lua" "http://127.0.0.1:$PORT$ROUTE" \
        | awk '/requests in/ { print $1 }'
}

wait_one() {
    local _
    for _ in $(seq 1 600); do curl -s -o /dev/null "http://127.0.0.1:$PORT/plaintext" && break; sleep 0.2; done
    # pam-cache: the one worker caches the route
    for _ in 1 2 3 4 5; do curl -s -o /dev/null "http://127.0.0.1:$PORT$ROUTE"; done
}
