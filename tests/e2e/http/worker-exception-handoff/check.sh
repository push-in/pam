# --recycle-worker-on-exception with a busy sibling: the retired worker hands
# the connections it accepts to the sibling, whose loop is held by a request,
# and exits once its replacement is ready. The sibling reads the hand-offs
# after the sender is gone and must still serve them: each client gets its
# response, never a reset without one.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
. "$(dirname "$0")/../worker-exception-recycle/lib.sh"
[ "$(status /)" = 200 ] || { echo "/ failed" >&2; exit 1; }
[ "$(status /e)" = 500 ] || { echo "/e did not answer 500" >&2; exit 1; }
pids=()
for i in 1 2 3 4 5 6 7 8; do
    curl -s --max-time 15 -o "hold.$i" -w '%{http_code} %{errormsg}' "$BASE/hold" > "hold.$i.code" &
    pids+=($!)
done
wait "${pids[@]}"
for i in 1 2 3 4 5 6 7 8; do
    code=$(cat "hold.$i.code")
    case $code in
        200*|503*) ;;
        *) echo "/hold $i got no response: $code" >&2; exit 1 ;;
    esac
done
wait_log 'Worker is replaced after an unhandled RuntimeException' || exit 1
