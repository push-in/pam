#!/usr/bin/env bash
# c/tools/build-static-php.sh, c/tools/build-gd.sh and c/tools/build-pcre2.sh
# refuse an upstream source whose SHA-256 is not the pinned one, a cached file
# included, before anything is downloaded or compiled (ADR 0014). Needs
# neither a compiler nor the network.
#
# Usage: c/tools/test-static-php-sources.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
script=$here/build-static-php.sh
gd_script=$here/build-gd.sh
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fail() {
    echo "test-static-php-sources: $*" >&2
    exit 1
}

# Every fetch passes its pinned hash variable (fallback URLs follow it on the
# next line), and every hash is 64 hex digits.
for file in "$script" "$gd_script"; do
    unpinned=$(grep -E '^fetch "' "$file" | grep -vE '"\$[A-Z0-9_]+_SHA256"( \\)?$' || true)
    [ -z "$unpinned" ] || fail "${file##*/}: fetch without a pinned SHA-256: $unpinned"
    bad=$(grep -E '^[A-Z0-9_]+_SHA256=' "$file" | grep -vE '^[A-Z0-9_]+_SHA256=[0-9a-f]{64}$' || true)
    [ -z "$bad" ] || fail "${file##*/}: malformed SHA-256: $bad"
done
grep -q '^fetch "' "$gd_script" || fail "build-gd.sh fetches nothing"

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

# The same for build-gd.sh's first source, libgd's orig tarball.
gd_version=$(sed -n 's/^GD_VERSION=//p' "$gd_script")
mkdir -p "$work/gdsrc"
printf 'not the libgd tarball\n' > "$work/gdsrc/libgd2_$gd_version.orig.tar.gz"
status=0
output=$(PATH="$work/bin:$PATH" SRC_CACHE="$work/gdsrc" WORK="$work/gdwork" \
    bash "$gd_script" fetch 2>&1) || status=$?
[ "$status" -ne 0 ] || fail "build-gd.sh accepted a tampered libgd2_$gd_version.orig.tar.gz"
grep -q "libgd2_$gd_version.orig.tar.gz does not match its pinned SHA-256" <<< "$output" ||
    fail "no SHA-256 error from build-gd.sh: $output"
[ ! -e "$work/curl.log" ] || fail "build-gd.sh downloaded despite the mismatch: $(cat "$work/curl.log")"

# And for build-pcre2.sh (the shared bundle's PCRE2), which reads its pin
# from build-static-php.sh: the same version and hash, refused when tampered.
pcre2_script=$here/build-pcre2.sh
pcre2_version=$(sed -n 's/^PCRE2_VERSION=//p' "$script")
[ -n "$pcre2_version" ] || fail "build-static-php.sh pins no PCRE2_VERSION"
grep -q '^PCRE2_VERSION=$(sed .*build-static-php.sh")$' "$pcre2_script" ||
    fail "build-pcre2.sh does not read PCRE2_VERSION from build-static-php.sh"
grep -q '^PCRE2_SHA256=$(sed .*build-static-php.sh")$' "$pcre2_script" ||
    fail "build-pcre2.sh does not read PCRE2_SHA256 from build-static-php.sh"
mkdir -p "$work/pcre2src"
printf 'not the PCRE2 tarball\n' > "$work/pcre2src/pcre2-$pcre2_version.tar.bz2"
status=0
output=$(PATH="$work/bin:$PATH" SRC_CACHE="$work/pcre2src" WORK="$work/pcre2work" \
    bash "$pcre2_script" fetch 2>&1) || status=$?
[ "$status" -ne 0 ] || fail "build-pcre2.sh accepted a tampered pcre2-$pcre2_version.tar.bz2"
grep -q "pcre2-$pcre2_version.tar.bz2 does not match its pinned SHA-256 $(sed -n 's/^PCRE2_SHA256=//p' "$script")" \
    <<< "$output" || fail "no SHA-256 error from build-pcre2.sh: $output"
[ ! -e "$work/curl.log" ] || fail "build-pcre2.sh downloaded despite the mismatch: $(cat "$work/curl.log")"

# fetch() and apply_series(), from c/tools/sources.sh, with a curl that serves
# files from a directory, logs its retry flag per URL, and answers 404 (exit
# 22) for any URL on the host "down". The host "flaky" refuses the connection
# (exit 7) unless curl may retry it: `--retry 3` alone gave up at once
# (push-in/pam-team#1063). A 404 before a fallback must not get
# --retry-all-errors, which waits out the whole retry window on it.
# shellcheck source=c/tools/sources.sh
. "$here/sources.sh"
mkdir -p "$work/unit/src" "$work/unit/served"
printf 'the real tarball\n' > "$work/unit/served/lib-1.0.tar.gz"
good=$(sha256sum "$work/unit/served/lib-1.0.tar.gz" | cut -d' ' -f1)
cat > "$work/bin/curl" <<CURL
#!/bin/sh
for url; do :; done
case " \$* " in
    *" --retry-all-errors "*) retry=all ;;
    *" --retry-connrefused "*) retry=connrefused ;;
    *) retry=none ;;
