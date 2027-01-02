# --recycle-worker-on-exception, exception thrown by a WebSocket handler and
# the worker left with no connection and no traffic: it must still exit and
# be replaced (no retired worker parked forever). ws.py.
set -u
python3 "$(dirname "$0")/ws.py" 127.0.0.1 "$SERVER_PORT"
