# fastcgi_finish_request() over TLS (BASE, PORT, CASE_DIR from the runner):
# HTTP/1.1 and HTTP/2 through ALPN, and HTTP/3 when a QUIC curl is available
# (CURL_H3, as in tls-h3).
set -u
fail() { echo "finish-tls: $*" >&2; exit 1; }
U="https://127.0.0.1:$PORT"

check() { # label, curl args...
    local label=$1
    shift
    local started out ms
    started=$(date +%s%N)
    out=$("$@" -sk --max-time 20 -o "$CASE_DIR/out.$label" -w '%{http_code} %{http_version}' "$U/basic?ms=800&tag=$label") \
        || fail "$label: curl failed"
    ms=$(( ($(date +%s%N) - started) / 1000000 ))
    [ "$(cat "$CASE_DIR/out.$label")" = ok ] || fail "$label body: $(cat "$CASE_DIR/out.$label")"
    case $out in 201\ *) ;; *) fail "$label status: $out" ;; esac
    [ "$ms" -lt 400 ] || fail "$label answered after ${ms} ms"
    echo "$label: ${out#201 } answered in ${ms} ms"
}

check h1 curl --http1.1
[ "$(curl -sk --http1.1 "$U/log")" = "basic h1 HTTP/1.1" ] || fail "h1 log"
check h2 curl --http2
[ "$(curl -sk --http2 "$U/log")" = "basic h2 HTTP/2" ] || fail "h2 log"
[ "$(curl -sk --http2 "$U/stream?ms=1&tag=s2")" = "chunk;tail" ] || fail "h2 stream"
[ "$(curl -sk --http2 -X POST --data-binary 'hello h2' "$U/body?ms=1&tag=b2")" = "got 8" ] || fail "h2 body"
sleep 0.2
[ "$(curl -sk --http2 "$U/log")" = "$(printf 'stream s2\nbody b2 hello h2')" ] || fail "h2 stream/body log"

if [ -n "${CURL_H3:-}" ]; then
    read -r -a h3curl <<< "$CURL_H3"
elif curl --version | grep -q HTTP3; then
    h3curl=(curl)
else
    echo "finish-tls: no HTTP/3 curl, HTTP/3 skipped"
    exit 0
fi
check h3 "${h3curl[@]}" --http3-only
[ "$(curl -sk --http2 "$U/log")" = "basic h3 HTTP/3" ] || fail "h3 log"
# Pacing holds a new connection's first packets for microseconds: without the
# transport's flush they waited for the handler (about 1 in 5 runs).
for round in 1 2 3 4 5 6 7 8 9 10; do
    curl -sk --http2 -o /dev/null "$U/"
    ttfb=$("${h3curl[@]}" -sk --http3-only --max-time 20 -o /dev/null -w '%{time_starttransfer}' "$U/basic?ms=300&tag=r$round")
    awk -v t="$ttfb" 'BEGIN { exit !(t < 0.2) }' || fail "h3 round $round answered after ${ttfb}s"
    [ "$(curl -sk --http2 "$U/log")" = "basic r$round HTTP/3" ] || fail "h3 round $round log"
done
[ "$("${h3curl[@]}" -sk --http3-only "$U/stream?ms=1&tag=s3")" = "chunk;tail" ] || fail "h3 stream"
[ "$("${h3curl[@]}" -sk --http3-only -X POST --data-binary 'hello h3' "$U/body?ms=1&tag=b3")" = "got 8" ] || fail "h3 body"
sleep 0.2
[ "$(curl -sk --http2 "$U/log")" = "$(printf 'stream s3\nbody b3 hello h3')" ] || fail "h3 stream/body log"
