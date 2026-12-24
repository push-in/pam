#!/usr/bin/env bash
# fetch() of runtime-builder/ios/build.sh against a local HTTP server and the
# real curl: it waits out a host that is unreachable for a while, moves on to
# the fallback when the first host stays down, and stops on a SHA-256 mismatch
# without trying another URL (push-in/pam-team#370). A 404 before a fallback
# moves on at once, while a refused connection there is still waited out
# (push-in/pam-team#1063). Runs on Linux, without Xcode or the network.
#
# Usage: runtime-builder/ios/test-fetch.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
script=$here/build.sh
work=$(mktemp -d)
server_pid=
cleanup() {
    [ -z "$server_pid" ] || kill "$server_pid" 2>/dev/null || true
    rm -rf -- "$work"
}
trap cleanup EXIT
fail() {
    echo "test-fetch: $*" >&2
    exit 1
}

# Every download of the build goes through fetch(), with a pinned SHA-256.
grep -q '^fetch() {' "$script" || fail "build.sh has no fetch()"
raw=$(grep -nE '^\s*curl ' "$script" || true)
[ -z "$raw" ] || fail "a download outside fetch(): $raw"
fetches=$(grep -cE '^\s*fetch "' "$script")
[ "$fetches" -eq 3 ] || fail "expected the PHP, OpenSSL and libsodium downloads through fetch(), found $fetches"
grep -q -- '--retry-all-errors' "$script" || fail "fetch() does not retry every error (a DNS failure is curl exit 6)"
grep -q -- '--retry-connrefused' "$script" || fail "fetch() does not retry a refused connection before a fallback"
grep -q -- '--retry-max-time 300' "$script" || fail "fetch() has no retry window of minutes"

eval "$(sed -n '/^fetch() {/,/^}/p' "$script")"

served=$work/served
mkdir -p "$served" "$work/out"
printf 'the real tarball\n' > "$served/lib-1.0.tar.gz"
good=$(shasum -a 256 "$served/lib-1.0.tar.gz" | cut -d' ' -f1)
printf 'a tampered tarball\n' > "$served/tampered-1.0.tar.gz"

port=$(python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1]); s.close()')
down=$(python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1]); s.close()')
# Serves $served after a delay (connections are refused until then) and logs
# every requested path, so a test can tell which URLs were tried.
start_server() {
    local delay=$1
    python3 -I - "$served" "$port" "$delay" "$work/requests.log" <<'PY' &
import http.server
import sys
import time

root, port, delay, log = sys.argv[1], int(sys.argv[2]), float(sys.argv[3]), sys.argv[4]
time.sleep(delay)


class Handler(http.server.SimpleHTTPRequestHandler):
    def __init__(self, *args, **kwargs):
        super().__init__(*args, directory=root, **kwargs)

    def do_GET(self):
        with open(log, "a", encoding="utf-8") as stream:
            stream.write(self.path + "\n")
        super().do_GET()

    def log_message(self, *args):
        pass


http.server.ThreadingHTTPServer(("127.0.0.1", port), Handler).serve_forever()
PY
    server_pid=$!
}
stop_server() {
    kill "$server_pid" 2>/dev/null || true
    wait "$server_pid" 2>/dev/null || true
    server_pid=
    rm -f -- "$work/requests.log"
}

# 1. The host is unreachable for 9 s, then answers: the retry window waits it
#    out. `curl --retry 3` gave up after 1 + 2 + 4 s on the errors it retries
#    (a DNS failure), and did not retry a refused connection at all.
start_server 9
started=$(date +%s)
(PAM_FETCH_RETRIES=8 PAM_FETCH_RETRY_DELAY=2 \
    fetch "http://127.0.0.1:$port/lib-1.0.tar.gz" "$good" "$work/out/lib-1.0.tar.gz") 2>/dev/null ||
    fail "fetch gave up on a host that came back after 9 s"
cmp -s "$served/lib-1.0.tar.gz" "$work/out/lib-1.0.tar.gz" || fail "the waited-for download is not the served file"
[ $(($(date +%s) - started)) -ge 8 ] || fail "the first download did not wait for the host"
stop_server

# 2. The first host stays down: the fallback serves the same file.
start_server 0
rm -f -- "$work/out/lib-1.0.tar.gz"
(PAM_FETCH_RETRIES=1 PAM_FETCH_RETRY_DELAY=1 \
    fetch "http://127.0.0.1:$down/lib-1.0.tar.gz" "$good" "$work/out/lib-1.0.tar.gz" \
    "http://127.0.0.1:$port/lib-1.0.tar.gz") 2>/dev/null || fail "fetch did not move on to the fallback"
