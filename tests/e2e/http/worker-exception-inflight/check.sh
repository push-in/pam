# --recycle-worker-on-exception with requests already running: a request
# suspended in the worker when another one's exception reaches the runtime is
# cancelled and gets 503 with Retry-After. Resumed, it would read the rest of
# the reply the exception left half read: another client's data.
#
# A client that disconnects mid-exchange cancels its request, which is not an
# unhandled exception and does not recycle the worker: a protocol client that
# closes its connection on any Throwable keeps the next request clean.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
. "$(dirname "$0")/../worker-exception-recycle/lib.sh"
start_fake

first=$(get /b) || { echo "/b failed" >&2; exit 1; }
pid=${first%% *}

curl -s --max-time 5 -D slow.headers -o slow.body -w '%{http_code}' "$BASE/slow" > slow.code &
slow=$!
sleep 0.15
[ "$(status /e)" = 500 ] || { echo "/e did not answer 500" >&2; exit 1; }
wait "$slow"
code=$(cat slow.code)
if [ "$code" != 503 ]; then
    echo "the request running during the exception answered $code: $(cat slow.body)" >&2
    exit 1
fi
grep -qi '^retry-after: 1' slow.headers || { echo "503 without Retry-After: $(cat slow.headers)" >&2; exit 1; }
if grep -q 'part' slow.body; then
    echo "the cancelled request leaked a reply: $(cat slow.body)" >&2
    exit 1
fi
next=$(get_new_worker /b "$pid") || exit 1
expect_reply "$next" "b-part1 b-part2"

# The client leaves while the request waits between the two lines.
pid=${next%% *}
curl -s --max-time 0.3 -o /dev/null "$BASE/cpause" || true
sleep 1.2
after=$(get /cb) || { echo "/cb after the disconnect failed" >&2; exit 1; }
[ "${after%% *}" = "$pid" ] || { echo "a client disconnect replaced the worker ($pid -> ${after%% *})" >&2; exit 1; }
expect_reply "$after" "cb-part1 cb-part2"
