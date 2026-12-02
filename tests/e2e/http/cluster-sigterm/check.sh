# SIGTERM drains: an in-flight slow request completes, then the master exits.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
out=$(mktemp)
curl -s --max-time 10 -o "$out" -w '%{http_code}' "$BASE/slow" > "$out.code" &
client=$!
sleep 0.3
kill -TERM "$SERVER_PID"
wait "$client"
code=$(cat "$out.code")
body=$(cat "$out")
rm -f "$out" "$out.code"
[ "$code" = 200 ] && [ "$body" = 'slow done' ] || { echo "in-flight request got $code '$body'" >&2; exit 1; }
wait_gone "$SERVER_PID" 10 || { echo "the master did not exit after draining" >&2; exit 1; }
