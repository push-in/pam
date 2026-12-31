# --recycle-worker-on-exception: an exception that reaches the runtime
# unhandled, halfway through a reply of a client the application keeps in a
# static property, replaces the worker, so the next request reads its own
# reply. An exception the application handles keeps the worker.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
. "$(dirname "$0")/lib.sh"
start_fake

first=$(get /b) || { echo "/b failed" >&2; exit 1; }
pid=${first%% *}
expect_reply "$first" "b-part1 b-part2"

[ "$(status /handled)" = 500 ] || { echo "/handled did not answer 500" >&2; exit 1; }
same=$(get /b) || { echo "/b after /handled failed" >&2; exit 1; }
[ "${same%% *}" = "$pid" ] || { echo "a handled exception replaced the worker ($pid -> ${same%% *})" >&2; exit 1; }

[ "$(status /e)" = 500 ] || { echo "/e did not answer 500" >&2; exit 1; }
next=$(get_new_worker /b "$pid") || exit 1
expect_reply "$next" "b-part1 b-part2"
wait_log 'Worker is replaced after an unhandled RuntimeException' || exit 1

# The same from a register_shutdown_function() callback, after the response left.
pid=${next%% *}
sent=$(get /shutdown) || { echo "/shutdown failed" >&2; exit 1; }
[ "${sent%% *}" = "$pid" ] || { echo "/shutdown ran on another worker" >&2; exit 1; }
next=$(get_new_worker /b "$pid") || exit 1
expect_reply "$next" "b-part1 b-part2"
if grep -q 'generation [0-9]* exited with \(signal\|exit status: [1-9]\)' server.log; then
    grep 'exited with' server.log >&2
    echo "a retired worker must exit cleanly" >&2
    exit 1
fi
