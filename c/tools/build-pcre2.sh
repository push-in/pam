#!/usr/bin/env bash
# Build PCRE2 from the pinned source the static engine uses (card #348): the
# shared library of the Linux PHP bundle (the shared aarch64 release and the
# development and CI bundle of scripts/build-c.sh), and the static library of
# the Android, iOS, tvOS and macOS PHP runtimes (card #862).
#
#   c/tools/build-pcre2.sh fetch            download and check the source only
#   c/tools/build-pcre2.sh shared <prefix>  <prefix>/lib/libpcre2-8.so.0, with
#                                           JIT, for scripts/build-php-bundle.sh
#                                           (PCRE2_PREFIX)
#   c/tools/build-pcre2.sh static <prefix>  <prefix>/lib/libpcre2-8.a and
#                                           <prefix>/include/pcre2.h, without
#                                           JIT, for PHP's --with-external-pcre
#                                           in runtime-builder/android/build.sh
#                                           and runtime-builder/ios/build.sh
# The build also leaves <prefix>/third-party/: used.txt and the source
# tarball, for THIRD-PARTY-NOTICES.
#
# The static x86_64 engine builds PCRE2 itself (c/tools/build-static-php.sh,
# PCRE2_VERSION and PCRE2_SHA256, read from there so both stay one pin). The
# shared bundle otherwise copies the libpcre2-8.so.0 of the build container,
# packages.sury.org's, which can lag a security release (10.50: seven
# advisories that reach PHP, three in the JIT that PHP turns on). libphp.so
# and the extensions only need the soname libpcre2-8.so.0 and PCRE2's stable
# ABI, so a newer build loads in place of the distribution's.
#
#   WORK=dir        scratch directory (default mktemp; removed at the end)
#   SRC_CACHE=dir   where downloaded sources are kept (default WORK/src)
#   SOURCES_LOG=f   append "file sha256 url" per source (default WORK/sources.txt)
#   JOBS=n          parallel jobs (default nproc)
#   HOST=triplet    cross-compile (e.g. aarch64-linux-gnu) with CC and STRIP
#                   from the environment, and AR and RANLIB when set (static)
#   BUILD=triplet   the build machine, for a HOST that config.sub reads as the
#                   same machine (aarch64-apple-darwin for an iOS device on an
#                   Apple silicon Mac): keeps configure cross-compiling
#   TARGET_CFLAGS=flags  added to CFLAGS and LDFLAGS (static): the Apple
#                   runtimes' -arch, -isysroot and deployment target
#
# Needs gcc (or CC), make, curl, bzip2 and sha256sum or shasum.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
mode=${1:-}
prefix=${2:-}
case $mode in
    fetch) ;;
    shared|static)
        [ -n "$prefix" ] || { echo "usage: build-pcre2.sh $mode <prefix>" >&2; exit 64; }
        mkdir -p "$prefix"
        prefix=$(cd "$prefix" && pwd)
        ;;
    *) sed -n '2,/^set -e/p' "$0" | sed -e '$d' -e 's/^# \{0,1\}//' >&2; exit 64 ;;
esac

PCRE2_VERSION=$(sed -n 's/^PCRE2_VERSION=//p' "$here/build-static-php.sh")
PCRE2_SHA256=$(sed -n 's/^PCRE2_SHA256=//p' "$here/build-static-php.sh")
[[ $PCRE2_VERSION =~ ^[0-9]+\.[0-9]+$ ]] ||
    { echo "build-pcre2: no PCRE2_VERSION in build-static-php.sh" >&2; exit 1; }

if [ -z "${WORK:-}" ]; then
    WORK=$(mktemp -d "${TMPDIR:-/tmp}/pam-pcre2.XXXXXX")
    trap 'rm -rf -- "$WORK"' EXIT
fi
mkdir -p "$WORK"
WORK=$(cd "$WORK" && pwd)
SRC=${SRC_CACHE:-$WORK/src}
mkdir -p "$SRC"
JOBS=${JOBS:-$(nproc)}
HOST=${HOST:-}
# shellcheck source=c/tools/sources.sh
. "$here/sources.sh"

tarball=pcre2-$PCRE2_VERSION.tar.bz2
fetch "https://github.com/PCRE2Project/pcre2/releases/download/pcre2-$PCRE2_VERSION/$tarball" "$PCRE2_SHA256"
[ "$mode" != fetch ] || exit 0

log() { printf '\n== build-pcre2: %s\n' "$*"; }
STRIP=${STRIP:-strip}
configure_cross=()
if [ -n "$HOST" ]; then
    configure_cross=("--host=$HOST" "CC=${CC:?HOST needs CC}")
    [ -z "${AR:-}" ] || configure_cross+=("AR=$AR")
    [ -z "${RANLIB:-}" ] || configure_cross+=("RANLIB=$RANLIB")
    [ -z "${BUILD:-}" ] || configure_cross+=("--build=$BUILD")
fi
TARGET_CFLAGS=${TARGET_CFLAGS:-}

log "PCRE2 $PCRE2_VERSION"
rm -rf "$WORK/pcre2-$PCRE2_VERSION"
tar -xjf "$SRC/$tarball" -C "$WORK"

