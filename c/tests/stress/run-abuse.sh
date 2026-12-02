#!/usr/bin/env bash
# Resource abuse scenarios, one server per scenario (abuse.py).
#   run-abuse.sh [SCENARIO...]     default: all
# STRESS_BIN picks the build (ASan by default; build-probe for RSS numbers).
set -u
. "$(dirname "$0")/lib.sh"
ulimit -n 32768 # this shell and its children only (10k connections each side)
export PAMC_PROBE_FILE=$STRESS_OUT/probe
scenarios=("$@")
[ ${#scenarios[@]} -gt 0 ] || scenarios=(slowloris header-bomb idle-keepalive body-limit slow-reader disconnects fd-exhaustion)
failed=0
asan_options=${ASAN_OPTIONS:-}
for scenario in "${scenarios[@]}"; do
    unset STRESS_HEADER_TIMEOUT_MS STRESS_REQUEST_TIMEOUT_MS STRESS_MAX_HEADER STRESS_MAX_BODY
    export ASAN_OPTIONS=$asan_options
    extra=()
    case $scenario in
        slowloris) export STRESS_HEADER_TIMEOUT_MS=5000; extra=(--connections 1000 --interval-s 2 --timeout-s 5) ;;
        header-bomb) export STRESS_MAX_HEADER=16384; extra=(--connections 200 --max-header 16384) ;;
        idle-keepalive) extra=(--connections "${IDLE_CONNECTIONS:-10000}") ;;
        body-limit) export STRESS_MAX_BODY=1048576; extra=(--connections 50 --max-body 1048576) ;;
        slow-reader)
            export STRESS_REQUEST_TIMEOUT_MS=120000; extra=(--stream-mb 100 --rate-mb 10)
            # ASan keeps freed chunks in a 256 MB quarantine, which the RSS
            # growth check would count as the stream's buffer: keep it small
            export ASAN_OPTIONS=$asan_options:quarantine_size_mb=4:thread_local_quarantine_size_kb=64
            ;;
        disconnects) extra=(--connections 200) ;;
        fd-exhaustion) extra=(--connections 600) ;;
    esac
    # fd-exhaustion: the server alone gets a 256 fd limit (the soft limit is
    # raised back for the client right after the start)
    [ "$scenario" = fd-exhaustion ] && ulimit -Sn 256
    start_server || { ulimit -Sn 32768; failed=$((failed + 1)); continue; }
    ulimit -Sn 32768
    nice -n 10 python3 -I "$STRESS_DIR/abuse.py" "$scenario" --port "$SERVER_PORT" --pid "$SERVER_PID" "${extra[@]}" || failed=$((failed + 1))
    alive=yes; server_alive || alive=no
    stop_server
    [ "$alive" = yes ] && [ "$SERVER_EXIT" = 0 ] || { echo "  server alive=$alive exit=$SERVER_EXIT"; failed=$((failed + 1)); }
done
reports=$(sanitizer_reports)
[ "$reports" = 0 ] || failed=$((failed + 1))
echo "$([ $failed = 0 ] && echo PASS || echo FAIL) abuse-run failed=$failed sanitizer_reports=$reports bin=$STRESS_BIN logs=$STRESS_OUT"
[ $failed = 0 ]
