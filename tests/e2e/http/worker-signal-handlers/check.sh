# The worker keeps its own SIGTERM handler after a request ignored SIGTERM:
# the server stops gracefully, not after the master's kill timeout.
start=$(date +%s)
kill -TERM "$SERVER_PID"
for _ in $(seq 1 50); do
    kill -0 "$SERVER_PID" 2>/dev/null || exit 0
    sleep 0.1
done
echo "the server did not stop within 5 s of SIGTERM"
exit 1
