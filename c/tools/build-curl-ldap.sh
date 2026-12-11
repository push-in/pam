#!/usr/bin/env bash
# Build libcurl and the OpenLDAP client libraries from pinned sources, on
# OpenSSL, for the static x86_64 engine of `pam` (ADR 0027; card #571).
#
#   c/tools/build-curl-ldap.sh fetch            download and check the sources only
#   c/tools/build-curl-ldap.sh static <prefix>  libcurl.a, libssh2.a, libpsl.a,
#                                               libldap.a, liblber.a + headers
#                                               (c/tools/build-static-php.sh)
#
# Ubuntu's libcurl.a and libldap.a link eight LGPL libraries into the
# Apache-2.0 engine (GnuTLS, Nettle, GMP, libtasn1, libssh, librtmp, libidn2,
# libunistring), and with GnuTLS a second TLS stack next to OpenSSL. Built
# here instead:
#   - OpenLDAP's libldap and liblber (2.6 LTS, client only), with TLS through
#     OpenSSL and SASL through Cyrus SASL, which `pam` keeps shared and loads
#     on first use (c/src/static_lazy.c). Two clients link them: curl's
#     ldap:// and ldaps://, and libpq's LDAP lookup of pg_service entries.
#   - libssh2 (BSD-3-Clause) on OpenSSL, in place of libssh, for curl's SCP
#     and SFTP.
#   - libpsl with its built-in Public Suffix List and no IDNA library: curl
#     still refuses cookies for a public suffix.
#   - curl: Ubuntu's 7.81.0 source package with its patch series (CVE fixes
#     included), the release the engine linked before, built like Ubuntu's
#     OpenSSL flavour (whose series ends with the GnuTLS and NSS flavours'
#     two patches, left out). curl 8.24 removed NTLM, TLS-SRP and SMB, which
#     PHP code asks for by name; moving to it is its own decision. Changed
#     against Ubuntu's: libssh2 instead of libssh (Ubuntu's choice on some
#     architectures), no RTMP (no library maintains it; nothing in PHP needs
#     it) and no libidn2 (a host name outside ASCII must come in its ASCII
#     form, idn_to_ascii()). Kerberos (GSS-API) stays, loaded on first use.
#
#   PREFIX_DEPS=dir  prefix with OpenSSL's static libraries and headers (the
#                    static build's PREFIX); the result is installed there
#   DEPS_ROOT=dir    prefix of the distribution's headers (default /usr)
#   DEPS_LIB=dir     its static archives (default DEPS_ROOT/lib/x86_64-linux-gnu)
#   DEPS_SHARED=dir  shared libraries for configure's link tests of what `pam`
#                    loads on first use (SASL, Kerberos); the static build's DEV
#   KRB5_VERSION=v   version of those Kerberos libraries (curl_version() shows it)
#   WORK=dir         scratch directory (default mktemp; removed at the end)
#   SRC_CACHE=dir    where downloaded sources are kept (default WORK/src)
#   SOURCES_LOG=f    append "file sha256 url" per source (default WORK/sources.txt)
#   JOBS=n           parallel jobs (default nproc)
#
# Needs gcc, make, autoconf, automake, libtool, curl and python3.
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
mode=${1:-}
prefix=${2:-}
case $mode in
    fetch) ;;
    static)
        [ -n "$prefix" ] || { echo "usage: build-curl-ldap.sh static <prefix>" >&2; exit 64; }
        mkdir -p "$prefix"
        prefix=$(cd "$prefix" && pwd)
        ;;
    *) sed -n '2,/^set -e/p' "$0" | sed -e '$d' -e 's/^# \{0,1\}//' >&2; exit 64 ;;
esac

