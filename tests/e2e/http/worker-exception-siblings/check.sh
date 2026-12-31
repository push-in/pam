# --recycle-worker-on-exception with siblings: the retired worker hands the
# connections it accepts to its siblings while its replacement boots, so a
# client that opens a connection per request gets no 503 from it. Three
# rounds on four workers: a sibling that accepts is always left.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
. "$(dirname "$0")/../worker-exception-recycle/lib.sh"
start_fake
get /b > /dev/null || { echo "/b failed" >&2; exit 1; }

for round in 1 2 3; do
    out=$(curl -s --max-time 5 -w '\n%{http_code}' "$BASE/e")
    [ "${out##*$'\n'}" = 500 ] || { echo "round $round: /e answered ${out##*$'\n'}" >&2; exit 1; }
    for i in 1 2 3; do
        out=$(curl -s --max-time 5 -w '\n%{http_code}' "$BASE/b")
        code=${out##*$'\n'}
        [ "$code" = 200 ] || { echo "round $round: /b answered $code: ${out%$'\n'*}" >&2; exit 1; }
        expect_reply "${out%$'\n'*}" "b-part1 b-part2"
    done
done
wait_log 'Worker is replaced after an unhandled RuntimeException' || exit 1
