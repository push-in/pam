# Helpers for the cluster-* check scripts (sourced; SERVER_PID/SERVER_PORT set).
BASE="http://127.0.0.1:$SERVER_PORT"

# True while $1 runs (a zombie counts as gone: the runner reaps it later).
alive() {
    if [ ! -d /proc/self ]; then # macOS: no /proc
        local ps_state
        ps_state=$(ps -o stat= -p "$1" 2>/dev/null) || return 1
        case $ps_state in Z*) return 1 ;; esac
        return 0
    fi
    [ -r "/proc/$1/stat" ] || return 1
    local state
    state=$(sed 's/^.*) //' "/proc/$1/stat" | cut -d' ' -f1)
    [ "$state" != Z ]
}

# Waits up to $2 seconds (default 10) for $1 to exit.
wait_gone() {
    local i
    for i in $(seq 1 $((${2:-10} * 20))); do
        alive "$1" || return 0
        sleep 0.05
    done
    return 1
}

# Waits up to $2 seconds for server.log to contain the fixed string $1.
wait_log() {
    local i
    for i in $(seq 1 $((${2:-10} * 20))); do
        grep -Fq -- "$1" server.log && return 0
        sleep 0.05
    done
    echo "server.log lacks '$1'" >&2
    return 1
}

# Fresh-connection GET; prints the body, fails on a non-200 answer.
get() {
    local out
    out=$(curl -s --max-time 5 -w '\n%{http_code}' "$BASE$1") || return 1
    [ "${out##*$'\n'}" = 200 ] || return 1
    printf '%s\n' "${out%$'\n'*}"
}

distinct_pids() {
    local n=$1 i
    for i in $(seq 1 "$n"); do get /pid || echo FAILED; done | sort -u
}
