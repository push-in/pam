#!/bin/sh
# Refuse a sanitizer build (`make -C c asan`, c/mk/stress.mk) whose objects
# were compiled without the sanitizers. Only the link line carried
# -fsanitize from 2026-12-05 until this check existed: the binary loaded the
# ASan and UBSan runtimes, so the CI job looked instrumented, but no load,
# store or undefined-behaviour check ran in pam's own code (an `override
# CFLAGS` in c/mk/tls.mk and c/mk/h3.mk made the plain `CFLAGS +=` of the
# sanitizer switch a no-op).
#
#   check-sanitizer-objects.sh <build-dir>      e.g. c/build-asan
#
# Each of the objects below must reference both an AddressSanitizer report
# function (__asan_report_*) and a UndefinedBehaviorSanitizer handler
# (__ubsan_handle_*). They are the request path every scenario of
# c/tests/stress exercises. Needs nm (binutils).

set -eu

test "$#" -eq 1 || {
    echo "Usage: check-sanitizer-objects.sh <build-dir>" >&2
    exit 64
}
build_dir=$1
command -v nm >/dev/null 2>&1 || {
    echo "check-sanitizer-objects: nm is required." >&2
    exit 69
}

objects="request.o http1.o h2.o"
failures=0
fail() {
    echo "check-sanitizer-objects: $1" >&2
    failures=$((failures + 1))
}

for object in ${objects}; do
    path="${build_dir}/obj/${object}"
    if ! test -f "${path}"; then
        fail "${path} is missing"
        continue
    fi
    symbols=$(LC_ALL=C nm -u "${path}" 2>/dev/null) || {
        fail "nm cannot read ${path}"
        continue
    }
    asan=$(printf '%s\n' "${symbols}" | grep -c '__asan_report' || true)
    ubsan=$(printf '%s\n' "${symbols}" | grep -c '__ubsan_handle' || true)
    test "${asan}" -gt 0 ||
        fail "${path} has no AddressSanitizer checks (compiled without -fsanitize=address)"
    test "${ubsan}" -gt 0 ||
        fail "${path} has no UndefinedBehaviorSanitizer checks (compiled without -fsanitize=undefined)"
    if test "${asan}" -gt 0 && test "${ubsan}" -gt 0; then
        echo "check-sanitizer-objects: ${path}: ${asan} ASan report and ${ubsan} UBSan handler symbols"
    fi
done

test "${failures}" -eq 0 || exit 70
