# One warning for the server, not one per worker.
set -u
sleep 0.5
count=$(grep -c 'reach only the sockets of the worker' server.log)
[ "$count" -eq 1 ] || { echo "expected 1 warning, got $count" >&2; cat server.log >&2; exit 1; }
