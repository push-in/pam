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
# PHP_SDK    macOS: the PHP embed SDK, runtime/macos/<runtime-id> from
#            runtime-builder/ios/build.sh --php 8.5 macos (default: the newest
#            runtime/macos/8.5.* with bin/php-config); nghttp2 and brotli come
#            from c/tools/build-darwin-deps.sh on first use (c/mk/darwin.inc)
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
    Darwin)
        php_sdk=${PHP_SDK:-}
        if [ -z "${php_sdk}" ]; then
            php_config=$(find "${repository_root}"/runtime/macos/8.5.* -type f -path '*/bin/php-config' 2>/dev/null |
                sort | tail -n 1)
            [ -n "${php_config}" ] || {
                echo "build-c.sh: no macOS PHP SDK; run runtime-builder/ios/build.sh --php 8.5 macos or set PHP_SDK" >&2
                exit 69
            }
            php_sdk=$(dirname "$(dirname "${php_config}")")
        fi
        php_sdk=$(CDPATH='' cd -- "${php_sdk}" && pwd) # make runs in c/
        [ -f "${php_sdk}/lib/libphp.dylib" ] || {
            echo "build-c.sh: ${php_sdk} has no lib/libphp.dylib" >&2
            exit 69
        }
        deps=${DARWIN_DEPS:-${repository_root}/c/third_party/darwin-deps}
        if [ ! -f "${deps}/lib/libnghttp2.a" ] || [ ! -f "${deps}/lib/libbrotlienc.a" ] || [ ! -f "${deps}/lib/libbrotlidec.a" ] ||
            [ ! -f "${deps}/THIRD-PARTY-NOTICES" ]; then
            "${repository_root}/c/tools/build-darwin-deps.sh" "${deps}"
        fi
        exec make -C "${repository_root}/c" -j"${jobs}" \
            PHP_DIST="${php_sdk}" PHP_INCLUDE="${php_sdk}/include/php" DARWIN_DEPS="${deps}" "$@"
        ;;
    *)
        echo "build-c.sh: unsupported platform $(uname -s)" >&2
        exit 69
        ;;
esac
