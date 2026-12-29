#!/usr/bin/env bash
# The first byte of a flushed response arrives before the handler's wait ends,
# over HTTP/1.1 (chunked) and HTTP/2 (push-in/pam-team#1466).
set -euo pipefail

fail() {
    echo "$1" >&2
    exit 1
}

# check LABEL PATH MAX_FIRST_MS MIN_TOTAL_MS BODY [curl args]
check() {
    local label=$1 path=$2 max_first=$3 min_total=$4 body=$5
    shift 5
    local out
    out=$(curl -sS --max-time 10 "$@" -D "$CASE_DIR/headers.txt" -o "$CASE_DIR/body.txt" \
        -w '%{http_version} %{time_starttransfer} %{time_total}' "$BASE$path")
    local version first total
    read -r version first total <<<"$out"
    local first_ms total_ms
    first_ms=$(awk -v t="$first" 'BEGIN { printf "%d", t * 1000 }')
    total_ms=$(awk -v t="$total" 'BEGIN { printf "%d", t * 1000 }')
    [ "$(cat "$CASE_DIR/body.txt")" = "$body" ] || fail "$label: body $(cat "$CASE_DIR/body.txt")"
    [ "$first_ms" -lt "$max_first" ] || fail "$label: first byte at ${first_ms} ms (HTTP/$version)"
    [ "$total_ms" -ge "$min_total" ] || fail "$label: done at ${total_ms} ms (HTTP/$version)"
    echo "$label HTTP/$version first=${first_ms}ms total=${total_ms}ms"
}

check flush /flush?ms=600 100 550 ab --http1.1
grep -qi '^x-early: 1' "$CASE_DIR/headers.txt" || fail "flush: no x-early"
grep -qi '^transfer-encoding: chunked' "$CASE_DIR/headers.txt" || fail "flush: not chunked"
check flush-h2 /flush?ms=600 100 550 ab --http2-prior-knowledge
grep -qi '^x-early: 1' "$CASE_DIR/headers.txt" || fail "flush-h2: no x-early"
grep -q '^HTTP/2 200' "$CASE_DIR/headers.txt" || fail "flush-h2: not HTTP/2"
grep -qi '^content-length' "$CASE_DIR/headers.txt" && fail "flush-h2: content-length"
check ob-flush /ob-flush?ms=600 100 550 ab --http1.1
check ended-buffers /ended-buffers?ms=600 100 550 ab --http1.1
check wait-then-flush /wait-then-flush?ms=600 150 600 abc --http1.1
# The application's own buffer is not flushed by flush(): no early byte.
check own-buffer /own-buffer?ms=400 10000 0 buffered --http1.1
first=$(curl -sS -o /dev/null -w '%{time_starttransfer}' "$BASE/own-buffer?ms=400")
awk -v t="$first" 'BEGIN { exit !(t >= 0.35) }' || fail "own-buffer: first byte at ${first}s"
rm -f "$CASE_DIR/headers.txt" "$CASE_DIR/body.txt"
