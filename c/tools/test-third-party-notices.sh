#!/usr/bin/env bash
# scripts/third-party-notices.sh writes one section per component the build
# used, with the PHP notice on top, and refuses anything the build used that
# no component claims, a component without its license text, an item two
# components claim, and a license PAM's Apache-2.0 cannot ship. Needs neither a compiler nor the network.
#
# Usage: c/tools/test-third-party-notices.sh
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
script=$here/../../scripts/third-party-notices.sh
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
fail() {
    echo "test-third-party-notices: $*" >&2
    exit 1
}

# Fixture: an upstream tarball, an extracted Ubuntu package and a vendored
# directory.
mkdir -p "$work/src/php-8.5.13" "$work/root/usr/share/doc/libpng-dev" "$work/repo/c/third_party/nghttp3"
printf 'PHP LICENSE TEXT\n' > "$work/src/php-8.5.13/LICENSE"
tar -C "$work/src" -cJf "$work/src/php-8.5.13.tar.xz" php-8.5.13
# A GitHub tag tarball (v1.4.2.tar.gz) and an Ubuntu source package (.orig
# with its .debian patches, and the -dev package of the same library).
mkdir -p "$work/src/libavif-1.4.2" "$work/src/libxslt-1.1.34"
printf 'AVIF LICENSE TEXT\n' > "$work/src/libavif-1.4.2/LICENSE"
tar -C "$work/src" -czf "$work/src/v1.4.2.tar.gz" libavif-1.4.2
printf 'XSLT COPYRIGHT TEXT\n' > "$work/src/libxslt-1.1.34/Copyright"
tar -C "$work/src" -czf "$work/src/libxslt_1.1.34.orig.tar.gz" libxslt-1.1.34
printf 'PNG COPYRIGHT TEXT\n' > "$work/root/usr/share/doc/libpng-dev/copyright"
printf 'NGHTTP3 COPYING TEXT\n' > "$work/repo/c/third_party/nghttp3/COPYING"
printf '#define NGHTTP3_VERSION "1.19.0"\n' > "$work/repo/c/third_party/nghttp3/version.h"
# -dev packages that point at their library's copyright, which only the host
# root (the build container) has: a linked file and a linked directory.
mkdir -p "$work/root/usr/share/doc/libssl-dev" "$work/host/usr/share/doc/libssl3" "$work/host/usr/share/doc/libbz2-1.0"
ln -s ../libssl3/copyright "$work/root/usr/share/doc/libssl-dev/copyright"
ln -s libbz2-1.0 "$work/root/usr/share/doc/libbz2-dev"
printf 'SSL COPYRIGHT TEXT\n' > "$work/host/usr/share/doc/libssl3/copyright"
printf 'BZIP2 COPYRIGHT TEXT\n' > "$work/host/usr/share/doc/libbz2-1.0/copyright"
tab=$'\t'
cat > "$work/components.tsv" <<EOF
# name	SPDX	match	texts	version
PHP${tab}PHP-3.01${tab}src:php-*.tar.xz deb:libphp8.*-embed_* so:libphp.so${tab}src:php-*.tar.xz:LICENSE|doc:libphp8.*-embed${tab}-
libpng${tab}Libpng${tab}deb:libpng-dev_* a:libpng16.a${tab}doc:libpng-dev${tab}-
nghttp3${tab}MIT${tab}dir:c/third_party/nghttp3${tab}repo:c/third_party/nghttp3/COPYING${tab}define:c/third_party/nghttp3/version.h:NGHTTP3_VERSION
OpenSSL (Ubuntu)${tab}Apache-2.0${tab}deb:libssl-dev_*${tab}doc:libssl-dev${tab}-
bzip2${tab}bzip2-1.0.6${tab}deb:libbz2-dev_*${tab}doc:libbz2-dev${tab}-
libavif${tab}BSD-2-Clause${tab}src:v*.tar.gz so:libavif.so.*${tab}src:v*.tar.gz:LICENSE${tab}-
libxslt${tab}MIT${tab}src:libxslt_* deb:libxslt1-dev_* a:libxslt.a${tab}src:libxslt_*.orig.tar.gz:Copyright${tab}-
Unused${tab}MIT${tab}a:libunused.a${tab}repo:does/not/exist${tab}1.0
EOF
cat > "$work/used.txt" <<'EOF'
src php-8.5.13.tar.xz
deb libpng-dev_1.6.37-3build5_amd64.deb
a libpng16.a
dir c/third_party/nghttp3
deb libssl-dev_3.0.2-0ubuntu1.31_amd64.deb
deb libbz2-dev_1.0.8-5ubuntu0.1_amd64.deb
deb libxslt1-dev_1.1.34-4ubuntu0.22.04.5_amd64.deb
src libxslt_1.1.34.orig.tar.gz
src libxslt_1.1.34-4ubuntu0.22.04.5.debian.tar.xz
a libxslt.a
src v1.4.2.tar.gz
so libavif.so.16
EOF
run() {
    bash "$script" --components "$work/components.tsv" --used "$work/used.txt" --sources "$work/src" \
        --docroot "$work/empty" --docroot "$work/root" --docroot "$work/host" --repo "$work/repo" --out "$work/NOTICES"
}

