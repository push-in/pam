#!/usr/bin/env bash
# Static OpenSSL 3.5 (the QUIC TLS API ngtcp2 needs) for the shared Linux
# build of `pam`, so HTTP/3 ships on every target, aarch64 included. The PAM
# bundle's libssl.so.3 (Ubuntu 22.04, OpenSSL 3.0) has no QUIC API; with this
# prefix in c/third_party/openssl-quic, c/mk/h3.mk links pam's C TLS, HTTP/3,
# WebSocket, edge and data code against these archives (one private copy,
# symbols not exported), while PHP's openssl extension keeps the bundle's
# libssl. The static and PGO builds use the PHP SDK's OpenSSL 3.5 instead.
#
#   c/tools/build-openssl-quic.sh [OUT]   (default c/third_party/openssl-quic)
#   SRC=dir  where the tarball is cached (default OUT/src)
#   JOBS=n   parallel jobs (default 4)
#   OPENSSL_TARGET=name   OpenSSL Configure target for a cross build (e.g.
#            linux-aarch64, with CC/AR/RANLIB naming the cross toolchain);
#            default: ./config detects the host
set -euo pipefail

OPENSSL_VERSION=3.5.10
OPENSSL_SHA256=809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03

here=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
OUT=${1:-$here/../third_party/openssl-quic}
mkdir -p "$OUT"
OUT=$(CDPATH='' cd -- "$OUT" && pwd)
SRC=${SRC:-$OUT/src}
JOBS=${JOBS:-4}

if [ -f "$OUT/lib/libssl.a" ] && grep -q "OPENSSL_VERSION_TEXT \"OpenSSL $OPENSSL_VERSION " "$OUT/include/openssl/opensslv.h" 2>/dev/null; then
    echo "build-openssl-quic: OpenSSL $OPENSSL_VERSION already in $OUT"
    exit 0
fi

mkdir -p "$SRC"
tarball=$SRC/openssl-$OPENSSL_VERSION.tar.gz
# Same retry window as fetch() in sources.sh (push-in/pam-team#1063).
[ -f "$tarball" ] || curl -fsSL --retry "${PAM_FETCH_RETRIES:-8}" --retry-delay "${PAM_FETCH_RETRY_DELAY:-15}" \
    --retry-max-time 300 --retry-all-errors -o "$tarball" \
    "https://github.com/openssl/openssl/releases/download/openssl-$OPENSSL_VERSION/openssl-$OPENSSL_VERSION.tar.gz"
echo "$OPENSSL_SHA256  $tarball" | sha256sum -c - >/dev/null

work=$(mktemp -d "${TMPDIR:-/tmp}/openssl-quic.XXXXXX")
trap 'rm -rf "$work"' EXIT
tar -xzf "$tarball" -C "$work"
cd "$work/openssl-$OPENSSL_VERSION"
# Ubuntu's defaults (CA store and openssl.cnf in /usr/lib/ssl, security
# level 2), position independent for the PIE `pam`, libraries only.
if [ -n "${OPENSSL_TARGET:-}" ]; then
    configure=(./Configure "$OPENSSL_TARGET")
else
    configure=(./config)
fi
"${configure[@]}" no-shared no-tests no-docs no-apps -fPIC --prefix="$OUT" --libdir=lib \
    --openssldir=/usr/lib/ssl -DOPENSSL_TLS_SECURITY_LEVEL=2 -DOPENSSL_USE_NODELETE >/dev/null
nice -n 10 make -j"$JOBS" build_libs >/dev/null
make install_dev >/dev/null
rm -rf "$OUT/lib/pkgconfig" "$OUT/lib/cmake"
echo "build-openssl-quic: OpenSSL $OPENSSL_VERSION in $OUT"
