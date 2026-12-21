# Both workers serve server.php, not the index.php next to it.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
wait_log 'started 2 worker(s)' 5 || { echo "expected 2 workers" >&2; exit 1; }
for i in $(seq 1 20); do
    body=$(curl -s "$BASE/")
    [ "$body" = 'server.php foo' ] || { echo "request $i got '$body'" >&2; exit 1; }
done
