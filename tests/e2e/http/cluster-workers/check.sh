# Two workers answer: fresh connections reach two distinct worker PIDs.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
pids=$(distinct_pids 60)
if printf '%s\n' "$pids" | grep -q FAILED; then echo "a request failed" >&2; exit 1; fi
count=$(printf '%s\n' "$pids" | grep -c .)
[ "$count" -eq 2 ] || { echo "expected 2 worker PIDs, got $count: $pids" >&2; exit 1; }
for pid in $pids; do [ "$pid" != "$SERVER_PID" ] || { echo "the master served a request" >&2; exit 1; }; done
workers=$(for i in $(seq 1 60); do get /worker; done | sort -u | tr '\n' ' ')
[ "$workers" = "1 2 " ] || { echo "expected PAM_WORKER_ID 1 and 2, got '$workers'" >&2; exit 1; }
wait_log 'started 2 worker(s); send SIGHUP for zero-downtime reload' 1
[ "$(grep -c '● READY Pam listening on http://127.0.0.1:'"$SERVER_PORT"' worker=' server.log)" -eq 2 ] \
    || { echo "expected two READY lines" >&2; exit 1; }
