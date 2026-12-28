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
libpng${tab}libpng-2.0${tab}deb:libpng-dev_* a:libpng16.a${tab}doc:libpng-dev${tab}-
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
    'libpng 1.6.37-3build5' 'License: libpng-2.0' 'PNG COPYRIGHT TEXT' \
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
printf 'libpng\tlibpng-2.0\tdeb:libpng-dev_* a:libpng16.a\tdoc:libpng-dev\t-\n' >> "$work/components.tsv"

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

# A define: version (the vendored headers' upstream version) gives way to the
# Ubuntu source package or package built from that same upstream version,
# which names the patched build (macOS's nghttp2, c/tools/build-darwin-deps.sh,
# and the Linux libnghttp2-dev); the vendored directory alone keeps the
# define, and so does a build of another upstream version.
mkdir -p "$work/n2/src/nghttp2-1.43.0" "$work/n2/repo/c/third_party/nghttp2/nghttp2"
printf 'NGHTTP2 COPYING TEXT\n' > "$work/n2/src/nghttp2-1.43.0/COPYING"
tar -C "$work/n2/src" -cjf "$work/n2/src/nghttp2_1.43.0.orig.tar.bz2" nghttp2-1.43.0
cp "$work/n2/src/nghttp2-1.43.0/COPYING" "$work/n2/repo/c/third_party/nghttp2/COPYING"
printf '#define NGHTTP2_VERSION "1.43.0"\n' > "$work/n2/repo/c/third_party/nghttp2/nghttp2/nghttp2ver.h"
printf 'nghttp2\tMIT\tsrc:nghttp2_* deb:libnghttp2-dev_* dir:c/third_party/nghttp2\t%s\t%s\n' \
    'src:nghttp2_*.orig.tar.*:COPYING|repo:c/third_party/nghttp2/COPYING' \
    'define:c/third_party/nghttp2/nghttp2/nghttp2ver.h:NGHTTP2_VERSION' > "$work/n2/components.tsv"
nghttp2_notices() { # used items... -> the version line
    printf '%s\n' "$@" > "$work/n2/used.txt"
    bash "$script" --components "$work/n2/components.tsv" --used "$work/n2/used.txt" --sources "$work/n2/src" \
        --repo "$work/n2/repo" --out "$work/n2/NOTICES" || fail "nghttp2 fixture refused: $*"
    grep '^nghttp2 ' "$work/n2/NOTICES"
}
[ "$(nghttp2_notices 'src nghttp2_1.43.0.orig.tar.bz2' 'src nghttp2_1.43.0-1ubuntu0.5.debian.tar.xz' \
    'dir c/third_party/nghttp2')" = 'nghttp2 1.43.0-1ubuntu0.5' ] || fail "the Ubuntu source package's revision is not the version"
grep -qxF 'NGHTTP2 COPYING TEXT' "$work/n2/NOTICES" || fail "no nghttp2 text from the orig tarball"
[ "$(nghttp2_notices 'deb libnghttp2-dev_1.43.0-1ubuntu0.5_amd64.deb' 'dir c/third_party/nghttp2')" = \
    'nghttp2 1.43.0-1ubuntu0.5' ] || fail "the package's revision is not the version"
[ "$(nghttp2_notices 'dir c/third_party/nghttp2')" = 'nghttp2 1.43.0' ] || fail "the vendored copy lost its define version"
[ "$(nghttp2_notices 'deb libnghttp2-dev_1.52.0-1ubuntu0.1_amd64.deb' 'dir c/third_party/nghttp2')" = \
    'nghttp2 1.43.0' ] || fail "a package of another upstream version replaced the define version"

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

