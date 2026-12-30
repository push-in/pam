#!/usr/bin/env bash
# Tests of the configuration gate.
#
#   benchmarks/matrix/tests/gate_test.sh          gate.php on fixed /_runtime answers (any PHP)
#   LIVE=1 benchmarks/matrix/tests/gate_test.sh   also run.sh on a copy of the harness whose
#                                                 conf/php.ini turns the JIT off (PHP-FPM only):
#                                                 the run must stop at the gate, naming the setting
#
# The live test needs what run.sh needs (README.md) and uses ports PORT+1.. and PG_PORT.
set -euo pipefail

MATRIX=$(cd "$(dirname "$0")/.." && pwd)
PHP_BIN=${PHP_BIN:-${PAM_BIN:-php}}
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
failures=0

fail() { echo "FAIL $*" >&2; failures=$((failures + 1)); }

runtime() { # <file> <jit> <jit_on> [php]
    cat >"$1" <<JSON
{"php":"${4:-8.5.13}","sapi":"x","opcache.enable":"1","opcache.jit":"$2","opcache.jit_buffer_size":"128M",
 "opcache.validate_timestamps":"0","opcache_enabled":true,"jit_on":$3}
JSON
}

runtime "$work/pam.json" tracing true
runtime "$work/fpm.json" tracing true 8.5.14
runtime "$work/fpm-off.json" off false
echo '{"hello":1}' >"$work/bad.json"

# the same settings pass, a different PHP version is only noted
if ! out=$("$PHP_BIN" "$MATRIX/gate.php" pam="$work/pam.json" fpm="$work/fpm.json" 2>&1); then
    fail "same settings refused: $out"
elif [[ $out != *"fpm runs PHP 8.5.14, pam runs PHP 8.5.13"* ]]; then
    fail "the PHP version difference is not noted: $out"
fi

# the JIT off on one server refuses, and says which setting
status=0
out=$("$PHP_BIN" "$MATRIX/gate.php" pam="$work/pam.json" fpm="$work/fpm-off.json" 2>&1) || status=$?
[ "$status" -eq 1 ] || fail "JIT off: exit $status, expected 1"
[[ $out == *"gate: fpm has opcache.jit=off, pam has opcache.jit=tracing"* ]] || fail "JIT off: no opcache.jit line: $out"
[[ $out == *"gate: fpm has jit_on=off, pam has jit_on=on"* ]] || fail "JIT off: no jit_on line: $out"

# a file that is not a /_runtime answer
status=0
"$PHP_BIN" "$MATRIX/gate.php" pam="$work/pam.json" fpm="$work/bad.json" >/dev/null 2>&1 || status=$?
[ "$status" -eq 2 ] || fail "not a /_runtime answer: exit $status, expected 2"

if [ "${LIVE:-0}" = 1 ]; then
    cp -a "$MATRIX" "$work/matrix"
    rm -rf "$work/matrix/results"
    sed -i 's/^opcache.jit = tracing$/opcache.jit = off/' "$work/matrix/conf/php.ini"
    grep -q '^opcache.jit = off$' "$work/matrix/conf/php.ini" || fail "live: cannot mutate conf/php.ini"
    status=0
    out=$(ROUNDS=1 DURATION=1s WARMUP=1s RESULTS="$work/results" "$work/matrix/run.sh" slim all 2>&1) || status=$?
    [ "$status" -ne 0 ] || fail "live: run.sh timed a server with the JIT off"
    [[ $out == *"the gate refused the run"* ]] || fail "live: the run did not stop at the gate: $(tail -5 <<<"$out")"
    # PHP reports opcache.jit=off as an empty value: only the name is checked
    [[ $out == *"gate: fpm has opcache.jit="* && $out == *"gate: fpm has jit_on=off"* ]] \
        || fail "live: the refusal does not name opcache.jit and jit_on: $(tail -5 <<<"$out")"
    ! grep -q ',fpm,' "$work/results"/*.csv 2>/dev/null || fail "live: a measurement of fpm was written"
fi

if [ "$failures" -gt 0 ]; then
    echo "gate_test: $failures failure(s)" >&2
    exit 1
fi
echo "gate_test: ok$([ "${LIVE:-0}" = 1 ] && echo " (live)")"