run || fail "the fixture build was refused"
notices=$(cat "$work/NOTICES")
grep -q 'This product includes PHP software, freely available from' <<< "$notices" || fail "no PHP notice"
for expected in 'PHP 8.5.13' 'License: PHP-3.01' 'PHP LICENSE TEXT' \
    'libpng 1.6.37-3build5' 'License: Libpng' 'PNG COPYRIGHT TEXT' \
    'nghttp3 1.19.0' 'NGHTTP3 COPYING TEXT' 'OpenSSL (Ubuntu) 3.0.2-0ubuntu1.31' 'SSL COPYRIGHT TEXT' \
    'bzip2 1.0.8-5ubuntu0.1' 'BZIP2 COPYRIGHT TEXT' 'libavif 1.4.2' 'AVIF LICENSE TEXT' \
    'libxslt 1.1.34-4ubuntu0.22.04.5' 'XSLT COPYRIGHT TEXT'; do
    grep -qxF "$expected" <<< "$notices" || fail "missing line: $expected"
done
! grep -q Unused <<< "$notices" || fail "a component the build did not use was listed"

refused() {
    local why=$1 expected=$2 output status=0
    output=$(run 2>&1) || status=$?
    [ "$status" -ne 0 ] || fail "accepted $why"
    grep -qF "$expected" <<< "$output" || fail "$why: unexpected message: $output"
}

# Something the build used that no component claims.
printf 'so libheif.so.1\n' >> "$work/used.txt"
refused "an unclaimed shared library" "no component in components.tsv for: so libheif.so.1"
sed -i '$d' "$work/used.txt"

# A component dropped from the list.
grep -v '^libpng' "$work/components.tsv" > "$work/c" && mv "$work/c" "$work/components.tsv"
refused "a dropped component" "deb libpng-dev_1.6.37-3build5_amd64.deb a libpng16.a"
printf 'libpng\tLibpng\tdeb:libpng-dev_* a:libpng16.a\tdoc:libpng-dev\t-\n' >> "$work/components.tsv"

# A license text that is not there.
rm "$work/root/usr/share/doc/libpng-dev/copyright"
refused "a missing copyright file" "no usr/share/doc/libpng-dev/copyright"
printf 'PNG COPYRIGHT TEXT\n' > "$work/root/usr/share/doc/libpng-dev/copyright"

# A linked copyright whose target no root has.
rm "$work/host/usr/share/doc/libssl3/copyright"
refused "a dangling copyright link" "usr/share/doc/libssl-dev points at libssl3"
printf 'SSL COPYRIGHT TEXT\n' > "$work/host/usr/share/doc/libssl3/copyright"

# Two components claiming the same item.
printf 'Other\tMIT\ta:libpng*.a\trepo:c/third_party/nghttp3/COPYING\t1.0\n' >> "$work/components.tsv"
refused "an item two components claim" "a libpng16.a matches both"
sed -i '$d' "$work/components.tsv"

run || fail "the restored fixture was refused"
[ ! -e "$work/NOTICES.tmp" ] || fail "a temporary file was left behind"

