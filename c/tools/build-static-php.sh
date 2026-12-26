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
#     15-20% faster). The Ubuntu archives built against 3.0 (libpq) link
#     unchanged: OpenSSL keeps the ABI within 3.x. OPENSSLDIR stays Ubuntu's
#     /usr/lib/ssl (CA store, openssl.cnf);
#   - libcurl and OpenLDAP's client are built from source on that OpenSSL,
#     with libssh2 and libpsl (c/tools/build-curl-ldap.sh, ADR 0027): Ubuntu's
#     archives linked GnuTLS, Nettle, GMP, libtasn1, libssh, librtmp, libidn2
#     and libunistring, LGPL code the Apache-2.0 engine must not link;
#   - Kerberos (gssapi_krb5) stays shared (Ubuntu has no archive), and so
#     does SASL (Ubuntu's archive embeds every plugin and their database
#     clients, unlike the shared library); libavif stays shared too. All of
#     them are loaded lazily on first use (c/src/static_lazy.c): the AVIF
#     codecs (libaom, dav1d) cost startup time when loaded eagerly, Kerberos
#     and SASL ~0.6 ms. libheif and its codecs (de265, x265, numa: 17 MB) are
#     left out: PHP has no HEIF function, so libgd's HEIF code is never
#     linked, and its security fixes for jammy are ESM-only.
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

PHP_VERSION=8.5.14
PHP_SHA256=1aa2b57cb65747377cb76c54c21780b6fb5b1906af431f8e2812e5ab3435e17e
PCRE2_VERSION=10.50
PCRE2_SHA256=7fab184d17d8f24f52deb4eb3782af7484541913cbc75295c5d292b1cf9e1a1d
ONIG_VERSION=6.9.10
ONIG_SHA256=2a5cfc5ae259e4e97f86b68dfffc152cdaffe94e2060b770cb827238d769fc05
# libxslt: the orig tarball and Ubuntu's debian/ directory of jammy-security's
# libxslt 1.1.34-4ubuntu0.22.04.5 (its patch series is applied in order). A
# release fails while jammy publishes a newer revision than XSLT_UBUNTU
# (scripts/check-ubuntu-source-pins.py).
XSLT_VERSION=1.1.34
XSLT_UBUNTU=4ubuntu0.22.04.5
XSLT_SHA256=98b1bd46d6792925ad2dfe9a87452ea2adebf69dcb9919ffd55bf926a7f93f7f
XSLT_DEBIAN_SHA256=76d7caee2003cc8a22efa91f08355eb862a61e084230f3af1174a19f5d4c766a
LIBZIP_VERSION=1.12.1
LIBZIP_SHA256=c40062022a1963c80573d48f6070792297cecd7c6bffe3aefcac0d8b9bee8913
OPENSSL_VERSION=3.5.10
OPENSSL_SHA256=809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03
# GD and its AVIF codecs: c/tools/build-gd.sh; curl, libssh2, libpsl and
# OpenLDAP: c/tools/build-curl-ldap.sh (their own pins).

# Ubuntu 22.04 packages providing the static archives and headers. libgd and
# libavif are built here (step 3); libxml2 and liblzma are pinned to Ubuntu's
# own builds (the bundle's), not newer sury ones. libkeyutils-dev only names
# the version of the libkeyutils.so.1 Kerberos loads (THIRD-PARTY-NOTICES).
# krb5-multidev holds the Kerberos headers: libkrb5-dev's include/gssapi/*.h
# are symlinks into it, and `apt-get download` takes no dependencies. Without
# it those symlinks dangle, and the compiler quietly falls back to the build
# machine's /usr/include (or, with none there, curl drops GSS-API).
DEBS="libicu-dev libxml2-dev/jammy-updates libpng-dev libfreetype-dev libfontconfig-dev
libssl-dev zlib1g-dev libbrotli-dev libffi-dev libexpat1-dev libx11-dev uuid-dev x11proto-dev
libonig-dev libsodium-dev libargon2-dev libsqlite3-dev libbz2-dev liblzma-dev/jammy-updates libxslt1-dev
libjpeg-turbo8-dev libwebp-dev libzstd-dev libxpm-dev libpq-dev
postgresql-server-dev-14 libnghttp2-dev libsasl2-dev libkrb5-dev krb5-multidev
libxcb1-dev libxau-dev libxdmcp-dev libbsd-dev libmd-dev
libkeyutils-dev comerr-dev"

