#!/usr/bin/env bash
# What one request costs a server of the matrix, with one worker:
#
#   benchmarks/matrix/cost.sh <framework> <server>
#
# The same app, routes, database and gate as run.sh, but instead of req/s it
# counts the work a request takes, which does not depend on the load of the
# machine:
#
#   ir        user-space instructions per request of the whole server (every
#             process: nginx and PHP-FPM alike), under callgrind. The server
#             boots once; for each route the counters are zeroed, wrk sends
#             requests for COST_DURATION seconds and the counters are dumped.
#             What the server does with no request (its timers) is measured the
#             same way first and taken out.
#   syscalls  system calls per request (the kernel's share of the cost), under
#             strace -f, counted between the start and the end of each window.
#   rss       with no tool around the server: the memory of its process tree
#             (pss/anon, as run.sh) after RSS_REQUESTS requests of each route,
#             and the CPU time (user + system) those requests took, a check on
#             the other two that does depend on the machine; the /_runtime
#             answer of that worker goes to the .env and through the gate.
#
# Writes results/cost/<stamp>.<framework>.<server>.{csv,env,functions.txt}:
# one line per number, the binaries and settings, and the functions with the
# most instructions per request of every window. cost-report.php makes the
# table out of any number of those CSVs.
# shellcheck source-path=SCRIPTDIR
set -Eeuo pipefail
# set -e ends the run without a word: say where
trap 'echo "cost.sh: line $LINENO: \"$BASH_COMMAND\" failed (exit $?)" >&2' ERR

# shellcheck source=lib/common.sh
. "$(dirname "$0")/lib/common.sh"
# shellcheck source=lib/servers.sh
. "$MATRIX/lib/servers.sh"
# shellcheck source=lib/routes.sh
. "$MATRIX/lib/routes.sh"

VALGRIND_BIN=${VALGRIND_BIN:-valgrind}
CALLGRIND_CONTROL=${CALLGRIND_CONTROL:-$(dirname "$(command -v "$VALGRIND_BIN" || echo valgrind)")/callgrind_control}
STRACE_BIN=${STRACE_BIN:-strace}
PYTHON=${PYTHON:-python3}
COST_MODES=${COST_MODES:-rss ir syscalls}
COST_DURATION=${COST_DURATION:-10}
COST_WARMUP=${COST_WARMUP:-5}
REPEATS=${REPEATS:-2}
# ir: at most MAX_WINDOWS windows a route to get REPEATS in a row within STEADY (1%) of their mean
MAX_WINDOWS=${MAX_WINDOWS:-8}
STEADY=${STEADY:-0.01}
RSS_REQUESTS=${RSS_REQUESTS:-10000}
COST_CONNECTIONS=${COST_CONNECTIONS:-8}
SESSIONS=${SESSIONS:-64}
# a server under valgrind boots tens of times slower
START_TIMEOUT=${START_TIMEOUT:-300}
# shellcheck disable=SC2034 # read by start_server
WORKERS=1
COST=$MATRIX/lib/cost.py

usage() { echo "usage: $0 <framework> <server>" >&2; exit 2; }
[ $# -eq 2 ] || usage
framework=$1 server=$2
app="$MATRIX/apps/$framework"
[ -d "$app" ] && [ "$framework" != shared ] || die "no app '$framework' in $MATRIX/apps"
case " $ALL_SERVERS " in *" $server "*) ;; *) die "unknown server '$server' (one of: $ALL_SERVERS)" ;; esac
bin=$(server_binary "$server")
[ -n "$bin" ] || die "$server: its binary is not set (see README.md)"
command -v "$bin" >/dev/null || die "$server: cannot run '$bin'"
if [ "$server" = fpm ]; then
    command -v "$NGINX_BIN" >/dev/null || die "fpm: cannot run nginx ('$NGINX_BIN')"
fi
for mode in $COST_MODES; do
    case $mode in
        rss) ;;
        ir) command -v "$VALGRIND_BIN" >/dev/null && [ -x "$CALLGRIND_CONTROL" ] \
            || die "ir needs valgrind ('$VALGRIND_BIN') and callgrind_control ('$CALLGRIND_CONTROL')" ;;
        syscalls) command -v "$STRACE_BIN" >/dev/null || die "syscalls needs strace ('$STRACE_BIN')" ;;
        *) die "unknown mode '$mode' (rss, ir, syscalls)" ;;
    esac
