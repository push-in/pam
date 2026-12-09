#!/usr/bin/env bash
# c/tools/build-static-php.sh refuses an upstream source whose SHA-256 is not
# the pinned one, a cached file included, before anything is downloaded or
# compiled (ADR 0014). Needs neither a compiler nor the network.
#
# Usage: c/tools/test-static-php-sources.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
script=$here/build-static-php.sh
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fail() {
    echo "test-static-php-sources: $*" >&2
    exit 1
}

# Every fetch passes its pinned hash variable, and every hash is 64 hex digits.
unpinned=$(grep -E '^fetch "' "$script" | grep -vE '"\$[A-Z0-9]+_SHA256"$' || true)
[ -z "$unpinned" ] || fail "fetch without a pinned SHA-256: $unpinned"
bad=$(grep -E '^[A-Z0-9]+_SHA256=' "$script" | grep -vE '^[A-Z0-9]+_SHA256=[0-9a-f]{64}$' || true)
[ -z "$bad" ] || fail "malformed SHA-256: $bad"

# A tampered PHP tarball in the source cache (the first source fetched), and
# a curl that records every call: nothing may be downloaded.
php_version=$(sed -n 's/^PHP_VERSION=//p' "$script")
mkdir -p "$work/src" "$work/dist/lib" "$work/bin"
printf 'not the php.net tarball\n' > "$work/src/php-$php_version.tar.xz"
printf '#!/bin/sh\necho "$@" >> "%s/curl.log"\nexit 1\n' "$work" > "$work/bin/curl"
chmod +x "$work/bin/curl"
status=0
output=$(PATH="$work/bin:$PATH" VERIFY_SOURCES_ONLY=1 SRC_CACHE="$work/src" WORK="$work/work" \
    PHP_DIST="$work/dist" OUT="$work/out" bash "$script" 2>&1) || status=$?
[ "$status" -ne 0 ] || fail "a tampered php-$php_version.tar.xz was accepted"
grep -q "php-$php_version.tar.xz does not match its pinned SHA-256" <<< "$output" ||
    fail "no SHA-256 error for the tampered tarball: $output"
[ ! -e "$work/curl.log" ] || fail "downloaded despite the mismatch: $(cat "$work/curl.log")"
[ -f "$work/src/php-$php_version.tar.xz" ] || fail "the tampered file must stay for inspection"
[ ! -e "$work/out" ] || fail "OUT was written"
echo "static PHP sources: pinned SHA-256 for every source; a tampered tarball stops the build"
