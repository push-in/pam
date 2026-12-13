# A second pam on the port of the one the runner started (sourced by the
# port-second-instance* check scripts; SERVER_PORT and PAM_E2E_BIN set).
#
# Since the C runtime every listener had SO_REUSEPORT, and the kernel let a
# second pam of the same user join the port and take part of its connections
# (#599). As in PAM 2.2.28, the second pam must stop with PAM-E008 (exit 70)
# in each of the three ways to serve, without announcing itself, and the
# first must keep every connection.
set -u

expect_busy() {
    local mode=$1 code out
    out=$(mktemp)
    case $mode in
        single) PAM_E2E_INSTANCE=second PAM_PORT=$SERVER_PORT timeout -k 5 30 "$PAM_E2E_BIN" server.php > "$out" 2>&1 < /dev/null ;;
        workers) PAM_E2E_INSTANCE=second PAM_PORT=$SERVER_PORT PAM_WORKERS=2 timeout -k 5 30 "$PAM_E2E_BIN" server.php > "$out" 2>&1 < /dev/null ;;
        start) PAM_E2E_INSTANCE=second PAM_PORT=$SERVER_PORT timeout -k 5 30 "$PAM_E2E_BIN" start server.php --workers 2 > "$out" 2>&1 < /dev/null ;;
    esac
    code=$?
    local failed=0
    if [ "$code" != 70 ]; then
        echo "second pam ($mode): exit $code, expected 70" >&2
        failed=1
    fi
    if ! grep -Eq "\[PAM-E008\] cannot listen on 127\.0\.0\.1:$SERVER_PORT: Address already in use \(os error (98|48)\)" "$out"; then
        echo "second pam ($mode): no PAM-E008 for the busy port" >&2
        failed=1
    fi
    if grep -Eq 'pam: serving|READY' "$out"; then
        echo "second pam ($mode): announced itself as serving" >&2
        failed=1
    fi
    [ "$failed" = 0 ] || sed "s/^/  [$mode] /" "$out" >&2
    rm -f "$out"
    return "$failed"
}

# Every answer comes from the first pam, on fresh connections.
expect_first_only() {
    local i body
    for i in $(seq 1 20); do
        body=$(curl -s --max-time 5 "http://127.0.0.1:$SERVER_PORT/") || { echo "request $i failed" >&2; return 1; }
        [ "$body" = first ] || { echo "request $i answered by the $body pam" >&2; return 1; }
    done
}

status=0
for mode in single workers start; do
    expect_busy "$mode" || status=1
    expect_first_only || status=1
done
exit "$status"
