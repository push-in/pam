#!/usr/bin/env bash

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
RESULTS="${PAM_BENCH_RESULTS:-$ROOT/benchmarks/octane/results}"
PORT="${PAM_BENCH_PORT:-38080}"
THREADS="${PAM_BENCH_THREADS:-4}"
CONNECTIONS="${PAM_BENCH_CONNECTIONS:-128}"
DURATION="${PAM_BENCH_DURATION:-15s}"
WARMUP_DURATION="${PAM_BENCH_WARMUP_DURATION:-5s}"
ROUNDS="${PAM_BENCH_ROUNDS:-3}"
COOLDOWN="${PAM_BENCH_COOLDOWN:-2}"
WORKERS="${PAM_BENCH_WORKERS:-1}"
LOGICAL_CPUS="$(getconf _NPROCESSORS_ONLN)"
CPU_SPLIT=$((LOGICAL_CPUS / 2))
SERVER_CPUSET="${PAM_BENCH_SERVER_CPUSET:-0-$((CPU_SPLIT - 1))}"
LOAD_CPUSET="${PAM_BENCH_LOAD_CPUSET:-$CPU_SPLIT-$((LOGICAL_CPUS - 1))}"
export PAM_BENCH_SERVER_CPUSET="$SERVER_CPUSET"
export PAM_BENCH_LOAD_CPUSET="$LOAD_CPUSET"
FRANKEN_THREADS=$((WORKERS + 1))
PAM_BINARY="${PAM_BENCH_BINARY:-$ROOT/c/build/bin/pam}"
export PAM_BENCH_BINARY="$PAM_BINARY"
# FrankenPHP 1.14.2 on PHP 8.5.14 plus pcntl (Dockerfile.frankenphp).
FRANKEN_IMAGE="pam-bench-frankenphp:1.14.2-php8.5.14"
export PAM_BENCH_FRANKEN_IMAGE="$FRANKEN_IMAGE"
SWOOLE_IMAGE="pam-bench-openswoole:26.11.1-php8.5.14"
export PAM_BENCH_SWOOLE_IMAGE="$SWOOLE_IMAGE"
RUNTIME_ORDER="${PAM_BENCH_RUNTIME_ORDER:-pam frankenphp frankenphp-match openswoole}"
export PAM_BENCH_RUNTIME_ORDER="$RUNTIME_ORDER"
SERVER_PID=""
SAMPLER_PID=""

cleanup() {
    stop_sampler
    if [[ -n "$SERVER_PID" ]]; then
        kill -TERM "$SERVER_PID" 2>/dev/null || true
        for _ in $(seq 1 100); do
            kill -0 "$SERVER_PID" 2>/dev/null || break
            sleep 0.05
        done
        kill -KILL "$SERVER_PID" 2>/dev/null || true
        wait "$SERVER_PID" 2>/dev/null || true
    fi
    docker rm -f pam-bench-franken pam-bench-swoole >/dev/null 2>&1 || true
}
trap cleanup EXIT INT TERM

# Every runtime but PAM (which sets the same values for its workers) reads its
# OPcache and JIT settings from this file; capture_runtime_identity records
# what each worker actually runs with.
OPCACHE_INI="$ROOT/benchmarks/octane/opcache.ini"

start_sampler() {
    local runtime="$1"
    local root_pid="$2"
    if [[ "${PAM_BENCH_SAMPLE_RESOURCES:-1}" != "1" ]]; then
        return 0
    fi
    "$ROOT/benchmarks/octane/sample-process.sh" \
        "$root_pid" "$RESULTS/resources.$runtime.csv" &
    SAMPLER_PID=$!
}

stop_sampler() {
    if [[ -n "$SAMPLER_PID" ]]; then
        kill -TERM "$SAMPLER_PID" 2>/dev/null || true
        wait "$SAMPLER_PID" 2>/dev/null || true
        SAMPLER_PID=""
    fi
}

wait_ready() {
    local runtime="$1"
    local deadline=$((SECONDS + 30))
    until curl --fail --silent --connect-timeout 1 --max-time 1 \
        "http://127.0.0.1:$PORT/api/ping" >/dev/null; do
        if (( SECONDS >= deadline )); then
            echo "benchmark server did not become ready" >&2
            exit 1
        fi
        sleep 0.05
    done
    local identity
    case "$runtime" in
        pam)
            identity="$(curl --fail --silent --connect-timeout 1 --max-time 2 \
                "http://127.0.0.1:$PORT/metrics")"
            [[ "$identity" == *"pam_http_requests_total"* ]] || {
                echo "port $PORT is not served by PAM" >&2
                exit 1
            }
            ;;
        frankenphp | frankenphp-match)
            identity="$(curl --silent --show-error --connect-timeout 1 --max-time 2 \
                --head "http://127.0.0.1:$PORT/api/ping")"
            [[ "${identity,,}" == *"server: frankenphp"* ]] || {
                echo "port $PORT is not served by FrankenPHP" >&2
                exit 1
            }
            ;;
        openswoole)
            docker inspect --format '{{.State.Running}}' pam-bench-swoole | grep -qx true || {
                echo "OpenSwoole container exited before readiness" >&2
                exit 1
            }
            ;;
    esac
}

