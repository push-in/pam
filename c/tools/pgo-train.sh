#!/usr/bin/env bash
# PGO training run: drives an instrumented `pam` (PGO=generate, see
# c/mk/pgo.mk) through representative work, so the profile it writes covers
# what `pam` does in production:
#
#   - tooling commands (--version, completion, catalog, doctor, info, routes)
#   - one-shot scripts: hello, -r, an extension mix (intl, mbstring, gd,
#     pdo_sqlite) and a CPU-bound mix (arrays, strings, regex, JSON, objects)
#   - HTTP: plain text, JSON, routing with parameters, query and POST JSON,
#     under wrk, in one process (`pam server.php`) and with prefork workers
#     and the tracing JIT (`pam start server.php --workers 2`); HTTPS,
#     HTTP/2 and HTTP/3 (h2load --h3 from the pam-h2load-h3:local image, if built)
#   - WebSocket echo (text, acks, binary)
#   - the control planes: admin endpoints and the pool ingress (HTTP/1.1,
#     Connection: close, h2c), `pam start --admin-address --ingress-address`
#   - the e2e suite (tests/e2e/run.sh), unless E2E=0
#
# Usage: c/tools/pgo-train.sh path/to/instrumented/pam
#   WRK_SECONDS=3   length of each wrk run (default 3)
#   E2E=0           skip the e2e suite (default 1)
#
# Needs wrk, curl and python3. Everything runs under nice -n 10 on
# 127.0.0.1 and is bounded (a few minutes); the servers it starts are
# stopped by PID. The profile lands where the binary was built to write it
# (PGO_PROFILE_DIR/php and PGO_PROFILE_DIR/core).
set -uo pipefail

[ $# -eq 1 ] || { echo "usage: $0 path/to/instrumented/pam" >&2; exit 2; }
BIN=$(cd "$(dirname "$1")" && pwd)/$(basename "$1")
[ -x "$BIN" ] || { echo "not executable: $1" >&2; exit 2; }
for tool in wrk curl python3; do
    command -v "$tool" >/dev/null || { echo "$tool is required" >&2; exit 2; }
done
here=$(cd "$(dirname "$0")" && pwd)
repo=$(cd "$here/../.." && pwd)
WRK_SECONDS=${WRK_SECONDS:-3}
E2E=${E2E:-1}
export NO_COLOR=1 PAM_COLOR=never

WORK=$(mktemp -d "${TMPDIR:-/tmp}/pam-pgo-train.XXXXXX")
SERVER_PID=""
stop_server() {
    local pid=$SERVER_PID
    SERVER_PID=""
    [ -n "$pid" ] || return 0
    kill -TERM "$pid" 2>/dev/null
    for _ in $(seq 1 100); do
        kill -0 "$pid" 2>/dev/null || break
        sleep 0.1
    done
    kill -0 "$pid" 2>/dev/null && kill -KILL "$pid" 2>/dev/null
    wait "$pid" 2>/dev/null
    return 0
}
trap 'stop_server; rm -rf "$WORK"' EXIT

step() { printf '== %s\n' "$*"; }
run() { nice -n 10 "$BIN" "$@" >/dev/null 2>&1 </dev/null; }

free_port() {
    python3 -I -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])'
}

# start_server DIR ARGS... -> SERVER_PID, PORT
start_server() {
    local dir=$1
    shift
    PORT=$(free_port)
    (cd "$dir" && exec env PAM_PORT="$PORT" nice -n 10 "$BIN" "$@" >server.log 2>&1 </dev/null) &
    SERVER_PID=$!
    for _ in $(seq 1 100); do
        kill -0 "$SERVER_PID" 2>/dev/null || { cat "$dir/server.log" >&2; return 1; }
        curl -sk -o /dev/null --max-time 1 "${SCHEME:-http}://127.0.0.1:$PORT/" && return 0
        sleep 0.1
    done
    return 1
}

load() {
    nice -n 10 wrk -t2 -c32 -d"${WRK_SECONDS}s" "$@" 2>&1 | awk '/Requests\/sec/ {printf "   %s req/s\n", $2}'
}

