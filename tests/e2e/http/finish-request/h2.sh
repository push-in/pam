# fastcgi_finish_request() over cleartext HTTP/2: the response is complete
# before the handler's work, and the stream ends at the call.
set -eu
# Reads /log until it holds exactly the entries of $1 (joined by newlines, in
# any order), for up to 10 s: the finished handler goes on in the same worker,
# and other requests may run before it does.
wait_log() {
    seen=""
    deadline=$(( $(date +%s) + 10 ))
    while :; do
        got=$(curl -sS --http2-prior-knowledge "$BASE/log")
        [ -n "$got" ] && seen="${seen:+$seen
}$got"
        [ "$(printf '%s\n' "$seen" | sort)" = "$(printf '%s\n' "$1" | sort)" ] && return 0
        [ "$(date +%s)" -lt "$deadline" ] || { echo "log: $seen"; exit 1; }
        sleep 0.05
    done
}
started=$(date +%s%N)
out=$(curl -sS --http2-prior-knowledge -D - "$BASE/basic?ms=1000&tag=h2")
ms=$(( ($(date +%s%N) - started) / 1000000 ))
printf '%s\n' "$out" | grep -q '^HTTP/2 201' || { echo "status: $out"; exit 1; }
printf '%s\n' "$out" | grep -qi '^x-finish: yes' || { echo "headers: $out"; exit 1; }
[ "$(printf '%s' "$out" | tail -c 2)" = ok ] || { echo "body: $out"; exit 1; }
[ "$ms" -lt 500 ] || { echo "HTTP/2 answered after ${ms} ms"; exit 1; }
wait_log "basic h2 first=true second=false"
n=$(curl -sS --http2-prior-knowledge "$BASE/suspends")
[ "$n" = 0 ] || { echo "HTTP/2 /basic suspended the Fiber $n time(s)"; exit 1; }
body=$(curl -sS --http2-prior-knowledge "$BASE/stream?ms=1&tag=h2s")
[ "$body" = "chunk;tail" ] || { echo "stream: $body"; exit 1; }
body=$(curl -sS --http2-prior-knowledge "$BASE/after-wait?ms=1&tag=h2w")
[ "$body" = "before;after" ] || { echo "after-wait: $body"; exit 1; }
wait_log "$(printf 'stream h2s done\nafter-wait h2w resumed')"
started=$(date +%s%N)
body=$(curl -sS --http2-prior-knowledge "$BASE/flush-then-finish?ms=1000&tag=h2f")
fms=$(( ($(date +%s%N) - started) / 1000000 ))
[ "$body" = "one;two" ] || { echo "flush-then-finish: $body"; exit 1; }
[ "$fms" -lt 500 ] || { echo "HTTP/2 flush-then-finish ended after ${fms} ms"; exit 1; }
wait_log "flush-then-finish h2f finished=true"
echo "h2: answered in ${ms} ms"
