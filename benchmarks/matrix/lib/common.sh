# Shared settings and helpers of benchmarks/matrix (sourced by run.sh).
# shellcheck shell=bash

MATRIX=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)

PAM_BIN=${PAM_BIN:-pam}
FRANKENPHP_BIN=${FRANKENPHP_BIN:-}
PHP_FPM_BIN=${PHP_FPM_BIN:-}
NGINX_BIN=${NGINX_BIN:-}
# shared extensions PHP-FPM loads with -d extension= (a minimal build has PDO as a shared module)
PHP_FPM_EXTENSIONS=${PHP_FPM_EXTENSIONS:-}
# Swoole: the PHP CLI that runs it (swoole.so goes in PHP_CLI_EXTENSIONS)
SWOOLE_PHP_BIN=${SWOOLE_PHP_BIN:-}
# shared extensions the PHP CLI servers (Swoole) load (extension= lines of their php.ini)
PHP_CLI_EXTENSIONS=${PHP_CLI_EXTENSIONS:-$PHP_FPM_EXTENSIONS}
WRK_BIN=${WRK_BIN:-wrk}
# the PHP that runs composer, the seed and the reports: PAM's by default
PHP_BIN=${PHP_BIN:-$PAM_BIN}
# directory with initdb, pg_ctl and postgres, and the libraries they need when
# they are not the system's (an unpacked .deb: its usr/lib/x86_64-linux-gnu)
PG_BIN=${PG_BIN:-}
PG_LIBRARY_PATH=${PG_LIBRARY_PATH:-}

WORKERS=${WORKERS:-4}
CONNECTIONS=${CONNECTIONS:-64}
THREADS=${THREADS:-4}
DURATION=${DURATION:-20s}
WARMUP=${WARMUP:-5s}
ROUNDS=${ROUNDS:-5}
SERVER_CPUS=${SERVER_CPUS:-0-3}
CLIENT_CPUS=${CLIENT_CPUS:-8-11}
PORT=${PORT:-18553}
PG_PORT=${PG_PORT:-15432}
ROUTES=${ROUTES:-/plaintext /json /db /queries?n=20 /fortunes /session /upload}
# sessions /session goes round (one cookie each), opened before timing
SESSIONS=${SESSIONS:-256}
# a round that starts or ends with a higher 1-minute load is marked and left out of the report
MAX_LOAD=${MAX_LOAD:-12}
# seconds a server gets to listen, and then to answer /_runtime
START_TIMEOUT=${START_TIMEOUT:-30}
RESULTS=${RESULTS:-$MATRIX/results}

# shellcheck disable=SC2034 # read by run.sh
ALL_SERVERS="pam frankenphp fpm swoole"

# Composer: COMPOSER_BIN when set, else PAM's own (`pam composer`)
composer_run() {
    if [ -n "${COMPOSER_BIN:-}" ]; then "$COMPOSER_BIN" "$@"; else "$PAM_BIN" composer "$@"; fi
}

die() { echo "matrix: $*" >&2; exit 1; }
note() { echo "matrix: $*" >&2; }
load1() { cut -d' ' -f1 /proc/loadavg; }

