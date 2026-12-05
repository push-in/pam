#!/usr/bin/env bash
# The whole stress suite, one heavy step at a time. Builds what it needs.
#   run-all.sh [quick]   quick: smaller iteration counts (a few minutes)
set -u
here=$(cd "$(dirname "$0")" && pwd)
c_dir=$(cd "$here/../.." && pwd)
root=${STRESS_OUT:-$(mktemp -d "${TMPDIR:-/tmp}/pam-stress-all.XXXXXX")}
mkdir -p "$root"
quick=${1:-}
fuzz_n=2000000; net_n=60000; soak_n=2000000; vg_n=2000
[ "$quick" = quick ] && { fuzz_n=100000; net_n=3000; soak_n=200000; vg_n=300; }
(cd "$c_dir" && nice -n 10 make -j4 >/dev/null && nice -n 10 make -j4 asan >/dev/null && nice -n 10 make -j4 probe >/dev/null) || exit 1
summary=$root/summary.txt
: > "$summary"
step() { echo "--- $1"; shift; "$@" 2>&1 | tee -a "$root/steps.log" | grep -E "^(PASS|FAIL)" | tee -a "$summary"; }
step fuzz make -C "$c_dir" --no-print-directory fuzz FUZZ_ITERATIONS=$fuzz_n
step regress env STRESS_OUT=$root/regress "$here/run-regress.sh"
step netfuzz env STRESS_OUT=$root/netfuzz "$here/run-netfuzz.sh" $net_n 1
step abuse-asan env STRESS_OUT=$root/abuse-asan "$here/run-abuse.sh"
step abuse-release env STRESS_BIN=$c_dir/build-probe/bin/pam STRESS_OUT=$root/abuse-release "$here/run-abuse.sh"
step tls-abuse env STRESS_OUT=$root/tls-abuse "$here/run-tls-abuse.sh"
step soak env SOAK_REQUESTS=$soak_n STRESS_OUT=$root/soak "$here/soak.sh"
step valgrind env VALGRIND_REQUESTS=$vg_n STRESS_OUT=$root/valgrind "$here/valgrind.sh"
fails=$(grep -c '^FAIL' "$summary")
echo "$([ "$fails" = 0 ] && echo PASS || echo FAIL) stress-all failures=$fails summary=$summary"
[ "$fails" = 0 ]