# A .tgz upstream tarball names its version without the extension (OpenLDAP).
printf 'OpenLDAP\tOLDAP-2.8\tsrc:openldap-*.tgz\trepo:c/third_party/nghttp3/COPYING\t-\n' > "$work/components.tsv"
printf 'src openldap-2.6.16.tgz\n' > "$work/used.txt"
bash "$script" --components "$work/components.tsv" --used "$work/used.txt" --repo "$work/repo" \
    --out "$work/NOTICES" || fail "a .tgz source was refused"
grep -qxF 'OpenLDAP 2.6.16' "$work/NOTICES" || fail "the .tgz version kept its extension: $(grep '^OpenLDAP' "$work/NOTICES")"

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
refused_gate "an SPDX expression with parentheses" "is not a reviewed SPDX id"
# The gate is an allow list of exact SPDX ids: anything else is refused,
# whatever the other alternatives or terms say.
sed -i '$d' "$work/components.tsv"
printf '%s\n' 'so libprobe.so' > "$work/used.txt"
probe() {
    printf 'Probe\t%s\tso:libprobe.so\trepo:c/third_party/nghttp3/COPYING\t1\n' "$1" >> "$work/components.tsv"
}
unprobe() {
    sed -i '$d' "$work/components.tsv"
}
for spdx in 'NOASSERTION' 'NONE' 'LicenseRef-Proprietary' 'OSL-3.0' 'EUPL-1.2' 'SSPL-1.0' 'CC-BY-SA-4.0' 'Sleepycat' \
    'GPL-2.0+' 'gpl-3.0-only' 'mit' 'MIT and GPL-2.0-only' 'mit AND gpl-3.0-or-later' 'MIT or GPL-2.0-only' \
    ' GPL-3.0-only' 'MIT ' 'MIT  AND BSD-3-Clause' 'MIT OR ' 'AND MIT' 'MIT OR OSL-3.0' 'MIT|GPL-2.0-only' \
    'MIT & BSD-3-Clause' 'GPL-2.0-only WITH GCC-exception-3.1' 'GPL-2.0-or-later WITH Classpath-exception-2.0' \
    'MIT WITH PCRE2-exception' 'BSD-3-Clause WITH Autoconf-exception-3.0'; do
    probe "$spdx"
    if [ "$spdx" = NOASSERTION ]; then
        refused_gate "SPDX '$spdx'" "Probe (NOASSERTION) has no reviewed license"
    else
        refused_gate "SPDX '$spdx'" "is not a reviewed SPDX id"
    fi
    unprobe
done
# GPL stays GPL in every spelling the allow list knows.
for spdx in 'GPL-3.0-or-later' 'AGPL-3.0-only' 'MIT AND GPL-2.0-only' 'GPL-3.0-only WITH Classpath-exception-2.0'; do
    probe "$spdx"
    case $spdx in
        *Classpath*) refused_gate "SPDX '$spdx'" "is not a reviewed SPDX id" ;;
        *) refused_gate "SPDX '$spdx'" "is GPL" ;;
    esac
    unprobe
done
for spdx in 'MIT OR GPL-2.0-only' 'BSD-3-Clause WITH PCRE2-exception' 'GPL-3.0-or-later WITH GCC-exception-3.1' \
    'Zend-2.0 AND BSL-1.0 AND BSD-Source-Code' 'LGPL-2.0-or-later' 'NOASSERTION OR MIT'; do
    probe "$spdx"
    gate || fail "the license gate refused SPDX '$spdx'"
    unprobe
done
# NOASSERTION passes only with a reviewed line (name, tab, what was found).
probe NOASSERTION
printf '# name\treason\nProbe\tcopyright file read: MIT-style notices only\n' > "$work/noassertion.tsv"
gate --noassertion "$work/noassertion.tsv" || fail "a reviewed NOASSERTION component was refused"
printf 'Other\tsomething else\n' > "$work/noassertion.tsv"
refused_gate "NOASSERTION reviewed under another name" "has no reviewed license" --noassertion "$work/noassertion.tsv"
printf 'Probe\n' > "$work/noassertion.tsv"
refused_gate "a NOASSERTION line without a reason" "'Probe' needs a reason" --noassertion "$work/noassertion.tsv"
refused_gate "a missing NOASSERTION list" "reviewed list not found" --noassertion "$work/none.tsv"
unprobe

