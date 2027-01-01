# A thousand in-place restarts of the worker's PHP request (maxRequests: 1)
# leave the worker's memory where it was after the first hundred: what each
# generation allocated (1 MiB in the entrypoint, 64 KiB kept in a static) went
# with it. The anonymous memory may move by 2 MiB at most.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
# the memory comes from /proc: macOS has none, the Linux run covers it
[ -r /proc/self/smaps_rollup ] || exit 0
anon_kib() { awk '$1 == "Pss_Anon:" { print $2 }' "/proc/$1/smaps_rollup"; }
run() {
    local i reply
    for i in $(seq 1 "$1"); do
        reply=$(get /) || { echo "request $i failed" >&2; exit 1; }
        [ "${reply#* }" = 1048576 ] || { echo "unexpected answer: $reply" >&2; exit 1; }
        pid=${reply%% *}
    done
}
pid=""
run 100
first=$pid before=$(anon_kib "$first")
run 1000
[ "$pid" = "$first" ] || { echo "the worker changed: $first then $pid" >&2; exit 1; }
after=$(anon_kib "$pid")
growth=$((after - before))
[ "$growth" -le 2048 ] || { echo "anonymous memory grew by $growth KiB over 1000 restarts ($before -> $after KiB)" >&2; exit 1; }
if grep -qE 'restarting|worker_restart_failed' server.log; then grep -E 'restarting|worker_restart_failed' server.log >&2; exit 1; fi
