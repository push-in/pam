# The bootstrap's register_shutdown_function() runs when the worker ends, as
# before (ADR 0050): stop the server and wait for its mark.
dir="${TMPDIR:-/tmp}/pam-e2e-shutdown-$SERVER_PORT"
if [ -f "$dir/boot" ]; then
    echo "the bootstrap's function ran before the worker ended"
    exit 1
fi
kill -TERM "$SERVER_PID"
for _ in $(seq 1 100); do
    [ -f "$dir/boot" ] && break
    sleep 0.1
done
status=0
if [ ! -f "$dir/boot" ]; then
    echo "the bootstrap's function did not run when the worker ended"
    status=1
fi
rm -rf "$dir"
exit $status
