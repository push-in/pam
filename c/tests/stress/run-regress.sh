#!/usr/bin/env bash
# Regression checks for the bugs the stress suite found (regress.py).
set -u
. "$(dirname "$0")/lib.sh"
export PAMC_PROBE_FILE=$STRESS_OUT/probe
STRESS_HEADER_TIMEOUT_MS=2000 STRESS_REQUEST_TIMEOUT_MS=3000 start_server || exit 1
STRESS_PID=$SERVER_PID python3 -I "$STRESS_DIR/regress.py" "$SERVER_PORT" "$@"
rc=$?
alive=yes; server_alive || alive=no
stop_server
reports=$(sanitizer_reports)
echo "server_alive=$alive exit=$SERVER_EXIT sanitizer_reports=$reports logs=$STRESS_OUT"
[ $rc -eq 0 ] && [ "$alive" = yes ] && [ "$reports" = 0 ]
