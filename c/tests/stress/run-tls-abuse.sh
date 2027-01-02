#!/usr/bin/env bash
# TLS abuse scenarios (tls_abuse.py), with TLS on the worker thread
# (PAM_TLS_THREADS=0), on helper threads (2) and with helpers that only run
# the handshakes (2, PAM_TLS_OFFLOAD=handshake), one server per scenario.
#   run-tls-abuse.sh [SCENARIO...]     default: all
# STRESS_BIN picks the build (ASan by default).
set -u
. "$(dirname "$0")/lib.sh"
ulimit -n 32768
export STRESS_TLS_DIR=$STRESS_OUT/tls
mkdir -p "$STRESS_TLS_DIR"
openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 2 -subj /CN=localhost \
    -keyout "$STRESS_TLS_DIR/key.pem" -out "$STRESS_TLS_DIR/cert.pem" >/dev/null 2>&1 || { echo "FAIL tls-abuse: openssl req"; exit 1; }
scenarios=("$@")
[ ${#scenarios[@]} -gt 0 ] || scenarios=(plain-http garbage slow-handshake abort-handshake reset-mid-response slow-reader
    upload pipeline request-with-finished resumption close-notify half-close idle-keepalive)
failed=0
for mode in 0 2 2:handshake; do
    threads=${mode%%:*}
    export PAM_TLS_THREADS=$threads PAM_TLS_OFFLOAD=
    [ "$mode" = "$threads" ] || export PAM_TLS_OFFLOAD=${mode#*:}
    for scenario in "${scenarios[@]}"; do
        unset STRESS_HEADER_TIMEOUT_MS STRESS_WORKERS
        extra=()
        case $scenario in
            slow-handshake | garbage) export STRESS_HEADER_TIMEOUT_MS=2000; extra=(--timeout-s 2) ;;
            resumption) export STRESS_WORKERS=2; extra=(--workers 2) ;;
            idle-keepalive) extra=(--connections 2000) ;;
        esac
        start_server || { failed=$((failed + 1)); continue; }
        printf 'threads=%s ' "$mode"
        nice -n 10 python3 -I "$STRESS_DIR/tls_abuse.py" "$scenario" --port "$SERVER_PORT" --pid "$SERVER_PID" "${extra[@]}" ||
            failed=$((failed + 1))
        alive=yes; server_alive || alive=no
        stop_server
        [ "$alive" = yes ] && [ "$SERVER_EXIT" = 0 ] || { echo "  server alive=$alive exit=$SERVER_EXIT"; failed=$((failed + 1)); }
    done
done
reports=$(sanitizer_reports)
[ "$reports" = 0 ] || failed=$((failed + 1))
echo "$([ $failed = 0 ] && echo PASS || echo FAIL) tls-abuse-run failed=$failed sanitizer_reports=$reports bin=$STRESS_BIN logs=$STRESS_OUT"
[ $failed = 0 ]