# Archives linked into `pam`, in dependency order (the link uses a group).
ARCHIVES="libxslt.a libexslt.a libxml2.a libicuio.a libicui18n.a libicuuc.a libicudata.a
libcurl.a libnghttp2.a libssh2.a libpsl.a libldap.a liblber.a
libpq.a libpgcommon_shlib.a libpgport_shlib.a
libgd.a libXpm.a libX11.a libxcb.a libXau.a libXdmcp.a libbsd.a libmd.a
libwebp.a libjpeg.a libpng16.a libfontconfig.a libfreetype.a
libexpat.a libuuid.a
libzip.a libbz2.a libonig.a libsodium.a libargon2.a libsqlite3.a libpcre2-8.a
libffi.a libssl.a libcrypto.a libzstd.a liblzma.a
libbrotlidec.a libbrotlienc.a libbrotlicommon.a libz.a libcom_err.a"

# Shared libraries `pam` loads lazily at run time (copied from PHP_DIST/lib).
RUNTIME_SHARED="libgssapi_krb5.so.2 libkrb5.so.3 libk5crypto.so.3 libkrb5support.so.0
libcom_err.so.2 libkeyutils.so.1 libsasl2.so.2"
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

# fetch() and apply_series(), shared with build-gd.sh.
# shellcheck source=c/tools/sources.sh
. "$here/sources.sh"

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
sources_log=$WORK/sources.txt
SRC_CACHE=$SRC SOURCES_LOG=$sources_log WORK=$WORK/gd "$here/build-gd.sh" fetch
SRC_CACHE=$SRC SOURCES_LOG=$sources_log WORK=$WORK/curl "$here/build-curl-ldap.sh" fetch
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
# libstdc++.a (ICU) comes from the compiler.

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
test -x "$CMAKE" || { echo "cmake is required for libzip" >&2; exit 1; }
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

# libgd and libavif.so.16 (libaom and dav1d inside), without HEIF; `pam`
# loads libavif on the first AVIF call (c/src/static_lazy.c).
gd_step=gd-avif-$(sha256sum "$here/build-gd.sh" | cut -c1-12)
if ! step_done "$gd_step"; then
SRC_CACHE=$SRC WORK=$WORK/gd DEPS_ROOT=$SYSROOT/usr JOBS=$JOBS "$here/build-gd.sh" static "$PREFIX"
rm -rf "$WORK/gd"
fi
mark_done "$gd_step"

# libcurl, libssh2, libpsl and OpenLDAP's libldap/liblber on the OpenSSL
# above (ADR 0027), with Kerberos at the version of jammy's packages.
curl_step=curl-ldap-$(sha256sum "$here/build-curl-ldap.sh" | cut -c1-12)
if ! step_done "$curl_step"; then
krb5_version=$(sed -n 's/^libkrb5-dev_\([0-9.]*\)-.*/\1/p' "$WORK/debs.txt")
KRB5_VERSION=$krb5_version SRC_CACHE=$SRC WORK=$WORK/curl PREFIX_DEPS=$PREFIX DEPS_ROOT=$SYSROOT/usr \
    DEPS_LIB=$SYSLIB DEPS_SHARED=$DEV JOBS=$JOBS "$here/build-curl-ldap.sh" static "$PREFIX"
rm -rf "$WORK/curl"
fi
mark_done "$curl_step"
# configure checks of ext/curl link with pkg-config flags: the bundle's shared
# libcurl, the same release (the link takes libcurl.a from ARCHIVES). A
# static-only curl lists every library libcurl.a needs in Libs; libssh2,
# libldap and liblber have no shared library in the bundle, so those -l
# resolved only to the build machine's own -dev packages (setup-php's), and
# without them "The libcurl check failed". The shared libcurl brings its own
# dependencies (-rpath-link), so the check needs -lcurl alone.
sed -i -e "s#^libdir=.*#libdir=$DEV#" -e 's#^Libs:.*#Libs: -L${libdir} -lcurl#' \
    -e '/^\(Requires\|Libs\)\.private:/d' "$PREFIX/lib/pkgconfig/libcurl.pc"