capture_runtime_identity() {
    local runtime="$1"
    curl --fail --silent --show-error --connect-timeout 1 --max-time 2 \
        "http://127.0.0.1:$PORT/api/runtime" >"$RESULTS/runtime.$runtime.json"
    php -r '
        $runtime = $argv[1];
        $data = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
        foreach (["php_version", "zts", "debug", "opcache", "jit_enabled", "sapi"] as $field) {
            if (!array_key_exists($field, $data)) throw new RuntimeException("$runtime identity misses $field");
        }
        if ($data["opcache"] !== true || $data["jit_enabled"] !== true) {
            throw new RuntimeException("$runtime must benchmark with OPcache and JIT enabled");
        }
    ' "$runtime" "$RESULTS/runtime.$runtime.json"
}

stop_local_server() {
    kill -TERM "$SERVER_PID" 2>/dev/null || true
    for _ in $(seq 1 100); do
        if ! kill -0 "$SERVER_PID" 2>/dev/null; then
            wait "$SERVER_PID" 2>/dev/null || true
            SERVER_PID=""
            return
        fi
        sleep 0.05
    done
    kill -KILL "$SERVER_PID" 2>/dev/null || true
    wait "$SERVER_PID" 2>/dev/null || true
    SERVER_PID=""
}

measure_round() {
    local runtime="$1"
    local path="$2"
    local round="$3"
    taskset -c "$LOAD_CPUSET" wrk -t"$THREADS" -c"$CONNECTIONS" -d"$WARMUP_DURATION" \
        "http://127.0.0.1:$PORT$path" >/dev/null
    local output="$RESULTS/$runtime.round-$round.txt"
    taskset -c "$LOAD_CPUSET" wrk -t"$THREADS" -c"$CONNECTIONS" -d"$DURATION" --latency \
        "http://127.0.0.1:$PORT$path" | tee "$output"
    php "$ROOT/benchmarks/octane/parse-wrk.php" "$runtime" "$round" "$output"
    sleep "$COOLDOWN"
}