# PHP's bundled libraries (c/tools/php-bundled.tsv): each is its own
# component, from the source build's objects or a distribution's extensions,
# and its repo: copy must be the same text as the tarball's.
bundled=$here/../../scripts/php-bundled-third-party.sh
mkdir -p "$work/php/php-8.5.13/ext/mbstring/libmbfl/mbfl" "$work/php/php-8.5.13/ext/lexbor/lexbor/core" \
    "$work/php/php-8.5.13/sapi/fpm" "$work/php/php-8.5.13/ext/opcache/jit/ir" "$work/repo/copies/ext/mbstring/libmbfl"
printf 'PHP LICENSE TEXT\n' > "$work/php/php-8.5.13/LICENSE"
printf 'REDIST TEXT\n' > "$work/php/php-8.5.13/README.REDIST.BINS"
printf 'MBFL LGPL TEXT\n' | tee "$work/php/php-8.5.13/ext/mbstring/libmbfl/LICENSE" \
    > "$work/repo/copies/ext/mbstring/libmbfl/LICENSE"
printf 'LEXBOR APACHE TEXT\n' > "$work/php/php-8.5.13/ext/lexbor/LICENSE"
printf 'FPM TEXT\n' > "$work/php/php-8.5.13/sapi/fpm/LICENSE"
printf 'IR TEXT\n' > "$work/php/php-8.5.13/ext/opcache/jit/ir/LICENSE"
: > "$work/php/php-8.5.13/ext/mbstring/libmbfl/mbfl/mbfilter.lo"
: > "$work/php/php-8.5.13/ext/lexbor/lexbor/core/array.o"
# README.REDIST.BINS blocks (c/tools/php-redist-blocks.tsv): a directory with
# an object, a source file with its object, a library not compiled and a
# source file without an object.
mkdir -p "$work/php/php-8.5.13/ext/standard" "$work/php/php-8.5.13/main"
: > "$work/php/php-8.5.13/ext/standard/scanf.c"
: > "$work/php/php-8.5.13/ext/standard/scanf.o"
: > "$work/php/php-8.5.13/main/strlcat.c"
tar -C "$work/php" -cJf "$work/src/php-8.5.13.tar.xz" php-8.5.13
printf '%s\n' '# The test blocks' "libmbfl (ext/mbstring)${tab}ext/mbstring/libmbfl" "ext/standard/scanf${tab}ext/standard/scanf" \
    "libgd (ext/gd)${tab}ext/gd/libgd" "main/strlcat${tab}main/strlcat" > "$work/php-redist.tsv"
cat > "$work/php-bundled.tsv" <<EOF
ext/lexbor${tab}core
ext/mbstring/libmbfl${tab}mbstring
ext/opcache/jit/ir${tab}opcache
sapi/fpm${tab}-
EOF
php_bundled() {
    bash "$bundled" --map "$work/php-bundled.tsv" --redist "$work/php-redist.tsv" --tarball php-8.5.13.tar.xz "$@"
}
# Only what was compiled (no JIT objects: no IR), then the README.REDIST.BINS
# paths with an object file (no libgd, and strlcat.c was never compiled).
[ "$(php_bundled --objects "$work/php/php-8.5.13" --source "$work/php/php-8.5.13")" = \
    "$(printf '%s\n' 'src php-8.5.13.tar.xz:ext/lexbor' 'src php-8.5.13.tar.xz:ext/mbstring/libmbfl' \
        'redist php-8.5.13.tar.xz:ext/mbstring/libmbfl' 'redist php-8.5.13.tar.xz:ext/standard/scanf')" ] ||
    fail "php-bundled-third-party.sh listed the wrong libraries for the objects"
