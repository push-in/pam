#!/usr/bin/env bash
# c/tools/build-darwin-deps.sh (macOS's static nghttp2 and brotli) refuses a
# source whose SHA-256 is not the pinned one, before anything is compiled or
# written to OUT, and builds nghttp2 from the same Ubuntu source package as
# the Linux builds' libnghttp2: its debian/patches/series must be the
# script's NGHTTP2_PATCHES, and every patch must apply. Runs on Linux.
#
# The first part needs neither a compiler nor the network; the second
# downloads the two pinned Ubuntu nghttp2 files (~4.5 MB, no compiler).
#
# Usage: c/tools/test-darwin-deps-sources.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
script=$here/build-darwin-deps.sh
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fail() {
    echo "test-darwin-deps-sources: $*" >&2
    exit 1
}
pin() { sed -n "s/^$1=//p" "$script"; }

# Every fetch passes its pinned hash variable, and every hash is 64 hex
# digits.
unpinned=$(grep -E '^fetch "' "$script" | grep -vE '^fetch "[^"]+" "\$[A-Z0-9_]+_SHA256"' || true)
[ -z "$unpinned" ] || fail "fetch without a pinned SHA-256: $unpinned"
bad=$(grep -E '^[A-Z0-9_]+_SHA256=' "$script" | grep -vE '^[A-Z0-9_]+_SHA256=[0-9a-f]{64}$' || true)
[ -z "$bad" ] || fail "malformed SHA-256: $bad"
version=$(pin NGHTTP2_VERSION) ubuntu=$(pin NGHTTP2_UBUNTU)
[ -n "$version" ] && [ -n "$ubuntu" ] || fail "no NGHTTP2_VERSION or NGHTTP2_UBUNTU"
# The fix of CVE-2026-27135 (the assertion that aborts the process) and of
# the two HTTP/2 floods are in the list the build checks the series against.
for patch in CVE-2023-44487.patch CVE-2024-28182-1.patch CVE-2024-28182-2.patch CVE-2026-27135-pre1.patch \
    CVE-2026-27135-pre2.patch CVE-2026-27135.patch CVE-2026-27135-post1.patch; do
    grep -qxF "$patch" "$script" || fail "NGHTTP2_PATCHES has no $patch"
done

# A curl that serves files from a directory, logs every URL with the errors
# it may retry, and answers 404 for archive.ubuntu.com: the launchpad
# fallback serves a tampered orig tarball. The archive URL must not retry
# every error, or a 404 waits out the retry window (push-in/pam-team#1063).
mkdir -p "$work/served" "$work/bin"
printf 'not the nghttp2 tarball\n' > "$work/served/nghttp2_$version.orig.tar.bz2"
cat > "$work/bin/curl" <<CURL
#!/bin/sh
out= url= retry=none
while [ \$# -gt 0 ]; do
    case \$1 in
        --output) out=\$2; shift ;;
        --retry|--retry-delay|--retry-max-time) shift ;;
        --retry-connrefused) retry=connrefused ;;
        --retry-all-errors) retry=all ;;
        -*) ;;
        *) url=\$1 ;;
    esac
    shift
done
echo "\$url \$retry" >> "$work/curl.log"
case \$url in *//archive.ubuntu.com/*) exit 22 ;; esac
cp "$work/served/\${url##*/}" "\$out"
CURL
chmod +x "$work/bin/curl"
status=0
output=$(PATH="$work/bin:$PATH" TMPDIR=$work sh "$script" "$work/out" 2>&1) || status=$?
[ "$status" -ne 0 ] || fail "a tampered nghttp2_$version.orig.tar.bz2 was accepted"
grep -qx "checksum mismatch: nghttp2_$version.orig.tar.bz2" <<< "$output" ||
    fail "no SHA-256 error for the tampered tarball: $output"
asked="http://archive.ubuntu.com/ubuntu/pool/main/n/nghttp2/nghttp2_$version.orig.tar.bz2 connrefused
https://launchpad.net/ubuntu/+archive/primary/+sourcefiles/nghttp2/$version-$ubuntu/nghttp2_$version.orig.tar.bz2 all"
[ "$(cat "$work/curl.log")" = "$asked" ] ||
    fail "not the archive (refused connections retried), then launchpad (every error), and nothing more: $(cat "$work/curl.log")"
[ ! -e "$work/out" ] || fail "OUT was written"

# The pinned sources: Ubuntu's series is NGHTTP2_PATCHES and every patch
# applies to the orig tarball; OUT stays untouched.
output=$(VERIFY_SOURCES_ONLY=1 TMPDIR=$work sh "$script" "$work/out" 2>&1) ||
    fail "the pinned nghttp2 $version-$ubuntu sources were refused: $output"
grep -qxF "darwin deps: sources match their pinned SHA-256; nghttp2 $version-$ubuntu patches apply" <<< "$output" ||
    fail "unexpected output: $output"
[ ! -e "$work/out" ] || fail "VERIFY_SOURCES_ONLY wrote OUT"
# A list that leaves out a patch of the series stops the build.
mkdir -p "$work/copy"
grep -vxF CVE-2026-27135.patch "$script" > "$work/copy/build-darwin-deps.sh"
status=0
output=$(VERIFY_SOURCES_ONLY=1 TMPDIR=$work sh "$work/copy/build-darwin-deps.sh" "$work/out" 2>&1) || status=$?
[ "$status" -ne 0 ] || fail "a series with a patch NGHTTP2_PATCHES lacks was accepted"
grep -qF "nghttp2 $version-$ubuntu: debian/patches/series is not NGHTTP2_PATCHES:" <<< "$output" ||
    fail "unexpected series message: $output"
[ -z "$(find "$work" -maxdepth 1 -name 'pam-darwin-deps.*')" ] || fail "a scratch directory was left behind"

echo "darwin deps: pinned SHA-256 for every source; a tampered tarball stops the build; nghttp2 $version-$ubuntu: Ubuntu's series is NGHTTP2_PATCHES and applies"
