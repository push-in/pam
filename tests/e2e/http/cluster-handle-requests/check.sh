# One worker serves every request from the state its entrypoint left: the
# static counter grows in one PID (worker mode), and --listen moves the
# address with no port in the code.
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
first=$(get /count) || { echo "/count failed" >&2; exit 1; }
pid=${first#* }
count=${first%% *}
for i in 1 2; do
    next=$(get /count) || { echo "/count failed" >&2; exit 1; }
    [ "$next" = "$((count + i)) $pid" ] || { echo "expected '$((count + i)) $pid', got '$next'" >&2; exit 1; }
done

# One request at a time: /inflight, sent while /slow waits on PAM, starts
# after /slow has returned (a second request in the middle of the first one
# would see inflight=2 slow_done=0).
rm -f slow.started
slow=$(mktemp)
curl -s --max-time 10 "$BASE/slow" > "$slow" &
slow_pid=$!
for i in $(seq 1 100); do
    [ -e slow.started ] && break
    sleep 0.05
done
[ -e slow.started ] || { echo "/slow never started" >&2; exit 1; }
inflight=$(get /inflight) || { echo "/inflight failed" >&2; exit 1; }
wait "$slow_pid"
[ "$(cat "$slow")" = 'slow done' ] || { echo "/slow: got '$(cat "$slow")'" >&2; exit 1; }
rm -f "$slow" slow.started
case $inflight in
    'inflight=1 slow_done='[1-9]*) ;;
    *) echo "a request started in the middle of /slow: '$inflight'" >&2; exit 1 ;;
esac

# --listen beats PAM_HOST and PAM_PORT from the environment.
listen_port=$(python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')
(exec env PAM_HOST=192.0.2.1 PAM_PORT=1 "$PAM_E2E_BIN" start server.php --workers 1 \
    --listen "127.0.0.1:$listen_port" > listen.log 2>&1 < /dev/null) &
listen_pid=$!
body=
for i in $(seq 1 100); do
    body=$(curl -s --max-time 2 "http://127.0.0.1:$listen_port/?name=listen") && [ -n "$body" ] && break
    sleep 0.1
done
kill -TERM "$listen_pid" 2>/dev/null
wait_gone "$listen_pid" 10 || kill -KILL "$listen_pid" 2>/dev/null
[ "$body" = 'hello listen' ] || { echo "--listen: got '$body'" >&2; cat listen.log >&2; exit 1; }

# The worker outlived the exit(0) of its entrypoint and was never restarted.
if grep -q 'restarting' server.log; then grep 'restarting' server.log >&2; exit 1; fi
