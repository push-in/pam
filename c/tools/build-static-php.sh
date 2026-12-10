#!/usr/bin/env bash
# Build a static PHP SDK for the C `pam` (Linux x86_64, glibc).
#
# The result links libphp and every extension of the shared PAM bundle into
# the `pam` executable, which removes the ~60 dlopen/relocation passes that
# dominate one-shot startup. Library versions follow the shared bundle, which
# is built from Ubuntu 22.04 + packages.sury.org/php:
#
#   - static archives come from the Ubuntu -dev packages (`apt-get download`,
#     no root needed, nothing is installed);
#   - libraries Ubuntu ships without an archive (PCRE2, see PCRE2_VERSION,
#     Oniguruma, libxslt/libexslt, libzip) are built from source: upstream
#     releases, except libxslt, which is Ubuntu jammy-security's source
#     package (upstream 1.1.34 with Ubuntu's CVE patches; libxslt 1.1.44 and
#     later need libxml2 2.15, and the engine links jammy's 2.9.13);
#   - GD is built from source too, without HEIF: libgd from Ubuntu's 2.3.3
#     source package with its patch series, and libavif 1.4 with libaom and
#     dav1d (jammy's libavif 0.9.3, libaom, dav1d and libheif get security
#     fixes only through Ubuntu Pro);
#   - OpenSSL is the upstream 3.5 LTS instead of Ubuntu's 3.0.2 (3.0 reached
#     its end of life in September 2026, and 3.5 runs a TLS 1.3 handshake
#     15-20% faster). The Ubuntu archives built against 3.0 (curl, libssh,
#     libpq, libzip) link unchanged: OpenSSL keeps the ABI within 3.x.
#     OPENSSLDIR stays Ubuntu's /usr/lib/ssl (CA store, openssl.cnf);
#   - Kerberos (gssapi_krb5) and p11-kit stay shared (Ubuntu has no archive),
#     and so does SASL (Ubuntu's archive embeds every plugin and their
#     database clients, unlike the shared library); libavif stays shared too.
#     All of them are loaded lazily on first use (c/src/static_lazy.c): the
#     AVIF codecs (libaom, dav1d) cost startup time when loaded eagerly,
#     Kerberos, p11-kit and SASL ~0.6 ms. libheif and its codecs (de265, x265,
#     numa: 17 MB) are left out: PHP has no HEIF function, so libgd's HEIF
#     code is never linked, and its security fixes for jammy are ESM-only.
#
# Usage:  c/tools/build-static-php.sh            # -> c/third_party/php-static
#   OUT=dir        output directory (default c/third_party/php-static)
#   WORK=dir       scratch directory (default mktemp; removed at the end)
#   PHP_DIST=dir   shared PAM bundle used for configure checks and the
#                  runtime libraries left shared (default: newest user install)
#   JOBS=n         make -j (default 6)
#   KEEP_WORK=1    keep the scratch directory (and resume an interrupted build)
#   SRC_CACHE=dir  where downloaded sources are kept (default WORK/src)
#   VERIFY_SOURCES_ONLY=1  stop once every upstream source is downloaded and
#                  matches its pinned SHA-256 (c/tools/test-static-php-sources.sh)
#
# Every source has a pinned SHA-256 (*_SHA256 below), checked for a cached
# file too: a missing or different hash stops the build before anything is
# compiled. Where the upstream publishes one, the hash is its own (php.net,
# OpenSSL's .sha256, Oniguruma's .sha256) or was checked against its GPG
# signature (PCRE2). libxslt's two files carry the hashes of jammy-security's
# Sources index, verified through the archive's signed InRelease. libzip
# publishes none: its hash is the same from libzip.org and from the GitHub
# release, downloaded twice. OUT/SOURCES lists what was used.
#
# The PECL timezonedb is not built in: PHP uses the newer of its own bundled
# database and the extension's, and a pinned extension goes stale (2026.3
# against PHP 8.5.13's 2026.6). The shared aarch64 bundle keeps it
# (.github/scripts/install-c-build-deps.sh), because PHP there comes from
# packages that read the system's zoneinfo.
#
# Optional profile-guided and link-time optimization of PHP itself (the
# libraries keep their plain -O2 builds; the default build is unchanged):
#   PGO=generate   instrument PHP; the `pam` linked with this SDK writes its
#                  profile to PGO_PROFILE_DIR/php (see c/tools/pgo-train.sh)
#   PGO=use        optimize PHP with the profile in PGO_PROFILE_DIR/php
#   PGO_PROFILE_DIR=dir   profile directory (required with PGO)
#   LTO=1          compile PHP to LTO objects; `pam` is then linked with
#                  -flto (c/mk/static.mk reads that from the SDK)
#   MARCH=name     -march for PHP (default: none, i.e. generic x86-64); with
#                  PGO, generate and use need the same MARCH (it changes code)
# A kept WORK rebuilds only PHP when these change. Full recipe: c/mk/pgo.mk.
#
# Then: cd c && make STATIC_PHP=$PWD/third_party/php-static
#
# Needs Ubuntu 22.04 apt sources plus packages.sury.org/php, gcc, cmake (or
# the Android SDK's), meson, ninja, nasm, autoconf, curl and pkg-config. Only
# apt-get download is used, so nothing is installed system-wide.
#
# Peak disk use is about 1.5 GB in WORK; OUT is about 130 MB.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
repo=$(cd "$here/../.." && pwd)
OUT=${OUT:-$repo/c/third_party/php-static}
JOBS=${JOBS:-6}
PHP_DIST=${PHP_DIST:-$(ls -d "$HOME"/.local/share/pam/v*-linux-x86_64 2>/dev/null | sort -V | tail -n 1)}
KEEP_WORK=${KEEP_WORK:-0}
PGO=${PGO:-}
LTO=${LTO:-0}
MARCH=${MARCH:-}
case $PGO in
    "" | generate | use) ;;
    *) echo "PGO must be generate or use" >&2; exit 2 ;;