# every PID under a PID, the PID included
tree() {
    local pid=$1 child
    echo "$pid"
    # a process that exits between the glob and the read has no children
    for child in $(cat /proc/"$pid"/task/*/children 2>/dev/null || true); do
        tree "$child"
    done
}

# memory of a process tree, in MiB: "<pss> <anon>". PSS counts the pages that
# processes share once. <anon> is the part of it the kernel cannot drop
# (Pss_Anon + Pss_Shmem: heaps, OPcache). The rest is file pages (the binary and
# its libraries), which go in and out of the page cache with the machine's other
# work, so <anon> is the one to compare.
memory_mib() {
    local pid
    for pid in $(tree "$1"); do
        cat /proc/"$pid"/smaps_rollup 2>/dev/null || true
    done | awk '
        $1 == "Pss:" { pss += $2 }
        $1 == "Pss_Anon:" || $1 == "Pss_Shmem:" { anon += $2 }
        END { printf "%.1f %.1f\n", pss / 1024, anon / 1024 }'
}

# waits until something answers on 127.0.0.1:$1, or the process $2 exits, for
# up to START_TIMEOUT seconds
wait_port() {
    local port=$1 pid=$2 _
    for _ in $(seq 1 $((START_TIMEOUT * 10))); do
        if (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then
            return 0
        fi
        kill -0 "$pid" 2>/dev/null || return 1
        sleep 0.1
    done
    return 1
}

# true when nothing listens on 127.0.0.1:$1 (another run of the matrix on the
# same machine would otherwise be measured in place of this one's server)
port_free() {
    ! (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null
}

# starts a command in a session of its own (its PID is the process group), in the background
spawn() {
    setsid "$@" &
}

# stops what spawn() started: TERM to its process group and to every process
# under it (a child that changed group or was reparented too), waits up to 5 s,
# then KILL what is left
stop_tree() {
    local pid=$1 pids _
    [ -n "$pid" ] || return 0
    pids=$(tree "$pid")
    kill -TERM -- "-$pid" 2>/dev/null || true
    # shellcheck disable=SC2086 # one PID per word
    kill -TERM $pids 2>/dev/null || true
    for _ in $(seq 1 50); do
        kill -0 -- "-$pid" 2>/dev/null || break
        sleep 0.1
    done
    kill -KILL -- "-$pid" 2>/dev/null || true
    # shellcheck disable=SC2086
    kill -KILL $pids 2>/dev/null || true
    # spawn() made $pid a session: a process forked while the signals went out
    # (PHP-FPM's master replacing a worker, slower under valgrind) is still in it,
    # even reparented to init. Done when the session stays empty for 1 s.
    local empty=0
    for _ in $(seq 1 100); do
        pids=$(session "$pid")
        if [ -z "$pids" ]; then
            empty=$((empty + 1))
            [ "$empty" -ge 10 ] && break
        else
            empty=0
            # shellcheck disable=SC2086
            kill -KILL $pids 2>/dev/null || true
        fi
        sleep 0.1
    done
    wait "$pid" 2>/dev/null || true
}

# the PIDs whose session is $1 (field 6 of /proc/<pid>/stat, counted after the
# command name in parentheses)
session() {
    local stat
    for stat in /proc/[0-9]*/stat; do
        # a process that exits between the glob and the read is not in the session
        sed 's/^\([0-9]*\) .*) [A-Za-z] [0-9]* [0-9]* \([0-9]*\) .*/\1 \2/' "$stat" 2>/dev/null || true
    done | awk -v sid="$1" '$2 == sid { print $1 }'
}

PG_PID=""
# runs PostgreSQL's programs with PG_LIBRARY_PATH (no other process gets it)
pg_env() {
    env ${PG_LIBRARY_PATH:+LD_LIBRARY_PATH="$PG_LIBRARY_PATH${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"} "$@"
}
start_postgres() {
    [ -n "$PG_BIN" ] || die "PG_BIN is not set (the directory of initdb, pg_ctl and postgres)"
    port_free "$PG_PORT" || die "port $PG_PORT is taken (another run?): set PG_PORT"
    pg_env "$PG_BIN/initdb" -D "$WORK/pg" -U bench --auth=trust -E UTF8 >"$WORK/pg-init.log" 2>&1 \
        || die "initdb failed: $(tail -3 "$WORK/pg-init.log")"
    # the database runs on the client's CPUs: the servers' CPUs are theirs alone
    spawn env ${PG_LIBRARY_PATH:+LD_LIBRARY_PATH="$PG_LIBRARY_PATH${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"} taskset -c "$CLIENT_CPUS" "$PG_BIN/postgres" -D "$WORK/pg" -k "$WORK" -p "$PG_PORT" \
        -c listen_addresses=127.0.0.1 -c max_connections=200 -c shared_buffers=128MB \
        -c fsync=off -c synchronous_commit=off -c full_page_writes=off >"$WORK/pg.log" 2>&1
    PG_PID=$!
    wait_port "$PG_PORT" "$PG_PID" || die "postgres did not start: $(tail -3 "$WORK/pg.log")"
    local _ created=""
    # the port answers before the server accepts sessions: retry for up to 5 s
    for _ in $(seq 1 50); do
        if "$PHP_BIN" -r '$p = new PDO("pgsql:host=127.0.0.1;port=" . $argv[1] . ";dbname=postgres", "bench"); $p->exec("CREATE DATABASE bench");' "$PG_PORT" 2>/dev/null; then
            created=1
            break
        fi
        sleep 0.1
    done
    [ -n "$created" ] || die "cannot create the bench database: $(tail -3 "$WORK/pg.log")"
    "$PHP_BIN" "$MATRIX/apps/shared/seed.php" "pgsql:host=127.0.0.1;port=$PG_PORT;dbname=bench" bench >&2 \
        || die "seeding failed"
}
stop_postgres() { stop_tree "$PG_PID"; PG_PID=""; }