done
for tool in "$WRK_BIN" "$PHP_BIN" "$PYTHON" taskset; do
    command -v "$tool" >/dev/null || die "cannot run '$tool'"
done

WORK=$(mktemp -d)
SERVER=""
cleanup() {
    local pid
    stop_tree "$SERVER"
    stop_postgres
    for pid in $(tree $$); do
        [ "$pid" = $$ ] || kill -TERM "$pid" 2>/dev/null || true
    done
    # last resort: every server of this run has $WORK in its arguments (its
    # config, valgrind's vgdb prefix); one that left the session (an FPM worker
    # under valgrind was found reparented to init after a cell) dies here
    for pid in $(pgrep -u "$(id -u)" -f -- "$WORK/" 2>/dev/null || true); do
        [ "$pid" = $$ ] && continue
        echo "cost.sh: killing a leftover process of this run: $(tr '\0' ' ' <"/proc/$pid/cmdline" 2>/dev/null | cut -c1-160)" >&2
        kill -KILL "$pid" 2>/dev/null || true
    done
    rm -rf "$WORK"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

mkdir -p "$RESULTS/cost"
stamp=$(date -u +%Y%m%dT%H%M%SZ)
base="$RESULTS/cost/$stamp.$framework.$server"
csv=$base.csv env_file=$base.env functions=$base.functions.txt
echo "framework,server,route,metric,repeat,requests,value,note" >"$csv"
: >"$functions"
row() { echo "$framework,$server,\"$1\",$2,$3,$4,$5,\"${6:-}\"" >>"$csv"; }

{
    echo "date: $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "command: benchmarks/matrix/cost.sh $*"
    echo "machine: $(uname -srm); $(grep -m1 'model name' /proc/cpuinfo | cut -d: -f2- | sed 's/^ //'); $(nproc) CPUs"
    echo "pam commit: $(git -C "$MATRIX" rev-parse HEAD 2>/dev/null || echo unknown)"
    echo "workers: 1; connections: $COST_CONNECTIONS; wrk threads: 1; window: ${COST_DURATION}s; warm-up: ${COST_WARMUP}s; repeats: $REPEATS; rss after: $RSS_REQUESTS requests a route"
    echo "modes: $COST_MODES; routes: $ROUTES; sessions for /session: $SESSIONS"
    echo "$server: $(server_version "$server")"
    echo "wrk: $({ "$WRK_BIN" -v 2>&1 || true; } | head -1)"
    [[ " $COST_MODES " == *" ir "* ]] && echo "valgrind: $("$VALGRIND_BIN" --version 2>&1)"
    [[ " $COST_MODES " == *" syscalls "* ]] && echo "strace: $("$STRACE_BIN" -V 2>&1 | head -1)"
} >"$env_file"

start_postgres
BENCH_DSN="pgsql:host=127.0.0.1;port=$PG_PORT;dbname=bench"
export BENCH_DSN
make_upload_body "$WORK/upload.json"
export BODY_FILE=$UPLOAD_BODY
# pam under callgrind: the first request of a route can outlast the 30 s hard
# request deadline (Laravel's first /session took 157 s), and the 504 replaces
# the worker being profiled. pam-octane reads PAM_REQUEST_TIMEOUT_MS when the
# app caches its config (setup.sh), so it is set before the install and holds
# for the cell's other modes too, where no request comes near 30 s.
if [ "$server" = pam ] && [[ " $COST_MODES " == *" ir "* ]]; then
    export PAM_REQUEST_TIMEOUT_MS=600000
    echo "pam: PAM_REQUEST_TIMEOUT_MS=$PAM_REQUEST_TIMEOUT_MS (read by pam-octane)" >>"$env_file"
fi
install_app "$app"
port=$((PORT + 1))

# wrk -t1 for $1 seconds on $route: prints "<requests> <socket errors + non-2xx>"
load() {
    local lua script=() out
    lua=$(route_script "$route")
    [ -n "$lua" ] && script=(-s "$lua")
    out=$(BENCH_COOKIES="$WORK/cookies.$server" BENCH_THREADS=1 taskset -c "$CLIENT_CPUS" \
        "$WRK_BIN" -t1 -c"$COST_CONNECTIONS" -d"$1s" --timeout 60s "${script[@]}" "http://127.0.0.1:$port$route" 2>&1) \
        || { echo "wrk failed: $out" >&2; return 1; }
    awk '
        /requests in/ { n = $1 }
        /Socket errors:/ { gsub(/,/, ""); bad += $4 + $6 + $8 + $10 }
        /Non-2xx or 3xx responses:/ { bad += $5 }
        END { printf "%d %d\n", n, bad }
    ' <<<"$out"
}

# boots the server under $SERVER_WRAP; the routes it answers wrong are left in
# $WORK/na.<route> with the reason (the rss boot decides, the others skip them)
boot() {
    start_server "$server" "$app" "$port" || die "$server did not start (mode $1)"
    SERVER=$SERVER_PID
    if [[ " $ROUTES " == *" /session "* ]] && ! na /session \
        && ! open_sessions "$server" "$port" 2>"$WORK/session.err"; then
        # the route is left out of this mode and the ones after it, with the reason
        { [ "$1" = rss ] || echo "under $1:"; cat "$WORK/session.err"; } >"$WORK/na./session"
        [ "$1" = rss ] || echo "n/a $framework $server /session: $(na_reason /session)" >>"$env_file"
    fi
}
halt() {
    stop_tree "$SERVER"
    # a process left over would keep running (under valgrind, for hours)
    [ -z "$(session "$SERVER")" ] || die "a process of $server outlived its stop: $(session "$SERVER" | tr '\n' ' ')"
    SERVER=""
}
# user + system CPU time of the server's process tree so far, in clock ticks
cpu_ticks() {
    local pid
    for pid in $(tree "$1"); do
        # fields 14 and 15 of /proc/<pid>/stat, counted after the command name in parentheses
        sed 's/^.*) //' /proc/"$pid"/stat 2>/dev/null || true
    done | awk '{ t += $12 + $13 } END { print t + 0 }'
}
na() { [ -f "$WORK/na.$1" ]; }
# the reason a route is n/a, on one line and without double quotes (the CSV quotes it)
na_reason() { tr '\n"' ' \047' <"$WORK/na.$1" | sed 's/ *$//'; }
mkdir -p "$WORK/na."

for mode in $COST_MODES; do
    note "$framework $server: $mode"
    run="$WORK/run/$server"
    case $mode in
        rss)
            SERVER_WRAP=()
            boot rss
            curl -s "http://127.0.0.1:$port/_runtime" >"$WORK/runtime.json"
            echo "runtime $framework $server: $(cat "$WORK/runtime.json")" >>"$env_file"
            "$PHP_BIN" "$MATRIX/gate.php" --ini="$MATRIX/conf/php.ini" "$server=$WORK/runtime.json" 2>>"$env_file" \
                || die "the gate refused $server (OPcache/JIT settings differ from conf/php.ini, see $env_file)"
            for route in $ROUTES; do
                if ! na "$route" && ! check_route "$server" "$port" "$route" >/dev/null 2>"$WORK/na.$route.tmp"; then
                    mv "$WORK/na.$route.tmp" "$WORK/na.$route"
                fi
                rm -f "$WORK/na.$route.tmp"
                if na "$route"; then
                    reason=$(na_reason "$route")
                    row "$route" na 0 0 "" "$reason"
                    echo "n/a $framework $server $route: $reason" >>"$env_file"
                    continue
                fi
                total=0 bad=0 ticks=$(cpu_ticks "$SERVER")
                while [ "$total" -lt "$RSS_REQUESTS" ]; do
                    read -r n b < <(load 2)
                    total=$((total + n)) bad=$((bad + b))
                done
                ticks=$(($(cpu_ticks "$SERVER") - ticks))
                read -r pss anon < <(memory_mib "$SERVER")
                note=$([ "$bad" -eq 0 ] || echo "$bad errors")
                row "$route" cpu_us_per_req 1 "$total" "$(awk -v t="$ticks" -v hz="$(getconf CLK_TCK)" -v n="$total" 'BEGIN { printf "%.1f", t * 1e6 / hz / n }')" "$note"
                row "$route" pss_mib 1 "$total" "$pss" "$note"
                row "$route" anon_mib 1 "$total" "$anon"
            done
            halt
            ;;
        ir)
            rm -rf "$run.cg" && mkdir -p "$run.cg"
            # Go under callgrind: valgrind aborts on the signals of Go's asynchronous
            # preemption, and runs one thread at a time, so with more than one P the
            # scheduler's spinning threads fill the window. Both settings only take
            # instructions away from FrankenPHP's count.
            go=()
            [ "$server" = frankenphp ] && go=(env GOMAXPROCS=1 GODEBUG=asyncpreemptoff=1)
            # pam under callgrind: a pause of a few hundred milliseconds (the GC, a
            # tracing JIT compile) becomes tens of seconds without a worker heartbeat,
            # and the master replaces the worker for the hard request deadline; the
            # replacement, booting the framework under valgrind, misses the startup
            # timeout. Neither option runs any code on the request path.
            # shellcheck disable=SC2034 # read by start_server
            [ "$server" = pam ] && PAM_START_ARGS=(--watchdog-grace 600000 --startup-timeout 600000)
            # VALGRIND_EXTRA: more valgrind options for every server (--fair-sched=yes
            # to rule valgrind's unfair thread lock out of a stall); written to the .env.
            read -r -a vg_extra <<<"${VALGRIND_EXTRA:-}"
            # shellcheck disable=SC2034 # read by start_server
            SERVER_WRAP=("${go[@]}" "$VALGRIND_BIN" --tool=callgrind --trace-children=yes --smc-check=all-non-file
                "${vg_extra[@]}"
                --vgdb-prefix="$run.cg/vgdb" --callgrind-out-file="$run.cg/cg.%p" --log-file="$run.cg/valgrind.%p.log")
            boot ir
            [ ${#vg_extra[@]} -eq 0 ] || echo "ir: valgrind with ${vg_extra[*]}" >>"$env_file"
            [ ${#go[@]} -eq 0 ] || echo "ir: frankenphp under callgrind with ${go[*]:1}" >>"$env_file"
            [ ${#PAM_START_ARGS[@]} -eq 0 ] || echo "ir: pam start under callgrind with ${PAM_START_ARGS[*]}" >>"$env_file"
            ir_start_args=("${PAM_START_ARGS[@]}")
            PAM_START_ARGS=()
            # IR_BOOT_PER_ROUTE=1: a fresh server for every route, for a server whose
            # tree under callgrind outgrows the sandbox's memory.high within a cell
            # (Laravel on pam, ~44 MB a request); written to the .env
            [ "${IR_BOOT_PER_ROUTE:-0}" = 1 ] && echo "ir: a server booted for every route (IR_BOOT_PER_ROUTE=1)" >>"$env_file"
            # every process of the server (the forked ones too) is reached through
            # this run's own vgdb prefix, never another valgrind of the machine; a
            # dump writes cg.<pid>.<k> for each, and the files a dump added are the
            # window's. A process that lost its environment (PHP-FPM's workers: the
            # master rewrites environ for their titles) names its vgdb FIFOs after
            # user "???", which vgdb looks for only with no USER and LOGNAME: so
            # twice, each process answering in one of the two.
            control() {
                "$CALLGRIND_CONTROL" --vgdb-prefix="$run.cg/vgdb" "$1" >/dev/null 2>&1 || true
                env -u USER -u LOGNAME "$CALLGRIND_CONTROL" --vgdb-prefix="$run.cg/vgdb" "$1" >/dev/null 2>&1 || true
            }
            profiles() { find "$run.cg" -maxdepth 1 -name 'cg.*.*' -printf '%f\n' | sort; }
            dump() {
                local before
                before=$(profiles)
                control --dump
                comm -13 <(echo "$before") <(profiles) | sed "s#^#$run.cg/#" >"$WORK/dumps"
                [ -s "$WORK/dumps" ] || die "callgrind_control dumped no profile (see $run.cg/valgrind.*.log)"
            }
            # memory of the profiled tree after each window: valgrind grows with every
            # trace the JIT compiles, and a sandbox's cgroup memory.high throttles the
            # whole tree (page faults sleep in reclaim) instead of killing it
            cgroup=/sys/fs/cgroup$(cut -d: -f3 /proc/self/cgroup 2>/dev/null)
            memline() {
                local pid rss=0 swap=0 kb
                for pid in $(session "$SERVER"); do
                    kb=$(awk '$1 == "VmRSS:" { print $2 }' "/proc/$pid/status" 2>/dev/null) && rss=$((rss + ${kb:-0}))
                    kb=$(awk '$1 == "VmSwap:" { print $2 }' "/proc/$pid/status" 2>/dev/null) && swap=$((swap + ${kb:-0}))
                done
                echo "$1 rss_mib=$((rss / 1024)) swap_mib=$((swap / 1024)) cgroup_mib=$(($(cat "$cgroup/memory.current" 2>/dev/null || echo 0) / 1048576)) cgroup_high=$(cat "$cgroup/memory.high" 2>/dev/null || echo ?) high_events=$(awk '$1 == "high" { print $2 }' "$cgroup/memory.events" 2>/dev/null)"
            }
            control --zero
            t0=$(date +%s.%N)
            sleep "$COST_DURATION"
            dump
            mapfile -t files <"$WORK/dumps"
            idle=$("$PYTHON" -I "$COST" rate "$t0" "$(date +%s.%N)" "${files[@]}")
            rm -f "${files[@]}"
            row "" idle_ir_per_s 1 0 "$idle"
            memline "booted" >>"$base.mem.txt"
            first=1
            for route in $ROUTES; do
                na "$route" && { row "$route" na 0 0 "" "$(na_reason "$route")"; continue; }
                if [ "${IR_BOOT_PER_ROUTE:-0}" = 1 ] && [ "$first" -eq 0 ]; then
                    halt
                    PAM_START_ARGS=("${ir_start_args[@]}")
                    boot ir
                    PAM_START_ARGS=()
                    memline "$route booted" >>"$base.mem.txt"
                fi
                first=0
                load "$COST_WARMUP" >/dev/null
                # the JIT keeps compiling for a while (slower under valgrind): windows
                # follow one another until the last REPEATS are within STEADY of their mean
                i=0 steady=""
                while [ "$i" -lt "$MAX_WINDOWS" ]; do
                    i=$((i + 1))
                    control --zero
                    t0=$(date +%s.%N)
                    read -r n bad < <(load "$COST_DURATION")
                    dump
                    t1=$(date +%s.%N)
                    memline "$route window $i" >>"$base.mem.txt"
                    if [ "$n" -eq 0 ]; then
                        # what the server ran in a window that answered nothing
                        mapfile -t files <"$WORK/dumps"
                        "$PYTHON" -I "$COST" ir 1 "$idle" "$t0" "$t1" "${files[@]}" >"$base.stall.txt" 3>&1 || true
                        {
                            # and where each of its threads waits (no ptrace needed)
                            for pid in $(session "$SERVER"); do
                                for task in /proc/"$pid"/task/*; do
                                    echo "$pid/${task##*/} $(cut -d' ' -f3 "$task/stat" 2>/dev/null) wchan=$(cat "$task/wchan" 2>/dev/null) syscall=$(cut -d' ' -f1-3 "$task/syscall" 2>/dev/null) $(tr '\0' ' ' <"/proc/$pid/cmdline" 2>/dev/null | cut -c1-80)"
                                done
                            done
                            # throttled by the cgroup: high_events grew in the window
                            tail -n 2 "$base.mem.txt"
                            # a stall ends, a hang does not: one more request, two minutes to answer
                            echo "after the window: $(curl -s -m 120 -o /dev/null -w '%{http_code} in %{time_total}s' "http://127.0.0.1:$port$route" 2>&1 || true)"
                        } >>"$base.stall.txt"
                        trend=$(for w in $(seq 1 $((i - 1))); do awk '$1 == "ir_per_req" { printf "%s ", $2 }' "$WORK/ir.$w"; done)
                    fi
                    [ "$n" -gt 0 ] || die "$route: no request answered in window $i (Ir a request of the windows before: $trend; profile of this one in $base.stall.txt) (${COST_DURATION}s, $bad errors); server log: $(tail -n 20 "$run/server.log" 2>/dev/null | tr '\n' ' '); valgrind: $(tail -n 3 "$run".cg/valgrind.*.log 2>/dev/null | tr '\n' ' ')"
                    mapfile -t files <"$WORK/dumps"
                    "$PYTHON" -I "$COST" ir "$n" "$idle" "$t0" "$t1" "${files[@]}" 3>"$WORK/fn.$i" >"$WORK/ir.$i"
                    # below 0: the idle rate taken after the boot was not idle (a
                    # request still running), or a profiled process was replaced
                    awk '$1 == "ir_per_req" && $2 < 0 { exit 1 }' "$WORK/ir.$i" \
                        || die "$route: window $i gives a negative Ir a request ($(awk '$1 == "ir_per_req" { print $2 }' "$WORK/ir.$i"); idle $idle Ir/s): the idle window after the boot was not idle, or the server replaced a profiled process; server log: $(tail -n 5 "$run/server.log" 2>/dev/null | tr '\n' ' ')"
                    # a profile takes megabytes: what is kept of it is in fn.<i>
                    rm -f "${files[@]}"
                    echo "$n $bad" >"$WORK/n.$i"
                    mapfile -t last < <(for w in $(seq $((i - REPEATS + 1)) "$i"); do
                        [ "$w" -ge 1 ] && awk '$1 == "ir_per_req" { print $2 }' "$WORK/ir.$w"; done)
                    if [ "$i" -ge "$REPEATS" ] && "$PYTHON" -I "$COST" steady "$STEADY" "${last[@]}"; then
                        steady=1
                        break
                    fi
                done
                first=$((i - REPEATS + 1))
                [ "$first" -ge 1 ] || first=1
                repeat=0
                for w in $(seq "$first" "$i"); do
                    repeat=$((repeat + 1))
                    read -r n bad <"$WORK/n.$w"
                    note=""
                    [ "$bad" -eq 0 ] || note="$bad errors"
                    [ -n "$steady" ] || note="${note:+$note; }not steady after $i windows"
                    echo "== $framework $server $route repeat $repeat (window $w of $i): $n requests" >>"$functions"
                    cat "$WORK/fn.$w" >>"$functions"
                    while read -r metric value; do
                        row "$route" "$metric" "$repeat" "$n" "$value" "$note"
                    done <"$WORK/ir.$w"
                done
            done
            halt
            ;;
        syscalls)
            rm -f "$WORK/buckets" "$WORK/windows" "$WORK/strace.fifo"
            # strace's log goes through a FIFO straight into a count of calls a
            # millisecond, read here: outside the server's session, which halt kills
            mkfifo "$WORK/strace.fifo"
            "$PYTHON" -I "$COST" buckets "$WORK/buckets" <"$WORK/strace.fifo" &
            counter=$!
            # shellcheck disable=SC2034 # read by start_server
            SERVER_WRAP=("$STRACE_BIN" -f -qq -ttt -o "$WORK/strace.fifo")
            boot syscalls
            for route in $ROUTES; do
                na "$route" && { row "$route" na 0 0 "" "$(na_reason "$route")"; continue; }
                load "$COST_WARMUP" >/dev/null
                for repeat in $(seq 1 "$REPEATS"); do
                    t0=$(date +%s.%N)
                    read -r n bad < <(load "$COST_DURATION")
                    echo "$route $repeat $n $bad $t0 $(date +%s.%N)" >>"$WORK/windows"
                done
            done
            # strace writes its last lines when the server is gone, the counter its count when the log ends
            halt
            wait "$counter" || die "the count of strace's log failed"
            while read -r route repeat n bad t0 t1; do
                row "$route" syscalls_per_req "$repeat" "$n" \
                    "$("$PYTHON" -I "$COST" syscalls "$n" "$t0" "$t1" "$WORK/buckets")" \
                    "$([ "$bad" -eq 0 ] || echo "$bad errors")"
            done <"$WORK/windows"
            ;;
    esac
done

note "results: $csv"
"$PHP_BIN" "$MATRIX/cost-report.php" "$csv"
