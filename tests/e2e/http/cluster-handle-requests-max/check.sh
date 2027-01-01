# 20 requests in a row: all answered. After its 5th request the worker starts
# its PHP request again in the same process (the entrypoint runs again, so the
# static counter starts over): one PID throughout, the counter never above 5,
# and no worker replaced or restarted as a crash.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
out=$(for i in $(seq 1 20); do get / || echo FAILED; sleep 0.02; done)
if printf '%s\n' "$out" | grep -q FAILED; then printf '%s\n' "$out" >&2; echo "a request failed" >&2; exit 1; fi
# (the readiness probe and the request block came first: the counter may
# start anywhere, then goes 1..5 over and over)
counts=$(printf '%s\n' "$out" | awk '{ print $1 }' | paste -sd ' ')
printf '%s\n' "$out" | awk 'NR > 1 && $1 != prev % 5 + 1 { bad = 1 } { prev = $1 } END { exit bad }' \
    || { echo "expected the counter to start over after every 5th request, saw: $counts" >&2; exit 1; }
printf '%s\n' "$out" | awk '$1 > 5 { bad = 1 } END { exit bad }' || { echo "the counter went above 5: $counts" >&2; exit 1; }
pids=$(printf '%s\n' "$out" | awk '{ print $2 }' | sort -u | grep -c .)
[ "$pids" -eq 1 ] || { echo "expected one worker process, saw $pids PIDs" >&2; exit 1; }
if grep -qE 'restarting|worker_restart_failed' server.log; then grep -E 'restarting|worker_restart_failed' server.log >&2; exit 1; fi
