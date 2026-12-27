#!/bin/bash
# cg.sh <route> [N]: PAM's worker under callgrind, instrumentation on only for N
# requests after a warm-up; instructions per request, top self/inclusive.
set -uo pipefail
. "$(dirname "$(readlink -f "$0")")/env.sh"
route=$1; n=${2:-1000}
VG=/home/tars/pam-team/tools/valgrind/bin
WORK=$(mktemp -d); trap 'stop_server; rm -rf "$WORK"' EXIT
out=$HERE/results/callgrind-pam-${route//\//_}; rm -rf "$out"; mkdir -p "$out"
port=$(free_port)
start_server pam "$port" "$VG/valgrind" --tool=callgrind --trace-children=yes --instr-atstart=no \
    --callgrind-out-file="$WORK/cg.%p" || exit 1
requests "$port" "$route" 500 > /dev/null
(cd "$WORK" && "$VG/callgrind_control" -i on > /dev/null)
requests "$port" "$route" "$n" > /dev/null
(cd "$WORK" && "$VG/callgrind_control" -i off > /dev/null && "$VG/callgrind_control" -d > /dev/null)
stop_server
best=$(for f in "$WORK"/cg.*; do printf '%s %s\n' "$(awk '/^(summary|totals):/ { print $2; exit }' "$f")" "$f"; done | sort -n | tail -1 | cut -d' ' -f2)
cp "$best" "$out/callgrind.out"
total=$(awk '/^(summary|totals):/ && $2 > 0 { print $2; exit }' "$best")
{
echo "route=$route requests=$n pam=$("$PAM_BIN" --version 2>&1 | head -1)"
echo "instructions per request: $(( total / n ))"
for mode in self inclusive; do
    echo; echo "## $mode"
    "$VG/callgrind_annotate" --inclusive=$([ $mode = self ] && echo no || echo yes) --threshold=99 "$best" \
      | awk -v n="$n" 'shown < 40 && /^ *[0-9,]+ \(/ && !/PROGRAM TOTALS/ { ir=$1; gsub(",","",ir); line=$0;
          sub(/^ *[0-9,]+ +\( *[0-9.]+%\) +/,"",line); sub(/ \[[^]]*\]$/,"",line); sub(/^.*\/php-[0-9.]+\//,"php-src/",line);
          printf "%8d  %s\n", ir/n, line; shown++ }'
done
} > "$out/report.txt"
head -2 "$out/report.txt"