# The shared build: PHP comes from the distribution's package, so its text
# is the package's copyright (the second alternative, a glob).
rm "$work/src/php-8.5.13.tar.xz"
mkdir -p "$work/host/usr/share/doc/libphp8.5-embed"
printf 'PHP PACKAGE COPYRIGHT\n' > "$work/host/usr/share/doc/libphp8.5-embed/copyright"
printf '%s\n' 'deb libphp8.5-embed_8.5.13-1+ubuntu22.04.1+deb.sury.org+1_arm64.deb' 'so libphp.so' > "$work/used.txt"
run || fail "the shared fixture was refused"
grep -qxF 'PHP 8.5.13-1+ubuntu22.04.1+deb.sury.org+1' "$work/NOTICES" || fail "no PHP package version"
grep -qxF 'PHP PACKAGE COPYRIGHT' "$work/NOTICES" || fail "no PHP package copyright"
# A library unpacked outside dpkg has no package to name its version: an
# error, unless the caller accepts it.
printf '%s\n' 'so libphp.so' > "$work/used.txt"
refused "a component without a version" "'PHP' has no version"
bash "$script" --components "$work/components.tsv" --used "$work/used.txt" --docroot "$work/host" \
    --unknown-version-ok --out "$work/NOTICES" 2>/dev/null || fail "--unknown-version-ok was refused"
grep -qxF 'PHP (version not recorded)' "$work/NOTICES" || fail "no unknown-version marker"
printf '%s\n' 'deb libphp8.5-embed_8.5.13-1+ubuntu22.04.1+deb.sury.org+1_arm64.deb' 'so libphp.so' > "$work/used.txt"
rm "$work/host/usr/share/doc/libphp8.5-embed/copyright"
refused "a text none of the alternatives has" "no source tarball php-*.tar.xz in $work/src"

# A step that had the sources (the macOS PHP runtime) wrote its notices; the
# packaging appends their sections after its own, without a second header.
printf 'nghttp3\tMIT\tdir:c/third_party/nghttp3\trepo:c/third_party/nghttp3/COPYING\t1.19.0\n' > "$work/components.tsv"
printf 'dir c/third_party/nghttp3\n' > "$work/used.txt"
cp "$work/NOTICES" "$work/EARLIER"
bash "$script" --components "$work/components.tsv" --used "$work/used.txt" --repo "$work/repo" \
    --include "$work/EARLIER" --out "$work/NOTICES" || fail "--include was refused"
[ "$(grep -c '^THIRD-PARTY NOTICES$' "$work/NOTICES")" = 1 ] || fail "the included header was repeated"
grep -qxF 'nghttp3 1.19.0' "$work/NOTICES" || fail "lost its own section"
grep -q '^PHP ' "$work/NOTICES" || fail "lost the included section"
printf 'no sections\n' > "$work/EARLIER"
output=$(bash "$script" --components "$work/components.tsv" --used "$work/used.txt" --repo "$work/repo" \
    --include "$work/EARLIER" --out "$work/NOTICES" 2>&1) && fail "accepted an include without sections"
grep -qF 'has no component section' <<< "$output" || fail "unexpected include message: $output"