[ "$(php_bundled --extensions 'opcache gd')" = \
    "$(printf '%s\n' 'so php-8.5.13.tar.xz:ext/lexbor' 'so php-8.5.13.tar.xz:ext/opcache/jit/ir')" ] ||
    fail "php-bundled-third-party.sh listed the wrong libraries for the extensions"
# A license file in the source no listed directory covers (a PHP update that
# bundles a new library) stops the build, and so does compiling what PAM
# says it never ships.
mkdir -p "$work/php/php-8.5.13/ext/new/libnew"
printf 'NEW\n' > "$work/php/php-8.5.13/ext/new/libnew/COPYING"
output=$(php_bundled --objects "$work/php/php-8.5.13" --source "$work/php/php-8.5.13" 2>&1) &&
    fail "php-bundled-third-party.sh accepted an unlisted bundled license"
grep -qF 'ext/new/libnew/COPYING' <<< "$output" || fail "unexpected bundled message: $output"
rm -r "$work/php/php-8.5.13/ext/new"
: > "$work/php/php-8.5.13/sapi/fpm/fpm.o"
output=$(php_bundled --objects "$work/php/php-8.5.13" 2>&1) && fail "php-bundled-third-party.sh accepted compiled FPM"
grep -qF 'sapi/fpm was compiled' <<< "$output" || fail "unexpected bundled message: $output"
rm "$work/php/php-8.5.13/sapi/fpm/fpm.o"
# A tree without the core objects is not the build tree: an error, not a
# silently shorter list.
output=$(php_bundled --objects "$work/src" 2>&1) && fail "php-bundled-third-party.sh accepted a tree without objects"
grep -qF 'no object file under' <<< "$output" || fail "unexpected bundled message: $output"

# PHP 8.4 (the macOS and iOS runtimes) bundles Lexbor in ext/dom/lexbor, for
# ext/dom, and has no ext/lexbor: given the source, a listed directory the
# version lacks is skipped, a "core" one too; without it, a missing core
# directory still stops the build.
php84=$work/php84/php-8.4.28
mkdir -p "$php84/ext/dom/lexbor/lexbor/core" "$php84/ext/mbstring/libmbfl/mbfl"
printf 'LEXBOR APACHE TEXT\n' > "$php84/ext/dom/lexbor/LICENSE"
printf 'MBFL LGPL TEXT\n' > "$php84/ext/mbstring/libmbfl/LICENSE"
: > "$php84/ext/dom/lexbor/lexbor/core/array.o"
: > "$php84/ext/mbstring/libmbfl/mbfl/mbfilter.lo"
cat > "$work/php-bundled-84.tsv" <<EOF
ext/lexbor${tab}core
ext/dom/lexbor${tab}dom
ext/mbstring/libmbfl${tab}mbstring
EOF
php_bundled_84() {
    bash "$bundled" --map "$work/php-bundled-84.tsv" --redist "$work/php-redist.tsv" --tarball php-8.4.28.tar.xz "$@"
}
[ "$(php_bundled_84 --objects "$php84" --source "$php84")" = \
    "$(printf '%s\n' 'src php-8.4.28.tar.xz:ext/dom/lexbor' 'src php-8.4.28.tar.xz:ext/mbstring/libmbfl' \
        'redist php-8.4.28.tar.xz:ext/mbstring/libmbfl')" ] ||
    fail "php-bundled-third-party.sh listed the wrong libraries for a PHP 8.4 build"
output=$(php_bundled_84 --objects "$php84" 2>&1) &&
    fail "php-bundled-third-party.sh accepted a missing core directory without the source"
