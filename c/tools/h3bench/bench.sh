#!/usr/bin/env bash
# HTTP/3 benchmark of pam binaries (e.g. Rust vs C): h2load --h3 from the
# pam-h2load-h3:local image (tests/e2e/docker/h2load-h3.Dockerfile), host
# network, alternating order per round; server pinned to SERVER_CPUS, client
# to CLIENT_CPUS. Saturation runs (req/s) and fixed-rate runs (*-at*: p50/p99
# at the same load). Run it through the heavy runner.
#   c/tools/h3bench/bench.sh ROUNDS c=c/build-pgo/pam-run rust=$(command -v pam)
#   python3 -I c/tools/h3bench/table.py $WORK/results.txt
set -u
HERE=$(cd "$(dirname "$0")" && pwd)
B=${WORK:-$(mktemp -d "${TMPDIR:-/tmp}/pam-h3bench.XXXXXX")}
mkdir -p "$B/app"
cp "$HERE/server.php" "$B/app/server.php"
[ -f "$B/app/cert.pem" ] || openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -days 3 \
    -subj /CN=localhost -addext subjectAltName=DNS:localhost,IP:127.0.0.1 \
    -keyout "$B/app/key.pem" -out "$B/app/cert.pem" > /dev/null 2>&1
echo "results: $B/results.txt" >&2
ROUNDS=$1; shift
PORT=${PORT:-19443}
out=$B/results.txt
rss_tree() { # pid -> KB (VmRSS of the process tree)
    local total=0 p
    for p in $1 $(pgrep -P "$1"); do
        total=$((total + $(awk '/VmRSS/ {print $2}' /proc/$p/status 2>/dev/null || echo 0)))
    done
    echo $total
}
h2() { docker run --rm --user "$(id -u):$(id -g)" --network host --cpuset-cpus=${CLIENT_CPUS:-6-9} --cpus=4 --cpu-shares=256 --memory=1g -v "$B/logs:/logs" pam-h2load-h3:local "$@"; }
mkdir -p "$B/logs"
scenarios=("small-c16-m8:/:-t4_-c16_-m8_-n100000" "json-c64-m1:/json:-t4_-c64_-m1_-n50000" "64k-c8-m4:/64k:-t4_-c8_-m4_-n10000" "small-at40k:/:-t4_-c16_-m8_--rps=2500_-n80000" "json-at8k:/json:-t4_-c64_-m1_--rps=125_-n16000" "64k-at8k:/64k:-t4_-c8_-m4_--rps=1000_-n16000")
[ -n "${SCENARIOS:-}" ] && read -r -a scenarios <<< "$SCENARIOS"
out=${OUT:-$out}
for r in $(seq 1 "$ROUNDS"); do
    specs=("$@")
    [ $((r % 2)) = 0 ] && specs=($(printf '%s\n' "$@" | tac))
    for spec in "${specs[@]}"; do
        label=${spec%%=*}; bin=${spec#*=}
        (cd "$B/app" && exec env PAM_PORT=$PORT taskset -c ${SERVER_CPUS:-2-5} "$bin" server.php > "$B/logs/server-$label.log" 2>&1 < /dev/null) &
        pid=$!
        ok=0
        for i in $(seq 1 100); do
            if curl -sk "https://127.0.0.1:$PORT/" > /dev/null 2>&1; then ok=1; break; fi
            sleep 0.1
        done
        [ $ok = 1 ] || { echo "$label failed to start"; kill "$pid"; wait "$pid"; continue; }
        sleep 0.3
        idle=$(rss_tree $pid)
        for sc in "${scenarios[@]}"; do
            name=${sc%%:*}; rest=${sc#*:}; path=${rest%%:*}; args=${rest#*:}; args=${args//_/ }
            h2 --h3 -c4 -m4 -n2000 "https://127.0.0.1:$PORT$path" > /dev/null 2>&1 # warm-up
            rm -f "$B/logs/req.log"
            res=$(h2 --h3 $args --log-file=/logs/req.log "https://127.0.0.1:$PORT$path" 2>&1)
            rps=$(awk '/^finished in/ {gsub(",","",$4); print $4}' <<< "$res")
            fails=$(awk '/^requests:/ {for (i=1;i<=NF;i++) if ($(i+1) ~ /^failed/) print $i}' <<< "$res")
            lat=$(python3 -I - "$B/logs/req.log" <<'PY'
import sys
d=sorted(int(l.split('\t')[2]) for l in open(sys.argv[1]) if l.strip())
print('%.3f %.3f' % (d[len(d)//2]/1000, d[min(len(d)-1, int(len(d)*0.99))]/1000) if d else 'nan nan')
PY
)
            echo "r$r $label $name rps=$rps p50ms=${lat% *} p99ms=${lat#* } fail=${fails:-?} rss_kb=$(rss_tree $pid) idle_kb=$idle" | tee -a "$out"
        done
        kill "$pid"; wait "$pid" 2>/dev/null
        sleep 0.5
    done
done