# Hashes: curl's two files carry those of jammy-security's Sources index,
# verified through the archive's signed InRelease. The others are of tarballs
# whose signatures were checked: libssh2 by Daniel Stenberg's key
# (27EDEAF22F3ABCEB50DB9A125CC908FDB71E12C2), libpsl by Tim Rühsen's
# (1CB27DBC98614B2D5841646D08302DB6A2670428), OpenLDAP by the OpenLDAP
# Project's (3CE269B5398BC8B785645E987F67D5FD1CE1CBCE), which also publishes
# its SHA3-512. A release fails while jammy publishes a newer curl revision
# than CURL_UBUNTU (scripts/check-ubuntu-source-pins.py).
CURL_VERSION=7.81.0
CURL_UBUNTU=1ubuntu1.30
CURL_SHA256=ac8e1087711084548d788ef18b9b732c8de887457b81f616fc681d1044b32f98
CURL_DEBIAN_SHA256=02a6980d0bd699a2a379e6609a7335c2c11db2cbda226abb6ac55366e1792169
LIBSSH2_VERSION=1.11.1
LIBSSH2_SHA256=9954cb54c4f548198a7cbebad248bdc87dd64bd26185708a294b2b50771e3769
LIBPSL_VERSION=0.23.3
LIBPSL_SHA256=93941f85a1e7bd593fa94f299233cb5dfc91cd144fd9a78a6ceb75001c5b03be
OPENLDAP_VERSION=2.6.16
OPENLDAP_SHA256=8d8452bc3f56aa7a392c62dd377733f83d1314eed6c52fe44028439a3bb4df18

if [ -z "${WORK:-}" ]; then
    WORK=$(mktemp -d "${TMPDIR:-/tmp}/pam-curl-ldap.XXXXXX")
    trap 'rm -rf -- "$WORK"' EXIT
fi
mkdir -p "$WORK"
WORK=$(cd "$WORK" && pwd)
SRC=${SRC_CACHE:-$WORK/src}
mkdir -p "$SRC"
JOBS=${JOBS:-$(nproc)}
# shellcheck source=c/tools/sources.sh
. "$here/sources.sh"

# The archive pool drops a revision's files soon after a newer one supersedes
# it; Launchpad keeps every published file, but its librarian can fail.
curl_pool=http://archive.ubuntu.com/ubuntu/pool/main/c/curl
curl_launchpad=https://launchpad.net/ubuntu/+archive/primary/+sourcefiles/curl/$CURL_VERSION-$CURL_UBUNTU
fetch "$curl_pool/curl_$CURL_VERSION.orig.tar.gz" "$CURL_SHA256" \
    "$curl_launchpad/curl_$CURL_VERSION.orig.tar.gz"
fetch "$curl_pool/curl_$CURL_VERSION-$CURL_UBUNTU.debian.tar.xz" "$CURL_DEBIAN_SHA256" \
    "$curl_launchpad/curl_$CURL_VERSION-$CURL_UBUNTU.debian.tar.xz"
fetch "https://libssh2.org/download/libssh2-$LIBSSH2_VERSION.tar.xz" "$LIBSSH2_SHA256" \
    "https://github.com/libssh2/libssh2/releases/download/libssh2-$LIBSSH2_VERSION/libssh2-$LIBSSH2_VERSION.tar.xz"
fetch "https://github.com/rockdaboot/libpsl/releases/download/$LIBPSL_VERSION/libpsl-$LIBPSL_VERSION.tar.gz" "$LIBPSL_SHA256"
fetch "https://www.openldap.org/software/download/OpenLDAP/openldap-release/openldap-$OPENLDAP_VERSION.tgz" "$OPENLDAP_SHA256"
[ "$mode" != fetch ] || exit 0

log() { printf '\n== build-curl-ldap: %s\n' "$*"; }
PREFIX_DEPS=${PREFIX_DEPS:?static needs PREFIX_DEPS (the prefix with OpenSSL)}
DEPS_ROOT=${DEPS_ROOT:-/usr}
DEPS_LIB=${DEPS_LIB:-$DEPS_ROOT/lib/x86_64-linux-gnu}
test -f "$PREFIX_DEPS/lib/libssl.a" || { echo "build-curl-ldap: no libssl.a in $PREFIX_DEPS/lib" >&2; exit 1; }
for archive in libz.a libnghttp2.a libbrotlidec.a libbrotlicommon.a libzstd.a; do
    test -f "$DEPS_LIB/$archive" || { echo "build-curl-ldap: no $archive in $DEPS_LIB" >&2; exit 1; }
