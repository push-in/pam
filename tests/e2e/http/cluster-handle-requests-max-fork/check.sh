# PAM_RESTART_IN_PLACE=0: maxRequests replaces the worker process after its
# 5th request (make-before-break, it serves on only until its replacement is
# ready), as before the restart in place; never restarted as a crash.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
out=$(for i in $(seq 1 20); do get / || echo FAILED; sleep 0.02; done)
if printf '%s\n' "$out" | grep -q FAILED; then printf '%s\n' "$out" >&2; echo "a request failed" >&2; exit 1; fi
max=$(printf '%s\n' "$out" | awk '{ if ($1 > m) m = $1 } END { print m }')
[ "$max" -lt 20 ] || { echo "the worker was never recycled" >&2; exit 1; }
pids=$(printf '%s\n' "$out" | awk '{ print $2 }' | sort -u | grep -c .)
[ "$pids" -ge 2 ] || { echo "expected recycled workers, saw $pids PIDs" >&2; exit 1; }
if grep -q 'restarting' server.log; then grep 'restarting' server.log >&2; exit 1; fi