# --- inputs ------------------------------------------------------------------
mkdir -p "$WORK/scripts" "$WORK/http" "$WORK/ws"
printf '<?php\necho "hello\\n";\n' > "$WORK/scripts/hello.php"
cat > "$WORK/scripts/extensions.php" <<'EOF'
<?php
$currency = (new NumberFormatter('pt_BR', NumberFormatter::CURRENCY))->formatCurrency(1234.5, 'BRL');
$upper = mb_strtoupper('ação');
$image = imagecreatetruecolor(16, 16);
imagefilledrectangle($image, 0, 0, 15, 15, imagecolorallocate($image, 200, 10, 20));
ob_start();
imagepng($image);
$png = strlen(ob_get_clean());
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE t (v TEXT)');
$pdo->exec("INSERT INTO t VALUES ('pam')");
echo $currency, ' ', $upper, ' ', $png > 0 ? 'png' : '-', ' ', $pdo->query('SELECT v FROM t')->fetchColumn(), "\n";
EOF
cat > "$WORK/scripts/cpu.php" <<'EOF'
<?php
declare(strict_types=1);

final class Point
{
    public function __construct(public readonly float $x, public readonly float $y) {}
    public function add(Point $o): Point { return new Point($this->x + $o->x, $this->y + $o->y); }
    public function length(): float { return sqrt($this->x * $this->x + $this->y * $this->y); }
}

function fib(int $n): int { return $n < 2 ? $n : fib($n - 1) + fib($n - 2); }

$rounds = (int) ($argv[1] ?? 1);
$sum = 0;
for ($r = 0; $r < $rounds; $r++) {
    $sum += fib(22);
    $list = range(1, 20000);
    shuffle($list);
    sort($list);
    $map = [];
    foreach ($list as $i) {
        $map['k' . ($i % 997)] = ($map['k' . ($i % 997)] ?? 0) + $i;
    }
    $sum += array_sum(array_map(static fn (int $v): int => $v * 2, array_filter($list, static fn (int $v): bool => $v % 3 === 0)));
    $text = str_repeat('The quick brown fox jumps over the lazy dog. ', 400);
    $sum += substr_count(strtolower($text), 'the') + strlen(ucwords($text)) + count(explode(' ', $text));
    $sum += preg_match_all('/\b(\w)(\w*)\b/u', $text, $m) + strlen(preg_replace('/o+/', '0', $text));
    $sum += strlen(sprintf('%05d-%s-%.3f', 42, 'x', 3.14159)) + strlen(implode(',', array_keys($map)));
    $doc = ['id' => $r, 'tags' => ['a', 'b', 'c'], 'map' => array_slice($map, 0, 200), 'nested' => ['x' => [1, 2, ['y' => null]]]];
    $json = json_encode($doc, JSON_THROW_ON_ERROR);
    $sum += count(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['map']);
    $p = new Point(0.0, 0.0);
    for ($i = 0; $i < 20000; $i++) {
        $p = $p->add(new Point(0.5, 0.25));
    }
    $sum += (int) $p->length();
    $s = '';
    for ($i = 0; $i < 20000; $i++) {
        $s .= chr(65 + $i % 26);
    }
    $sum += crc32($s) % 1000 + strlen(md5($s)) + strlen(hash('sha256', $s)) + strlen(base64_encode($s));
    $gen = (static function (): Generator { for ($i = 0; $i < 5000; $i++) { yield $i => $i * $i; } })();
    foreach ($gen as $k => $v) {
        $sum += $v % 7;
    }
    try {
        throw new RuntimeException('x');
    } catch (RuntimeException $e) {
        $sum += strlen($e->getMessage());
    }
}
echo $sum, "\n";
EOF
cat > "$WORK/http/server.php" <<'EOF'
<?php
declare(strict_types=1);

use Pam\Http\Request;
use Pam\Http\Response;
use Pam\Http\Server;