done
BASE_CFLAGS="-O2 -fstack-protector-strong -D_FORTIFY_SOURCE=2 -fPIC"
DEPS_SHARED=${DEPS_SHARED:?static needs DEPS_SHARED (shared SASL and Kerberos for link tests)}
# Headers: what this script installs, then OpenSSL's, then the distribution's.
# Libraries: this prefix and OpenSSL's hold only archives, so they win; SASL
# and Kerberos, which `pam` never links, come from DEPS_SHARED.
DEPS_CPPFLAGS="-I$prefix/include -I$PREFIX_DEPS/include -I$DEPS_ROOT/include -I$DEPS_ROOT/include/x86_64-linux-gnu"
DEPS_LDFLAGS="-L$prefix/lib -L$PREFIX_DEPS/lib -L$DEPS_SHARED -L$DEPS_LIB -Wl,-rpath-link,$DEPS_SHARED"
build=$WORK/build
rm -rf "$build"
mkdir -p "$build"
quiet() { "$@" > "$build/step.log" 2>&1 || { tail -n 40 "$build/step.log"; exit 1; }; }

log "libssh2 $LIBSSH2_VERSION (OpenSSL)"
tar -xJf "$SRC/libssh2-$LIBSSH2_VERSION.tar.xz" -C "$build"
(cd "$build/libssh2-$LIBSSH2_VERSION" &&
    quiet env CFLAGS="$BASE_CFLAGS" CPPFLAGS="$DEPS_CPPFLAGS" LDFLAGS="$DEPS_LDFLAGS" LIBS="-ldl -lpthread" \
        ./configure --prefix="$prefix" --libdir="$prefix/lib" --disable-shared --enable-static \
        --with-crypto=openssl --with-libssl-prefix="$PREFIX_DEPS" --with-libz --with-libz-prefix="$DEPS_ROOT" \
        --disable-examples-build --disable-docker-tests --disable-sshd-tests &&
    quiet nice -n 10 make -j"$JOBS" -C src && quiet make -C src install &&
    quiet make install-pkgconfigDATA install-includeHEADERS)

log "libpsl $LIBPSL_VERSION (built-in list, no IDNA library)"
tar -xzf "$SRC/libpsl-$LIBPSL_VERSION.tar.gz" -C "$build"
(cd "$build/libpsl-$LIBPSL_VERSION" &&
    quiet env CFLAGS="$BASE_CFLAGS" ./configure --prefix="$prefix" --libdir="$prefix/lib" \
        --disable-shared --enable-static --enable-builtin --disable-runtime \
        --disable-man --disable-gtk-doc --disable-nls &&
    quiet nice -n 10 make -j"$JOBS" -C src && quiet make -C src install &&
    quiet make -C include install && quiet make install-pkgconfigDATA)

log "OpenLDAP $OPENLDAP_VERSION (libldap and liblber only)"
tar -xzf "$SRC/openldap-$OPENLDAP_VERSION.tgz" -C "$build"
# Ubuntu's client defaults: /etc/ldap/ldap.conf (its --with-subdir=ldap), and
# OpenSSL's CA store when that file names none (OPENSSLDIR is Ubuntu's
# /usr/lib/ssl).
(cd "$build/openldap-$OPENLDAP_VERSION" &&
    quiet env CFLAGS="$BASE_CFLAGS" CPPFLAGS="$DEPS_CPPFLAGS" LDFLAGS="$DEPS_LDFLAGS" LIBS="-ldl -lpthread" \
        ./configure --prefix=/usr --sysconfdir=/etc --with-subdir=ldap --libdir=/usr/lib/x86_64-linux-gnu \
        --disable-shared --enable-static --disable-slapd --disable-debug --disable-syslog \
        --with-tls=openssl --with-cyrus-sasl --without-systemd --without-fetch &&
    quiet nice -n 10 make -j"$JOBS" depend &&
    quiet nice -n 10 make -j"$JOBS" -C include && quiet nice -n 10 make -j"$JOBS" -C libraries/liblber liblber.la &&
    quiet nice -n 10 make -j"$JOBS" -C libraries/libldap libldap.la)