# (word by word: pkgconf 1.x ends the line with a space, pkg-config 0.29 and
# pkgconf 2.x do not)
curl_libs=$(PKG_CONFIG_PATH="$PREFIX/lib/pkgconfig" PKG_CONFIG_LIBDIR="$PREFIX/lib/pkgconfig" pkg-config --libs libcurl)
# shellcheck disable=SC2086 # split on purpose
[ "$(printf '%s ' $curl_libs)" = "-L$DEV -lcurl " ] ||
    { echo "libcurl.pc still names more than the shared libcurl" >&2; exit 1; }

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
# The libraries PHP's source bundles under their own license, as compiled,
# for THIRD-PARTY-NOTICES (the tree goes away now).
"$repo/scripts/php-bundled-third-party.sh" --tarball "php-$PHP_VERSION.tar.xz" \
    --objects "$PHPSRC" --source "$PHPSRC" > "$WORK/php-out/third-party-used.txt"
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
# Every avif import of libgd, and every GSS-API and SASL import of the
# archives, must have a lazy trampoline, and every trampoline an import.
# libgd's heif_* imports have none on purpose (gd_heif.o is never linked; see
# c/src/static_lazy.c).
lazy_listed=$(grep -oE 'X\(LAZY_[A-Z0-9]+, [A-Za-z0-9_]+\)' "$repo/c/src/static_lazy.c" | sed 's/.*, //; s/)//' | sort -u)
lazy_needed=$( (nm -u "$OUT/lib/libgd.a" | awk '$2 ~ /^avif/ {print $2}'
    for archive in $ARCHIVES; do nm -u "$OUT/lib/$archive" 2>/dev/null; done |
        awk '$2 ~ /^(gss_|p11_kit_|sasl_)/ {print $2}') | sort -u)
uncovered=$(comm -13 <(echo "$lazy_listed") <(echo "$lazy_needed"))
[ -z "$uncovered" ] || { echo "c/src/static_lazy.c lacks: $uncovered" >&2; exit 1; }
unused=$(comm -23 <(echo "$lazy_listed") <(echo "$lazy_needed"))
[ -z "$unused" ] || { echo "c/src/static_lazy.c has trampolines nothing imports: $unused" >&2; exit 1; }
# Make fragment read by c/mk/static.mk: dependency archives (linked as a
# group), the libraries that stay shared (loaded lazily), and PHP's own
# EXTRA_LIBS for reference.
{
    echo "# Generated by c/tools/build-static-php.sh"
    echo "STATIC_PHP_VERSION := $PHP_VERSION"
    echo "STATIC_PHP_ARCHIVES :=" $ARCHIVES
    echo "# shared at run time, loaded on first call (c/src/static_lazy.c), never linked"
    echo "STATIC_PHP_LAZY := libgssapi_krb5.so.2 libsasl2.so.2 libavif.so.16"
    echo "STATIC_PHP_SYSTEM := -lresolv -lrt -ldl -lpthread -lm"
    echo "STATIC_PHP_TOOLCHAIN := -l:libstdc++.a"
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
# The libavif of step 3 (build-gd.sh checked it needs only libc and libm).
cp -L "$PREFIX/lib/libavif.so.16" "$OUT/dist/lib/"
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
# THIRD-PARTY-NOTICES for the archive built on this SDK: the upstream
# sources, the Ubuntu packages, the archives linked into the engine (the
# compiler's runtime included), the shared libraries next to it and the C
# core's vendored code. Something without a line in c/tools/third-party.tsv
# stops the build (card #533), and so does a GPL component or an LGPL one
# linked in outside c/tools/third-party-static-lgpl.tsv (cards #566, #571).
owner_deb() {
    local package
    package=$(dpkg -S "$(readlink -f "$1")" | head -n 1 | cut -d: -f1)
    dpkg-query -W -f '${Package}_${Version}_${Architecture}.deb\n' "$package"
}
{
    grep -v '^#' "$WORK/sources.txt" | awk '{print "src", $1}'
    sed 's/^/deb /' "$WORK/debs.txt"
    for archive in $ARCHIVES libstdc++.a; do echo "a $archive"; done
    for lib in "$OUT"/dist/lib/*.so*; do echo "so ${lib##*/}"; done
    "$repo/scripts/vendored-third-party.sh"
    echo "deb $(owner_deb "$(${CC:-cc} -print-file-name=libstdc++.a)")"
    cat "$WORK/php-out/third-party-used.txt" || {
        echo "WORK's PHP build predates its third-party list: remove $WORK/.done-php* and rebuild" >&2
        exit 1
    }
} > "$WORK/third-party-used.txt"
"$repo/scripts/third-party-notices.sh" --components "$here/third-party.tsv" --used "$WORK/third-party-used.txt" \
    --static-lgpl "$here/third-party-static-lgpl.tsv" --noassertion "$here/third-party-noassertion.tsv" \
    --include "$here/third-party-earlier-releases.txt" \
    --sources "$SRC" --docroot "$SYSROOT" --docroot / --repo "$repo" --out "$OUT/THIRD-PARTY-NOTICES"
[ -z "$PHP_OPT_FLAGS" ] || echo "PHP optimization flags: $PHP_OPT_FLAGS" >> "$OUT/BUILD-INFO"
log "done"
du -sh "$OUT"
