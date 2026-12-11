#!/usr/bin/env bash
# Build libgd and its AVIF codecs from pinned sources, without HEIF, for the
# Linux runtime of `pam` (ADR 0014; card #385).
#
#   c/tools/build-gd.sh fetch            download and check the sources only
#   c/tools/build-gd.sh static <prefix>  libgd.a + headers, libavif.so.16
#                                        (c/tools/build-static-php.sh)
#   c/tools/build-gd.sh shared <prefix>  libgd.so.3 + libavif.so.16 (the shared
#                                        aarch64 bundle, scripts/build-php-bundle.sh)
# Both builds also leave <prefix>/third-party/: used.txt and the source
# tarballs, for THIRD-PARTY-NOTICES.
#
# jammy's libavif 0.9.3 (CVE-2025-48174/-48175), libaom, dav1d and libheif get
# security fixes only through Ubuntu Pro, and no repository offers a newer
# libavif for jammy. So:
#   - libgd is Ubuntu's 2.3.3 source package, orig tarball plus debian/ (its
#     patch series, CVE fixes included, is applied in order), built like
#     Debian builds it, plus --without-heif: PHP has no HEIF function. The
#     shared libgd.so.3 has the same ABI as the distribution's, so the gd.so
#     of packages.sury.org loads it unchanged.
#   - libavif.so.16: libavif with dav1d (decoder) and libaom (encoder only),
#     both static and PIC inside it; it needs only libc and libm. No libyuv:
#     libavif converts RGB/YUV itself.
#   - Without TIFF nor libimagequant (card #566): both pull GPL code into the
#     Apache-2.0 archive (libtiff brings jbigkit, GPL-2.0+; libimagequant is
#     GPL-3.0+). PHP has no TIFF function, and imagetruecolortopalette() uses
#     libgd's own quantizer instead; the exported symbols do not change
#     (libgd keeps stubs), so neither does the ABI.
# libgd's other image libraries (PNG, JPEG, WebP, FreeType, Fontconfig, Xpm)
# are the distribution's, found under DEPS_ROOT.
#
#   WORK=dir        scratch directory (default mktemp; removed at the end)
#   SRC_CACHE=dir   where downloaded sources are kept (default WORK/src)
#   SOURCES_LOG=f   append "file sha256 url" per source (default WORK/sources.txt)
#   DEPS_ROOT=dir   prefix of the image libraries' headers (default /usr)
#   JOBS=n          parallel jobs (default nproc)
#   HOST=triplet    cross-compile (e.g. aarch64-linux-gnu) with CC, CXX, AR and
#                   STRIP from the environment
#
# Needs gcc, cmake (or the Android SDK's), meson, ninja, curl, patch, and
# nasm on x86_64.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
mode=${1:-}
prefix=${2:-}
case $mode in
    fetch) ;;
    static | shared)
        [ -n "$prefix" ] || { echo "usage: build-gd.sh $mode <prefix>" >&2; exit 64; }
        mkdir -p "$prefix"
        prefix=$(cd "$prefix" && pwd)
        ;;
    *) sed -n '2,/^set -e/p' "$0" | sed -e '$d' -e 's/^# \{0,1\}//' >&2; exit 64 ;;
esac

# Hashes: libgd's two files carry those of the Sources index of the Ubuntu
# series that publishes them, verified through the archive's signed InRelease.
# libaom's tarball is signed by the AOMedia release key, dav1d's by VideoLAN's
# (which also publishes its SHA-256); libavif publishes none, so its hash is
# the same from two downloads of the tag.
GD_VERSION=2.3.3
GD_UBUNTU=17ubuntu2
GD_SHA256=dd3f1f0bb016edcc0b2d082e8229c822ad1d02223511997c80461481759b1ed2
GD_DEBIAN_SHA256=eafc5bd07fcf904a1cf97cb27583db32f95f5268d3ef434fa41624f47d445dee
AVIF_VERSION=1.4.2
AVIF_SHA256=2b645287340ba5a631d268b551dc2d72bd73ac33335962dd36dcdb6d8366921d
AOM_VERSION=3.15.3
AOM_SHA256=12c01dc731ed7b5a999e28120b45bf58a002ba3435a4ba2cfbc1e084a27c9c04
DAV1D_VERSION=1.5.5
DAV1D_SHA256=ca96b1d0ba3f01f55de7231d775892b64994ba061aaeeaaa4f662a390b3abf9e