grep -qF "no object file under $php84/ext/lexbor" <<< "$output" || fail "unexpected bundled message: $output"
# ext/dom left out of the build: its Lexbor is not listed.
rm "$php84/ext/dom/lexbor/lexbor/core/array.o"
[ "$(php_bundled_84 --objects "$php84" --source "$php84")" = \
    "$(printf '%s\n' 'src php-8.4.28.tar.xz:ext/mbstring/libmbfl' 'redist php-8.4.28.tar.xz:ext/mbstring/libmbfl')" ] ||
    fail "php-bundled-third-party.sh listed Lexbor for a PHP 8.4 build without ext/dom"

# The vendored code (scripts/vendored-third-party.sh) comes from git, which
# refuses a checkout another user owns (the release containers) unless the
# global configuration's safe.directory names it; any git failure stops the
# build instead of leaving the vendored code out of the notices.
vendored=$here/../../scripts/vendored-third-party.sh
repository_root=$(cd "$here/../.." && pwd -P)
mkdir -p "$work/git-owner"
cat > "$work/git-owner/git" <<'EOF'
#!/bin/sh
# git as a release container sees a checkout another user owns.
case $(sed -n 's/^[[:space:]]*directory = //p' "${GIT_CONFIG_GLOBAL:-/nonexistent}" 2>/dev/null) in
    "$PAM_TEST_REPOSITORY") exec "$PAM_TEST_GIT" "$@" ;;
esac
echo "fatal: detected dubious ownership in repository at '$PAM_TEST_REPOSITORY'" >&2
exit 128
EOF
chmod +x "$work/git-owner/git"
real_git=$(command -v git)
output=$(PATH="$work/git-owner:$PATH" PAM_TEST_GIT=$real_git PAM_TEST_REPOSITORY=$repository_root \
    sh "$vendored" 2>&1) || fail "vendored-third-party.sh failed on a checkout another user owns: $output"
for directory in nghttp2 nghttp3 ngtcp2; do
    grep -qx "dir c/third_party/$directory" <<< "$output" || fail "vendored-third-party.sh left out $directory: $output"
done
cat > "$work/git-owner/git" <<'EOF'
#!/bin/sh
echo "fatal: detected dubious ownership in repository" >&2
exit 128
EOF
output=$(PATH="$work/git-owner:$PATH" sh "$vendored" 2>&1) && fail "vendored-third-party.sh ignored a git failure"
grep -qF 'git cannot list the files of' <<< "$output" || fail "unexpected vendored message: $output"

cat > "$work/components.tsv" <<EOF
PHP${tab}PHP-3.01${tab}src:php-*.tar.xz${tab}src:php-*.tar.xz:LICENSE src:php-*.tar.xz:README.REDIST.BINS${tab}-
Lexbor (PHP ext/lexbor)${tab}Apache-2.0${tab}src:php-*.tar.xz:ext/lexbor so:php-*.tar.xz:ext/lexbor${tab}src:php-*.tar.xz:ext/lexbor/LICENSE${tab}-
libmbfl (PHP ext/mbstring)${tab}LGPL-2.1-only${tab}src:php-*.tar.xz:ext/mbstring/libmbfl so:php-*.tar.xz:ext/mbstring/libmbfl${tab}src:php-*.tar.xz:ext/mbstring/libmbfl/LICENSE|repo:copies/ext/mbstring/libmbfl/LICENSE${tab}-
EOF
{
    echo 'src php-8.5.13.tar.xz'
    php_bundled --objects "$work/php/php-8.5.13"
} > "$work/used.txt"
php_gate() {
    gate --sources "$work/src" "$@"
}
# libmbfl is LGPL built into the engine: it needs the static LGPL list.
output=$(php_gate 2>&1) && fail "the license gate accepted PHP's static libmbfl without a reason"
grep -qF 'libmbfl (PHP ext/mbstring) (LGPL-2.1-only) is linked in statically' <<< "$output" ||
    fail "unexpected libmbfl refusal: $output"
