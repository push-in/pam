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
#   requests than the short one;
# - lib/cpu.sh counts the CPUs of a taskset list, the seconds of a duration,
#   the CPU time of a process tree, and the server CPU per request;
# - report.php reads a CSV with the server CPU columns of run.sh.
# shellcheck source-path=SCRIPTDIR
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

# shellcheck source=../lib/cpu.sh
. "$CORE/lib/cpu.sh"
tree() { echo "$1"; } # one process, no children
for case in "0-3 4" "0 1" "0-3,8 5" "0,2,4-5 4"; do
    read -r list want <<<"$case"
    [ "$(cpu_count "$list")" = "$want" ] || fail "cpu_count $list: $(cpu_count "$list"), not $want"
done
[ "$(seconds_of 15s)" = 15 ] && [ "$(seconds_of 2m)" = 120 ] && [ "$(seconds_of 7)" = 7 ] \
    || fail "seconds_of: $(seconds_of 15s) $(seconds_of 2m) $(seconds_of 7)"
# 300 ticks (3 s at 100 Hz) for 1,000 req/s over 10 s on 4 CPUs: 300 µs a request, 7.5% busy
out=$(CLK_TCK=100 server_cpu 300 1000 10 4)
[ "$out" = "300.0 0.07" ] || [ "$out" = "300.0 0.08" ] || fail "server_cpu: '$out'"
[ "$(server_cpu 300 0 10 4 | cut -d' ' -f1)" = "0.0" ] || fail "server_cpu without requests: $(server_cpu 300 0 10 4)"
# a process whose name has ")" and spaces, busy for 1.5 s of wall time (in user
# space and, with the redirection's open and close, in the kernel), then asleep
cp "$(command -v bash)" "$work/x) 1 2 (y"
# (the ":" keeps bash, and its name, from exec-ing sleep)
# shellcheck disable=SC2016 # the child's variables
"$work/x) 1 2 (y" -c 'end=$((${EPOCHREALTIME/./} + 1500000)); while [ ${EPOCHREALTIME/./} -lt $end ]; do : </dev/null; done; sleep 5; :' &
busy=$!
sleep 2
ticks=$(cpu_ticks "$busy")
# the same count read by Python, which splits the name off at the last ")",
# and the stime part of it
read -r want stime < <("$PYTHON" -I -c 'import glob, sys
f = [open(t).read().rpartition(")")[2].split() for t in glob.glob("/proc/%s/task/*/stat" % sys.argv[1])]
print(sum(int(x[11]) + int(x[12]) for x in f), sum(int(x[12]) for x in f))' "$busy")
kill "$busy"
wait "$busy" 2>/dev/null || true
[ "$ticks" = "$want" ] || fail "cpu_ticks of a process with ')' in its name: $ticks ticks, /proc says $want"
# (so that a count without stime cannot pass)
[ "$stime" -gt 0 ] || fail "the busy process spent no system time ($want ticks): the stime half of cpu_ticks is untested"
# (at least half of it on a busy machine, never more than the 2 s waited)
[ "$ticks" -ge $((CLK_TCK * 3 / 4)) ] && [ "$ticks" -le $((CLK_TCK * 2)) ] || fail "cpu_ticks of a process busy 1.5 s: $ticks ticks at $CLK_TCK Hz"

{
    echo "$header,server_cpu_us,server_busy"
    echo '1,hs-new,pam,"handshake",4000.00,,,0,0,30.0,25.0,1,1,250.0,0.98'
    echo '1,hs-new,nginx,"handshake",3000.00,,,0,0,15.0,12.0,1,1,333.3,0.99'
} >"$work/cpu.csv"
report=$(MAX_LOAD=999 "$PHP_BIN" "$CORE/../matrix/report.php" "$work/cpu.csv")
# shellcheck disable=SC2016
row=$(grep -F '`handshake`' <<<"$report" || true)
# shellcheck disable=SC2016
[ "$row" = '| `handshake` | 4,000 | - | 3,000 | - | 1.33× |' ] || fail "report.php with the CPU columns: '$row'"

if [ "$failures" -gt 0 ]; then
    echo "$failures failure(s)" >&2
    exit 1
fi
echo "results tests passed"
