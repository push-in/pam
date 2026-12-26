#!/usr/bin/env bash
# Differential check of the HTTP/1 head parser (headdiff.py): STRESS_BIN
# against HEADDIFF_REF_BIN (the last release, or `pam` on PATH).
#   run-headdiff.sh [ITERATIONS] [SEED]
set -u
. "$(dirname "$0")/lib.sh"
ref_bin=${HEADDIFF_REF_BIN:-$(command -v pam)}
STRESS_HEADER_TIMEOUT_MS=500 start_server || exit 1
port=$SERVER_PORT pid=$SERVER_PID
STRESS_BIN=$ref_bin STRESS_HEADER_TIMEOUT_MS=500 start_server || { SERVER_PID=$pid; stop_server; exit 1; }
ref_port=$SERVER_PORT ref_pid=$SERVER_PID
python3 -I "$STRESS_DIR/headdiff.py" "$port" "$ref_port" --iterations "${1:-3000}" --seed "${2:-1}"
rc=$?
stop_server
SERVER_PID=$pid
alive=yes; server_alive || alive=no
stop_server
reports=$(sanitizer_reports)
echo "server_alive=$alive exit=$SERVER_EXIT reference=$ref_bin (pid $ref_pid) sanitizer_reports=$reports logs=$STRESS_OUT"
[ $rc -eq 0 ] && [ "$alive" = yes ] && [ "$reports" = 0 ]