printf 'libmbfl (PHP ext/mbstring)\tbundled in PHP\n' > "$work/static-lgpl.tsv"
php_gate --static-lgpl "$work/static-lgpl.tsv" || fail "the PHP fixture was refused"
for expected in 'PHP 8.5.13' 'PHP LICENSE TEXT' 'REDIST TEXT' 'Lexbor (PHP ext/lexbor) 8.5.13' 'LEXBOR APACHE TEXT' \
    'libmbfl (PHP ext/mbstring) 8.5.13' 'License: LGPL-2.1-only' 'MBFL LGPL TEXT'; do
    grep -qxF "$expected" "$work/NOTICES" || fail "PHP notices miss: $expected"
done
# The distribution's PHP: shared, so no static list, and the texts come from
# the repo: copies; the version is the tarball the items name.
php_bundled --extensions mbstring | grep libmbfl > "$work/used.txt"
gate || fail "the shared libmbfl was refused"
grep -qxF 'libmbfl (PHP ext/mbstring) 8.5.13' "$work/NOTICES" || fail "no version for the shared libmbfl"
grep -qxF 'MBFL LGPL TEXT' "$work/NOTICES" || fail "the shared libmbfl has no text"
# A repo: copy that fell behind the tarball's text stops the source build.
printf 'MBFL OLD TEXT\n' > "$work/repo/copies/ext/mbstring/libmbfl/LICENSE"
{
    echo 'src php-8.5.13.tar.xz'
    php_bundled --objects "$work/php/php-8.5.13"
} > "$work/used.txt"
output=$(php_gate --static-lgpl "$work/static-lgpl.tsv" 2>&1) && fail "an outdated repo: copy was accepted"
grep -qF 'copies/ext/mbstring/libmbfl/LICENSE is not the same text as src:php-*.tar.xz:ext/mbstring/libmbfl/LICENSE' \
    <<< "$output" || fail "unexpected copy message: $output"
# A copy of one tarball's text (repo:PATH@TARBALL): the outdated copy still
# stops a build from that tarball, and a build from another PHP version (8.4
# for macOS and iOS, whose texts can differ) takes its tarball's text.
sed -i 's#|repo:copies/ext/mbstring/libmbfl/LICENSE#&@php-8.5.13.tar.xz#' "$work/components.tsv"
output=$(php_gate --static-lgpl "$work/static-lgpl.tsv" 2>&1) &&
    fail "an outdated copy of php-8.5.13.tar.xz's text was accepted"
grep -qF 'copies/ext/mbstring/libmbfl/LICENSE@php-8.5.13.tar.xz is not the same text' <<< "$output" ||
    fail "unexpected copy message: $output"
printf 'PHP LICENSE TEXT\n' > "$php84/LICENSE"
printf 'REDIST 8.4 TEXT\n' > "$php84/README.REDIST.BINS"
printf 'MBFL 8.4 TEXT\n' > "$php84/ext/mbstring/libmbfl/LICENSE"
mkdir -p "$work/src84"
tar -C "$work/php84" -cJf "$work/src84/php-8.4.28.tar.xz" php-8.4.28
printf '%s\n' 'src php-8.4.28.tar.xz' 'src php-8.4.28.tar.xz:ext/mbstring/libmbfl' > "$work/used.txt"
gate --sources "$work/src84" --static-lgpl "$work/static-lgpl.tsv" ||
    fail "a PHP 8.4 build was refused for a copy of php-8.5.13.tar.xz's text"
for expected in 'libmbfl (PHP ext/mbstring) 8.4.28' 'MBFL 8.4 TEXT' 'REDIST 8.4 TEXT'; do
    grep -qxF "$expected" "$work/NOTICES" || fail "PHP 8.4 notices miss: $expected"