openldap=$build/openldap-$OPENLDAP_VERSION
mkdir -p "$prefix/include" "$prefix/lib/pkgconfig"
cp "$openldap"/libraries/liblber/.libs/liblber.a "$openldap"/libraries/libldap/.libs/libldap.a "$prefix/lib/"
for header in lber.h lber_types.h ldap.h ldap_cdefs.h ldap_features.h ldap_schema.h ldap_utf8.h slapi-plugin.h; do
    cp "$openldap/include/$header" "$prefix/include/"
done
# For curl's configure: static linking needs the whole chain.
cat > "$prefix/lib/pkgconfig/ldap.pc" <<PC
prefix=$prefix
libdir=\${prefix}/lib
includedir=\${prefix}/include

Name: ldap (OpenLDAP)
Description: OpenLDAP client library
Version: $OPENLDAP_VERSION
Libs: -L\${libdir} -lldap -llber
Libs.private: -lsasl2 -lssl -lcrypto -ldl -lpthread
Cflags: -I\${includedir}
PC

log "curl $CURL_VERSION-$CURL_UBUNTU"
tar -xzf "$SRC/curl_$CURL_VERSION.orig.tar.gz" -C "$build"
tar -xJf "$SRC/curl_$CURL_VERSION-$CURL_UBUNTU.debian.tar.xz" -C "$build/curl-$CURL_VERSION"
series=$build/curl-$CURL_VERSION/debian/patches/series
[ "$(grep -vE '^\s*(#|$)' "$series" | tail -n 2 | tr '\n' ' ')" = "90_gnutls.patch 99_nss.patch " ] ||
    { echo "build-curl-ldap: curl's series no longer ends with the GnuTLS and NSS patches" >&2; exit 1; }
sed -i -E '/^(90_gnutls|99_nss)\.patch/d' "$series"
# libssh2, libpsl and OpenLDAP come from this prefix; their .pc files give
# the static link lines curl's configure tests with. curl takes Kerberos's
# flags from mit-krb5-gssapi.pc (without it, it looks for Heimdal's
# -lgssapi); jammy's comes with krb5-multidev, which the sysroot lacks.
mkdir -p "$build/pkgconfig"
cat > "$build/pkgconfig/mit-krb5-gssapi.pc" <<PC
Name: mit-krb5-gssapi
Description: MIT Kerberos GSS-API (shared, loaded by pam on first use)
Version: ${KRB5_VERSION:?static needs KRB5_VERSION}
Libs: -L$DEPS_SHARED -lgssapi_krb5 -lkrb5 -lk5crypto -lcom_err
Cflags: -I$DEPS_ROOT/include
PC
# The distribution's nghttp2, brotli, zstd and zlib, as found in DEPS_ROOT
# (curl 7.81 finds nghttp2 only through pkg-config).
for pc in libnghttp2 libbrotlicommon libbrotlidec libzstd zlib; do
    test -f "$DEPS_LIB/pkgconfig/$pc.pc" || { echo "build-curl-ldap: no $pc.pc in $DEPS_LIB/pkgconfig" >&2; exit 1; }
    sed -e "s#^prefix=.*#prefix=$DEPS_ROOT#" -e "s#^libdir=.*#libdir=$DEPS_LIB#" \
        -e "s#^includedir=/usr#includedir=$DEPS_ROOT#" "$DEPS_LIB/pkgconfig/$pc.pc" > "$build/pkgconfig/$pc.pc"