esac
if [ -n "$PGO" ]; then
    [ -n "${PGO_PROFILE_DIR:-}" ] || { echo "PGO=$PGO needs PGO_PROFILE_DIR" >&2; exit 2; }
    mkdir -p "$PGO_PROFILE_DIR/php"
    PGO_PROFILE_DIR=$(cd "$PGO_PROFILE_DIR" && pwd)
fi
if [ -z "${WORK:-}" ]; then
    WORK=$(mktemp -d "${TMPDIR:-/tmp}/pam-static-php.XXXXXX")
fi
mkdir -p "$WORK"
WORK=$(cd "$WORK" && pwd)

PHP_VERSION=8.5.13
PHP_SHA256=607602acaf0c3061818e9916ec44a058e8b3d43959a83862b9cd3ec7bf5b785f
PCRE2_VERSION=10.49
PCRE2_SHA256=53c156e1ba416a20da8e65395daa132da0d80e76910424caca3fcdae7831d384
ONIG_VERSION=6.9.10
ONIG_SHA256=2a5cfc5ae259e4e97f86b68dfffc152cdaffe94e2060b770cb827238d769fc05
# libxslt: the orig tarball and Ubuntu's debian/ directory of jammy-security's
# libxslt 1.1.34-4ubuntu0.22.04.5 (its patch series is applied in order).
XSLT_VERSION=1.1.34
XSLT_UBUNTU=4ubuntu0.22.04.5
XSLT_SHA256=98b1bd46d6792925ad2dfe9a87452ea2adebf69dcb9919ffd55bf926a7f93f7f
XSLT_DEBIAN_SHA256=76d7caee2003cc8a22efa91f08355eb862a61e084230f3af1174a19f5d4c766a
LIBZIP_VERSION=1.12.1
LIBZIP_SHA256=c40062022a1963c80573d48f6070792297cecd7c6bffe3aefcac0d8b9bee8913
OPENSSL_VERSION=3.5.10
OPENSSL_SHA256=809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03
# GD and its AVIF codecs, without HEIF (jammy's libavif 0.9.3, libaom, dav1d
# and libheif get security fixes only through Ubuntu Pro). libgd is Ubuntu's
# source package, orig tarball plus debian/ (its patch series, CVE fixes
# included, is applied in order), as for libxslt; its hashes come from the
# Sources index of the Ubuntu series that publishes it, verified through the
# archive's signed InRelease. libaom's tarball is signed by the AOMedia release
# key, dav1d's by VideoLAN's (which also publishes its SHA-256); libavif
# publishes none, so its hash is the same from two downloads of the tag.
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

# Ubuntu 22.04 packages providing the static archives and headers. libgd and
# libavif are built here (step 3); libxml2 and liblzma are pinned to Ubuntu's
# own builds (the bundle's), not newer sury ones.
DEBS="libicu-dev libxml2-dev/jammy-updates libpng-dev libfreetype-dev libfontconfig-dev libcurl4-openssl-dev
libssl-dev zlib1g-dev libbrotli-dev libffi-dev libexpat1-dev libx11-dev uuid-dev x11proto-dev
libonig-dev libsodium-dev libargon2-dev libsqlite3-dev libbz2-dev liblzma-dev/jammy-updates libxslt1-dev
libjpeg-turbo8-dev libwebp-dev libzstd-dev libtiff-dev libxpm-dev libpq-dev
postgresql-server-dev-14 libnghttp2-dev libidn2-dev librtmp-dev libpsl-dev libssh-dev libldap-dev
libsasl2-dev libkrb5-dev libgnutls28-dev libdeflate-dev libjbig-dev libimagequant-dev
libunistring-dev libgcrypt20-dev libgpg-error-dev libxcb1-dev libxau-dev libxdmcp-dev libbsd-dev
libmd-dev libgmp-dev nettle-dev libp11-kit-dev libtasn1-6-dev
libkeyutils-dev comerr-dev"

# Archives linked into `pam`, in dependency order (the link uses a group).
ARCHIVES="libxslt.a libexslt.a libxml2.a libicuio.a libicui18n.a libicuuc.a libicudata.a
libcurl.a libnghttp2.a librtmp.a libssh.a libpsl.a libldap.a liblber.a
libgnutls.a libhogweed.a libnettle.a libgmp.a libtasn1.a libidn2.a libunistring.a
libpq.a libpgcommon_shlib.a libpgport_shlib.a
libgd.a libimagequant.a libXpm.a libX11.a libxcb.a libXau.a libXdmcp.a libbsd.a libmd.a
libtiff.a libjbig.a libdeflate.a libwebp.a libjpeg.a libpng16.a libfontconfig.a libfreetype.a
libexpat.a libuuid.a
libzip.a libbz2.a libonig.a libsodium.a libargon2.a libsqlite3.a libpcre2-8.a
libffi.a libgcrypt.a libgpg-error.a libssl.a libcrypto.a libzstd.a liblzma.a
libbrotlidec.a libbrotlienc.a libbrotlicommon.a libz.a libkeyutils.a libcom_err.a"

# Shared libraries `pam` loads lazily at run time (copied from PHP_DIST/lib).
RUNTIME_SHARED="libgssapi_krb5.so.2 libkrb5.so.3 libk5crypto.so.3 libkrb5support.so.0
libcom_err.so.2 libkeyutils.so.1 libp11-kit.so.0 libsasl2.so.2"
# Loaded lazily (dlopen on first call) with their whole dependency closure.
# libavif.so.16 (with libaom and dav1d linked in) is built in step 3 and
# loaded lazily too.

log() { printf '\n== %s (disk free: %s)\n' "$*" "$(df -h --output=avail "$WORK" | tail -n 1 | tr -d ' ')"; }
nice_make() { nice -n 10 make -j"$JOBS" "$@"; }

cleanup() {
    if [ "$KEEP_WORK" != "1" ]; then
        rm -rf "$WORK"
    fi
}
trap cleanup EXIT