$routes = [
    ['GET', '#^/users/(\d+)$#', static fn (Response $res, array $m) => $res->json(['id' => (int) $m[1], 'name' => 'user' . $m[1]])],
    ['GET', '#^/posts/([a-z0-9-]+)/comments$#', static fn (Response $res, array $m) => $res->json(['post' => $m[1], 'comments' => []])],
];

Server::create(static function (Request $request, Response $response) use ($routes): mixed {
    switch ($request->path) {
        case '/':
        case '/text':
            return $response->send('hello world');
        case '/json':
            return $response->json(['ok' => true, 'name' => 'pam', 'items' => [1, 2, 3]]);
        case '/query':
            return $response->json($request->query());
        case '/echo-json':
            return $response->json(['received' => $request->json()]);
        case '/headers':
            return $response->header('X-Trace', (string) $request->getHeader('x-trace', '-'))->send('ok');
    }
    foreach ($routes as [$method, $pattern, $handler]) {
        if ($request->method === $method && preg_match($pattern, $request->path, $m)) {
            return $handler($response, $m);
        }
    }
    return $response->status(404)->send('not found');
})->listen((int) getenv('PAM_PORT'), '127.0.0.1', getenv('PGO_TLS_DIR') ? [
    'tlsCert' => getenv('PGO_TLS_DIR') . '/cert.pem',
    'tlsKey' => getenv('PGO_TLS_DIR') . '/key.pem',
] : []);
EOF
cat > "$WORK/http/post.lua" <<'EOF'
wrk.method = "POST"
wrk.body = '{"name":"pam","tags":["a","b"],"n":42}'
wrk.headers["Content-Type"] = "application/json"
EOF
printf '<?php\n$options = [];\nrequire getenv("PAM_E2E_LIB") . "/ws-server.php";\n' > "$WORK/ws/server.php"
cat > "$WORK/ws/client.py" <<'EOF'
import os
import sys

sys.path.insert(0, os.environ["PAM_E2E_LIB"])
from wsclient import Client, check  # noqa: E402

host, port, rounds = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
for _ in range(8):
    c = Client(host, port, path="/ws?room=a")
    c.expect_event("welcome")
    for i in range(rounds):
        c.send_event("echo", {"i": i, "text": "hello", "list": [1, 2, 3]})
        check(c.expect_event("echo")["i"] == i, "echo")
        c.send_event("ack", i, id=i)
        c.recv_message()
        c.send_binary(bytes(range(256)))
        c.recv_message()
    c.send_event("join", "r")
    c.send_event("room", {"room": "r", "message": "m"})
    c.expect_event("room")
    c.send_event("bye")
EOF
export PAM_E2E_LIB=$repo/tests/e2e/lib

started=$(date +%s)

# --- tooling -----------------------------------------------------------------
step "tooling commands"
for _ in 1 2 3; do
    run --version
    run completion bash
    run completion zsh
    run catalog --json
    run doctor --schema
    run info
    run extensions --no-dev
    run routes "$WORK/http/server.php"
    run help
    run help start
done

# --- scripts -----------------------------------------------------------------
step "scripts"
for _ in 1 2 3 4 5; do
    run "$WORK/scripts/hello.php"
    run -r 'echo strlen(str_repeat("x", 10)), "\n";'
    run "$WORK/scripts/extensions.php"
done
run "$WORK/scripts/cpu.php" 30

# --- HTTP --------------------------------------------------------------------
http_load() {
    local base=$1
    for path in /text /json /users/42 /posts/hello-world/comments '/query?a=1&b=two' /missing; do
        printf '   %s' "$path"
        load "$base$path"
    done
    printf '   POST /echo-json'
    load -s "$WORK/http/post.lua" "$base/echo-json"
}

step "HTTP, one process"
if start_server "$WORK/http" server.php; then
    http_load "http://127.0.0.1:$PORT"
fi
stop_server

step "HTTP, pam start --workers 2 (tracing JIT)"
if start_server "$WORK/http" start server.php --workers 2; then
    http_load "http://127.0.0.1:$PORT"
fi
stop_server

