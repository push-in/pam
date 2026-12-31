# Helpers for the worker-exception-* check scripts (sourced after
# ../cluster-workers/lib.sh).

# Starts fake.php, the two-line protocol server, and waits for its port.
start_fake() {
    "$PAM_E2E_BIN" fake.php > fake.log 2>&1 &
    FAKE_PID=$!
    trap 'kill "$FAKE_PID" 2>/dev/null' EXIT
    local i
    for i in $(seq 1 200); do
        [ -s fake.port ] && return 0
        sleep 0.05
    done
    echo "the fake protocol server did not start: $(cat fake.log)" >&2
    exit 1
}

# Status code of a fresh-connection GET.
status() {
    curl -s --max-time 5 -o /dev/null -w '%{http_code}' "$BASE$1"
}

# expect_reply "PID REPLY" "REPLY"
expect_reply() {
    [ "${1#* }" = "$2" ] || { echo "expected '$2', got '${1#* }'" >&2; exit 1; }
}

# GET $1 until a new worker answers it; the worker $2 must not serve it (its
# 503 while it drains, or a refused connection, is retried). Prints the body.
get_new_worker() {
    local i out code
    for i in $(seq 1 100); do
        out=$(curl -s --max-time 5 -w '\n%{http_code}' "$BASE$1") || out=$'\n000'
        code=${out##*$'\n'}
        out=${out%$'\n'*}
        if [ "$code" = 200 ]; then
            if [ "${out%% *}" = "$2" ]; then
                echo "worker $2 served $1 after the exception: '$out'" >&2
                return 1
            fi
            printf '%s\n' "$out"
            return 0
        fi
        [ "$code" = 503 ] || [ "$code" = 000 ] || { echo "$1 answered $code: $out" >&2; return 1; }
        sleep 0.1
    done
    echo "worker $2 was not replaced" >&2
    return 1
}