test -d "$PHP_DIST/lib" || { echo "PHP_DIST ($PHP_DIST) has no lib/" >&2; exit 1; }

SRC=${SRC_CACHE:-$WORK/src}
SYSROOT=$WORK/sysroot
PREFIX=$WORK/prefix
DEV=$WORK/dev
SYSLIB=$SYSROOT/usr/lib/x86_64-linux-gnu
mkdir -p "$SRC" "$SYSROOT" "$PREFIX/lib" "$PREFIX/include" "$DEV"

# Finished steps leave a stamp in WORK, so a kept WORK resumes.
step_done() { [ -f "$WORK/.done-$1" ]; }
mark_done() { touch "$WORK/.done-$1"; }

# fetch URL SHA256 [FALLBACK_URL...]: the file in SRC, downloaded unless
# cached (from the first URL that serves it), and only if it matches SHA256
# (a cached file too). A mismatch is an error, never a warning: the file
# stays for inspection, to be removed by hand.
fetch() {
    local url=$1 sha256=${2:-} file=$SRC/${1##*/} source
    if [[ ! $sha256 =~ ^[0-9a-f]{64}$ ]]; then
        echo "build-static-php: no pinned SHA-256 for ${file##*/}" >&2
        exit 1
    fi
    if [ ! -f "$file" ]; then
        for source in "$url" "${@:3}"; do
            if curl -fsSL --retry 3 -o "$file.part" "$source"; then
                url=$source
                break
            fi
            rm -f "$file.part"
        done
        [ -f "$file.part" ] || { echo "build-static-php: cannot download ${file##*/}" >&2; exit 1; }
        mv "$file.part" "$file"
    fi
    if ! printf '%s  %s\n' "$sha256" "$file" | sha256sum --check --strict --status; then
        echo "build-static-php: $file does not match its pinned SHA-256 $sha256 ($url); remove it to download it again" >&2
        exit 1
    fi
    printf '%s %s %s\n' "${file##*/}" "$sha256" "$url" >> "$WORK/sources.txt"
}

# apply_series DIR: the patches DIR/series lists, in order, from the source
# tree (quilt's format: one patch per line, `#` comments it out). A patch that
# does not apply stops the build. Debian's series also edits configure.ac and
# Makefile.am files, which its build regenerates with autoreconf. Here the
# shipped configure and Makefile.in stay: touched after the patches, they are
# newer than their inputs, so make never reruns autotools.
apply_series() {
    local dir=$1 line
    while IFS= read -r line || [ -n "$line" ]; do
        line=${line%%#*}
        line=${line%% *}
        [ -n "$line" ] || continue
        # explicit: the caller's `&&` list turns `set -e` off in here
        patch -p1 --forward --silent < "$dir/$line" ||
            { echo "build-static-php: $dir/$line does not apply" >&2; return 1; }
    done < "$dir/series"
    touch aclocal.m4 && touch configure config.h.in && find . -name Makefile.in -exec touch {} +
}

# --- 1. sources -------------------------------------------------------------
log "fetching sources"
: > "$WORK/sources.txt"
fetch "https://www.php.net/distributions/php-$PHP_VERSION.tar.xz" "$PHP_SHA256"
fetch "https://github.com/PCRE2Project/pcre2/releases/download/pcre2-$PCRE2_VERSION/pcre2-$PCRE2_VERSION.tar.bz2" "$PCRE2_SHA256"
fetch "https://github.com/kkos/oniguruma/releases/download/v$ONIG_VERSION/onig-$ONIG_VERSION.tar.gz" "$ONIG_SHA256"
# The archive pool drops a revision's files soon after a newer one supersedes
# it (jammy's release pocket keeps the orig tarball); Launchpad keeps every
# published file, but its librarian can fail.
xslt_pool=http://archive.ubuntu.com/ubuntu/pool/main/libx/libxslt
xslt_launchpad=https://launchpad.net/ubuntu/+archive/primary/+sourcefiles/libxslt/$XSLT_VERSION-$XSLT_UBUNTU
fetch "$xslt_pool/libxslt_$XSLT_VERSION.orig.tar.gz" "$XSLT_SHA256" \
    "$xslt_launchpad/libxslt_$XSLT_VERSION.orig.tar.gz"
fetch "$xslt_pool/libxslt_$XSLT_VERSION-$XSLT_UBUNTU.debian.tar.xz" "$XSLT_DEBIAN_SHA256" \
    "$xslt_launchpad/libxslt_$XSLT_VERSION-$XSLT_UBUNTU.debian.tar.xz"
fetch "https://libzip.org/download/libzip-$LIBZIP_VERSION.tar.xz" "$LIBZIP_SHA256"
fetch "https://github.com/openssl/openssl/releases/download/openssl-$OPENSSL_VERSION/openssl-$OPENSSL_VERSION.tar.gz" "$OPENSSL_SHA256"
gd_pool=http://archive.ubuntu.com/ubuntu/pool/main/libg/libgd2
gd_launchpad=https://launchpad.net/ubuntu/+archive/primary/+sourcefiles/libgd2/$GD_VERSION-$GD_UBUNTU
fetch "$gd_pool/libgd2_$GD_VERSION.orig.tar.gz" "$GD_SHA256" \
    "$gd_launchpad/libgd2_$GD_VERSION.orig.tar.gz"
fetch "$gd_pool/libgd2_$GD_VERSION-$GD_UBUNTU.debian.tar.xz" "$GD_DEBIAN_SHA256" \
    "$gd_launchpad/libgd2_$GD_VERSION-$GD_UBUNTU.debian.tar.xz"
fetch "https://github.com/AOMediaCodec/libavif/archive/refs/tags/v$AVIF_VERSION.tar.gz" "$AVIF_SHA256"
fetch "https://storage.googleapis.com/aom-releases/libaom-$AOM_VERSION.tar.gz" "$AOM_SHA256"
fetch "https://downloads.videolan.org/pub/videolan/dav1d/$DAV1D_VERSION/dav1d-$DAV1D_VERSION.tar.xz" "$DAV1D_SHA256"
if [ "${VERIFY_SOURCES_ONLY:-0}" = 1 ]; then
    log "every source matches its pinned SHA-256"
    exit 0
fi

# --- 2. Ubuntu static archives ---------------------------------------------
if ! step_done debs; then
log "downloading Ubuntu -dev packages"
mkdir -p "$WORK/debs"
(cd "$WORK/debs" && apt-get download $DEBS >/dev/null)
(cd "$WORK/debs" && ls -1 -- *.deb) > "$WORK/debs.txt" # for OUT/SOURCES
for deb in "$WORK"/debs/*.deb; do
    dpkg-deb -x "$deb" "$SYSROOT"
done
rm -rf "$WORK/debs"
fi
mark_done debs
# libpq.a needs PostgreSQL's common/port archives from the server -dev package.
cp "$SYSROOT"/usr/lib/postgresql/14/lib/libpg*_shlib.a "$SYSLIB/"
# libstdc++.a (ICU) and libgomp.a (OpenMP, used by libimagequant) come from
# the compiler.

# Configure checks link against the bundle's real shared libraries: an
# unversioned symlink per library, and pkg-config files pointing there.
for lib in "$PHP_DIST"/lib/lib*.so*; do
    name=${lib##*/}
    base=${name%%.so*}
    ln -sfn "$lib" "$DEV/$base.so"
done
mkdir -p "$WORK/pkgconfig"
for pc in "$SYSLIB"/pkgconfig/*.pc "$SYSROOT"/usr/share/pkgconfig/*.pc; do
    [ -f "$pc" ] || continue
    sed -e "s#^prefix=/usr\$#prefix=$SYSROOT/usr#" \
        -e "s#^includedir=/usr#includedir=$SYSROOT/usr#" \
        -e "s#^libdir=.*#libdir=$DEV#" -e "s#-I/usr/include#-I$SYSROOT/usr/include#g" \
        -e "s#-L/usr/lib/x86_64-linux-gnu#-L$DEV#g" "$pc" > "$WORK/pkgconfig/${pc##*/}"