if [ -z "${WORK:-}" ]; then
    WORK=$(mktemp -d "${TMPDIR:-/tmp}/pam-gd.XXXXXX")
    trap 'rm -rf -- "$WORK"' EXIT
fi
mkdir -p "$WORK"
WORK=$(cd "$WORK" && pwd)
SRC=${SRC_CACHE:-$WORK/src}
mkdir -p "$SRC"
JOBS=${JOBS:-$(nproc)}
DEPS_ROOT=${DEPS_ROOT:-/usr}
HOST=${HOST:-}
# shellcheck source=c/tools/sources.sh
. "$here/sources.sh"

# The archive pool drops a revision's files soon after a newer one supersedes
# it; Launchpad keeps every published file, but its librarian can fail.
gd_pool=http://archive.ubuntu.com/ubuntu/pool/main/libg/libgd2
gd_launchpad=https://launchpad.net/ubuntu/+archive/primary/+sourcefiles/libgd2/$GD_VERSION-$GD_UBUNTU
fetch "$gd_pool/libgd2_$GD_VERSION.orig.tar.gz" "$GD_SHA256" \
    "$gd_launchpad/libgd2_$GD_VERSION.orig.tar.gz"
fetch "$gd_pool/libgd2_$GD_VERSION-$GD_UBUNTU.debian.tar.xz" "$GD_DEBIAN_SHA256" \
    "$gd_launchpad/libgd2_$GD_VERSION-$GD_UBUNTU.debian.tar.xz"
fetch "https://github.com/AOMediaCodec/libavif/archive/refs/tags/v$AVIF_VERSION.tar.gz" "$AVIF_SHA256"
fetch "https://storage.googleapis.com/aom-releases/libaom-$AOM_VERSION.tar.gz" "$AOM_SHA256"
fetch "https://downloads.videolan.org/pub/videolan/dav1d/$DAV1D_VERSION/dav1d-$DAV1D_VERSION.tar.xz" "$DAV1D_SHA256"
[ "$mode" != fetch ] || exit 0

