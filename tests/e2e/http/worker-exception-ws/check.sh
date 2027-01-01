# --recycle-worker-on-exception with a WebSocket session: an event after the
# exception runs no PHP in the retired worker (ws.py).
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
. "$(dirname "$0")/../worker-exception-recycle/lib.sh"
start_fake
python3 "$(dirname "$0")/ws.py" 127.0.0.1 "$SERVER_PORT"
