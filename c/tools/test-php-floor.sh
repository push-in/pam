#!/usr/bin/env bash
# scripts/check-php-floor.sh refuses a PHP behind c/tools/build-static-php.sh's
# PHP_VERSION or on another series, accepts the pin and newer patches with or
# without a Debian revision, and only warns with --warn-only; an unreadable
# version fails in both modes. scripts/build-release-linux.sh runs it on
# php-config before building the shared variant (card #872). Needs neither a
# compiler nor the network.
#
# Usage: c/tools/test-php-floor.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
repository_root=$(cd "$here/../.." && pwd)
check=$repository_root/scripts/check-php-floor.sh
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fail() {
    echo "test-php-floor: $*" >&2
    exit 1
}

# expect <status> <version> [options...]: run the check against the fixture
# pin and compare the exit status; the output is left in $work/out.
expect() {
    local want=$1 version=$2 status=0
    shift 2
    "$check" --pin-script "$work/pin.sh" "$@" "$version" > "$work/out" 2>&1 || status=$?
    [ "$status" -eq "$want" ] || fail "'$version' $*: exit $status, expected $want: $(cat "$work/out")"
}

printf '#!/bin/sh\nPHP_VERSION=8.5.14\nPHP_SHA256=%s\n' "$(printf 'a%.0s' $(seq 64))" > "$work/pin.sh"

# Behind the pin: the sury package of the day before, the bare version, a
# pre-release, and an older series.
expect 1 '8.5.13-1+ubuntu22.04.1+deb.sury.org+1' --source 'php-config (packages.sury.org)'
grep -q 'php-config (packages.sury.org) is PHP 8.5.13-1+ubuntu22.04.1+deb.sury.org+1, behind the release.s pinned PHP 8.5.14' "$work/out" ||
    fail "the message names neither the source nor both versions: $(cat "$work/out")"
grep -q 'docs/php-version-policy.md' "$work/out" || fail "the message does not point at the release policy"
expect 1 8.5.13
expect 1 8.5.9
expect 1 8.5.14RC1
expect 1 8.5.14-dev
expect 1 8.4.29
grep -q 'another series' "$work/out" || fail "8.4.29 is not reported as another series: $(cat "$work/out")"
expect 1 9.5.14

# At or above it: the pin with a sury or Debian revision, an epoch, newer
# patches (10 > 9 numerically, not as text).
expect 0 8.5.14
expect 0 '8.5.14-1+debsuryorg22.04.1+1'
expect 0 '8.5.14-1+ubuntu22.04.1+deb.sury.org+1'
expect 0 '1:8.5.14-1'
expect 0 8.5.15
grep -q 'PHP 8.5.15 (pinned 8.5.14): OK' "$work/out" || fail "no OK line: $(cat "$work/out")"
printf '#!/bin/sh\nPHP_VERSION=8.5.9\n' > "$work/pin.sh"
expect 0 8.5.10
expect 1 8.5.8
printf '#!/bin/sh\nPHP_VERSION=8.5.14\n' > "$work/pin.sh"

# --warn-only reports and exits 0, with a GitHub annotation in Actions; an
# unreadable version is never only a warning.
expect 0 8.5.13 --warn-only
grep -q '^warning: PHP is PHP 8.5.13, behind' "$work/out" || fail "--warn-only printed no warning: $(cat "$work/out")"
GITHUB_ACTIONS=true expect 0 8.5.13 --warn-only
grep -q '^::warning title=PHP floor::' "$work/out" || fail "no warning annotation: $(cat "$work/out")"
GITHUB_ACTIONS=true expect 1 8.5.13
grep -q '^::error title=PHP floor::' "$work/out" || fail "no error annotation: $(cat "$work/out")"
for bad in '' garbage 8.5 8.5.14.1 v8.5.14 'PHP 8.5.14'; do
    expect 2 "$bad"
    expect 2 "$bad" --warn-only
done

# A pin that cannot be read fails, in both modes.
printf '#!/bin/sh\nPHP_VERSION=8.5\n' > "$work/pin.sh"
expect 2 8.5.14 --warn-only
rm "$work/pin.sh"
expect 2 8.5.14 --warn-only
status=0
"$check" --bogus 8.5.14 > /dev/null 2>&1 || status=$?
[ "$status" -eq 2 ] || fail "an unknown option exited $status, expected 2"

# The real pin: read from build-static-php.sh, its own version passes and the
# patch before it fails.
pin=$(sed -n 's/^PHP_VERSION=//p' "$here/build-static-php.sh")
[[ "$pin" =~ ^([0-9]+)\.([0-9]+)\.([0-9]+)$ ]] || fail "build-static-php.sh: PHP_VERSION '$pin' is not X.Y.Z"
"$check" "$pin" > /dev/null || fail "the pinned PHP $pin fails its own floor"
if [ "${BASH_REMATCH[3]}" -gt 0 ]; then
    status=0
    "$check" "${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.$((BASH_REMATCH[3] - 1))" > /dev/null 2>&1 || status=$?
    [ "$status" -eq 1 ] || fail "the patch before the pinned PHP $pin exited $status, expected 1"
fi

# build-release-linux.sh: a php-config behind the pin stops the shared
# variant before anything is built (no build-gd.sh, no make), and an unknown
# PAM_PHP_FLOOR is a usage error.
mkdir -p "$work/bin"
printf '#!/bin/sh\necho "$0 $*" >> "%s/calls.log"\nexit 99\n' "$work" > "$work/bin/stub"
chmod +x "$work/bin/stub"
for tool in cmake meson ninja make cc gcc patchelf curl apt-get; do
    ln -s stub "$work/bin/$tool"
done
printf '#!/bin/sh\ncase $1 in --version) echo 8.5.13 ;; *) exit 99 ;; esac\n' > "$work/bin/php-config"
chmod +x "$work/bin/php-config"
status=0
PATH="$work/bin:$PATH" WORK="$work/release" \
    "$repository_root/scripts/build-release-linux.sh" shared v0.0.0 linux-aarch64 "$work/dist" > "$work/out" 2>&1 || status=$?
[ "$status" -eq 1 ] || fail "build-release-linux.sh shared with PHP 8.5.13 exited $status, expected 1: $(cat "$work/out")"
grep -q 'php-config (packages.sury.org) is PHP 8.5.13, behind' "$work/out" ||
    fail "build-release-linux.sh did not report the floor: $(cat "$work/out")"
[ ! -e "$work/calls.log" ] || fail "build-release-linux.sh built before checking the floor: $(cat "$work/calls.log")"
status=0
PAM_PHP_FLOOR=off PATH="$work/bin:$PATH" WORK="$work/release" \
    "$repository_root/scripts/build-release-linux.sh" shared v0.0.0 linux-aarch64 "$work/dist" > "$work/out" 2>&1 || status=$?
[ "$status" -eq 64 ] || fail "PAM_PHP_FLOOR=off exited $status, expected 64: $(cat "$work/out")"

echo "test-php-floor: OK"