log() { printf '\n== build-gd: %s\n' "$*"; }
CMAKE=$(command -v cmake || ls -d "$HOME"/Android/Sdk/cmake/*/bin/cmake 2>/dev/null | sort -V | tail -n 1)
test -x "$CMAKE" || { echo "build-gd: cmake is required" >&2; exit 1; }
cpu=${HOST%%-*}
cpu=${cpu:-$(uname -m)}
tools="meson ninja"
[ "$cpu" != x86_64 ] || tools="$tools nasm"
for tool in $tools; do
    command -v "$tool" >/dev/null || { echo "build-gd: $tool is required" >&2; exit 1; }
done
BASE_CFLAGS="-O2 -fstack-protector-strong -D_FORTIFY_SOURCE=2 -fPIC"
STRIP=${STRIP:-strip}
cmake_cross=()
meson_cross=()
configure_cross=()
if [ -n "$HOST" ]; then
    cmake_cross=(-DCMAKE_SYSTEM_NAME=Linux "-DCMAKE_SYSTEM_PROCESSOR=$cpu")
    cat > "$WORK/meson-cross.ini" <<INI
[binaries]
c = '${CC:?HOST needs CC}'
cpp = '${CXX:?HOST needs CXX}'
ar = '${AR:?HOST needs AR}'
strip = '$STRIP'
[host_machine]
system = 'linux'
cpu_family = '$cpu'
cpu = '$cpu'
endian = 'little'
INI
    meson_cross=(--cross-file "$WORK/meson-cross.ini")
    configure_cross=("--host=$HOST")
fi

codecs=$WORK/codecs
rm -rf "$codecs" "$WORK/dav1d-$DAV1D_VERSION" "$WORK/libaom-$AOM_VERSION" "$WORK/libavif-$AVIF_VERSION" \
    "$WORK"/build-{aom,avif} "$WORK/libgd-$GD_VERSION"

log "dav1d $DAV1D_VERSION"
tar -xJf "$SRC/dav1d-$DAV1D_VERSION.tar.xz" -C "$WORK"
(cd "$WORK/dav1d-$DAV1D_VERSION" && CFLAGS="$BASE_CFLAGS" meson setup build "${meson_cross[@]}" \
    --prefix="$codecs" --libdir=lib --buildtype=release --default-library=static \
    -Denable_tools=false -Denable_tests=false >/dev/null &&
    nice -n 10 ninja -C build -j"$JOBS" >/dev/null && ninja -C build install >/dev/null)

log "libaom $AOM_VERSION (encoder)"
tar -xzf "$SRC/libaom-$AOM_VERSION.tar.gz" -C "$WORK"
"$CMAKE" -S "$WORK/libaom-$AOM_VERSION" -B "$WORK/build-aom" -G Ninja "${cmake_cross[@]}" \
    -DCMAKE_BUILD_TYPE=Release -DCMAKE_INSTALL_PREFIX="$codecs" -DCMAKE_INSTALL_LIBDIR=lib \
    -DCMAKE_POSITION_INDEPENDENT_CODE=ON -DBUILD_SHARED_LIBS=OFF -DCONFIG_AV1_DECODER=0 \
    -DENABLE_APPS=0 -DENABLE_DOCS=0 -DENABLE_EXAMPLES=0 -DENABLE_TESTS=0 -DENABLE_TOOLS=0 \
    -DCMAKE_C_FLAGS="$BASE_CFLAGS" -DCMAKE_CXX_FLAGS="$BASE_CFLAGS" >/dev/null
nice -n 10 ninja -C "$WORK/build-aom" -j"$JOBS" >/dev/null
ninja -C "$WORK/build-aom" install >/dev/null

log "libavif $AVIF_VERSION"
tar -xzf "$SRC/v$AVIF_VERSION.tar.gz" -C "$WORK"
PKG_CONFIG_PATH=$codecs/lib/pkgconfig "$CMAKE" -S "$WORK/libavif-$AVIF_VERSION" -B "$WORK/build-avif" -G Ninja \
    "${cmake_cross[@]}" -DCMAKE_BUILD_TYPE=Release -DCMAKE_INSTALL_PREFIX="$prefix" -DCMAKE_INSTALL_LIBDIR=lib \
    -DCMAKE_PREFIX_PATH="$codecs" -DBUILD_SHARED_LIBS=ON -DAVIF_CODEC_DAV1D=SYSTEM -DAVIF_CODEC_AOM=SYSTEM \
    -DAVIF_CODEC_AOM_DECODE=OFF -DAVIF_CODEC_AOM_ENCODE=ON -DAVIF_LIBYUV=OFF -DAVIF_LIBSHARPYUV=OFF \
    -DAVIF_LIBXML2=OFF -DAVIF_BUILD_APPS=OFF -DAVIF_BUILD_TESTS=OFF -DCMAKE_C_FLAGS="$BASE_CFLAGS" \
    -DCMAKE_SHARED_LINKER_FLAGS="-Wl,-z,relro,-z,now -Wl,--exclude-libs,ALL" >/dev/null
nice -n 10 ninja -C "$WORK/build-avif" -j"$JOBS" >/dev/null
ninja -C "$WORK/build-avif" install >/dev/null
"$STRIP" --strip-unneeded "$prefix/lib/libavif.so.16"
# libaom and dav1d are inside: anything beyond libc and libm is a regression
# (aarch64 also needs its dynamic loader, home of __stack_chk_guard).
avif_needed=$(LC_ALL=C readelf -d "$prefix/lib/libavif.so.16" |
    awk '/NEEDED/ {gsub(/[][]/, "", $5); if ($5 !~ /^ld-linux-/) print $5}' | sort | tr '\n' ' ')
[ "$avif_needed" = "libc.so.6 libm.so.6 " ] || { echo "build-gd: libavif.so.16 needs more than libc and libm: $avif_needed" >&2; exit 1; }

log "libgd $GD_VERSION-$GD_UBUNTU ($mode, without HEIF, TIFF nor libimagequant)"
if [ "$mode" = static ]; then
    gd_kind=(--enable-static --disable-shared)
else
    gd_kind=(--enable-shared --disable-static)
fi
tar -xzf "$SRC/libgd2_$GD_VERSION.orig.tar.gz" -C "$WORK"
tar -xJf "$SRC/libgd2_$GD_VERSION-$GD_UBUNTU.debian.tar.xz" -C "$WORK/libgd-$GD_VERSION"
(cd "$WORK/libgd-$GD_VERSION" && apply_series debian/patches &&
    CFLAGS="$BASE_CFLAGS" LDFLAGS="-Wl,-z,relro,-z,now" ./configure "${configure_cross[@]}" \
    --prefix="$prefix" --libdir="$prefix/lib" \
    "${gd_kind[@]}" --disable-rpath --without-raqm --without-heif --without-tiff --without-liq \
    --with-avif="$prefix" --with-png="$DEPS_ROOT" --with-jpeg="$DEPS_ROOT" --with-webp="$DEPS_ROOT" \
    --with-freetype="$DEPS_ROOT" --with-fontconfig="$DEPS_ROOT" --with-xpm="$DEPS_ROOT" \
    > "$WORK/gd-configure.log" 2>&1 &&
    grep -q 'Support for AVIF library: *yes' "$WORK/gd-configure.log" &&
    grep -q 'Support for HEIF library: *no' "$WORK/gd-configure.log" &&
    grep -q 'Support for TIFF library: *no' "$WORK/gd-configure.log" &&
    grep -q 'Support for liq library: *no' "$WORK/gd-configure.log" &&
    grep -q 'Support for Xpm library: *yes' "$WORK/gd-configure.log" &&
    nice -n 10 make -j"$JOBS" -C src libgd.la >> "$WORK/gd-configure.log" 2>&1 &&
    make -C src install-libLTLIBRARIES install-includeHEADERS >/dev/null) ||
    { tail -n 40 "$WORK/gd-configure.log"; exit 1; }
# Whatever configure found, nothing may call into TIFF or libimagequant.
gd_library=$prefix/lib/libgd.a
[ "$mode" = static ] || gd_library=$prefix/lib/libgd.so.3
gd_symbols=$(LC_ALL=C readelf -Ws "$gd_library")
gd_unwanted=$(awk '$7 == "UND" && $8 ~ /^(TIFF|liq_)/ {print $8}' <<< "$gd_symbols" | sort -u | tr '\n' ' ')
[ -z "$gd_unwanted" ] ||
    { echo "build-gd: ${gd_library##*/} still calls TIFF or libimagequant: $gd_unwanted" >&2; exit 1; }