# For THIRD-PARTY-NOTICES (scripts/third-party-notices.sh, src: line of
# c/tools/third-party.tsv): the tarball holds LICENCE.md.
third_party() {
    mkdir -p "$prefix/third-party/sources"
    cp "$SRC/$tarball" "$prefix/third-party/sources/$tarball"
    echo "src $tarball" > "$prefix/third-party/used.txt"
}

if [ "$mode" = static ]; then
    # The mobile runtimes run PHP with pcre.jit off (W^X on Android, code
    # signing on iOS; the bundled pcre2lib was built the same way,
    # --with-pcre-jit=no), so no JIT here: it would be dead code in every app.
    # Hidden visibility keeps PCRE2's symbols out of the dynamic symbol table
    # of the library that links it.
    (cd "$WORK/pcre2-$PCRE2_VERSION" &&
        CFLAGS="-O2 -fPIC -fstack-protector-strong -fvisibility=hidden -ffunction-sections -fdata-sections $TARGET_CFLAGS" \
            LDFLAGS="$TARGET_CFLAGS" \
            ./configure ${configure_cross[@]+"${configure_cross[@]}"} \
            --prefix="$prefix" --libdir="$prefix/lib" --disable-shared --enable-static \
            --enable-pcre2-8 --disable-pcre2-16 --disable-pcre2-32 --disable-jit --enable-unicode \
            > "$WORK/pcre2-configure.log" 2>&1 &&
        nice -n 10 make -j"$JOBS" libpcre2-8.la >> "$WORK/pcre2-configure.log" 2>&1) ||
        { tail -n 40 "$WORK/pcre2-configure.log"; exit 1; }
    built="$WORK/pcre2-$PCRE2_VERSION"
    ! grep -q '^#define SUPPORT_JIT' "$built/src/config.h" ||
        { echo "build-pcre2: the static PCRE2 must not compile in the JIT" >&2; exit 1; }
    # The header PHP compiles against must be the pinned release's.
    header_version=$(awk '$2 == "PCRE2_MAJOR" { major = $3 } $2 == "PCRE2_MINOR" { minor = $3 }
        END { print major "." minor }' "$built/src/pcre2.h")
    [ "$header_version" = "$PCRE2_VERSION" ] ||
        { echo "build-pcre2: pcre2.h is $header_version, the pin is $PCRE2_VERSION" >&2; exit 1; }
    mkdir -p "$prefix/lib" "$prefix/include"
    cp "$built/.libs/libpcre2-8.a" "$prefix/lib/libpcre2-8.a"
    cp "$built/src/pcre2.h" "$prefix/include/pcre2.h"
    # -S: --strip-debug for GNU and LLVM strip, the only spelling Apple's has.
    "$STRIP" -S "$prefix/lib/libpcre2-8.a"
    rm -rf "$built"
    third_party
    log "done: $prefix/lib/libpcre2-8.a"
    exit 0
fi
# Only the 8-bit library, as the distribution's libpcre2-8-0 package: JIT and
# Unicode on, no pcre2grep, pcre2test nor POSIX wrapper in the prefix.
(cd "$WORK/pcre2-$PCRE2_VERSION" &&
    CFLAGS="-O2 -fstack-protector-strong -D_FORTIFY_SOURCE=2 -fPIC" ./configure ${configure_cross[@]+"${configure_cross[@]}"} \
        --prefix="$prefix" --libdir="$prefix/lib" --enable-shared --disable-static \
        --enable-pcre2-8 --disable-pcre2-16 --disable-pcre2-32 --enable-jit --enable-unicode \
        > "$WORK/pcre2-configure.log" 2>&1 &&
    nice -n 10 make -j"$JOBS" libpcre2-8.la >> "$WORK/pcre2-configure.log" 2>&1) ||
    { tail -n 40 "$WORK/pcre2-configure.log"; exit 1; }
mkdir -p "$prefix/lib"
cp -L "$WORK/pcre2-$PCRE2_VERSION/.libs/libpcre2-8.so.0" "$prefix/lib/libpcre2-8.so.0"
"$STRIP" --strip-unneeded "$prefix/lib/libpcre2-8.so.0"

# The soname libphp.so asks for, nothing beyond libc, and the JIT compiled
# in (PHP's pcre.jit needs it; pcre2_jit_compile exists either way).
pcre2_dynamic=$(LC_ALL=C readelf -d "$prefix/lib/libpcre2-8.so.0")
grep -q 'Library soname: \[libpcre2-8.so.0\]' <<< "$pcre2_dynamic" ||
    { echo "build-pcre2: libpcre2-8.so.0 has another soname" >&2; exit 1; }
pcre2_needed=$(awk '/NEEDED/ { gsub(/[][]/, "", $NF); print $NF }' <<< "$pcre2_dynamic" |
    grep -v -E '^(libc\.so\.6|ld-linux-[a-z0-9_-]+\.so\.[0-9])$' || true)
[ -z "$pcre2_needed" ] ||
    { echo "build-pcre2: libpcre2-8.so.0 needs more than libc: $pcre2_needed" >&2; exit 1; }
grep -q '^#define SUPPORT_JIT' "$WORK/pcre2-$PCRE2_VERSION/src/config.h" ||
    { echo "build-pcre2: PCRE2 was configured without JIT" >&2; exit 1; }
rm -rf "$WORK/pcre2-$PCRE2_VERSION"

third_party
log "done: $prefix/lib/libpcre2-8.so.0"
