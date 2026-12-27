# The bootstrap's user wrappers after requests that unregister or replace
# them. The worker holds a reference to each and puts it back; on a PHP
# where it found no "stream factory" resource type (a build with
# PAMC_TEST_UNKNOWN_STREAM_FACTORY=1) it cannot, and the first request that
# changes the table drops them instead. Either way the worker never reads a
# freed wrapper: same pid, every answer a 200.
set -u
base="http://127.0.0.1:$SERVER_PORT"
get() { curl -s --max-time 5 -w '\n%{http_code}' "$base$1"; }
if grep -Fq 'no "stream factory" resource type' server.log; then
    expected='"registered":false,"value":null'
else
    expected='"registered":true,"value":42'
fi
first=$(get /boot)
pid=$(printf '%s' "$first" | sed -n 's/.*"pid":\([0-9]*\).*/\1/p' | head -n 1)
[ -n "$pid" ] || { echo "no pid in: $first" >&2; exit 1; }
expect() { # PATH TEXT: the worker answers PATH with TEXT, a 200
    local out
    out=$(get "$1")
    case "$out" in
        *"\"pid\":$pid,"*"$2"*200) ;;
        *) echo "$1: expected pid $pid and $2, got: $out" >&2; exit 1 ;;
    esac
}

# A request that puts its own wrapper in the place of the bootstrap's one
# does so for itself only: the later requests get the bootstrap's back, or
# no scheme at all, never the request's.
expect /replace-swap '"replaced":true,"value":"hijacked"'
expect /swap "$expected"
expect /swap "$expected"
expect /boot "$expected"

if [ "$expected" = '"registered":true,"value":42' ]; then
    # Removed again and again: each request drops only its own reference.
    for round in 1 2 3; do
        expect /remove-boot '"removed":true'
        expect /boot "$expected"
        expect /boot "$expected"
    done
fi
if grep -Eq 'Segmentation|SIGSEGV|signal: 11|restarting' server.log; then
    echo "the worker crashed:" >&2; tail -n 5 server.log >&2; exit 1
fi
