# The second run of the entrypoint does not serve (server.php). No request may
# reach PHP on that worker: each gets 200 from a run that serves, or 503 with
# Retry-After while the new worker boots; never the runtime's 404 of a PHP
# with no handler. Then the new process serves, and the log says why.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
codes=""
for i in $(seq 1 60); do
    out=$(curl -s --max-time 5 -D headers -w '\n%{http_code}' "$BASE/") || { echo "request $i failed" >&2; exit 1; }
    code=${out##*$'\n'}
    case $code in
        200) body=${out%$'\n'*}; [ "${body%% *}" != 2 ] || { echo "run 2 answered: $body" >&2; exit 1; } ;;
        503) grep -qi '^retry-after:' headers || { echo "503 without Retry-After" >&2; cat headers >&2; exit 1; } ;;
        *) echo "request $i: status $code: ${out%$'\n'*}" >&2; exit 1 ;;
    esac
    codes="$codes $code"
    sleep 0.02
done
case $codes in *503*) ;; *) echo "no request reached the worker between the runs:$codes" >&2; exit 1 ;; esac
last=$(get /) || { echo "the new worker does not serve" >&2; exit 1; }
[ "${last%% *}" -ge 3 ] || { echo "unexpected run: $last" >&2; exit 1; }
grep -q '"event":"worker_restart_failed"' server.log || { echo "server.log lacks worker_restart_failed" >&2; exit 1; }
