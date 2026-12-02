#!/usr/bin/env bash
# Network fuzzing of the ASan server: deterministic table, then random cases.
#   run-netfuzz.sh [ITERATIONS] [SEED]
set -u
. "$(dirname "$0")/lib.sh"
iterations=${1:-50000}
seed=${2:-1}
export STRESS_HEADER_TIMEOUT_MS=1000 STRESS_REQUEST_TIMEOUT_MS=2000
start_server || exit 1
rss0=$(rss_kb "$SERVER_PID"); fd0=$(fd_count "$SERVER_PID")
python3 -I "$STRESS_DIR/netfuzz.py" "$SERVER_PORT" --cases
rc1=$?
nice -n 10 python3 -I "$STRESS_DIR/netfuzz.py" "$SERVER_PORT" --iterations "$iterations" --seed "$seed" --server-timeout 2
rc2=$?
sleep 3 # let the server time out what the fuzzer left
rss1=$(rss_kb "$SERVER_PID"); fd1=$(fd_count "$SERVER_PID")
alive=yes; server_alive || alive=no
stop_server
reports=$(sanitizer_reports)
echo "server: alive=$alive exit=$SERVER_EXIT rss_kb=$rss0->$rss1 fds=$fd0->$fd1 sanitizer_reports=$reports"
ok=0; [ $rc1 -eq 0 ] && [ $rc2 -eq 0 ] && [ "$alive" = yes ] && [ "$reports" = 0 ] && [ "$SERVER_EXIT" = 0 ] && [ "$fd1" -le "$fd0" ] || ok=1
echo "$([ $ok = 0 ] && echo PASS || echo FAIL) netfuzz-run iterations=$iterations seed=$seed logs=$STRESS_OUT"
exit $ok
