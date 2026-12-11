#!/usr/bin/env bash
# An HTTP/3 curl (ngtcp2 + nghttp3 on OpenSSL 3.5's QUIC TLS API) for the
# HTTP/3 legs of tests/e2e (http:tls-h3) and tests/contracts, where Docker is
# not available (the release build runs inside an ubuntu:22.04 container).
# Same pinned versions as tests/e2e/docker/curl-h3.Dockerfile.
#
#   .github/scripts/build-curl-h3.sh OUT [OPENSSL]
#   OUT      install prefix; prints OUT/bin/curl when done
#   OPENSSL  OpenSSL 3.5 prefix (default: c/third_party/openssl-quic,
#            built by c/tools/build-openssl-quic.sh when missing)
#
# Needs a C toolchain, make, pkg-config, curl and zlib headers.
set -euo pipefail
out=${1:?usage: build-curl-h3.sh OUT [OPENSSL]}
root=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
openssl=${2:-${root}/c/third_party/openssl-quic}
mkdir -p "${out}"
out=$(CDPATH='' cd -- "${out}" && pwd)
if test -x "${out}/bin/curl" && "${out}/bin/curl" --version | grep -q HTTP3; then
    echo "${out}/bin/curl"
    exit 0
fi
"${root}/c/tools/build-openssl-quic.sh" "${openssl}" >&2
openssl=$(CDPATH='' cd -- "${openssl}" && pwd)

work=$(mktemp -d "${TMPDIR:-/tmp}/curl-h3.XXXXXX")
trap 'rm -rf "${work}"' EXIT
fetch() {
    curl -fsSL --retry 3 -o "${work}/$2" "$1"
    # sha256sum is GNU on Linux and BSD on macOS 15 (no long options)
    printf '%s  %s\n' "$3" "${work}/$2" | sha256sum -c - >&2
    tar -xJf "${work}/$2" -C "${work}"
}
fetch https://github.com/ngtcp2/nghttp3/releases/download/v1.19.0/nghttp3-1.19.0.tar.xz nghttp3.tar.xz \
    228e17f5cc3d4de7bfced9912bd09de30e7f45741cc47503cf88d3fa9209e155
fetch https://github.com/ngtcp2/ngtcp2/releases/download/v1.26.0/ngtcp2-1.26.0.tar.xz ngtcp2.tar.xz \
    7804aa0fa1c39942ba322a90805824c37231f7675b08d0c3cc4332858a7b085e
fetch https://curl.se/download/curl-8.23.0.tar.xz curl.tar.xz \
    8dadd7d2536a314f982ad05a651b713f426bf7d02cc2c76cffb9796f2218e6c5

jobs=${JOBS:-4}
ssl_cflags="-I${openssl}/include"
ssl_libs="-L${openssl}/lib -lssl -lcrypto -ldl -pthread"
# build-openssl-quic.sh installs no .pc files; ngtcp2's crypto_ossl .pc
# requires `openssl`, and curl only picks the OpenSSL 3.5 QUIC backend
# when pkg-config resolves it.
mkdir -p "${work}/pkgconfig"
for name in openssl libssl libcrypto; do
    printf 'Name: %s\nDescription: OpenSSL\nVersion: 3.5\nCflags: %s\nLibs: %s\n' \
        "${name}" "${ssl_cflags}" "${ssl_libs}" > "${work}/pkgconfig/${name}.pc"
done
# Only these .pc files: a system or Homebrew openssl.pc (openssl@4 on the
# macOS runners) must not answer for OpenSSL.
export PKG_CONFIG_LIBDIR="${out}/lib/pkgconfig:${work}/pkgconfig"
unset PKG_CONFIG_PATH
(
    cd "${work}/nghttp3-1.19.0"
    ./configure --prefix="${out}" --enable-lib-only --disable-shared --enable-static >/dev/null
    make -j"${jobs}" >/dev/null
    make install >/dev/null
) >&2
(
    cd "${work}/ngtcp2-1.26.0"
    OPENSSL_CFLAGS="${ssl_cflags}" OPENSSL_LIBS="${ssl_libs}" \
        ./configure --prefix="${out}" --enable-lib-only --disable-shared --enable-static --with-openssl >/dev/null
    make -j"${jobs}" >/dev/null
    make install >/dev/null
) >&2
(
    cd "${work}/curl-8.23.0"
    # curl's configure turns every -I of CPPFLAGS and CFLAGS (and of CC,
    # whose flags it moves there) into -isystem, its --with-openssl prefix
    # included, and any -I or CPATH directory comes before -isystem ones:
    # OpenSSL 4 headers on that path were compiled against the prefix's
    # libraries (macOS Intel, Homebrew's openssl@4: _ASN1_STRING_get_length
    # undefined at link). The prefix's headers go first in CPATH, searched
    # right after curl's own -I directories, as a copy: a directory both in
    # CPATH and -isystem counts as -isystem only.
    cp -R "${openssl}/include" "${work}/openssl-include"
    export CPATH="${work}/openssl-include${CPATH:+:${CPATH}}"
    CPPFLAGS="${ssl_cflags}" LDFLAGS="-L${openssl}/lib" \
        LIBS="-ldl -pthread" \
        ./configure --prefix="${out}" --disable-shared --enable-static --with-openssl="${openssl}" \
        --with-ngtcp2 --with-nghttp3 --without-nghttp2 --without-libpsl --without-libidn2 \
        --without-brotli --without-zstd --disable-ldap --disable-manual >/dev/null
    make -j"${jobs}" >/dev/null
    make install >/dev/null
) >&2
"${out}/bin/curl" --version | grep -q HTTP3
# the OpenSSL curl reports is the prefix's, e.g. "OpenSSL 3.5.10" -> OpenSSL/3.5.10
wanted=$(sed -n 's/^# *define OPENSSL_VERSION_TEXT "OpenSSL \([0-9][0-9.]*\) .*/\1/p' "${openssl}/include/openssl/opensslv.h")
reported=$("${out}/bin/curl" --version | head -n 1)
case "${reported}" in
    *" OpenSSL/${wanted}"* | *" OpenSSL/${wanted} "*) ;;
    *)
        echo "build-curl-h3: curl reports '${reported}', not OpenSSL/${wanted} from ${openssl}" >&2
        exit 1
        ;;
esac
echo "${out}/bin/curl"