done
export PKG_CONFIG_PATH=$PREFIX/lib/pkgconfig:$WORK/pkgconfig
export PKG_CONFIG_LIBDIR=$PKG_CONFIG_PATH
BASE_CFLAGS="-O2 -fstack-protector-strong -D_FORTIFY_SOURCE=2 -fPIC"
export CPPFLAGS="-I$PREFIX/include -I$SYSROOT/usr/include -I$SYSROOT/usr/include/x86_64-linux-gnu"
export LDFLAGS="-L$DEV -Wl,-rpath-link,$PHP_DIST/lib"

# --- 3. libraries without an Ubuntu archive ---------------------------------
if ! step_done pcre2; then
log "building PCRE2 $PCRE2_VERSION"
tar -xjf "$SRC/pcre2-$PCRE2_VERSION.tar.bz2" -C "$WORK"
(cd "$WORK/pcre2-$PCRE2_VERSION" && CFLAGS="$BASE_CFLAGS" ./configure --prefix="$PREFIX" --disable-shared \
    --enable-static --enable-jit --enable-unicode --disable-pcre2grep-jit >/dev/null &&
    nice_make >/dev/null 2>&1 && make install >/dev/null)
rm -rf "$WORK/pcre2-$PCRE2_VERSION"
fi
mark_done pcre2

if ! step_done openssl-$OPENSSL_VERSION; then
log "building OpenSSL $OPENSSL_VERSION"
tar -xzf "$SRC/openssl-$OPENSSL_VERSION.tar.gz" -C "$WORK"
# Ubuntu's own defines: security level 2 by default, no dlclose of providers.
(cd "$WORK/openssl-$OPENSSL_VERSION" &&
    ./Configure linux-x86_64 no-shared no-tests no-docs no-apps --prefix="$PREFIX" --libdir=lib \
    --openssldir=/usr/lib/ssl $BASE_CFLAGS -DOPENSSL_TLS_SECURITY_LEVEL=2 -DOPENSSL_USE_NODELETE >/dev/null &&
    nice_make build_libs >/dev/null 2>&1 && make install_dev >/dev/null)
rm -rf "$WORK/openssl-$OPENSSL_VERSION"
fi
mark_done openssl-$OPENSSL_VERSION

if ! step_done onig; then
log "building Oniguruma $ONIG_VERSION"
tar -xzf "$SRC/onig-$ONIG_VERSION.tar.gz" -C "$WORK"
(cd "$WORK/onig-${ONIG_VERSION%.*}" 2>/dev/null || cd "$WORK/onig-$ONIG_VERSION"
    CFLAGS="$BASE_CFLAGS" ./configure --prefix="$PREFIX" --disable-shared --enable-static >/dev/null &&
    nice_make >/dev/null 2>&1 && make install >/dev/null)
rm -rf "$WORK"/onig-*/
fi
mark_done onig

if ! step_done xslt-$XSLT_UBUNTU; then
log "building libxslt $XSLT_VERSION-$XSLT_UBUNTU"
rm -rf "$WORK/libxslt-$XSLT_VERSION"
tar -xzf "$SRC/libxslt_$XSLT_VERSION.orig.tar.gz" -C "$WORK"
tar -xJf "$SRC/libxslt_$XSLT_VERSION-$XSLT_UBUNTU.debian.tar.xz" -C "$WORK/libxslt-$XSLT_VERSION"
(cd "$WORK/libxslt-$XSLT_VERSION" && apply_series debian/patches &&
    CFLAGS="$BASE_CFLAGS" LIBGCRYPT_CFLAGS="-I$SYSROOT/usr/include" LIBGCRYPT_LIBS="-lgcrypt -lgpg-error" \
    ./configure --prefix="$PREFIX" --disable-shared --enable-static --without-python --without-debugger \
    --with-crypto --with-libxml-include-prefix="$SYSROOT/usr/include/libxml2" \
    --with-libxml-libs-prefix="$DEV" >/dev/null &&
    nice_make -C libxslt >/dev/null && nice_make -C libexslt >/dev/null &&
    make -C libxslt install >/dev/null && make -C libexslt install >/dev/null &&
    make install-pkgconfigDATA >/dev/null)