# TLS: on the worker thread and on helper threads, keep-alive, handshakes
# (wrk resumes its sessions) and HTTP/2
if openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 2 -subj /CN=localhost \
    -keyout "$WORK/http/key.pem" -out "$WORK/http/cert.pem" >/dev/null 2>&1; then
    h2bench=$(dirname "$BIN")/h2bench
    for threads in 0 2; do
        step "HTTPS, one process, PAM_TLS_THREADS=$threads"
        if SCHEME=https PGO_TLS_DIR=$WORK/http PAM_TLS_THREADS=$threads start_server "$WORK/http" server.php; then
            for path in /text /json; do
                printf '   %s' "$path"
                load "https://127.0.0.1:$PORT$path"
            done
            printf '   handshakes'
            load -H 'Connection: close' "https://127.0.0.1:$PORT/text"
            if [ -x "$h2bench" ]; then
                nice -n 10 "$h2bench" -t2 -c8 -m8 -d"$WRK_SECONDS" "https://127.0.0.1:$PORT/json" >/dev/null 2>&1 ||
                    echo "   h2bench failed" >&2
            fi
            # HTTP/3 (static and PGO builds) with h2load from the pam-h2load-h3:local
            # image (tests/e2e/docker/h2load-h3.Dockerfile), when it exists
            if [ "$threads" = 0 ] && command -v docker >/dev/null &&
                docker image inspect pam-h2load-h3:local >/dev/null 2>&1; then
                printf '   http/3\n'
                for args in "-c16 -m8 -n30000 /text" "-c32 -m1 -n10000 /json"; do
                    read -r h3c h3m h3n h3path <<< "$args"
                    docker run --rm --user "$(id -u):$(id -g)" --network host --cpus=2 --cpu-shares=256 \
                        --memory=512m pam-h2load-h3:local --h3 -t2 "$h3c" "$h3m" "$h3n" "https://127.0.0.1:$PORT$h3path" \
                        >/dev/null 2>&1 || echo "   h2load --h3 failed" >&2
                done
            fi
        fi
        stop_server
    done
fi

# --- WebSocket ---------------------------------------------------------------
step "WebSocket echo"
if start_server "$WORK/ws" server.php; then
    nice -n 10 python3 -I -B "$WORK/ws/client.py" 127.0.0.1 "$PORT" 300 || echo "   websocket client failed" >&2
fi
stop_server

# --- control planes ----------------------------------------------------------
step "admin and ingress control planes"
admin=$(free_port); ingress=$(free_port)
(cd "$repo/c/tests/control" && exec env PAM_TEST_PORT="$(free_port)" nice -n 10 "$BIN" start server.php \
    --ingress-address "127.0.0.1:$ingress" --pool api=2@/api --pool web=2@'*' \
    --admin-address "127.0.0.1:$admin" >"$WORK/control.log" 2>&1 </dev/null) &
SERVER_PID=$!
for _ in $(seq 1 200); do
    curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$admin/ready" -w '%{http_code}' | grep -q 200 && break
    sleep 0.1
done
for url in "http://127.0.0.1:$admin/metrics" "http://127.0.0.1:$admin/ready" "http://127.0.0.1:$admin/diagnostics" \
           "http://127.0.0.1:$ingress/api/pool" "http://127.0.0.1:$ingress/ping"; do
    load "$url"
done
load -H 'Connection: close' "http://127.0.0.1:$ingress/ping"
for _ in 1 2 3 4 5; do curl -s --http2-prior-knowledge -o /dev/null "http://127.0.0.1:$ingress/api/pool"; done
stop_server

# --- e2e suite ---------------------------------------------------------------
if [ "$E2E" = 1 ]; then
    step "e2e suite (failures are expected only if the build itself is broken)"
    PAM_BIN=$BIN nice -n 10 "$repo/tests/e2e/run.sh" 2>&1 | awk '/^(PASS|FAIL)/ {count[$1]++} END {printf "   PASS %d FAIL %d\n", count["PASS"], count["FAIL"]}'
fi

step "done in $(($(date +%s) - started)) s"