done
curl_pkgconfig=$prefix/lib/pkgconfig:$PREFIX_DEPS/lib/pkgconfig:$build/pkgconfig
# Ubuntu's flags (debian/rules), minus the shared library's. IPv6 is asked
# for: 7.81's run test for it is not valid C for GCC 14 and later. Like
# Ubuntu's build (buildconf), autotools run again after the patches: several
# CVE fixes add sources to lib/Makefile.inc (lib/fopen.c, CVE-2022-32207).
(cd "$build/curl-$CURL_VERSION" && apply_series debian/patches && quiet autoreconf -fi &&
    quiet env CFLAGS="$BASE_CFLAGS" CPPFLAGS="$DEPS_CPPFLAGS" LDFLAGS="$DEPS_LDFLAGS" \
        LIBS="-lsasl2 -lssl -lcrypto -lz -lgssapi_krb5 -lkrb5 -lk5crypto -lcom_err -ldl -lpthread" \
        PKG_CONFIG_PATH="$curl_pkgconfig" PKG_CONFIG_LIBDIR="$curl_pkgconfig" \
        ./configure --prefix="$prefix" --libdir="$prefix/lib" --disable-shared --enable-static \
        --disable-dependency-tracking --disable-symbol-hiding --enable-threaded-resolver --enable-ipv6 \
        --with-lber-lib=lber --with-gssapi="$DEPS_ROOT" --with-nghttp2="$DEPS_ROOT" \
        --with-openssl="$PREFIX_DEPS" --with-ca-path=/etc/ssl/certs \
        --with-ca-bundle=/etc/ssl/certs/ca-certificates.crt \
        --without-libssh --with-libssh2="$prefix" --without-librtmp --without-libidn2 \
        --with-brotli="$DEPS_ROOT" --with-zstd="$DEPS_ROOT" --with-zlib="$DEPS_ROOT" \
        --enable-ldap --enable-ldaps --without-gnutls --without-nss --without-libgsasl \
        --disable-manual &&
    quiet nice -n 10 make -j"$JOBS" -C lib && quiet make -C lib install && quiet make -C include install &&
    quiet make install-pkgconfigDATA)
curl_features=$(PKG_CONFIG_PATH="$prefix/lib/pkgconfig" PKG_CONFIG_LIBDIR="$prefix/lib/pkgconfig" \
    pkg-config --variable=supported_features libcurl)
curl_protocols=$(PKG_CONFIG_PATH="$prefix/lib/pkgconfig" PKG_CONFIG_LIBDIR="$prefix/lib/pkgconfig" \
    pkg-config --variable=supported_protocols libcurl)
# Everything Ubuntu's libcurl.a offered, but IDN.
for feature in SSL HTTP2 PSL GSS-API Kerberos SPNEGO NTLM NTLM_WB TLS-SRP brotli zstd libz HSTS alt-svc \
    HTTPS-proxy UnixSockets AsynchDNS IPv6 Largefile; do
    grep -qw -- "$feature" <<< "$curl_features" ||
        { echo "build-curl-ldap: curl lacks $feature (features: $curl_features)" >&2; exit 1; }
done
for protocol in DICT FILE FTP FTPS GOPHER GOPHERS HTTP HTTPS IMAP IMAPS LDAP LDAPS MQTT POP3 POP3S RTSP SCP SFTP \
    SMB SMBS SMTP SMTPS TELNET TFTP; do
    grep -qw -- "$protocol" <<< "$curl_protocols" ||
        { echo "build-curl-ldap: curl lacks $protocol (protocols: $curl_protocols)" >&2; exit 1; }
done
if grep -qw -- RTMP <<< "$curl_protocols"; then
    echo "build-curl-ldap: curl still has RTMP" >&2
    exit 1
fi

# Every curl-internal call resolves inside libcurl.a: a source a patch added
# but the build left out shows up here, not at the engine's link.
curl_missing=$(comm -23 \
    <(LC_ALL=C nm -u "$prefix/lib/libcurl.a" 2>/dev/null | awk '$2 ~ /^Curl_/ {print $2}' | sort -u) \
    <(LC_ALL=C nm --defined-only "$prefix/lib/libcurl.a" 2>/dev/null | awk 'NF == 3 {print $3}' | sort -u) | tr '\n' ' ')
[ -z "$curl_missing" ] || { echo "build-curl-ldap: libcurl.a calls what it does not define: $curl_missing" >&2; exit 1; }

# Nothing built here may call into an LGPL library or a second TLS stack.
unwanted=$(for archive in libcurl.a libssh2.a libpsl.a libldap.a liblber.a; do
    LC_ALL=C nm -u "$prefix/lib/$archive" 2>/dev/null
done | awk '$2 ~ /^(gnutls_|nettle_|__gmp|asn1_|RTMP_|ssh_|idn2_|u8_|u32_|uc_)/ {print $2}' | sort -u | tr '\n' ' ')
[ -z "$unwanted" ] || { echo "build-curl-ldap: still calls LGPL code: $unwanted" >&2; exit 1; }
rm -rf "$build"
log "done: $prefix/lib"
