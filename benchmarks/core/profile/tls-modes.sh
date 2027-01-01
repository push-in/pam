#!/usr/bin/env bash
# PAM's TLS modes on the same CPUs (SERVER_CPUS, 3 of them by default):
#
#   relay      1 worker and 2 helper threads that run the handshakes and the
#              record crypto; the worker reads plaintext from a socketpair
#              (PAM_TLS_THREADS=2 PAM_TLS_OFFLOAD=connection)
#   handshake  1 worker and 2 helper threads that run only the handshakes; the
#              worker takes the socket and its SSL after it (PAM_TLS_OFFLOAD=handshake)
#   inline     one worker per CPU, each doing its own TLS (PAM_TLS_THREADS=0)
#
#   benchmarks/core/profile/tls-modes.sh [mode...]     default: all three
#
# ROUNDS (3) rounds, the modes interleaved in an order that rotates from round
# to round, each a `run.sh $SERVER` over https (pam-cache by default; pam runs
# every request through PHP) with one round of its own
# (keep-alive sets, then HANDSHAKES). The CSVs land in
# CORE_RESULTS/tls-modes/<stamp>/<mode>.<round>.csv and the script prints the
# median of every column the report compares. Then, unless SYSCALLS=0, the
# system calls per keep-alive request of each mode (profile/cost.sh syscalls,
# which does not depend on the load): cost.sh pins the server to one CPU, so
# the helper threads are forced on with PAM_TLS_THREADS.
# shellcheck source-path=SCRIPTDIR
set -euo pipefail
PROFILE=$(cd "$(dirname "$0")" && pwd)
CORE=$(dirname "$PROFILE")
SERVER_CPUS=${SERVER_CPUS:-0-2}
ROUNDS=${ROUNDS:-3}
SYSCALLS=${SYSCALLS:-1}
SERVER=${SERVER:-pam-cache}
case $SERVER in pam | pam-cache) ;; *) echo "tls-modes: SERVER is pam or pam-cache" >&2; exit 2 ;; esac
results=${CORE_RESULTS:-$CORE/results}/tls-modes/$(date -u +%Y%m%dT%H%M%SZ)
modes=("$@")
[ ${#modes[@]} -gt 0 ] || modes=(relay handshake inline)
for mode in "${modes[@]}"; do
    case $mode in relay | handshake | inline) ;; *) echo "tls-modes: unknown mode '$mode'" >&2; exit 2 ;; esac
done
cpus=$(taskset -c "$SERVER_CPUS" nproc)
mkdir -p "$results"

# mode_env <mode>: the environment of the server and its worker count, in ENV
mode_env() {
    case $1 in
        relay) ENV=(PAM_TLS_THREADS=2 PAM_TLS_OFFLOAD=connection WORKERS=1) ;;
        handshake) ENV=(PAM_TLS_THREADS=2 PAM_TLS_OFFLOAD=handshake WORKERS=1) ;;
        inline) ENV=(PAM_TLS_THREADS=0 PAM_TLS_OFFLOAD= WORKERS="$cpus") ;;
    esac
}

for round in $(seq 1 "$ROUNDS"); do
    for i in "${!modes[@]}"; do
        mode=${modes[$(( (i + round - 1) % ${#modes[@]} ))]}
        mode_env "$mode"
        out=$results/$mode.$round
        mkdir -p "$out"
        echo "tls-modes: round $round, $mode" >&2
        env "${ENV[@]}" SCHEME=https SERVER_CPUS="$SERVER_CPUS" HANDSHAKE_SERVER_CPUS="${HANDSHAKE_SERVER_CPUS:-$SERVER_CPUS}" \
            ROUNDS=1 CORE_RESULTS="$out" "$CORE/run.sh" "$SERVER" >"$out/run.log" 2>&1 ||
            { echo "tls-modes: run.sh failed, see $out/run.log" >&2; exit 1; }
        csvs=("$out"/*.csv)
        cp "${csvs[-1]}" "$results/$mode.$round.csv"
    done
done

echo "# $results ($SERVER, $ROUNDS rounds, server CPUs $SERVER_CPUS)"
python3 -I - "$results" "${modes[@]}" <<'PYEOF'
import csv, statistics, sys, glob, os
root, modes = sys.argv[1], sys.argv[2:]
cols = ["rps", "p99_ms", "server_cpu_us", "server_busy", "load_start"]
rows = {}
for mode in modes:
    for path in sorted(glob.glob(os.path.join(root, f"{mode}.*.csv"))):
        for r in csv.DictReader(open(path)):
            rows.setdefault((r["framework"], r["route"]), {}).setdefault(mode, []).append(r)
print("| set | route | mode | " + " | ".join(cols) + " | rounds |")
print("|---|---|---|" + "---:|" * (len(cols) + 1))
for (fw, route), by_mode in rows.items():
    for mode in modes:
        rs = by_mode.get(mode, [])
        med = []
        for c in cols:
            vals = [float(r[c]) for r in rs if r.get(c) not in (None, "")]
            med.append(f"{statistics.median(vals):.2f}" if vals else "")
        print(f"| {fw} | {route} | {mode} | " + " | ".join(med) + f" | {len(rs)} |")
PYEOF

if [ "$SYSCALLS" = 1 ]; then
    for mode in "${modes[@]}"; do
        mode_env "$mode"
        [ "$mode" = inline ] && ENV=(PAM_TLS_THREADS=0 PAM_TLS_OFFLOAD=)
        printf '%s: ' "$mode"
        env "${ENV[@]}" SCHEME=https "$PROFILE/cost.sh" syscalls "$SERVER" /plaintext 2>&1 | grep -E 'total|not a result' | head -1
    done
fi