measure_suite() {
    local runtime="$1"
    local edge_name="$2"
    local scenarios=(uncached blade database large-json edge)
    local paths=(/api/ping /api/blade /api/database /api/large-json /api/cached)
    for round in $(seq 1 "$ROUNDS"); do
        local offset=$(( (round - 1 + WORKERS) % ${#scenarios[@]} ))
        for position in $(seq 0 $((${#scenarios[@]} - 1))); do
            local index=$(( (position + offset) % ${#scenarios[@]} ))
            local scenario="${scenarios[$index]}"
            local name="$runtime-$scenario"
            [[ "$scenario" == "edge" ]] && name="$runtime-$edge_name"
            measure_round "$name" "${paths[$index]}" "$round"
        done
    done
}

benchmark_pam() {
    echo "Benchmarking PAM"
    (
        cd "$OCTANE_FIXTURE"
        # The opt-in cache can exceed ten million requests during the
        # release matrix. Recycling here would benchmark supervisor churn
        # instead of the HTTP/cache implementation, so keep the release
        # evidence below a deliberately unreachable per-run ceiling.
        exec taskset -c "$SERVER_CPUSET" env PAM_RESPONSE_CACHE_PATHS=/api/cached \
            "$PAM_BINARY" start artisan --workers "$WORKERS" --max-requests 1000000000 \
                -- pam:octane --host=127.0.0.1 --port="$PORT"
    ) >"$RESULTS/pam.server.log" 2>&1 &
    SERVER_PID=$!
    wait_ready pam
    capture_runtime_identity pam
    start_sampler pam "$SERVER_PID"
    measure_suite pam edge-cache
    stop_sampler
    stop_local_server
}

# FrankenPHP the way Laravel Octane runs it for its users: `php artisan
# octane:frankenphp`, which starts the image's frankenphp with the Caddyfile
# that laravel/octane ships (src/Commands/stubs/Caddyfile: php_server with
# try_files, compression, FrankenPHP's default thread count).
benchmark_frankenphp() {
    echo "Benchmarking FrankenPHP (php artisan octane:frankenphp)"
    # Octane downloads a frankenphp binary when none is on the PATH; the
    # measured one must be the image's.
    docker run --rm "$FRANKEN_IMAGE" sh -c 'command -v frankenphp && command -v php' >/dev/null || {
        echo "the FrankenPHP image has no frankenphp or php on the PATH" >&2
        exit 1
    }
    docker run --rm --name pam-bench-franken --network host --cpuset-cpus "$SERVER_CPUSET" \
        -v "$ROOT:/workspace" -w /workspace/.pam-octane/tests/Fixtures/laravel \
        -v "$OPCACHE_INI:/usr/local/etc/php/conf.d/99-pam-benchmark.ini:ro" \
        -e APP_ENV=production -e APP_DEBUG=false \
        -e COMPOSER_VENDOR_DIR=/workspace/.pam-octane/vendor \
        "$FRANKEN_IMAGE" php artisan octane:frankenphp --no-interaction \
            --host=127.0.0.1 --port="$PORT" \
            --workers="$WORKERS" --max-requests=1000000000 \
        >"$RESULTS/frankenphp.server.log" 2>&1 &
    SERVER_PID=$!
    wait_ready frankenphp
    [[ ! -e "$OCTANE_FIXTURE/frankenphp" ]] || {
        echo "Octane downloaded its own frankenphp binary" >&2
        exit 1
    }
    capture_runtime_identity frankenphp
    start_sampler frankenphp "container:pam-bench-franken"
    measure_suite frankenphp edge-comparison
    stop_sampler
    docker rm -f pam-bench-franken >/dev/null 2>&1 || true
    wait "$SERVER_PID" || true
    SERVER_PID=""
}

# FrankenPHP with every request sent straight to the worker (`match *`, no
# file lookup per request), as FrankenPHP's performance guide recommends:
# benchmarks/octane/Caddyfile.
benchmark_frankenphp-match() {
    echo "Benchmarking FrankenPHP (worker with match *)"
    docker run --rm --name pam-bench-franken --network host --cpuset-cpus "$SERVER_CPUSET" \
        -v "$ROOT:/workspace" -w /workspace \
        -v "$OPCACHE_INI:/usr/local/etc/php/conf.d/99-pam-benchmark.ini:ro" \
        -e APP_ENV=production -e APP_DEBUG=false \
        -e COMPOSER_VENDOR_DIR=/workspace/.pam-octane/vendor \
        -e PAM_BENCH_PORT="$PORT" -e PAM_BENCH_WORKERS="$WORKERS" \
        -e PAM_BENCH_FRANKEN_THREADS="$FRANKEN_THREADS" \
        -v "$ROOT/benchmarks/octane/Caddyfile:/etc/caddy/Caddyfile:ro" \
        "$FRANKEN_IMAGE" frankenphp run --config /etc/caddy/Caddyfile \
        >"$RESULTS/frankenphp-match.server.log" 2>&1 &
    SERVER_PID=$!
    wait_ready frankenphp-match
    capture_runtime_identity frankenphp-match
    start_sampler frankenphp-match "container:pam-bench-franken"
    measure_suite frankenphp-match edge-comparison
    stop_sampler
    docker rm -f pam-bench-franken >/dev/null 2>&1 || true
    wait "$SERVER_PID" || true
    SERVER_PID=""
}

benchmark_openswoole() {
    echo "Benchmarking OpenSwoole"
    docker run --rm --name pam-bench-swoole --network host --cpuset-cpus "$SERVER_CPUSET" \
        -v "$ROOT:/workspace" -w /workspace/.pam-octane/tests/Fixtures/laravel \
        -v "$OPCACHE_INI:/usr/local/etc/php/conf.d/99-pam-benchmark.ini:ro" \
        -e APP_ENV=production -e APP_DEBUG=false \
        -e COMPOSER_VENDOR_DIR=/workspace/.pam-octane/vendor \
        "$SWOOLE_IMAGE" php artisan octane:start --server=swoole \
            --host=127.0.0.1 --port="$PORT" \
            --workers="$WORKERS" --max-requests=1000000000 \
        >"$RESULTS/openswoole.server.log" 2>&1 &
    SERVER_PID=$!
    wait_ready openswoole
    capture_runtime_identity openswoole
    start_sampler openswoole "container:pam-bench-swoole"
    measure_suite openswoole edge-comparison
    stop_sampler
    docker rm -f pam-bench-swoole >/dev/null 2>&1 || true
    wait "$SERVER_PID" || true
    SERVER_PID=""
}

mkdir -p "$RESULTS"
find "$RESULTS" -maxdepth 1 -type f -delete

if [[ ! -x "$PAM_BINARY" ]]; then
    "$ROOT/scripts/build-c.sh"
fi
source "$ROOT/benchmarks/octane/fixture.sh"
prepare_octane_fixture

if ! docker image inspect "$FRANKEN_IMAGE" >/dev/null 2>&1; then
    docker build --file "$ROOT/benchmarks/octane/Dockerfile.frankenphp" \
        --tag "$FRANKEN_IMAGE" "$ROOT/benchmarks/octane"
fi
# After the images exist, so that metadata.json records their digests.
php "$ROOT/benchmarks/octane/metadata.php" "$RESULTS"

# SCRATCH (push-in/pam-team#1296, never merged): PAM and FrankenPHP (match *)
# on Blade and ping with the server on 1 CPU and on 2 CPUs, in the same job,
# with the server's CPU time per scenario (user+sys of its process tree).
ticks() {
    local root=$1 total=0 pid child queue=("$1")
    while ((${#queue[@]})); do
        pid=${queue[0]}; queue=("${queue[@]:1}")
        total=$((total + $(awk '{print $14 + $15}' "/proc/$pid/stat" 2>/dev/null || echo 0)))
        for child in $(cat /proc/"$pid"/task/*/children 2>/dev/null); do queue+=("$child"); done
    done
    echo "$total"
}
server_root() {
    case "$1" in
        pam) echo "$SERVER_PID" ;;
        *) docker inspect --format '{{.State.Pid}}' pam-bench-franken ;;
    esac
}
TSV="$RESULTS/cpuset.tsv"
printf 'server_cpuset\tround\truntime\troute\trps\tp99\tserver_cores\tcpu_us_per_request\n' >"$TSV"
CLK=$(getconf CLK_TCK)
for cpus in 0 0-1; do
    SERVER_CPUSET=$cpus
    for round in $(seq 1 "$ROUNDS"); do
        for runtime in pam frankenphp-match; do
            case "$runtime" in
                pam)
                    ( cd "$OCTANE_FIXTURE"
                      exec taskset -c "$SERVER_CPUSET" "$PAM_BINARY" start artisan --workers 1 --max-requests 1000000000 \
                          -- pam:octane --host=127.0.0.1 --port="$PORT" ) >"$RESULTS/pam.$cpus.server.log" 2>&1 &
                    SERVER_PID=$! ;;
                *)
                    docker run --rm --name pam-bench-franken --network host --cpuset-cpus "$SERVER_CPUSET" \
                        -v "$ROOT:/workspace" -w /workspace \
                        -v "$OPCACHE_INI:/usr/local/etc/php/conf.d/99-pam-benchmark.ini:ro" \
                        -e APP_ENV=production -e APP_DEBUG=false \
                        -e COMPOSER_VENDOR_DIR=/workspace/.pam-octane/vendor \
                        -e PAM_BENCH_PORT="$PORT" -e PAM_BENCH_WORKERS=1 -e PAM_BENCH_FRANKEN_THREADS=2 \
                        -v "$ROOT/benchmarks/octane/Caddyfile:/etc/caddy/Caddyfile:ro" \
                        "$FRANKEN_IMAGE" frankenphp run --config /etc/caddy/Caddyfile \
                        >"$RESULTS/frankenphp-match.$cpus.server.log" 2>&1 &
                    SERVER_PID=$! ;;
            esac
            wait_ready "$runtime"
            [[ $round == 1 ]] && capture_runtime_identity "$runtime"
            root=$(server_root "$runtime")
            for path in /api/blade /api/ping; do
                taskset -c "$LOAD_CPUSET" wrk -t"$THREADS" -c"$CONNECTIONS" -d"$WARMUP_DURATION" "http://127.0.0.1:$PORT$path" >/dev/null
                out="$RESULTS/$runtime.cpus-$cpus${path//\//_}.round-$round.txt"
                t0=$(ticks "$root"); s0=$(date +%s%N)
                taskset -c "$LOAD_CPUSET" wrk -t"$THREADS" -c"$CONNECTIONS" -d"$DURATION" --latency "http://127.0.0.1:$PORT$path" >"$out"
                t1=$(ticks "$root"); s1=$(date +%s%N)
                rps=$(awk '/Requests\/sec/ {print $2}' "$out"); p99=$(awk '$1 == "99%" {print $2}' "$out")
                cores=$(php -r 'printf("%.3f", ($argv[1] - $argv[2]) / $argv[3] / (($argv[4] - $argv[5]) / 1e9));' "$t1" "$t0" "$CLK" "$s1" "$s0")
                us=$(php -r 'printf("%.1f", $argv[1] / $argv[2] * 1e6);' "$cores" "$rps")
                printf '%s\t%s\t%s\t%s\t%s\t%s\t%s\t%s\n' "$cpus" "$round" "$runtime" "$path" "$rps" "$p99" "$cores" "$us" | tee -a "$TSV"
                sleep "$COOLDOWN"
            done
            if [[ $runtime == pam ]]; then stop_local_server; else docker rm -f pam-bench-franken >/dev/null 2>&1 || true; wait "$SERVER_PID" || true; SERVER_PID=""; fi
        done
    done
done
lscpu >"$RESULTS/lscpu.txt"
