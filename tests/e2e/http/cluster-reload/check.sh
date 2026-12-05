# SIGHUP: zero-downtime reload. A curl loop on fresh connections runs across
# two reloads and must not see a single failed request.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
before=$(distinct_pids 20)
results=$(mktemp)
(
    end=$((SECONDS + 4))
    while [ $SECONDS -lt $end ]; do
        get /pid > /dev/null && echo ok || echo FAIL
    done > "$results"
) &
loop=$!
sleep 0.5
kill -HUP "$SERVER_PID"
wait_log 'Pam master activated worker generation 2' 10 || exit 1
sleep 0.5
kill -HUP "$SERVER_PID"
wait_log 'Pam master activated worker generation 3' 10 || exit 1
wait "$loop"
total=$(grep -c . "$results")
failed=$(grep -c FAIL "$results")
rm -f "$results"
[ "$total" -ge 50 ] || { echo "only $total requests ran" >&2; exit 1; }
[ "$failed" -eq 0 ] || { echo "$failed/$total requests failed during the reloads" >&2; exit 1; }
after=$(distinct_pids 20)
for pid in $after; do
    if printf '%s\n' "$before" | grep -qx "$pid"; then echo "worker $pid survived the reload" >&2; exit 1; fi
done
alive "$SERVER_PID" || { echo "the master exited" >&2; exit 1; }