if [ "$mode" = shared ]; then
    "$STRIP" --strip-unneeded "$prefix/lib/libgd.so.3"
    # The soname gd.so asks for, and no HEIF (nor the old AVIF), TIFF or
    # libimagequant behind it.
    gd_needed=$(LC_ALL=C readelf -d "$prefix/lib/libgd.so.3")
    grep -q 'Library soname: \[libgd.so.3\]' <<< "$gd_needed" ||
        { echo "build-gd: libgd.so.3 has another soname" >&2; exit 1; }
    for unwanted in libheif libtiff libimagequant; do
        ! grep -q "NEEDED.*\\[$unwanted" <<< "$gd_needed" ||
            { echo "build-gd: libgd.so.3 still needs $unwanted" >&2; exit 1; }
    done
    grep -q 'NEEDED.*\[libavif.so.16\]' <<< "$gd_needed" ||
        { echo "build-gd: libgd.so.3 does not link libavif.so.16" >&2; exit 1; }
    # It decodes images an app receives: full RELRO, as libavif above
    # (scripts/check-elf-hardening.sh checks both again in the package).
    grep -Eq '\(BIND_NOW\)|\(FLAGS(_1)?\).*NOW' <<< "$gd_needed" ||
        { echo "build-gd: libgd.so.3 is not linked with -z now" >&2; exit 1; }
fi
rm -rf "$codecs" "$WORK/dav1d-$DAV1D_VERSION" "$WORK/libaom-$AOM_VERSION" "$WORK/libavif-$AVIF_VERSION" \
    "$WORK"/build-{aom,avif} "$WORK/libgd-$GD_VERSION"
# For THIRD-PARTY-NOTICES (scripts/third-party-notices.sh): what this prefix
# was built from, with the tarballs their license texts come from, since WORK
# may go away before the bundle is assembled.
mkdir -p "$prefix/third-party/sources"
: > "$prefix/third-party/used.txt"
for file in "libgd2_$GD_VERSION.orig.tar.gz" "libgd2_$GD_VERSION-$GD_UBUNTU.debian.tar.xz" \
    "v$AVIF_VERSION.tar.gz" "libaom-$AOM_VERSION.tar.gz" "dav1d-$DAV1D_VERSION.tar.xz"; do
    cp "$SRC/$file" "$prefix/third-party/sources/$file"
    echo "src $file" >> "$prefix/third-party/used.txt"
done
log "done: $prefix/lib"
