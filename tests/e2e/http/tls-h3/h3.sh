# HTTP/3 checks (BASE, PORT, CASE_DIR from the runner).
# PAM_E2E_EXPECT_H3=0: a build without QUIC (make H3=0)
# must serve no HTTP/3 and advertise no Alt-Svc.
# HTTP/3 client: $CURL_H3, the host curl when it has HTTP3, or the
# pam-curl-h3:local image (tests/e2e/docker/curl-h3.Dockerfile).
set -u
fail() { echo "h3: $*" >&2; exit 1; }

alt=$(curl -sk --http2 -o /dev/null -D - "$BASE/" | tr -d '\r' | awk -F': ' 'tolower($1)=="alt-svc" {print $2}')
alt11=$(curl -sk --http1.1 -o /dev/null -D - "$BASE/" | tr -d '\r' | awk -F': ' 'tolower($1)=="alt-svc" {print $2}')
if [ "${PAM_E2E_EXPECT_H3:-1}" = 0 ]; then
    [ -z "$alt$alt11" ] || fail "Alt-Svc advertised without HTTP/3: $alt$alt11"
    exit 0
fi
[ "$alt" = "h3=\":$PORT\"; ma=86400" ] || fail "h2 alt-svc '$alt'"
[ "$alt11" = "h3=\":$PORT\"; ma=86400" ] || fail "http/1.1 alt-svc '$alt11'"

if [ -n "${CURL_H3:-}" ]; then
    read -r -a h3curl <<< "$CURL_H3"
elif curl --version | grep -q HTTP3; then
    h3curl=(curl)
elif docker image inspect pam-curl-h3:local > /dev/null 2>&1; then
    h3curl=(docker run --rm -i --network host --cpus=1 --cpu-shares=256 --memory=256m pam-curl-h3:local)
else
    fail "no HTTP/3 curl (set CURL_H3 or build pam-curl-h3:local)"
fi
U="https://127.0.0.1:$PORT"
q() { "${h3curl[@]}" -sk --http3-only --max-time 20 "$@"; }

# one curl run per check keeps the failure readable
out=$(q -w '\n%{http_code} %{http_version}' "$U/ping?query=quic") || fail "GET /ping failed"
[ "$(tail -n1 <<< "$out")" = "200 3" ] || fail "GET /ping: $(tail -n1 <<< "$out")"
grep -q '"query":"quic"' <<< "$out" || fail "GET /ping body: $out"
grep -qF '"protocol":"HTTP\/3"' <<< "$out" || fail "SERVER_PROTOCOL: $out"

headers=$(q -D - -o /dev/null "$U/created" | tr -d '\r')
grep -q '^HTTP/3 201' <<< "$headers" || fail "201: $headers"
grep -qi '^x-mixed-case: Yes' <<< "$headers" || fail "x-mixed-case: $headers"
grep -qi '^alt-svc' <<< "$headers" && fail "alt-svc on an HTTP/3 response"

out=$(q -X POST --data-binary 'hello h3' -H 'X-Test: yes' -H 'Cookie: a=1' -H 'Cookie: b=2' "$U/echo")
# RFC 9114 4.2.1: cookie fields join with "; "; :authority becomes Host.
# The Rust reference joins them with ", " and leaves Host empty over HTTP/3.
case $out in
    "{\"method\":\"POST\",\"body\":\"hello h3\",\"cookie\":\"a=1; b=2\",\"x-test\":\"yes\",\"host\":\"127.0.0.1:$PORT\"}") ;;
    "{\"method\":\"POST\",\"body\":\"hello h3\",\"cookie\":\"a=1, b=2\",\"x-test\":\"yes\",\"host\":null}") ;; # Rust
    *) fail "echo: $out" ;;
esac

[ "$(q -o /dev/null -w '%{http_code} %{size_download}' -I "$U/")" = "200 0" ] || fail "HEAD"
# HEAD's content-length: the GET body's size (dropped or declared), or none (RFC 9110 8.6)
headers=$(q -I "$U/" | tr -d '\r')
grep -qi '^content-length: 2$' <<< "$headers" || fail "HEAD / content-length: $headers"
headers=$(q -I "$U/head-emptied" | tr -d '\r')
grep -qi '^content-length' <<< "$headers" && fail "HEAD of an emptied body has a content-length: $headers"
headers=$(q -I "$U/head-declared" | tr -d '\r')
grep -qi '^content-length: 18$' <<< "$headers" || fail "HEAD declared content-length: $headers"
# no corsOrigins: a CORS preflight over HTTP/3 reaches the application too
out=$(q -X OPTIONS -H 'Origin: https://app.example' -H 'Access-Control-Request-Method: PUT' -w ' %{http_code}' "$U/")
[ "$out" = "ok 200" ] || fail "preflight: $out"
[ "$(q -o /dev/null -w '%{http_code} %{size_download}' "$U/empty")" = "204 0" ] || fail "204"
[ "$(q -w ' %{http_code}' "$U/missing")" = "not found 404" ] || fail "404"

out=$(q "$U/large" | md5sum | cut -d' ' -f1)
[ "$out" = "$(python3 -I -c 'import hashlib; print(hashlib.md5(b"abcdefghij" * 104857 + b"END-OK").hexdigest())')" ] || fail "large md5"
[ "$(q -o /dev/null -w '%{size_download}' "$U/large")" = 1048576 ] || fail "large size"

[ "$(q "$U/chunks")" = "$(printf 'chunk-0\nchunk-1\nchunk-2')" ] || fail "chunks"
[ "$(q -o /dev/null -w '%{http_code} %{size_download}' "$U/big-stream")" = "200 4194310" ] || fail "big-stream"

# 3 MiB upload (flow control both ways)
out=$(head -c 3145728 /dev/zero | tr '\0' a | q -X POST --data-binary @- "$U/upload-size")
[ "$out" = '{"bytes":3145728,"md5":"6a11a8872b36343799a15617bea78cef"}' ] || fail "upload: $out"

# limits, with the Rust JSON errors
out=$(head -c 5000000 /dev/zero | q -X POST --data-binary @- -w ' %{http_code}' "$U/upload-size")
[ "$out" = '{"error":"Payload Too Large","message":"request body exceeds the configured limit"} 413' ] || fail "413: $out"
many=()
for i in $(seq 1 120); do many+=(-H "x-h$i: v"); done
out=$(q "${many[@]}" -w ' %{http_code}' "$U/")
[ "$out" = '{"error":"Request Header Fields Too Large","message":"request headers exceed the configured limit"} 431' ] || fail "431: $out"

# :authority is uri-host [":" port] as Host over HTTP/1.1 (push-in/pam-team#306).
# curl sends -H Host as :authority; nghttp3 already ends the connection on
# userinfo ("@"), so these are values only the server's check refuses.
for bad in 'app.test:80x' '[not-v6]:443' 'app.test,evil.example'; do
    out=$(q -H "Host: $bad" -w '%{http_code}' "$U/ping")
    [ "$out" = $'malformed request headers\n400' ] || fail "Host $bad: $out"
done

# 20 parallel requests multiplexed on one QUIC connection, 300 ms each
urls=()
for i in $(seq 1 20); do urls+=(-o /dev/null "$U/slow"); done
start=$(date +%s%N)
out=$(q -Z --parallel-max 20 -w '%{http_code}\n' "${urls[@]}" | sort | uniq -c | tr -s ' ')
ms=$(( ($(date +%s%N) - start) / 1000000 ))
[ "$out" = " 20 200" ] || fail "parallel: $out"
[ "$ms" -lt 3000 ] || fail "parallel took ${ms} ms"
echo "h3 ok"
