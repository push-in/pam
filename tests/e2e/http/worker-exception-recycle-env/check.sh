# PAM_RECYCLE_WORKER_ON_EXCEPTION=1 does what --recycle-worker-on-exception does.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
. "$(dirname "$0")/../worker-exception-recycle/lib.sh"
start_fake

first=$(get /b) || { echo "/b failed" >&2; exit 1; }
[ "$(status /e)" = 500 ] || { echo "/e did not answer 500" >&2; exit 1; }
next=$(get_new_worker /b "${first%% *}") || exit 1
expect_reply "$next" "b-part1 b-part2"
wait_log 'Worker is replaced after an unhandled RuntimeException'
