# A handler that kills its worker: the master restarts it (with backoff) and
# the cluster keeps answering.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
curl -s --max-time 5 -o /dev/null "$BASE/crash"
wait_log 'exited with signal: 9 (SIGKILL); restarting' 10 || exit 1
sleep 0.5
pids=$(distinct_pids 40)
if printf '%s\n' "$pids" | grep -q FAILED; then echo "a request failed after the restart" >&2; exit 1; fi
count=$(printf '%s\n' "$pids" | grep -c .)
[ "$count" -eq 2 ] || { echo "expected 2 live workers after the restart, got $count" >&2; exit 1; }
[ "$(grep -c '● READY' server.log)" -ge 3 ] || { echo "the crashed worker was not restarted" >&2; exit 1; }