done
# README.REDIST.BINS keeps only the blocks of the code the build compiled
# (redist items): the index line and the text of a block whose paths have no
# object go, a numbered list inside a kept block stays, and a block the list
# does not name stays. Without redist items (a distribution's PHP) the text
# stays whole.
redist_php=$work/php-redist/php-8.5.13
mkdir -p "$redist_php" "$work/src-redist"
printf 'PHP LICENSE TEXT\n' > "$redist_php/LICENSE"
cat > "$redist_php/README.REDIST.BINS" <<'EOF'
 1. libgd (ext/gd)
 2. ext/standard/scanf
 3. A block no list names
 4. libmbfl (ext/mbstring)

1. libgd (ext/gd)

GD COPYRIGHT
1. Redistributions of GD


2. ext/standard/scanf

SCANF COPYRIGHT
1. Redistributions of source code must retain the above copyright
4. Neither the name of the author


3. A block

UNKNOWN BLOCK TEXT
EOF
tar -C "$work/php-redist" -cJf "$work/src-redist/php-8.5.13.tar.xz" php-8.5.13
printf '%s\n' "PHP${tab}PHP-3.01${tab}src:php-*.tar.xz${tab}src:php-*.tar.xz:LICENSE src:php-*.tar.xz:README.REDIST.BINS${tab}-" \
    > "$work/components-redist.tsv"
redist_gate() {
    bash "$script" --components "$work/components-redist.tsv" --used "$work/used.txt" --repo "$work/repo" \
        --sources "$work/src-redist" --php-redist "$work/php-redist.tsv" --out "$work/NOTICES" "$@"
}
printf '%s\n' 'src php-8.5.13.tar.xz' 'redist php-8.5.13.tar.xz:ext/standard/scanf' > "$work/used.txt"
redist_gate || fail "the PHP notices with redist items were refused"
sed -n '/^ 2\. ext\/standard\/scanf$/,/^UNKNOWN BLOCK TEXT$/p' "$work/NOTICES" > "$work/redist-kept.txt"
[ "$(cat "$work/redist-kept.txt")" = "$(printf '%s\n' ' 2. ext/standard/scanf' ' 3. A block no list names' '' \
    '2. ext/standard/scanf' '' 'SCANF COPYRIGHT' '1. Redistributions of source code must retain the above copyright' \
    '4. Neither the name of the author' '' '' '3. A block' '' 'UNKNOWN BLOCK TEXT')" ] ||
    fail "README.REDIST.BINS kept the wrong blocks: $(cat "$work/redist-kept.txt")"
for gone in ' 1. libgd (ext/gd)' 'GD COPYRIGHT' ' 4. libmbfl (ext/mbstring)'; do
    ! grep -qxF "$gone" "$work/NOTICES" || fail "README.REDIST.BINS kept a block the build did not compile: $gone"
done
grep -qxF 'PHP LICENSE TEXT' "$work/NOTICES" || fail "the PHP notices lost the PHP license"
printf '%s\n' 'src php-8.5.13.tar.xz' 'redist php-8.5.13.tar.xz:ext/standard/scanf' 'redist php-8.5.13.tar.xz:ext/gd/libgd' > "$work/used.txt"
redist_gate || fail "the PHP notices with gd were refused"
for kept in ' 1. libgd (ext/gd)' 'GD COPYRIGHT' '1. Redistributions of GD' 'SCANF COPYRIGHT'; do
    grep -qxF "$kept" "$work/NOTICES" || fail "README.REDIST.BINS lost the block of a compiled library: $kept"
done
printf '%s\n' 'src php-8.5.13.tar.xz' > "$work/used.txt"
redist_gate || fail "the PHP notices without redist items were refused"
sed -n '/^ 1\. libgd (ext\/gd)$/,/^UNKNOWN BLOCK TEXT$/p' "$work/NOTICES" | cmp -s - "$redist_php/README.REDIST.BINS" ||
    fail "README.REDIST.BINS without redist items is not the whole text"
