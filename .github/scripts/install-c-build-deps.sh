#!/usr/bin/env bash
# Installs what scripts/build-release-linux.sh needs on Ubuntu 22.04 (the
# release container) or 24.04 (CI runners): a C toolchain, the PHP Embed SDK
# from ppa:ondrej/php with the extensions the bundle ships, the pinned
# timezonedb extension, the headers of the C core's direct dependencies, and
# the tools of the static/PGO builds (apt-get download, cmake, wrk).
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
    build-essential pkg-config autoconf automake libtool cmake python3 wrk procps \
    libssl-dev libbrotli-dev zlib1g-dev
"${root}/.github/scripts/add-ondrej-php-ppa.sh"
apt-get update
apt-get install -y --no-install-recommends \
    -o Dpkg::Options::=--force-confnew \
    "libphp${php}-embed" "php${php}-dev" "php${php}-cli" "php${php}-bcmath" "php${php}-curl" \
    "php${php}-gd" "php${php}-intl" "php${php}-mbstring" "php${php}-mysql" "php${php}-pgsql" \
    "php${php}-sqlite3" "php${php}-xml" "php${php}-zip" "php${php}-soap"
update-alternatives --set php-config "/usr/bin/php-config${php}" 2>/dev/null || true
update-alternatives --set phpize "/usr/bin/phpize${php}" 2>/dev/null || true

# The pinned portable timezone database (PECL timezonedb).
work=$(mktemp -d)
trap 'rm -rf -- "${work}"' EXIT
curl --fail --silent --show-error --location \
    https://pecl.php.net/get/timezonedb-2026.3.tgz --output "${work}/timezonedb.tgz"
printf '%s  %s\n' 4b6cbc1f3fe7aebf9e2d9f00469afb4a050c8b196f18b1e637fda4b33df17dd1 \
    "${work}/timezonedb.tgz" | sha256sum --check --strict
mkdir -p "${work}/timezonedb"
tar -xzf "${work}/timezonedb.tgz" -C "${work}/timezonedb" --strip-components=1
(
    cd "${work}/timezonedb"
    "phpize${php}"
    ./configure --with-php-config="php-config${php}"
    make -j"$(nproc)"
    make install
)
