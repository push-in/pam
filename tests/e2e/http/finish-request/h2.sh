# fastcgi_finish_request() over cleartext HTTP/2: the response is complete
# before the handler's work, and the stream ends at the call.
set -eu
started=$(date +%s%N)
out=$(curl -sS --http2-prior-knowledge -D - "$BASE/basic?ms=1000&tag=h2")
ms=$(( ($(date +%s%N) - started) / 1000000 ))
printf '%s\n' "$out" | grep -q '^HTTP/2 201' || { echo "status: $out"; exit 1; }
printf '%s\n' "$out" | grep -qi '^x-finish: yes' || { echo "headers: $out"; exit 1; }
[ "$(printf '%s' "$out" | tail -c 2)" = ok ] || { echo "body: $out"; exit 1; }
[ "$ms" -lt 300 ] || { echo "HTTP/2 answered after ${ms} ms"; exit 1; }
log=$(curl -sS --http2-prior-knowledge "$BASE/log")
[ "$log" = "basic h2 first=true second=false" ] || { echo "log: $log"; exit 1; }
body=$(curl -sS --http2-prior-knowledge "$BASE/stream?ms=1&tag=h2s")
[ "$body" = "chunk;tail" ] || { echo "stream: $body"; exit 1; }
body=$(curl -sS --http2-prior-knowledge "$BASE/after-wait?ms=1&tag=h2w")
[ "$body" = "before;after" ] || { echo "after-wait: $body"; exit 1; }
sleep 0.2
log=$(curl -sS --http2-prior-knowledge "$BASE/log")
[ "$log" = "$(printf 'stream h2s done\nafter-wait h2w resumed')" ] || { echo "log: $log"; exit 1; }
started=$(date +%s%N)
body=$(curl -sS --http2-prior-knowledge "$BASE/flush-then-finish?ms=1000&tag=h2f")
fms=$(( ($(date +%s%N) - started) / 1000000 ))
[ "$body" = "one;two" ] || { echo "flush-then-finish: $body"; exit 1; }
[ "$fms" -lt 300 ] || { echo "HTTP/2 flush-then-finish ended after ${fms} ms"; exit 1; }
sleep 1.1
log=$(curl -sS --http2-prior-knowledge "$BASE/log")
[ "$log" = "flush-then-finish h2f finished=true" ] || { echo "log: $log"; exit 1; }
echo "h2: answered in ${ms} ms"
