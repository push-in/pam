#!/usr/bin/env bash
# Tests of what the harness records and reports (any PHP, Python 3 and awk; no server):
#
#   benchmarks/core/tests/results_test.sh
#
# - conf/wrk.awk records no percentile, not 0 ms, when wrk prints 0.00us for it
#   (wrk 4.1 does under pipelining);
# - report.php takes the median p99 of the rounds that have one, and prints "-"
#   when none has (empty fields, and the 0.000 of CSVs recorded before);
# - the per-request scripts of cost.sh refuse a long run that did not serve more
#   requests than the short one.
set -euo pipefail

CORE=$(cd "$(dirname "$0")/.." && pwd)
PHP_BIN=${PHP_BIN:-${PAM_BIN:-php}}
PYTHON=${PYTHON:-python3}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
failures=0

fail() { echo "FAIL $*" >&2; failures=$((failures + 1)); }

wrk_output() { # <p50> <p99>
    cat <<OUT
Running 6s test @ http://127.0.0.1:18001/static/16k.bin
  4 threads and 512 connections
  Thread Stats   Avg      Stdev     Max   +/- Stdev
    Latency   240.10ms  301.22ms   1.28s    81.20%
    Req/Sec    12.11k     3.02k   20.40k    70.00%
  Latency Distribution
     50%  $1
     75%  402.11ms
     90%  690.40ms
     99%  $2
  290211 requests in 6.00s, 4.45GB read
  Socket errors: connect 0, read 3, write 0, timeout 2
Requests/sec:  48368.50
Transfer/sec:    758.12MB
OUT
}

out=$(wrk_output 344.25ms 1.10s | awk -f "$CORE/conf/wrk.awk")
[ "$out" = "48368.50 344.250 1100.000 5 0" ] || fail "wrk.awk, every percentile: '$out'"
out=$(wrk_output 344.25ms 0.00us | awk -f "$CORE/conf/wrk.awk")
[ "$out" = "48368.50 344.250 - 5 0" ] || fail "wrk.awk, p99 of 0.00us: '$out'"
out=$(wrk_output 0.00us 0.00us | awk -f "$CORE/conf/wrk.awk")
[ "$out" = "48368.50 - - 5 0" ] || fail "wrk.awk, no percentile: '$out'"
out=$(wrk_output 85.00us 912.00us | awk -f "$CORE/conf/wrk.awk")
[ "$out" = "48368.50 0.085 0.912 5 0" ] || fail "wrk.awk, microseconds: '$out'"

header="round,framework,server,route,rps,p50_ms,p99_ms,errors,non2xx,pss_mib,anon_mib,load_start,load_end"
{
    echo "$header"
    # pam: one round without a p99 (empty), one with the 0.000 of an older CSV, one real
    echo '1,c64-p16,pam,"/plaintext",100000,1.000,,0,0,10.0,8.0,1,1'
    echo '2,c64-p16,pam,"/plaintext",110000,1.000,0.000,0,0,10.0,8.0,1,1'
    echo '3,c64-p16,pam,"/plaintext",120000,1.000,7.500,0,0,10.0,8.0,1,1'
    # nginx: no round with a p99
    echo '1,c64-p16,nginx,"/plaintext",90000,1.000,,0,0,5.0,4.0,1,1'
    echo '2,c64-p16,nginx,"/plaintext",95000,1.000,0.000,0,0,5.0,4.0,1,1'
} >"$work/p99.csv"
report=$(MAX_LOAD=999 "$PHP_BIN" "$CORE/../matrix/report.php" "$work/p99.csv")
# shellcheck disable=SC2016 # Markdown backquotes, not a command
row=$(grep -F '`/plaintext`' <<<"$report" || true)
# shellcheck disable=SC2016
[ "$row" = '| `/plaintext` | 110,000 | 7.50 | 92,500 | - | 1.19× |' ] || fail "report.php p99 row: '$row'"

if "$PYTHON" -I "$CORE/profile/sysdiff.py" 1000 /dev/null 900 /dev/null >/dev/null 2>&1; then
    fail "sysdiff.py accepted a long run with fewer requests"
fi
if "$PYTHON" -I "$CORE/profile/sysdiff.py" 1000 /dev/null 1000 /dev/null >/dev/null 2>&1; then
    fail "sysdiff.py accepted a long run with as many requests"
fi
if "$PYTHON" -I "$CORE/profile/cgself.py" --per 0 /dev/null /dev/null >/dev/null 2>&1; then
    fail "cgself.py accepted 0 more requests"
fi

if [ "$failures" -gt 0 ]; then
    echo "$failures failure(s)" >&2
    exit 1
fi
echo "results tests passed"
