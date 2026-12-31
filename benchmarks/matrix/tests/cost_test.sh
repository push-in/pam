#!/usr/bin/env bash
# Tests of the arithmetic of cost.sh (lib/cost.py and cost-report.php) on fixed
# callgrind dumps, an strace -f -ttt log and a results CSV.
#
#   benchmarks/matrix/tests/cost_test.sh
set -euo pipefail

MATRIX=$(cd "$(dirname "$0")/.." && pwd)
PHP_BIN=${PHP_BIN:-${PAM_BIN:-php}}
PYTHON=${PYTHON:-python3}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
failures=0

fail() { echo "FAIL $*" >&2; failures=$((failures + 1)); }
expect() { [ "$2" = "$3" ] || fail "$1: expected '$3', got '$2'"; }

# two processes of one server: a worker (PHP, JIT code, libc) and nginx
cat >"$work/cg.1.1" <<'CG'
events: Ir
ob=(1) /usr/lib/libphp.so
fl=(1) zend_execute.c
fn=(1) execute_ex
10 6000
fn=(2) zend_hash_find
12 2000
cfn=(1)
calls=4 10
12 99999
ob=(2) ???
fl=(2) ???
fn=(3) 0x0000000041000000
0 1000
ob=(3) /usr/lib/x86_64-linux-gnu/libc.so.6
fl=(3) memcpy.S
fn=(4) __memcpy_avx_unaligned
1 500
summary: 9500
CG
cat >"$work/cg.2.1" <<'CG'
events: Ir
ob=(1) /usr/sbin/nginx
fl=(1) ngx_http_parse.c
fn=(1) ngx_http_parse_request_line
5 500
summary: 500
CG

# 10000 instructions in a 2 s window of 10 requests, 100 a second idle: 980 a request
out=$("$PYTHON" -I "$MATRIX/lib/cost.py" ir 10 100 1000.0 1002.0 "$work/cg.1.1" "$work/cg.2.1" 3>"$work/functions")
expect "Ir/req" "$(awk '$1 == "ir_per_req" { print $2 }' <<<"$out")" 980
expect "php share (the inclusive cost of a call is not counted twice)" "$(awk '$1 == "ir_php_per_req" { print $2 }' <<<"$out")" 800
expect "jit share" "$(awk '$1 == "ir_jit_per_req" { print $2 }' <<<"$out")" 100
expect "libc share" "$(awk '$1 == "ir_libc_per_req" { print $2 }' <<<"$out")" 50
expect "server share (nginx)" "$(awk '$1 == "ir_server_per_req" { print $2 }' <<<"$out")" 50
grep -q '^ *600 execute_ex$' "$work/functions" || fail "functions: execute_ex is not 600 a request: $(cat "$work/functions")"
expect "idle rate" "$("$PYTHON" -I "$MATRIX/lib/cost.py" rate 0 4 "$work/cg.2.1")" 125
"$PYTHON" -I "$MATRIX/lib/cost.py" ir 10 0 0 1 3>/dev/null 2>/dev/null && fail "no dump accepted"

# steady: every value within the fraction of the mean
"$PYTHON" -I "$MATRIX/lib/cost.py" steady 0.01 1000 1015 || fail "1000 and 1015 are within 1% of their mean"
"$PYTHON" -I "$MATRIX/lib/cost.py" steady 0.01 1000 1030 && fail "1000 and 1030 are not within 1% of their mean"
"$PYTHON" -I "$MATRIX/lib/cost.py" steady 0.01 && fail "no value is not steady"

# the calls whose entry is in the window, counted by millisecond: an unfinished
# call counts once, its resumption, a signal and an exit do not, nor the calls
# before and after
cat >"$work/strace.txt" <<'ST'
101 1000.500000 epoll_wait(5, [], 512, 100) = 0
101 1001.000001 epoll_wait(5,  <unfinished ...>
102 1001.000002 read(7, "GET / HTTP/1.1\r\n", 8192) = 16
101 1001.000003 <... epoll_wait resumed>[{events=EPOLLIN}], 512, 100) = 1
102 1001.000004 writev(7, [{iov_base="HTTP/1.1 200 OK", iov_len=15}], 1) = 15
102 1001.000005 --- SIGCHLD {si_signo=SIGCHLD} ---
103 1001.000006 +++ exited with 0 +++
102 1001.500000 close(7) = 0
102 1002.500000 close(8) = 0
ST
"$PYTHON" -I "$MATRIX/lib/cost.py" buckets "$work/buckets" <"$work/strace.txt"
expect "syscalls/req" "$("$PYTHON" -I "$MATRIX/lib/cost.py" syscalls 2 1001.0 1002.0 "$work/buckets")" 2.00
expect "syscalls/req to the millisecond" "$("$PYTHON" -I "$MATRIX/lib/cost.py" syscalls 1 1001.0 1001.4 "$work/buckets")" 3.00

# the report: means, the spread over 1%, PAM over the others, n/d with its reason
cat >"$work/r.leaf.pam.csv" <<'CSV'
framework,server,route,metric,repeat,requests,value,note
leaf,pam,"",idle_ir_per_s,1,0,1000,""
leaf,pam,"/json",ir_per_req,1,500,100000,""
leaf,pam,"/json",ir_per_req,2,500,100400,""
leaf,pam,"/json",syscalls_per_req,1,500,4.00,""
leaf,pam,"/json",syscalls_per_req,2,500,4.00,""
leaf,pam,"/session",ir_per_req,1,500,300000,""
leaf,pam,"/json",cpu_us_per_req,1,10000,55.5,""
leaf,pam,"/json",pss_mib,1,10000,30.0,""
leaf,pam,"/json",anon_mib,1,10000,20.0,""
CSV
cat >"$work/r.leaf.frankenphp.csv" <<'CSV'
framework,server,route,metric,repeat,requests,value,note
leaf,frankenphp,"/json",ir_per_req,1,500,200000,""
leaf,frankenphp,"/json",ir_per_req,2,500,240000,""
leaf,frankenphp,"/json",syscalls_per_req,1,500,8.00,""
leaf,frankenphp,"/session",na,0,0,,"HTTP 500"
CSV
echo 'runtime leaf frankenphp: {"php":"8.6.1"}' >"$work/r.leaf.frankenphp.env"
echo 'runtime leaf pam: {"php":"8.5.13"}' >"$work/r.leaf.pam.env"
report=$("$PHP_BIN" "$MATRIX/cost-report.php" "$work/r.leaf.pam.csv" "$work/r.leaf.frankenphp.csv")
grep -qF '| /json | 100,200 | 220,000 ±9.1% | 0.46 | 4.00 | 8.00 | 0.50 | 55.5 |  |' <<<"$report" || fail "report /json row: $report"
grep -qF '| /session | 300,000 | n/d |  |' <<<"$report" || fail "report /session row: $report"
grep -qF 'frankenphp PHP 8.6.1 (different PHP versions)' <<<"$report" || fail "report PHP versions: $report"
grep -qF 'frankenphp /session: n/d (HTTP 500)' <<<"$report" || fail "report n/d reason: $report"
grep -qF 'pam anon 20.0 MiB (pss 30.0)' <<<"$report" || fail "report memory: $report"

[ "$failures" -eq 0 ] && echo "cost: all passed"
exit $((failures > 0))
