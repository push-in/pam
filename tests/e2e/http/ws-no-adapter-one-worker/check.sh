# No warning with a single worker.
set -u
sleep 0.5
grep -q '● READY' server.log || { echo "the server never logged READY" >&2; exit 1; }
if grep -q 'reach only the sockets' server.log; then echo "warned with one worker" >&2; cat server.log >&2; exit 1; fi
