#!/usr/bin/env bash
# Build the C `pam` for development, tests and CI: c/build/bin/pam, linked to
# a shared PHP bundle and run straight from the checkout (c/build is a
# runnable install layout). Extra arguments go to make (targets, CFLAGS=...).
#
#   scripts/build-c.sh                  # c/build/bin/pam
#   scripts/build-c.sh edge-test        # a C unit test target
#
# PHP_DIST   an existing PHP bundle (default: .pam-sdk/php-bundle, built
#            from the system's php-config / libphpX.Y-embed on first use by
#            scripts/build-php-bundle.sh; see .github/scripts/install-c-build-deps.sh)
# JOBS       parallel jobs (default: nproc)
set -euo pipefail

repository_root=$(CDPATH='' cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
jobs=${JOBS:-$(getconf _NPROCESSORS_ONLN)}
case $(uname -s) in
    Linux)
        php_dist=${PHP_DIST:-${repository_root}/.pam-sdk/php-bundle}
        if [ ! -f "${php_dist}/lib/libphp.so" ]; then
            "${repository_root}/scripts/build-php-bundle.sh" "${php_dist}"
        fi
        exec make -C "${repository_root}/c" -j"${jobs}" \
            PHP_DIST="${php_dist}" PHP_INCLUDE="$(php-config --include-dir)" "$@"
        ;;
    *)
        echo "build-c.sh: unsupported platform $(uname -s)" >&2
        exit 69
        ;;
esac