rm -rf "$WORK/libxslt-$XSLT_VERSION"
fi
mark_done xslt-$XSLT_UBUNTU

CMAKE=$(command -v cmake || ls -d "$HOME"/Android/Sdk/cmake/*/bin/cmake 2>/dev/null | sort -V | tail -n 1)
test -x "$CMAKE" || { echo "cmake is required (libzip, libaom, libavif)" >&2; exit 1; }
if ! step_done libzip; then
log "building libzip $LIBZIP_VERSION"
tar -xJf "$SRC/libzip-$LIBZIP_VERSION.tar.xz" -C "$WORK"
(cd "$WORK/libzip-$LIBZIP_VERSION" && mkdir build && cd build &&
    CFLAGS="$BASE_CFLAGS $CPPFLAGS" "$CMAKE" .. -G "Unix Makefiles" -DCMAKE_INSTALL_PREFIX="$PREFIX" \
    -DCMAKE_INSTALL_LIBDIR=lib -DBUILD_SHARED_LIBS=OFF -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DENABLE_OPENSSL=ON -DENABLE_GNUTLS=OFF -DENABLE_MBEDTLS=OFF -DENABLE_COMMONCRYPTO=OFF \
    -DENABLE_WINDOWS_CRYPTO=OFF -DENABLE_BZIP2=ON -DENABLE_LZMA=OFF -DENABLE_ZSTD=OFF \
    -DBUILD_TOOLS=OFF -DBUILD_REGRESS=OFF -DBUILD_OSSFUZZ=OFF -DBUILD_EXAMPLES=OFF -DBUILD_DOC=OFF \
    -DZLIB_INCLUDE_DIR="$SYSROOT/usr/include" -DZLIB_LIBRARY="$SYSLIB/libz.a" \
    -DBZIP2_INCLUDE_DIR="$SYSROOT/usr/include" -DBZIP2_LIBRARIES="$SYSLIB/libbz2.a" \
    -DOPENSSL_INCLUDE_DIR="$PREFIX/include" -DOPENSSL_CRYPTO_LIBRARY="$PREFIX/lib/libcrypto.a" \
    -DOPENSSL_SSL_LIBRARY="$PREFIX/lib/libssl.a" >/dev/null 2>&1 &&
    nice_make >/dev/null 2>&1 && make install >/dev/null)
rm -rf "$WORK/libzip-$LIBZIP_VERSION"
# configure checks of ext/zip link with pkg-config flags: use the shared one.
sed -i "s#^libdir=.*#libdir=$DEV#" "$PREFIX"/lib/pkgconfig/*.pc
fi
mark_done libzip

# AVIF for libgd: dav1d decodes, libaom encodes (its decoder is left out), both
# static and PIC inside one libavif.so.16, which `pam` loads on the first AVIF
# call (c/src/static_lazy.c). No libyuv: libavif converts RGB/YUV itself.
for tool in meson ninja nasm; do
    command -v "$tool" >/dev/null || { echo "$tool is required for dav1d and libaom" >&2; exit 1; }
done
if ! step_done avif-$AVIF_VERSION-$AOM_VERSION-$DAV1D_VERSION; then
log "building dav1d $DAV1D_VERSION, libaom $AOM_VERSION and libavif $AVIF_VERSION"
AVIF_PREFIX=$WORK/avif
rm -rf "$AVIF_PREFIX" "$WORK/dav1d-$DAV1D_VERSION" "$WORK/libaom-$AOM_VERSION" "$WORK/libavif-$AVIF_VERSION" "$WORK"/build-{aom,avif}
tar -xJf "$SRC/dav1d-$DAV1D_VERSION.tar.xz" -C "$WORK"
(cd "$WORK/dav1d-$DAV1D_VERSION" && CFLAGS="$BASE_CFLAGS" meson setup build --prefix="$AVIF_PREFIX" --libdir=lib \
    --buildtype=release --default-library=static -Denable_tools=false -Denable_tests=false >/dev/null &&
    nice -n 10 ninja -C build -j"$JOBS" >/dev/null && ninja -C build install >/dev/null)
tar -xzf "$SRC/libaom-$AOM_VERSION.tar.gz" -C "$WORK"
"$CMAKE" -S "$WORK/libaom-$AOM_VERSION" -B "$WORK/build-aom" -G Ninja -DCMAKE_BUILD_TYPE=Release \
    -DCMAKE_INSTALL_PREFIX="$AVIF_PREFIX" -DCMAKE_INSTALL_LIBDIR=lib -DCMAKE_POSITION_INDEPENDENT_CODE=ON \
    -DBUILD_SHARED_LIBS=OFF -DCONFIG_AV1_DECODER=0 -DENABLE_DOCS=0 -DENABLE_EXAMPLES=0 -DENABLE_TESTS=0 \
    -DENABLE_TOOLS=0 -DCMAKE_C_FLAGS="$BASE_CFLAGS" -DCMAKE_CXX_FLAGS="$BASE_CFLAGS" >/dev/null
nice -n 10 ninja -C "$WORK/build-aom" -j"$JOBS" >/dev/null && ninja -C "$WORK/build-aom" install >/dev/null
tar -xzf "$SRC/v$AVIF_VERSION.tar.gz" -C "$WORK"
PKG_CONFIG_PATH=$AVIF_PREFIX/lib/pkgconfig "$CMAKE" -S "$WORK/libavif-$AVIF_VERSION" -B "$WORK/build-avif" -G Ninja \
    -DCMAKE_BUILD_TYPE=Release -DCMAKE_INSTALL_PREFIX="$PREFIX" -DCMAKE_INSTALL_LIBDIR=lib \
    -DCMAKE_PREFIX_PATH="$AVIF_PREFIX" -DBUILD_SHARED_LIBS=ON -DAVIF_CODEC_DAV1D=SYSTEM -DAVIF_CODEC_AOM=SYSTEM \
    -DAVIF_CODEC_AOM_DECODE=OFF -DAVIF_CODEC_AOM_ENCODE=ON -DAVIF_LIBYUV=OFF -DAVIF_LIBSHARPYUV=OFF \
    -DAVIF_LIBXML2=OFF -DAVIF_BUILD_APPS=OFF -DAVIF_BUILD_TESTS=OFF -DCMAKE_C_FLAGS="$BASE_CFLAGS" \
    -DCMAKE_SHARED_LINKER_FLAGS="-Wl,-z,relro,-z,now -Wl,--exclude-libs,ALL" >/dev/null
nice -n 10 ninja -C "$WORK/build-avif" -j"$JOBS" >/dev/null && ninja -C "$WORK/build-avif" install >/dev/null
rm -rf "$AVIF_PREFIX" "$WORK/dav1d-$DAV1D_VERSION" "$WORK/libaom-$AOM_VERSION" "$WORK/libavif-$AVIF_VERSION" "$WORK"/build-{aom,avif}
fi
mark_done avif-$AVIF_VERSION-$AOM_VERSION-$DAV1D_VERSION

# libgd as Debian/Ubuntu build it (autotools, same features), plus
# --without-heif: PHP has no HEIF function. Only the static library is built.
if ! step_done gd-$GD_UBUNTU-$AVIF_VERSION; then
log "building libgd $GD_VERSION-$GD_UBUNTU"
rm -rf "$WORK/libgd-$GD_VERSION"
tar -xzf "$SRC/libgd2_$GD_VERSION.orig.tar.gz" -C "$WORK"
tar -xJf "$SRC/libgd2_$GD_VERSION-$GD_UBUNTU.debian.tar.xz" -C "$WORK/libgd-$GD_VERSION"
(cd "$WORK/libgd-$GD_VERSION" && apply_series debian/patches &&
    CFLAGS="$BASE_CFLAGS" ./configure --prefix="$PREFIX" --libdir="$PREFIX/lib" --enable-static --disable-shared \
    --disable-rpath --without-raqm --without-heif --with-avif="$PREFIX" --with-tiff="$SYSROOT/usr" \
    --with-png="$SYSROOT/usr" --with-jpeg="$SYSROOT/usr" --with-webp="$SYSROOT/usr" \
    --with-freetype="$SYSROOT/usr" --with-fontconfig="$SYSROOT/usr" --with-xpm="$SYSROOT/usr" \
    --with-liq="$SYSROOT/usr" > "$WORK/gd-configure.log" 2>&1 &&
    grep -q 'Support for AVIF library: *yes' "$WORK/gd-configure.log" &&
    grep -q 'Support for HEIF library: *no' "$WORK/gd-configure.log" &&
    grep -q 'Support for Xpm library: *yes' "$WORK/gd-configure.log" &&
    nice_make -C src libgd.la >> "$WORK/gd-configure.log" 2>&1 &&
    make -C src install-libLTLIBRARIES install-includeHEADERS >/dev/null) ||
    { tail -n 40 "$WORK/gd-configure.log"; exit 1; }
rm -rf "$WORK/libgd-$GD_VERSION"
fi
mark_done gd-$GD_UBUNTU-$AVIF_VERSION

# --- 4. PHP -----------------------------------------------------------------
PHPSRC=$WORK/php-$PHP_VERSION
# Optimization flags go to PHP's PROF_FLAGS at make time (CFLAGS and
# CXXFLAGS of every object), not to configure, so the configure checks and
# config.h stay identical to the plain build. Profiles are keyed by the
# object path relative to the source tree, so any WORK can reuse them.
PHP_OPT_FLAGS=""
PHP_CONFIGURE_TOOLS=()
case $PGO in
    generate)
        PHP_OPT_FLAGS="-fprofile-generate=$PGO_PROFILE_DIR/php -fprofile-prefix-path=$PHPSRC -fprofile-update=atomic"
        ;;
    use)
        ls "$PGO_PROFILE_DIR"/php/*.gcda >/dev/null 2>&1 ||
            { echo "no profile in $PGO_PROFILE_DIR/php (run c/tools/pgo-train.sh)" >&2; exit 1; }
        PHP_OPT_FLAGS="-fprofile-use=$PGO_PROFILE_DIR/php -fprofile-prefix-path=$PHPSRC -fprofile-partial-training"
        # a function the patches below change has a stale profile: compile it
        # without one instead of failing
        PHP_OPT_FLAGS+=" -fprofile-correction -Wno-missing-profile -Wno-error=coverage-mismatch"
        ;;
esac
if [ "$LTO" = "1" ]; then
    PHP_OPT_FLAGS+=" -flto=auto"
    PHP_CONFIGURE_TOOLS=(AR=gcc-ar RANLIB=gcc-ranlib NM=gcc-nm)
fi
[ -z "$MARCH" ] || PHP_OPT_FLAGS+=" -march=$MARCH"
PHP_OPT_FLAGS=${PHP_OPT_FLAGS# }
# A kept WORK rebuilds PHP (only) when the optimization flags change.
php_step=php
[ -z "$PHP_OPT_FLAGS" ] || php_step=php-$(printf '%s' "$PHP_OPT_FLAGS" | md5sum | cut -c1-12)
if ! step_done "$php_step"; then
rm -f "$WORK"/.done-php*
rm -rf "$WORK/php-out"
rm -rf "$PHPSRC"
log "building PHP $PHP_VERSION"
tar -xJf "$SRC/php-$PHP_VERSION.tar.xz" -C "$WORK"
# Debian/ondrej defaults that the shared bundle reports.
sed -i 's#PHP_INI_ENTRY("session.save_path",\s*"",#PHP_INI_ENTRY("session.save_path", "/var/lib/php/sessions",#' \
    "$PHPSRC/ext/session/session.c"
grep -q '"/var/lib/php/sessions"' "$PHPSRC/ext/session/session.c"
# OPcache validates a cached script by its file's mtime, in whole seconds.
# The CLI keeps its file cache across runs (c/src/runtime.c), so a file
# replaced with the same mtime (tar, rsync -a, cp -p, SOURCE_DATE_EPOCH
# builds) or rewritten within the same second ran stale code. Use the later
# of mtime and ctime: the kernel sets ctime on every write, rename or chmod
# and nothing can set it back. With file_update_protection (2 s) a file is
# cached only once its ctime is in the past, so an entry always matches the
# content it was compiled from.
sed -i -e 's/return tmpbuf->st_mtime;/return tmpbuf->st_ctime > tmpbuf->st_mtime ? tmpbuf->st_ctime : tmpbuf->st_mtime;/' \
    -e 's/^\treturn statbuf.st_mtime;$/\treturn statbuf.st_ctime > statbuf.st_mtime ? statbuf.st_ctime : statbuf.st_mtime;/' \
    "$PHPSRC/ext/opcache/ZendAccelerator.c"
[ "$(grep -c 'st_ctime > [a-z]*\(->\|\.\)st_mtime ?' "$PHPSRC/ext/opcache/ZendAccelerator.c")" = 2 ]
cd "$PHPSRC"
nice -n 10 ./buildconf --force >/dev/null 2>&1
PHP_CONFIGURE=(
    --prefix=/usr --with-libdir=lib --libdir=/usr/lib/php --datadir=/usr/share/php/8.5
    --mandir=/usr/share/man --localstatedir=/var --sysconfdir=/etc
    --with-config-file-path=/etc/php/8.5/embed --with-config-file-scan-dir=/etc/php/8.5/embed/conf.d
    --enable-embed=static --disable-cli --disable-cgi --disable-phpdbg --disable-fpm --without-pear
    --disable-all --disable-rpath --enable-option-checking=fatal
    --with-openssl --with-external-pcre --with-pcre-jit --with-zlib --enable-filter --enable-session
    --enable-pcntl --with-sodium --with-libxml --with-password-argon2 --with-mhash
    --enable-bcmath --enable-calendar --enable-ctype --with-curl --enable-dom
    --enable-exif --with-ffi --enable-fileinfo --enable-ftp --enable-gd
    --with-external-gd --with-gettext --with-iconv --enable-intl --enable-mbstring --enable-mysqlnd
    --with-mysqli=mysqlnd --enable-pdo --with-pdo-mysql=mysqlnd --with-pdo-pgsql --with-pdo-sqlite
    --with-pgsql --enable-phar --enable-posix --enable-shmop --enable-simplexml --enable-soap
    --enable-sockets --with-sqlite3 --enable-sysvmsg --enable-sysvsem --enable-sysvshm
    --enable-tokenizer --enable-xml --enable-xmlreader --enable-xmlwriter --with-xsl --with-zip
    --with-mysql-sock=/var/run/mysqld/mysqld.sock
)
GDLIB_CFLAGS="-I$PREFIX/include" GDLIB_LIBS="-L$DEV -lgd" \
EXTENSION_DIR=/usr/lib/php/20250925 PROG_SENDMAIL=/usr/sbin/sendmail PHP_BUILD_PROVIDER="PAM static" \
CFLAGS="$BASE_CFLAGS -fno-semantic-interposition" CXXFLAGS="$BASE_CFLAGS" \
    nice -n 10 ./configure "${PHP_CONFIGURE[@]}" "${PHP_CONFIGURE_TOOLS[@]}" >"$WORK/configure.log" 2>&1 ||
    { tail -n 40 "$WORK/configure.log"; exit 1; }
# Debian's include_path and PEAR directory defaults.
sed -i -e 's#^\(\#define PHP_INCLUDE_PATH\s*\).*#\1".:/usr/share/php"#' \
    -e 's#^\(\#define PEAR_INSTALLDIR\s*\).*#\1"/usr/share/php"#' main/build-defs.h
grep -q 'PEAR_INSTALLDIR\s*"/usr/share/php"' main/build-defs.h
# GCC cannot stream global register variables (the HYBRID VM's frame and
# opline registers) through LTO: those two files stay regular objects.
if [ "$LTO" = "1" ]; then
    for object in Zend/zend_execute ext/opcache/jit/zend_jit_vm_helpers; do
        rule="^$object\\.lo: .*/${object##*/}\\.c\$"
        grep -q "$rule" Makefile
        sed -i "\\#$rule#{n;s#\$# -fno-lto#}" Makefile
    done
    [ "$(grep -c -- ' -fno-lto$' Makefile)" = 2 ]
fi
# Register the modules in the shared bundle's order (built-ins, then conf.d),
# so get_loaded_extensions() lists them identically.
python3 -I "$here/static-module-order.py" main/internal_functions.c
nice_make ${PHP_OPT_FLAGS:+"PROF_FLAGS=$PHP_OPT_FLAGS"} >"$WORK/make.log" 2>&1 || { tail -n 40 "$WORK/make.log"; exit 1; }
grep -E '^EXTRA_LIBS' Makefile > "$WORK/extra_libs.txt"
mkdir -p "$WORK/php-out/lib"
cp libs/libphp.a "$WORK/php-out/lib/"
make install-headers INSTALL_ROOT="$WORK/install" >/dev/null
mv "$WORK/install/usr/include" "$WORK/php-out/include"
cd "$WORK"
rm -rf "$PHPSRC" "$WORK/install"
fi
mark_done "$php_step"

# --- 5. assemble OUT --------------------------------------------------------
log "assembling $OUT"
rm -rf "$OUT"
mkdir -p "$OUT/lib" "$OUT/include" "$OUT/dist/lib/php/extensions" "$OUT/dist/etc/conf.d"
cp "$WORK/php-out/lib/libphp.a" "$OUT/lib/"
cp -a "$WORK/php-out/include/php" "$OUT/include/"
# the C core's TLS code compiles against the OpenSSL it links (c/mk/static.mk)
cp -a "$PREFIX/include/openssl" "$OUT/include/"
missing=""
for archive in $ARCHIVES; do
    for dir in "$PREFIX/lib" "$SYSLIB"; do
        if [ -f "$dir/$archive" ]; then
            cp "$dir/$archive" "$OUT/lib/"
            continue 2
        fi
    done
    missing="$missing $archive"
done
[ -z "$missing" ] || { echo "missing archives:$missing" >&2; exit 1; }
# libsodium bundles its own argon2 with the same global names as libargon2
# (used by password_hash). Rename libsodium's private copies; the sodium
# extension only calls crypto_* / sodium_*.
defined() { nm -g --defined-only "$1" 2>/dev/null | awk 'NF == 3 {print $3}' | sort -u; }
comm -12 <(defined "$OUT/lib/libargon2.a") <(defined "$OUT/lib/libsodium.a") |
    awk '{print $1, "pam_sodium_" $1}' > "$WORK/sodium-renames.txt"
objcopy --redefine-syms="$WORK/sodium-renames.txt" "$OUT/lib/libsodium.a"
# Every avif import of libgd, and every GSS-API, p11-kit and SASL import of
# the archives, must have a lazy trampoline. libgd's heif_* imports have none
# on purpose (gd_heif.o is never linked; see c/src/static_lazy.c).
lazy_listed=$(grep -oE 'X\(LAZY_[A-Z0-9]+, [A-Za-z0-9_]+\)' "$repo/c/src/static_lazy.c" | sed 's/.*, //; s/)//' | sort -u)
lazy_needed=$( (nm -u "$OUT/lib/libgd.a" | awk '$2 ~ /^avif/ {print $2}'
    for archive in $ARCHIVES; do nm -u "$OUT/lib/$archive" 2>/dev/null; done |
        awk '$2 ~ /^(gss_|p11_kit_|sasl_)/ {print $2}') | sort -u)
uncovered=$(comm -13 <(echo "$lazy_listed") <(echo "$lazy_needed"))
[ -z "$uncovered" ] || { echo "c/src/static_lazy.c lacks: $uncovered" >&2; exit 1; }
# Make fragment read by c/mk/static.mk: dependency archives (linked as a
# group), the libraries that stay shared (loaded lazily), and PHP's own
# EXTRA_LIBS for reference.
{
    echo "# Generated by c/tools/build-static-php.sh"
    echo "STATIC_PHP_VERSION := $PHP_VERSION"
    echo "STATIC_PHP_ARCHIVES :=" $ARCHIVES
    echo "# shared at run time, loaded on first call (c/src/static_lazy.c), never linked"
    echo "STATIC_PHP_LAZY := libgssapi_krb5.so.2 libp11-kit.so.0 libsasl2.so.2 libavif.so.16"
    echo "STATIC_PHP_SYSTEM := -lresolv -lrt -ldl -lpthread -lm"
    echo "STATIC_PHP_TOOLCHAIN := -l:libstdc++.a -l:libgomp.a"
    if [ -n "$PHP_OPT_FLAGS" ]; then
        # how `pam` must be linked against this libphp.a (c/mk/static.mk)
        echo "STATIC_PHP_PGO := $PGO"
        echo "STATIC_PHP_LTO := $([ "$LTO" = 1 ] && echo 1)"
        echo "STATIC_PHP_OPT_FLAGS := $PHP_OPT_FLAGS"
    fi
    sed 's/^EXTRA_LIBS =/# php EXTRA_LIBS:/' "$WORK/extra_libs.txt"
} > "$OUT/static-php.mk"

# Runtime layout for `make STATIC_PHP=...`: php.ini, an empty conf.d (all
# extensions are built in) and the few shared libraries.
cp "$PHP_DIST/etc/php.ini" "$OUT/dist/etc/php.ini"
closure() {
    LD_LIBRARY_PATH="$PHP_DIST/lib" ldd "$@" | awk '$3 ~ "^'"$PHP_DIST"'/lib/" {print $3}' | sort -u
}
for lib in $RUNTIME_SHARED; do
    echo "$PHP_DIST/lib/$lib"
done | sort -u > "$WORK/shared.txt"
closure $(cat "$WORK/shared.txt") >> "$WORK/shared.txt"
for lib in $(sort -u "$WORK/shared.txt"); do
    cp -L "$lib" "$OUT/dist/lib/"
done
# The libavif of step 3 (libaom and dav1d inside; it needs only libc and libm).
cp -L "$PREFIX/lib/libavif.so.16" "$OUT/dist/lib/"
strip --strip-unneeded "$OUT/dist/lib/libavif.so.16"
avif_needed=$(readelf -d "$OUT/dist/lib/libavif.so.16" | awk '/NEEDED/ {gsub(/[][]/, "", $5); print $5}' | sort | tr '\n' ' ')
[ "$avif_needed" = "libc.so.6 libm.so.6 " ] || { echo "libavif.so.16 needs more than libc and libm: $avif_needed" >&2; exit 1; }
# The Makefile's `-lphp` must resolve to something: an empty archive (the
# real one is linked whole by c/mk/static.mk).
rm -f "$OUT/dist/lib/libphp.a"
ar rc "$OUT/dist/lib/libphp.a"
printf '%s\n' "PHP $PHP_VERSION static SDK" "built from: $PHP_DIST" "date: $(date -u +%FT%TZ)" > "$OUT/BUILD-INFO"
# What the SDK was built from: the upstream sources with their SHA-256, and
# the Ubuntu packages (verified by apt) with their versions.
{
    echo "# upstream source, SHA-256, URL"
    cat "$WORK/sources.txt"
    echo "# Ubuntu packages"
    cat "$WORK/debs.txt" 2>/dev/null || echo "(not recorded: WORK was kept from an older build)"
} > "$OUT/SOURCES"
[ -z "$PHP_OPT_FLAGS" ] || echo "PHP optimization flags: $PHP_OPT_FLAGS" >> "$OUT/BUILD-INFO"
log "done"
du -sh "$OUT"
