#!/usr/bin/env bash
# Runs the same abuse against the C core (release flags + probe) and the
# Rust reference (`pam` on PATH, or PAM_REF_BIN) and prints both verdicts.
set -u
here=$(cd "$(dirname "$0")" && pwd)
c_bin=${C_BIN:-$(cd "$here/../.." && pwd)/build-probe/bin/pam}
ref_bin=${PAM_REF_BIN:-$(command -v pam)}
root=${STRESS_OUT:-$(mktemp -d "${TMPDIR:-/tmp}/pam-compare.XXXXXX")}
for side in c rust; do
    bin=$c_bin; [ $side = rust ] && bin=$ref_bin
    echo "=== $side: $bin"
    STRESS_BIN=$bin STRESS_OUT=$root/$side-regress "$here/run-regress.sh" 2>&1 | grep -E "^(PASS|FAIL)|server_alive"
    STRESS_BIN=$bin STRESS_OUT=$root/$side-netfuzz "$here/run-netfuzz.sh" "${COMPARE_FUZZ:-5000}" 5 2>&1 | grep -E "^(PASS|FAIL)|server:"
    STRESS_BIN=$bin STRESS_OUT=$root/$side-abuse "$here/run-abuse.sh" 2>&1 | grep -E "^(PASS|FAIL)|server alive"
    STRESS_BIN=$bin STRESS_OUT=$root/$side-soak SOAK_REQUESTS=${COMPARE_SOAK:-500000} "$here/soak.sh" 2>&1 | grep -E "^(PASS|FAIL)"
done
echo "logs: $root"