cmp -s "$served/lib-1.0.tar.gz" "$work/out/lib-1.0.tar.gz" || fail "the fallback download is not the served file"
grep -qx '/lib-1.0.tar.gz' "$work/requests.log" || fail "the fallback was not requested"

# 3. A tampered file stops the build: no other URL is tried, nothing is kept.
: > "$work/requests.log"
status=0
output=$( (PAM_FETCH_RETRIES=1 PAM_FETCH_RETRY_DELAY=1 \
    fetch "http://127.0.0.1:$port/tampered-1.0.tar.gz" "$good" "$work/out/tampered-1.0.tar.gz" \
    "http://127.0.0.1:$port/lib-1.0.tar.gz") 2>&1) || status=$?
[ "$status" -ne 0 ] || fail "a tampered download was accepted"
grep -q 'does not match its pinned SHA-256' <<< "$output" || fail "no SHA-256 error for the tampered file: $output"
[ "$(cat "$work/requests.log")" = '/tampered-1.0.tar.gz' ] ||
    fail "a SHA-256 mismatch moved on to another URL: $(tr '\n' ' ' < "$work/requests.log")"
[ ! -e "$work/out/tampered-1.0.tar.gz" ] && [ ! -e "$work/out/tampered-1.0.tar.gz.part" ] ||
    fail "the tampered download was kept"

# 4. Every source down: fetch fails and leaves no partial file.
stop_server
status=0
(PAM_FETCH_RETRIES=1 PAM_FETCH_RETRY_DELAY=1 \
    fetch "http://127.0.0.1:$down/lib-1.0.tar.gz" "$good" "$work/out/none.tar.gz" \
    "http://127.0.0.1:$port/lib-1.0.tar.gz") 2>/dev/null || status=$?
[ "$status" -ne 0 ] || fail "fetch succeeded with every source down"
[ ! -e "$work/out/none.tar.gz.part" ] || fail "a failed download left a .part file"

# 5. A 404 before a fallback goes to the fallback at once: with
#    --retry-all-errors there, it waited out the whole window first (8 x 2 s
#    here, 2 minutes in a build). Ubuntu's pool answers 404 once a security
#    update supersedes the pinned revision.
start_server 0
rm -f -- "$work/out/lib-1.0.tar.gz"
started=$(date +%s)
(PAM_FETCH_RETRIES=8 PAM_FETCH_RETRY_DELAY=2 \
    fetch "http://127.0.0.1:$port/gone/lib-1.0.tar.gz" "$good" "$work/out/lib-1.0.tar.gz" \
    "http://127.0.0.1:$port/lib-1.0.tar.gz") 2>/dev/null || fail "fetch did not move on from a 404 to the fallback"
elapsed=$(($(date +%s) - started))
[ "$elapsed" -lt 4 ] || fail "a 404 before a fallback was retried for ${elapsed} s"
[ "$(tr '\n' ' ' < "$work/requests.log")" = '/gone/lib-1.0.tar.gz /lib-1.0.tar.gz ' ] ||
    fail "not the 404 once, then the fallback: $(tr '\n' ' ' < "$work/requests.log")"
stop_server

# 6. A refused connection before a fallback is still waited out: the host
#    answers after 5 s, and the (unreachable) fallback is never needed.
start_server 5
rm -f -- "$work/out/lib-1.0.tar.gz"
(PAM_FETCH_RETRIES=8 PAM_FETCH_RETRY_DELAY=2 \
    fetch "http://127.0.0.1:$port/lib-1.0.tar.gz" "$good" "$work/out/lib-1.0.tar.gz" \
    "http://127.0.0.1:$down/lib-1.0.tar.gz") 2>/dev/null ||
    fail "fetch gave up on a refused connection before a fallback"
cmp -s "$served/lib-1.0.tar.gz" "$work/out/lib-1.0.tar.gz" || fail "the waited-for download is not the served file"
stop_server

# 7. No pinned SHA-256, no download.
status=0
(fetch "http://127.0.0.1:$down/lib-1.0.tar.gz" "" "$work/out/unpinned.tar.gz") 2>/dev/null || status=$?
[ "$status" -ne 0 ] || fail "fetch downloaded without a pinned SHA-256"

echo "test-fetch: ok"
