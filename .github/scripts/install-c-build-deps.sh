#!/usr/bin/env bash
# Installs what scripts/build-release-linux.sh needs on Ubuntu 22.04 (the
# release container) or 24.04 (CI runners): a C toolchain, the PHP Embed SDK
# from packages.sury.org with the extensions the bundle ships, the pinned
# timezonedb extension, the headers of the C core's direct dependencies, and
# the tools of the static/PGO builds (apt-get download, cmake, wrk). meson,
# ninja and nasm (AVIF codecs) and the image libraries' headers are for
# c/tools/build-gd.sh, which builds libgd for both the static engine and the
# shared aarch64 bundle.
#   PHP_SERIES=8.5   PHP release line
set -euo pipefail

php=${PHP_SERIES:-8.5}
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
if [ "$(id -u)" -ne 0 ]; then
    exec sudo --preserve-env=PHP_SERIES -- "$0" "$@"
fi
export DEBIAN_FRONTEND=noninteractive

apt-get update
apt-get install -y --no-install-recommends \
    ca-certificates curl git gnupg patchelf unzip zstd xz-utils file jq \
    build-essential pkg-config autoconf automake libtool cmake meson ninja-build nasm python3 wrk procps \
    libssl-dev libbrotli-dev zlib1g-dev \
    libicu-dev
# libicu-dev: the static bundle's src/icu_data.c includes ICU's headers; on
# ubuntu:22.04 (the release container) they match the SDK's ICU 70.
"${root}/.github/scripts/add-sury-php-repo.sh"
apt-get update
# PCRE2 is named so it also comes from packages.sury.org: libphpX.Y-embed only
# asks for libpcre2-8-0 >= 10.32, so apt keeps the installed one. In the release
# container that is the libpcre2-8.so.0 setup-php's cached PHP build unpacks
# into /usr/lib (outside dpkg), which the shared aarch64 bundle would ship.
apt-get install -y --no-install-recommends \
    -o Dpkg::Options::=--force-confnew \
    "libphp${php}-embed" "php${php}-dev" "php${php}-cli" "php${php}-bcmath" "php${php}-curl" \
    "php${php}-gd" "php${php}-intl" "php${php}-mbstring" "php${php}-mysql" "php${php}-pgsql" \
    "php${php}-sqlite3" "php${php}-xml" "php${php}-zip" "php${php}-soap" \
    libpcre2-8-0 libpcre2-dev
# The headers libgd builds against (c/tools/build-gd.sh shared), from the same
# repositories as the libraries php-gd installed, so they match.
apt-get install -y --no-install-recommends \
    libpng-dev libjpeg-dev libwebp-dev libtiff-dev libfreetype-dev libfontconfig-dev \
    libxpm-dev libimagequant-dev
update-alternatives --set php-config "/usr/bin/php-config${php}" 2>/dev/null || true
update-alternatives --set phpize "/usr/bin/phpize${php}" 2>/dev/null || true

# The pinned portable timezone database: the timezonedb extension from its
# source repository at the commit of its release tag (the same sources as the
# PECL tarball, which "Sunset PECL" would retire). scripts/check-timezonedb-release.py
# reads these three lines and reports a newer tag.
timezonedb_version=2026.6
timezonedb_commit=708cb99391c9d16990f83c1d12af9a1b5f5b7002
timezonedb_sha256=77cd44d6cdfdb4316fc99bddd6efe625a0bbe0158d09f92c8855b7eba2d6e334
work=$(mktemp -d)
trap 'rm -rf -- "${work}"' EXIT
curl --fail --silent --show-error --location --retry 6 --retry-all-errors --retry-delay 15 \
    "https://codeload.github.com/php/pecl-datetime-timezonedb/tar.gz/${timezonedb_commit}" \
    --output "${work}/timezonedb.tgz"
printf '%s  %s\n' "${timezonedb_sha256}" "${work}/timezonedb.tgz" | sha256sum --check --strict
mkdir -p "${work}/timezonedb"
tar -xzf "${work}/timezonedb.tgz" -C "${work}/timezonedb" --strip-components=1
(
    cd "${work}/timezonedb"
    grep -Fq "#define PHP_TIMEZONEDB_VERSION \"${timezonedb_version}\"" php_timezonedb.h || {
        echo "timezonedb ${timezonedb_commit} is not version ${timezonedb_version}" >&2
        exit 1
    }
    "phpize${php}"
    ./configure --with-php-config="php-config${php}"
    make -j"$(nproc)"
    make install
)

# The io_uring backend needs the Linux 6.8 UAPI header (the portable release
# builds in ubuntu:22.04, whose linux-libc-dev is 5.15). The header only
# defines constants and structures; the backend probes the running kernel and
# falls back to epoll on kernels without these features.
if ! grep -q IORING_SETUP_SINGLE_ISSUER /usr/include/linux/io_uring.h 2>/dev/null; then
    curl --fail --silent --show-error --location --retry 6 --retry-all-errors --retry-delay 15 \
        https://raw.githubusercontent.com/torvalds/linux/v6.8/include/uapi/linux/io_uring.h \
        --output "${work}/io_uring.h"
    printf '%s  %s\n' 56e3bcec1647ff0bfd1e88f8f760ee2a5573288087267b796368fb1c94182005 \
        "${work}/io_uring.h" | sha256sum --check --strict
    install -D -m 0644 "${work}/io_uring.h" /usr/local/include/linux/io_uring.h
fi
