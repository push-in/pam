# shared settings for the #1296 scripts
ROOT=/home/tars/pam-team/ws/dev2/pam-1285
FIXTURE=$ROOT/.pam-octane/tests/Fixtures/laravel
VENDOR=$ROOT/.pam-octane/vendor
PAM_BIN=${PAM_BIN:-/home/tars/pam-team/tools/pam/v2.2.43-linux-x86_64/bin/pam}
FRANKEN=/home/tars/pam-team/tools/frankenphp-1.14.2/frankenphp
WRK=/home/tars/pam-team/tools/wrk/wrk
HERE=$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")
SERVER_CPUS=${SERVER_CPUS:-2}
free_port() { python3 -c 'import socket;s=socket.socket();s.bind(("127.0.0.1",0));print(s.getsockname()[1])'; }
tree() { local p=$1 c; echo "$p"; for c in $(cat /proc/"$p"/task/*/children 2>/dev/null); do tree "$c"; done; }
# start_server <pam|franken> <port> [wrapper...]
start_server() {
    local rt=$1 port=$2; shift 2
    if [ "$rt" = pam ]; then
        (cd "$FIXTURE" && COMPOSER_VENDOR_DIR=$VENDOR APP_ENV=production APP_DEBUG=false PAM_PORT=$port \
            exec "$@" taskset -c "$SERVER_CPUS" "$PAM_BIN" start artisan --workers 1 --max-requests 1000000000 \
            -- pam:octane --host=127.0.0.1 --port="$port") > "$WORK/server.log" 2>&1 &
    else
        sed -e "s#/workspace/.pam-octane/tests/Fixtures/laravel#$FIXTURE#g" "$ROOT/benchmarks/octane/Caddyfile" > "$WORK/Caddyfile"
        mkdir -p "$WORK/ini"; { cat "$ROOT/benchmarks/octane/opcache.ini"; echo memory_limit=128M; } > "$WORK/ini/99-bench.ini"
        (cd "$WORK" && COMPOSER_VENDOR_DIR=$VENDOR APP_ENV=production APP_DEBUG=false PAM_BENCH_PORT=$port PAM_BENCH_WORKERS=1 \
            PAM_BENCH_FRANKEN_THREADS=2 PHP_INI_SCAN_DIR=$WORK/ini \
            exec "$@" taskset -c "$SERVER_CPUS" "$FRANKEN" run --config "$WORK/Caddyfile" --adapter caddyfile) > "$WORK/server.log" 2>&1 &
    fi
    SERVER=$!
    for _ in $(seq 300); do curl -fs -o /dev/null "http://127.0.0.1:$port/api/ping" && return 0; sleep 0.2; done
    echo "server did not start" >&2; tail -5 "$WORK/server.log" >&2; return 1
}
stop_server() { [ -z "${SERVER:-}" ] && return; kill -TERM $(tree "$SERVER") 2>/dev/null; wait "$SERVER" 2>/dev/null; SERVER=; }
# requests <port> <route> <n>: n sequential keep-alive requests; prints the last body size
requests() {
    python3 -I - "$@" <<'PY'
import http.client, sys
port, route, n = int(sys.argv[1]), sys.argv[2], int(sys.argv[3])
c = http.client.HTTPConnection("127.0.0.1", port)
for _ in range(n):
    c.request("GET", route); r = c.getresponse(); body = r.read()
    if r.status != 200: sys.exit(f"{route}: HTTP {r.status}")
print(len(body))
PY
}