printf '%s\n' 'src php-8.5.13.tar.xz' 'redist ext/gd/libgd' > "$work/used.txt"
output=$(redist_gate 2>&1) && fail "a redist item without its tarball was accepted"
grep -qF 'malformed redist item ext/gd/libgd' <<< "$output" || fail "unexpected redist message: $output"
# The real list names each block of the real README.REDIST.BINS copy, as
# its index titles them: a PHP update that adds or renames a block needs a
# decision there (an unnamed block would stay in every notices file).
real_titles=$(sed -n '/^$/q;s/^ \{0,1\}[0-9]\{1,\}\. //p' "$here/third-party-texts/php/README.REDIST.BINS")
[ "$(grep -v '^#' "$here/php-redist-blocks.tsv" | cut -f1)" = "$real_titles" ] ||
    fail "c/tools/php-redist-blocks.tsv does not list the blocks of c/tools/third-party-texts/php/README.REDIST.BINS"

# The real PHP copies are the static build's PHP version's texts: a PHP
# update without refreshed copies stops the static build.
static_php_version=$(sed -n 's/^PHP_VERSION=//p' "$here/build-static-php.sh")
origins=$(grep -o 'repo:c/tools/third-party-texts/php/[^|[:space:]]*' "$here/third-party.tsv" | sed 's/.*@//' | sort -u)
[ "$origins" = "php-$static_php_version.tar.xz" ] ||
    fail "c/tools/third-party.tsv's PHP copies are of '$origins', the static build is PHP $static_php_version"
grep -qF "php-$static_php_version" "$here/third-party-texts/php/README" ||
    fail "c/tools/third-party-texts/php/README does not name php-$static_php_version"

# The real components file: every SPDX term is on the allow list, every
# NOASSERTION component is reviewed, and the only GPL components are the ones
# earlier releases shipped (c/tools/third-party-earlier-releases.txt), which
# no build may use any more. One shipped item per component, preferring a
# shared library so the static LGPL rule stays out of the way.
real_used=$work/real-used.txt
: > "$real_used"
while IFS=$'\t' read -r name spdx match rest; do
    case $name in '' | '#'*) continue ;; esac
    item=
    for kind in so a src dir; do
        for pattern in $match; do
            [ -z "$item" ] && [ "${pattern%%:*}" = "$kind" ] || continue
            item=$(sed -e 's/\[[^]]*\]/1/g' -e 's/\*/1/g' <<< "${pattern#*:}")
            item="$kind $item"
        done
    done
    [ -z "$item" ] || echo "$item" >> "$real_used"
done < "$here/third-party.tsv"
output=$(bash "$script" --components "$here/third-party.tsv" --used "$real_used" --repo "$work/repo" \
    --noassertion "$here/third-party-noassertion.tsv" --static-lgpl "$here/third-party-static-lgpl.tsv" \
    --out "$work/NOTICES" 2>&1) && fail "the real components file accepted its GPL components"
refusals=$(grep -F 'third-party-notices: license: ' <<< "$output" | sed 's/^third-party-notices: license: //' | sort)
[ "$refusals" = "$(printf '%s\n' 'JBIG-KIT (GPL-2.0-or-later) is GPL' 'libimagequant (GPL-3.0-or-later) is GPL' \
    'x265 (GPL-2.0-or-later) is GPL')" ] || fail "unexpected license verdicts for c/tools/third-party.tsv: $refusals"
# Every reviewed name is a component.
for list in third-party-noassertion.tsv third-party-static-lgpl.tsv; do
    while IFS=$'\t' read -r name _; do
        case $name in '' | '#'*) continue ;; esac
        cut -f1 "$here/third-party.tsv" | grep -qxF -- "$name" || fail "$list names '$name', which no component is"
    done < "$here/$list"
done

echo "Third-party notices: every used item has a component and its license text; an unclaimed item, a dropped component, a missing text, a double claim, GPL code, LGPL linked in without a reason, an SPDX term off the allow list, an unreviewed NOASSERTION, an unlisted library bundled in PHP, a git failure listing the vendored code or an outdated text copy stops the build"
