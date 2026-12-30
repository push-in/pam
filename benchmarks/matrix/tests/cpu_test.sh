#!/usr/bin/env bash
# Tests of the server CPU per request (lib/common.sh): the arithmetic, and the
# ticks of a busy process tree with its threads and children.
#
#   benchmarks/matrix/tests/cpu_test.sh
set -euo pipefail

MATRIX=$(cd "$(dirname "$0")/.." && pwd)
# shellcheck source=lib/common.sh
. "$MATRIX/lib/common.sh"
failures=0

fail() { echo "FAIL $*" >&2; failures=$((failures + 1)); }

expect() { # <want> <ticks> <requests>
    local got
    got=$(cpu_us_per_request "$2" "$3")
    [ "$got" = "$1" ] || fail "cpu_us_per_request $2 $3 = '$got', want $1"
}

[ "$CLK_TCK" -gt 0 ] || fail "CLK_TCK is '$CLK_TCK'"
expect "$(awk -v hz="$CLK_TCK" 'BEGIN { printf "%.1f", 5 * 1e6 / hz / 100 }')" 5 100
expect 0.0 5 0
expect 0.0 5 ""
expect 0.0 0 1000

# a parent that only waits for a busy child: the child's CPU counts
bash -c 'timeout 1 sh -c "while :; do :; done" & wait' &
busy=$!
sleep 0.2
start=$(cpu_ticks "$busy")
sleep 0.5
end=$(cpu_ticks "$busy")
wait "$busy" || true
ticks=$((end - start))
# 0.5 s of one busy CPU, with room for a loaded machine
if [ "$ticks" -lt $((CLK_TCK / 20)) ] || [ "$ticks" -gt $((CLK_TCK * 6 / 10)) ]; then
    fail "a busy child for 0.5 s counted $ticks ticks (CLK_TCK $CLK_TCK)"
fi

if [ "$failures" -gt 0 ]; then
    exit 1
fi
echo "cpu: ok ($ticks ticks in 0.5 s)"
