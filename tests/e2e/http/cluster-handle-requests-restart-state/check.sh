# Generations of the worker's PHP request (maxRequests: 3), in one PID. Within
# one, what PAM undoes after every request (the environment, the working
# directory, the error handler) is undone after /set, and what stays in the
# worker by design (an INI directive, a stream wrapper, a global, a static)
# stays. After each restart all of it is fresh, from the boot values taken
# again by the new request, and the entrypoint ran again.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
clean="precision=14 env=false cwd=boot handler=none wrapper=none global=none"
after_set="precision=5 env=false cwd=boot handler=none wrapper=set global=set"
seen=()
fail() { printf '%s\n' "${seen[@]}" >&2; echo "$*" >&2; exit 1; }
ask() { reply=$(get "$1") || fail "$1 failed"; seen+=("$1 -> $reply"); }
# the readiness probe and the request block were served first: go to the
# first request of a generation
for _ in 1 2 3 4; do
    ask /get
    set -- $reply
    [ "$2" = 1 ] && break
done
[ "$2" = 1 ] || fail "no generation started over within 4 requests"
generation=$1 pid=$3
[ "$reply" = "$generation 1 $pid $clean" ] || fail "first request of a generation"
for round in 1 2; do
    ask /set
    [ "$reply" = set ] || fail "/set"
    # the same generation: the per-request states are undone, the worker's stay
    ask /get
    [ "$reply" = "$generation 3 $pid $after_set" ] || fail "after /set (round $round)"
    # the next generation: the entrypoint ran again, everything is fresh
    ask /get
    set -- $reply
    [ "$1" != "$generation" ] || fail "the entrypoint did not run again (round $round)"
    generation=$1
    [ "$reply" = "$generation 1 $pid $clean" ] || fail "after the restart (round $round)"
done
if grep -qE 'restarting|worker_restart_failed' server.log; then grep -E 'restarting|worker_restart_failed' server.log >&2; exit 1; fi
