# --max-requests 3: every worker is replaced after three requests (make-before-
# break), so 30 requests reach more than the two first PIDs and none of them fails.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
pids=$(for i in $(seq 1 30); do get /pid || echo FAILED; sleep 0.02; done | sort -u)
if printf '%s\n' "$pids" | grep -q FAILED; then echo "a request failed" >&2; exit 1; fi
count=$(printf '%s\n' "$pids" | grep -c .)
[ "$count" -ge 4 ] || { echo "expected recycled workers, saw only $count PIDs" >&2; exit 1; }
if grep -q 'restarting' server.log; then
    grep 'restarting' server.log >&2
    echo "recycled workers must be replaced, not restarted as crashes" >&2
    exit 1
fi
