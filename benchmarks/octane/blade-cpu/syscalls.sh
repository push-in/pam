#!/bin/bash
# syscalls.sh <pam|franken> <route> [N]: syscalls per request by name, from two
# `strace -c -f` runs that differ only in the number of requests (N and 2N).
set -uo pipefail
. "$(dirname "$(readlink -f "$0")")/env.sh"
rt=$1; route=$2; n=${3:-2000}
WORK=$(mktemp -d); trap 'stop_server; rm -rf "$WORK"' EXIT
out=$HERE/results/syscalls-$rt-${route//\//_}; mkdir -p "$out"
for count in $n $((2 * n)); do
    port=$(free_port)
    start_server "$rt" "$port" strace -c -f -q -o "$out/strace-$count.txt" || exit 1
    requests "$port" "$route" 300 > /dev/null     # warm-up (JIT, view cache)
    bytes=$(requests "$port" "$route" "$count")
    stop_server; sleep 1
done
python3 -I - "$out/strace-$n.txt" "$out/strace-$((2 * n)).txt" "$n" "$bytes" <<'PY' | tee "$out/per-request.txt"
import sys
def calls(path):
    out = {}
    for line in open(path):
        f = line.split()
        if len(f) >= 5 and f[0][0].isdigit() and f[-1] != "total":
            out[f[-1]] = int(f[3])
    return out
a, b, n = calls(sys.argv[1]), calls(sys.argv[2]), int(sys.argv[3])
rows = sorted(((b.get(k, 0) - a.get(k, 0)) / n, k) for k in set(a) | set(b))
print(f"body bytes {sys.argv[4]}")
total = 0
for per, name in reversed(rows):
    if per >= 0.05:
        print(f"{per:7.2f}  {name}"); total += per
print(f"{total:7.2f}  total (>= 0.05 per request)")
PY