esac
echo "\$url \$retry" >> "$work/unit/curl.log"
case \$url in *//down/*) exit 22 ;; esac
case \$url in *//flaky/*) [ \$retry != none ] || exit 7 ;; esac
while [ \$# -gt 0 ]; do [ "\$1" = -o ] && out=\$2; shift; done
cp "$work/unit/served/\${url##*/}" "\$out"
CURL
chmod +x "$work/bin/curl"
(
    PATH="$work/bin:$PATH" SRC=$work/unit/src WORK=$work/unit
    : > "$WORK/sources.txt"
    fetch "https://down/lib-1.0.tar.gz" "$good" "https://up/lib-1.0.tar.gz"
    grep -qx "lib-1.0.tar.gz $good https://up/lib-1.0.tar.gz" "$WORK/sources.txt"
) || fail "fetch did not fall back to the next URL"
grep -qx "https://down/lib-1.0.tar.gz connrefused" "$work/unit/curl.log" ||
    fail "a URL with a fallback retried every error (a 404 waits out the window): $(cat "$work/unit/curl.log")"
rm -f "$work/unit/src/lib-1.0.tar.gz" "$work/unit/curl.log"
for fallback in "" "https://up/lib-1.0.tar.gz"; do
    (
        PATH="$work/bin:$PATH" SRC=$work/unit/src WORK=$work/unit
        : > "$WORK/sources.txt"
        fetch "https://flaky/lib-1.0.tar.gz" "$good" ${fallback:+"$fallback"}
        grep -qx "lib-1.0.tar.gz $good https://flaky/lib-1.0.tar.gz" "$WORK/sources.txt"
    ) 2>/dev/null || fail "fetch did not retry a refused connection${fallback:+ before a fallback}"
    rm -f "$work/unit/src/lib-1.0.tar.gz"
done
rm -f "$work/unit/curl.log"
# shellcheck disable=SC2034 # SRC and WORK are read by fetch()
if (PATH="$work/bin:$PATH" SRC=$work/unit/src WORK=$work/unit
    fetch "https://down/lib-1.0.tar.gz" "$good" "https://down/again/lib-1.0.tar.gz") 2>/dev/null; then
    fail "fetch succeeded with every URL down"
fi
tail -n 1 "$work/unit/curl.log" | grep -qx "https://down/again/lib-1.0.tar.gz all" ||
    fail "the last URL did not retry every error: $(cat "$work/unit/curl.log")"
[ ! -e "$work/unit/src/lib-1.0.tar.gz.part" ] || fail "a failed download left a .part file"
# shellcheck disable=SC2034 # SRC and WORK are read by fetch()
if (PATH="$work/bin:$PATH" SRC=$work/unit/src WORK=$work/unit
    fetch "https://down/lib-1.0.tar.gz" "$(printf '%064d' 0)" "https://up/lib-1.0.tar.gz") 2>/dev/null; then
    fail "a fallback URL skipped the SHA-256 check"
fi

# apply_series applies the listed patches in order, skips commented ones, and
# stops on a patch that does not apply.
tree=$work/unit/tree
mkdir -p "$tree/debian/patches"
printf 'one\n' > "$tree/file.c"
printf 'AM_INIT_AUTOMAKE\n' > "$tree/configure.ac"
touch "$tree/configure" "$tree/aclocal.m4" "$tree/config.h.in" "$tree/Makefile.in"
cat > "$tree/debian/patches/first.patch" <<'PATCH'
--- a/file.c
+++ b/file.c
@@ -1 +1 @@
-one
+two
PATCH
cat > "$tree/debian/patches/second.patch" <<'PATCH'
--- a/file.c
+++ b/file.c
@@ -1 +1 @@
-two
+three
PATCH
printf 'first.patch\n#skipped.patch\n\nsecond.patch\n' > "$tree/debian/patches/series"
(cd "$tree" && apply_series debian/patches) || fail "apply_series failed on a good series"
[ "$(cat "$tree/file.c")" = three ] || fail "apply_series did not apply the series in order"
[ "$tree/Makefile.in" -nt "$tree/configure.ac" ] || fail "Makefile.in is not newer than its inputs"
if (cd "$tree" && apply_series debian/patches) >/dev/null 2>&1; then
    fail "apply_series went on after a patch that does not apply"
fi
echo "static PHP sources: pinned SHA-256 for every source; a tampered tarball stops the build; fetch falls back to the next URL; the patch series applies in order"

# The notices that list what those sources became (CI runs this script).
bash "$here/test-third-party-notices.sh"

# macOS's nghttp2 and brotli (c/tools/build-darwin-deps.sh): the same pins,
# and Ubuntu's nghttp2 security patches; this one downloads the two pinned
# Ubuntu nghttp2 files.
bash "$here/test-darwin-deps-sources.sh"
