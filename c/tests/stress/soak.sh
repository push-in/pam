#!/usr/bin/env bash
# Soak: SOAK_REQUESTS (default 2,000,000) requests of a handler mix through
# wrk segments of at most 30 s, sampling RSS, fds, PHP memory and the probe
# counters every SAMPLE_S seconds. Pass: no errors, RSS and fds plateau.
#   STRESS_BIN defaults to build-probe (release flags + probe): ASan's
#   quarantine would hide the RSS trend.
set -u
STRESS_BIN=${STRESS_BIN:-$(cd "$(dirname "$0")/../.." && pwd)/build-probe/bin/pam}
. "$(dirname "$0")/lib.sh"
target=${SOAK_REQUESTS:-2000000}
segment_s=${SOAK_SEGMENT_S:-30}
max_total_s=${SOAK_MAX_S:-1200}
sample_s=${SAMPLE_S:-2}
export PAMC_PROBE_FILE=$STRESS_OUT/probe
start_server || exit 1
samples=$STRESS_OUT/soak-samples.csv
echo "t_s,requests,rss_kb,fds,php_memory,connections,live,timers,watches,deferred,releases" > "$samples"

sample() { # $1 = requests done so far
    # the probe creates its file at startup; without it SIGUSR2 would kill the server
    [ -e "$PAMC_PROBE_FILE" ] && kill -USR2 "$SERVER_PID" 2>/dev/null && sleep 0.05
    local probe mem
    probe=$(tail -n1 "$PAMC_PROBE_FILE" 2>/dev/null)
    mem=$(curl -s --max-time 2 "http://127.0.0.1:$SERVER_PORT/mem" | sed -n 's/.*"memory":\([0-9]*\).*/\1/p')
    get() { echo "$probe" | tr ' ' '\n' | sed -n "s/^$1=//p"; }
    echo "$(( $(date +%s) - t0 )),$1,$(rss_kb "$SERVER_PID"),$(fd_count "$SERVER_PID"),${mem:-0},$(get connections),$(get live),$(get timers),$(get watches),$(get deferred),$(get releases)" >> "$samples"
}

t0=$(date +%s)
sample 0
done_requests=0; errors=0; segments=0
fd_idle0=$(fd_count "$SERVER_PID")
while [ "$done_requests" -lt "$target" ] && [ $(( $(date +%s) - t0 )) -lt "$max_total_s" ]; do
    segments=$((segments + 1))
    out=$STRESS_OUT/wrk.$segments.txt
    nice -n 10 wrk -t2 -c64 -d"${segment_s}s" --latency -s "$STRESS_DIR/soak.lua" "http://127.0.0.1:$SERVER_PORT/" > "$out" 2>&1 &
    wrk_pid=$!
    while kill -0 "$wrk_pid" 2>/dev/null; do
        sleep "$sample_s"
        sample "$done_requests"
    done
    wait "$wrk_pid"
    n=$(sed -n 's/^ *\([0-9]*\) requests in.*/\1/p' "$out")
    non2xx=$(sed -n 's/^ *Non-2xx or 3xx responses: *\([0-9]*\).*/\1/p' "$out")
    sockerr=$(sed -n 's/^ *Socket errors: connect \([0-9]*\), read \([0-9]*\), write \([0-9]*\), timeout \([0-9]*\).*/\1+\2+\3+\4/p' "$out")
    done_requests=$((done_requests + ${n:-0}))
    errors=$((errors + ${non2xx:-0} + ${sockerr:-0}))
    echo "segment $segments: requests=${n:-0} rps=$(sed -n 's/^Requests\/sec: *//p' "$out") non2xx=${non2xx:-0} socket_errors=${sockerr:-0} total=$done_requests"
    sample "$done_requests"
done
sleep 2
sample "$done_requests"
fd_idle1=$(fd_count "$SERVER_PID")
alive=yes; server_alive || alive=no
stop_server
reports=$(sanitizer_reports)
python3 -I - "$samples" "$done_requests" "$target" "$errors" "$fd_idle0" "$fd_idle1" "$alive" "$SERVER_EXIT" "$reports" <<'PY'
import csv, sys
path, done, target, errors, fd0, fd1, alive, exit_code, reports = sys.argv[1:]
rows = [r for r in csv.DictReader(open(path))]
for r in rows:
    for k in r:
        r[k] = int(r[k] or 0)
warm = rows[len(rows) // 4:]  # after warmup
# PHP memory is only comparable between samples in the same state: under load
# it follows the requests in flight (noise), idle it is the retained memory.
# A leak shows as idle growth (the idle samples sit between wrk rounds); the
# loaded slope only counts on runs long enough to average the noise out.
loaded = [r for r in warm if r["connections"] > 0] or warm
idle = [r for r in rows[1:] if r["connections"] == 0 and r["live"] == 0]
def slope(key, sample=None):
    sample = warm if sample is None else sample
    xs = [r["t_s"] for r in sample]; ys = [r[key] for r in sample]
    n = len(xs); mx = sum(xs) / n; my = sum(ys) / n
    var = sum((x - mx) ** 2 for x in xs) or 1
    return sum((x - mx) * (y - my) for x, y in zip(xs, ys)) / var * 60  # per minute
rss = [r["rss_kb"] for r in rows]
warm_rss = [r["rss_kb"] for r in warm]
growth_after_warmup = warm_rss[-1] - warm_rss[0]
rss_slope = slope("rss_kb")
mem_slope = slope("php_memory", loaded)
idle_mem_growth = idle[-1]["php_memory"] - idle[0]["php_memory"] if len(idle) >= 2 else 0
fd_max = max(r["fds"] for r in rows)
live_max = max(r["live"] for r in rows)
ok = (int(done) >= int(target) and int(errors) == 0 and alive == "yes" and exit_code == "0" and reports == "0"
      and growth_after_warmup < 4096 and rss_slope < 1024 and int(fd1) <= int(fd0) and idle_mem_growth < 64 * 1024
      and (loaded[-1]["t_s"] - loaded[0]["t_s"] < 300 or abs(mem_slope) < 64 * 1024))
print(f"{'PASS' if ok else 'FAIL'} soak requests={done} errors={errors} samples={len(rows)} "
      f"rss_kb=start {rss[0]} warm {warm_rss[0]} end {rss[-1]} peak {max(rss)} growth_after_warmup_kb={growth_after_warmup} "
      f"rss_slope_kb_per_min={rss_slope:.0f} php_memory_slope_b_per_min={mem_slope:.0f} idle_php_memory_growth_b={idle_mem_growth} "
      f"fds idle {fd0}->{fd1} peak {fd_max} live_max={live_max} timers_end={rows[-1]['timers']} "
      f"server_alive={alive} exit={exit_code} sanitizer_reports={reports}")
sys.exit(0 if ok else 1)
PY
