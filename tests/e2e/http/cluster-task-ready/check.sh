# One HTTP worker plus one task worker: /ready turns 200 once both are up
# (desiredWorkers counts task workers), instead of staying 503.
set -u
ready=
for _ in $(seq 1 100); do
    ready=$(curl -s -w '\nstatus=%{http_code}' "http://127.0.0.1:${ADMIN_PORT}/ready" || true)
    case $ready in *status=200*) break ;; esac
    sleep 0.1
done
for part in 'status=200' '"desiredWorkers":2' '"readyWorkers":2' '"pool":"tasks"'; do
    case $ready in *"$part"*) ;; *) echo "/ready lacks $part: $ready" >&2; exit 1 ;; esac
done