# License gate (card #566): PAM is Apache-2.0.
cat > "$work/components.tsv" <<EOF
nghttp3${tab}MIT${tab}dir:c/third_party/nghttp3${tab}repo:c/third_party/nghttp3/COPYING${tab}1.19.0
GCC runtime${tab}GPL-3.0-or-later WITH GCC-exception-3.1${tab}a:libstdc++.a${tab}repo:c/third_party/nghttp3/COPYING${tab}12
FreeType${tab}FTL OR GPL-2.0-or-later${tab}a:libfreetype.a${tab}repo:c/third_party/nghttp3/COPYING${tab}2.11
GnuTLS${tab}LGPL-2.1-or-later${tab}a:libgnutls.a so:libgnutls.so.*${tab}repo:c/third_party/nghttp3/COPYING${tab}3.7
Nettle${tab}LGPL-3.0-or-later OR GPL-2.0-or-later${tab}so:libnettle.so.*${tab}repo:c/third_party/nghttp3/COPYING${tab}3.7
libimagequant${tab}GPL-3.0-or-later${tab}deb:libimagequant-dev_* a:libimagequant.a so:libimagequant.so.*${tab}repo:c/third_party/nghttp3/COPYING${tab}2.17
x265${tab}GPL-2.0-or-later${tab}so:libx265.so.*${tab}repo:c/third_party/nghttp3/COPYING${tab}3.5
libaom${tab}BSD-2-Clause AND LicenseRef-AOM-Patent-License-1.0${tab}so:libaom.so.*${tab}repo:c/third_party/nghttp3/COPYING${tab}3.15
EOF
gate() {
    bash "$script" --components "$work/components.tsv" --used "$work/used.txt" --repo "$work/repo" \
        --out "$work/NOTICES" "$@"
}
refused_gate() {
    local why=$1 expected=$2 output status=0
    shift 2
    output=$(gate "$@" 2>&1) || status=$?
    [ "$status" -ne 0 ] || fail "the license gate accepted $why"
    grep -qF "$expected" <<< "$output" || fail "$why: unexpected message: $output"
    [ ! -e "$work/NOTICES.tmp" ] || fail "$why: a temporary file was left behind"
}
# A runtime exception, a permissive alternative, an AND of permissive terms,
# LGPL as a shared library and a GPL -dev package that is only a build input.
printf '%s\n' 'dir c/third_party/nghttp3' 'a libstdc++.a' 'a libfreetype.a' 'so libgnutls.so.30' \
    'so libnettle.so.8' 'so libaom.so.3' 'deb libimagequant-dev_2.17.0-1_amd64.deb' > "$work/used.txt"
gate || fail "the license gate refused permissive, excepted, shared LGPL or build-only components"
grep -qxF 'GnuTLS 3.7' "$work/NOTICES" || fail "the shared LGPL component is not listed"
grep -qxF 'libimagequant 2.17' "$work/NOTICES" || fail "the build-only GPL package is not listed"
for item in 'a libimagequant.a' 'so libimagequant.so.0' 'so libx265.so.199'; do
    printf '%s\n' 'dir c/third_party/nghttp3' "$item" > "$work/used.txt"
    refused_gate "GPL code ($item)" "is GPL"
done
printf '%s\n' 'so libx265.so.199' 'a libimagequant.a' > "$work/used.txt"
output=$(gate 2>&1) && fail "the license gate accepted two GPL components"
for name in 'x265 (GPL-2.0-or-later)' 'libimagequant (GPL-3.0-or-later)'; do
    grep -qF "license: $name is GPL" <<< "$output" || fail "not every refusal was reported: $output"
done
# LGPL linked in: refused, unless the static LGPL list names it with a reason.
printf '%s\n' 'a libgnutls.a' > "$work/used.txt"
refused_gate "static LGPL" "GnuTLS (LGPL-2.1-or-later) is linked in statically"
printf '# name\treason\nGnuTLS\tcurl, card #571\n' > "$work/static-lgpl.tsv"
gate --static-lgpl "$work/static-lgpl.tsv" || fail "a listed static LGPL component was refused"
printf 'Nettle\tanother component\n' > "$work/static-lgpl.tsv"
refused_gate "static LGPL listed under another name" "is linked in statically" --static-lgpl "$work/static-lgpl.tsv"
printf 'GnuTLS\n' > "$work/static-lgpl.tsv"
refused_gate "a static LGPL line without a reason" "'GnuTLS' needs a reason" --static-lgpl "$work/static-lgpl.tsv"
# The list does not excuse GPL.
printf 'libimagequant\tno\n' > "$work/static-lgpl.tsv"
printf '%s\n' 'a libimagequant.a' > "$work/used.txt"
refused_gate "GPL on the static LGPL list" "is GPL" --static-lgpl "$work/static-lgpl.tsv"
# An expression the gate cannot read is refused, not guessed.
printf 'Grouped\t(MIT OR GPL-2.0-only) AND BSD-3-Clause\tso:libgrouped.so\trepo:c/third_party/nghttp3/COPYING\t1\n' \
    >> "$work/components.tsv"
printf '%s\n' 'so libgrouped.so' > "$work/used.txt"
refused_gate "an SPDX expression with parentheses" "SPDX expression with parentheses"

echo "Third-party notices: every used item has a component and its license text; an unclaimed item, a dropped component, a missing text, a double claim, GPL code or LGPL linked in without a reason stops the build"
