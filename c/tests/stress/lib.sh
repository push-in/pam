# Shared helpers for the stress scripts (source it). Only PIDs started here
# are ever signalled.
#
#   STRESS_BIN   server binary (default: c/build-asan/bin/pam)
#   STRESS_OUT   directory for logs and samples (default: a fresh mktemp dir)

STRESS_DIR=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
C_DIR=$(cd "$STRESS_DIR/../.." && pwd)
STRESS_BIN=${STRESS_BIN:-$C_DIR/build-asan/bin/pam}
STRESS_OUT=${STRESS_OUT:-$(mktemp -d "${TMPDIR:-/tmp}/pam-stress.XXXXXX")}
mkdir -p "$STRESS_OUT"

export ASAN_OPTIONS=${ASAN_OPTIONS:-detect_leaks=1:abort_on_error=0:halt_on_error=1:exitcode=86:log_path=$STRESS_OUT/asan:detect_stack_use_after_return=0:allocator_may_return_null=1}
export LSAN_OPTIONS=${LSAN_OPTIONS:-suppressions=$STRESS_DIR/lsan.supp:print_suppressions=0}
export UBSAN_OPTIONS=${UBSAN_OPTIONS:-halt_on_error=1:print_stacktrace=1:log_path=$STRESS_OUT/ubsan}
export PAM_QUIET=1
# Keep PHP's shared extensions mapped at shutdown: their process-lifetime
# globals stay reachable and their frames symbolized, so LSan reports only
# real leaks (with it, the suppression file below is not even needed).
export ZEND_DONT_UNLOAD_MODULES=1

SERVER_PID=
SERVER_PORT=

free_port() {
    python3 -I -c 'import socket; s=socket.socket(); s.bind(("127.0.0.1",0)); print(s.getsockname()[1]); s.close()'
}

# start_server [script] — env STRESS_* tune the limits (see server.php);
# STRESS_WORKERS=N runs `pam start --workers N`, STRESS_TLS_DIR serves HTTPS
start_server() {
    local script=${1:-$STRESS_DIR/server.php}
    SERVER_PORT=$(free_port)
    local command=("$STRESS_BIN" "$script")
    [ -z "${STRESS_WORKERS:-}" ] || command=("$STRESS_BIN" start "$script" --workers "$STRESS_WORKERS")
    local scheme=http
    [ -z "${STRESS_TLS_DIR:-}" ] || scheme=https
    # STRESS_WRAPPER: e.g. "valgrind --tool=memcheck ..." (execs in the same PID)
    PAM_PORT=$SERVER_PORT nice -n 10 ${STRESS_WRAPPER:-} "${command[@]}" >"$STRESS_OUT/server.$SERVER_PORT.log" 2>&1 &
    SERVER_PID=$!
    local i
    for i in $(seq 1 $(( ${STRESS_START_S:-20} * 10 ))); do
        if curl -sk -o /dev/null --max-time 1 "$scheme://127.0.0.1:$SERVER_PORT/text"; then
            return 0
        fi
        if ! kill -0 "$SERVER_PID" 2>/dev/null; then
            echo "server exited during startup" >&2
            cat "$STRESS_OUT/server.$SERVER_PORT.log" >&2
            return 1
        fi
        sleep 0.1
    done
    echo "server did not answer" >&2
    return 1
}

server_alive() { kill -0 "$SERVER_PID" 2>/dev/null; }

# stop_server: TERM, wait up to STRESS_STOP_S (40 s) for the drain, then KILL.
stop_server() {
    [ -n "$SERVER_PID" ] || return 0
    kill -TERM "$SERVER_PID" 2>/dev/null
    local i
    for i in $(seq 1 $(( ${STRESS_STOP_S:-40} * 10 ))); do
        kill -0 "$SERVER_PID" 2>/dev/null || break
        sleep 0.1
    done
    if kill -0 "$SERVER_PID" 2>/dev/null; then
        echo "server $SERVER_PID ignored TERM for ${STRESS_STOP_S:-40} s: KILL" >&2
        kill -KILL "$SERVER_PID" 2>/dev/null
    fi
    wait "$SERVER_PID" 2>/dev/null
    SERVER_EXIT=$?
    SERVER_PID=
}

rss_kb() { awk '/^VmRSS:/ {print $2}' "/proc/$1/status" 2>/dev/null || echo 0; }
fd_count() { ls "/proc/$1/fd" 2>/dev/null | wc -l; }

# sanitizer_reports: number of ASan/UBSan/LSan reports written so far
sanitizer_reports() {
    cat "$STRESS_OUT"/asan.* "$STRESS_OUT"/ubsan.* 2>/dev/null | grep -cE '^(==[0-9]+==ERROR|SUMMARY: |.*runtime error:)' || true
}

stress_cleanup() {
    stop_server
}
trap stress_cleanup EXIT
