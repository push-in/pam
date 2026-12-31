# Without --recycle-worker-on-exception a worker survives an unhandled
# exception, as under FrankenPHP and Swoole: a client the application keeps
# in a static property stays halfway through its reply, and the next request
# reads the rest of it.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
. "$(dirname "$0")/../worker-exception-recycle/lib.sh"
start_fake

first=$(get /b) || { echo "/b failed" >&2; exit 1; }
pid=${first%% *}
[ "$(status /e)" = 500 ] || { echo "/e did not answer 500" >&2; exit 1; }
next=$(get /b) || { echo "/b after /e failed" >&2; exit 1; }
[ "${next%% *}" = "$pid" ] || { echo "the worker was replaced ($pid -> ${next%% *})" >&2; exit 1; }
expect_reply "$next" "e-part2 b-part1"
if grep -q 'Worker is replaced' server.log; then
    echo "the worker logged a replacement without the option" >&2
    exit 1
fi
