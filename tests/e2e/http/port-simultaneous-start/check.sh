# Two pams started at the same instant on a free port (#612). Both used to
# pass the free-port probe of #599 before either listened, then both opened
# SO_REUSEPORT listeners and split the port without an error. The port lock
# taken before the probe lets one serve; the other stops with PAM-E008
# (exit 70). Each start races in each of the three ways to serve; a race
# lost to timing shows as a pair that both answer, which fails the case.
set -u
TRIALS=${PAM_E2E_RACE_TRIALS:-8}
# Outside the ephemeral range, as the runner's free_port: a client socket
# the kernel bound to the port would make both pams fail.
PORT=$(python3 -I -c '
import random, socket
for _ in range(100):
    port = random.randint(20000, 31999)
    s = socket.socket()
    try:
        s.bind(("127.0.0.1", port))
    except OSError:
        continue
    finally:
        s.close()
    print(port)
    break
')
[ -n "$PORT" ] || { echo "no free port" >&2; exit 1; }
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

launch() { # launch MODE NAME: one pam in the background, its pid in $!
    case $1 in
        single) PAM_E2E_INSTANCE=$2 PAM_PORT=$PORT "$PAM_E2E_BIN" server.php > "$work/$2.log" 2>&1 < /dev/null & ;;
        workers) PAM_E2E_INSTANCE=$2 PAM_PORT=$PORT PAM_WORKERS=2 "$PAM_E2E_BIN" server.php > "$work/$2.log" 2>&1 < /dev/null & ;;
        start) PAM_E2E_INSTANCE=$2 PAM_PORT=$PORT "$PAM_E2E_BIN" start server.php --workers 2 > "$work/$2.log" 2>&1 < /dev/null & ;;
    esac
}

port_free() {
    ! curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$PORT/" 2>/dev/null
}

trial() { # trial MODE N: 0 when exactly one pam serves and the other stopped with PAM-E008
    local mode=$1 n=$2 a b i loser= winner= code body
    launch "$mode" a; a=$!
    launch "$mode" b; b=$!
    # the loser stops on its own; the winner keeps serving
    for i in $(seq 1 200); do
        if ! kill -0 "$a" 2>/dev/null; then loser=$a winner=b; break; fi
        if ! kill -0 "$b" 2>/dev/null; then loser=$b winner=a; break; fi
        sleep 0.1
    done
    local failed=0
    if [ -z "$loser" ]; then
        echo "$mode #$n: both pams still run after 20 s" >&2
        failed=1
    else
        wait "$loser"; code=$?
        local name=a; [ "$winner" = a ] && name=b
        if [ "$code" != 70 ]; then
            echo "$mode #$n: the pam that stopped exited $code, expected 70" >&2
            failed=1
        fi
        if ! grep -Eq "\[PAM-E008\] cannot listen on 127\.0\.0\.1:$PORT: Address already in use \(os error (98|48)\)" "$work/$name.log"; then
            echo "$mode #$n: the pam that stopped did not report PAM-E008" >&2
            failed=1
        fi
        for i in $(seq 1 100); do
            curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$PORT/" 2>/dev/null && break
            sleep 0.1
        done
        for i in $(seq 1 20); do
            body=$(curl -s --max-time 5 -H 'Connection: close' "http://127.0.0.1:$PORT/") || { echo "$mode #$n: request $i failed" >&2; failed=1; break; }
            [ "$body" = "$winner" ] || { echo "$mode #$n: request $i answered by '$body', not the $winner pam" >&2; failed=1; break; }
        done
    fi
    [ "$failed" = 0 ] || { sed "s/^/  [$mode #$n a] /" "$work/a.log"; sed "s/^/  [$mode #$n b] /" "$work/b.log"; } >&2
    kill -TERM "$a" "$b" 2>/dev/null
    wait "$a" "$b" 2>/dev/null
    for i in $(seq 1 100); do port_free && break; sleep 0.1; done
    return "$failed"
}

# A single pam lets the port go when it starts draining, not when it exits:
# with a half-sent request held open it drains for up to the request
# timeout, and a pam started meanwhile serves (the lock goes with the
# listener).
handover() {
    local a b holder i body failed=0
    launch single a; a=$!
    for i in $(seq 1 100); do
        curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$PORT/" 2>/dev/null && break
        sleep 0.1
    done
    python3 -I -c '
import socket, sys, time
s = socket.create_connection(("127.0.0.1", int(sys.argv[1])))
s.sendall(b"GET / HTTP/1.1\r\nHost: e2e\r\n")
time.sleep(8)
' "$PORT" & holder=$!
    sleep 0.3
    kill -TERM "$a"
    sleep 0.3
    launch single b; b=$!
    for i in $(seq 1 50); do
        body=$(curl -s --max-time 1 -H 'Connection: close' "http://127.0.0.1:$PORT/" 2>/dev/null) && [ "$body" = b ] && break
        sleep 0.1
    done
    if [ "$body" != b ]; then
        echo "handover: a pam started while another drains did not serve (got '$body')" >&2
        failed=1
    fi
    if ! kill -0 "$a" 2>/dev/null; then
        echo "handover: the draining pam exited before the new one served; nothing was checked" >&2
        failed=1
    fi
    [ "$failed" = 0 ] || { sed "s/^/  [handover a] /" "$work/a.log"; sed "s/^/  [handover b] /" "$work/b.log"; } >&2
    kill "$holder" 2>/dev/null
    kill -TERM "$a" "$b" 2>/dev/null
    wait "$holder" "$a" "$b" 2>/dev/null
    for i in $(seq 1 100); do port_free && break; sleep 0.1; done
    return "$failed"
}

status=0
for mode in single workers start; do
    for n in $(seq 1 "$TRIALS"); do
        trial "$mode" "$n" || status=1
    done
done
handover || status=1
exit "$status"
