#!/usr/bin/env bash
# Build and package the Linux release of the C `pam` (no Rust involved).
#
#   scripts/build-release-linux.sh <variant> <version-tag> <target> <output-directory>
#
#   variant  shared  pam linked to the bundled libphp.so (c/build)
#            static  PHP and its extensions linked into pam (c/build-static)
#            pgo     static, with PHP and the core built with PGO + LTO
#                    (c/build-pgo; the profile comes from c/tools/pgo-train.sh)
#   target   linux-x86_64 | linux-aarch64
#
# Runs on Ubuntu 22.04 with packages.sury.org/php: php8.X-dev, libphp8.X-embed
# and the extension packages of scripts/build-php-bundle.sh installed. Every
# variant builds libgd (c/tools/build-gd.sh: cmake, meson, ninja, nasm on
# x86_64, and the image libraries' -dev packages). The static variants also
# need the jammy and sury apt sources (apt-get download), autoconf and
# pkg-config; pgo needs wrk, curl and python3.
# PAM_UPDATE_SIGNING_IDENTITY_SHA256 / PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256
# are pinned into share/pam/update-authority.json (c/mk/cli-c.mk).
#   PAM_PHP_FLOOR=enforce|warn  a PHP behind c/tools/build-static-php.sh's
#            PHP_VERSION fails the build (enforce, the default and the
#            release's) or only warns (warn, pull requests): scripts/check-php-floor.sh
#   JOBS=n   parallel jobs (default: nproc)
#   WORK=dir scratch directory (default: mktemp)
set -euo pipefail

test "$#" -eq 4 || {
    sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//' >&2
    exit 64
}
variant=$1
release_tag=$2
target=$3
output_directory=$4
case ${variant} in shared | static | pgo) ;; *) echo "unknown variant: ${variant}" >&2; exit 64 ;; esac
case ${target} in linux-x86_64 | linux-aarch64) ;; *) echo "unknown target: ${target}" >&2; exit 64 ;; esac

repository_root=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
c_root=${repository_root}/c
JOBS=${JOBS:-$(nproc)}
WORK=${WORK:-$(mktemp -d "${TMPDIR:-/tmp}/pam-release.XXXXXX")}
mkdir -p "${WORK}" "${output_directory}"
WORK=$(CDPATH= cd -- "${WORK}" && pwd)
output_directory=$(CDPATH= cd -- "${output_directory}" && pwd)

log() { printf '\n== %s\n' "$*"; }

# The shared variant ships packages.sury.org's libphp, at whatever version apt
# has today; sury can lag a PHP security release (card #872). Fail before an
# hour of building when php-config is already behind the pinned PHP, and
# check the built engine again below.
php_floor=("${repository_root}/scripts/check-php-floor.sh")
case ${PAM_PHP_FLOOR:-enforce} in
    enforce) ;;
    warn) php_floor+=(--warn-only) ;;
    *) echo "PAM_PHP_FLOOR must be enforce or warn, not '${PAM_PHP_FLOOR}'" >&2; exit 64 ;;
esac
if test "${variant}" = shared; then
    log "PHP floor (packages.sury.org)"
    "${php_floor[@]}" --source "php-config (packages.sury.org)" "$(php-config --version)"
fi

# The shared variant ships the bundle's libraries as they are: its libgd is
# built from pinned sources without HEIF (c/tools/build-gd.sh), like the
# static engine's, instead of the distribution's libgd, libheif and AVIF
# codecs, whose fixes for jammy are ESM-only (card #385).
# Its THIRD-PARTY-NOTICES is the archive's, so it must pass the license gate.
# The static and PGO variants ship the static SDK's notices instead (c/Makefile
# links them): their bundle is only the SDK's input, with the distribution's
# libgd, and no notices for it is no error.
# Its PCRE2 is the static engine's pinned one too (c/tools/build-pcre2.sh):
# packages.sury.org's can lag a security release (card #348).
gd_prefix=
pcre2_prefix=
bundle_notices=optional
if test "${variant}" = shared; then
    log "libgd and libavif from pinned sources"
    gd_prefix=${WORK}/gd
    WORK=${WORK}/gd-work JOBS=${JOBS} "${c_root}/tools/build-gd.sh" shared "${gd_prefix}"
    log "PCRE2 from its pinned source"
    pcre2_prefix=${WORK}/pcre2
    WORK=${WORK}/pcre2-work JOBS=${JOBS} "${c_root}/tools/build-pcre2.sh" shared "${pcre2_prefix}"
    bundle_notices=required
fi

log "PHP bundle (shared libphp + extensions)"
php_bundle=${WORK}/php-bundle
# The published runtime takes only unchanged files of installed packages (#354).
PAM_BUNDLE_PROVENANCE=${PAM_BUNDLE_PROVENANCE:-strict} \
    GD_PREFIX=${gd_prefix} PCRE2_PREFIX=${pcre2_prefix} PAM_THIRD_PARTY_NOTICES=${bundle_notices} \
    "${repository_root}/scripts/build-php-bundle.sh" "${php_bundle}"
php_include=$(php-config --include-dir)

log "shared build (c/build)"
make -C "${c_root}" -j"${JOBS}" PHP_DIST="${php_bundle}" PHP_INCLUDE="${php_include}"
build_directory=${c_root}/build

case ${variant} in
    static)
        log "static PHP SDK"
        OUT=${c_root}/third_party/php-static PHP_DIST=${php_bundle} WORK=${WORK}/static-php JOBS=${JOBS} \
            "${c_root}/tools/build-static-php.sh"
        log "static build (c/build-static)"
        make -C "${c_root}" -j"${JOBS}" STATIC_PHP="${c_root}/third_party/php-static" BUILD=build-static
        build_directory=${c_root}/build-static
        ;;
    pgo)
        profile=${WORK}/pgo-profile
        log "instrumented static PHP SDK"
        PGO=generate PGO_PROFILE_DIR=${profile} OUT=${c_root}/third_party/php-static-pgo-gen \
            PHP_DIST=${php_bundle} WORK=${WORK}/static-php KEEP_WORK=1 JOBS=${JOBS} \
            "${c_root}/tools/build-static-php.sh"
        make -C "${c_root}" -j"${JOBS}" STATIC_PHP="${c_root}/third_party/php-static-pgo-gen" \
            PGO=generate PGO_PROFILE_DIR="${profile}" BUILD=build-pgo-gen
        log "PGO training"
        "${c_root}/tools/pgo-train.sh" "${c_root}/build-pgo-gen/bin/pam"
        log "optimized static PHP SDK (PGO + LTO)"
        PGO=use LTO=1 PGO_PROFILE_DIR=${profile} OUT=${c_root}/third_party/php-static-pgo \
            PHP_DIST=${php_bundle} WORK=${WORK}/static-php KEEP_WORK=1 JOBS=${JOBS} \
            "${c_root}/tools/build-static-php.sh"
        make -C "${c_root}" -j"${JOBS}" STATIC_PHP="${c_root}/third_party/php-static-pgo" \
            PGO=use LTO=1 LTO_JOBS="${JOBS}" PGO_PROFILE_DIR="${profile}" BUILD=build-pgo
        build_directory=${c_root}/build-pgo
        ;;
esac

log "identity"
actual=$("${build_directory}/bin/pam" --version)
test "${actual}" = "pam ${release_tag#v}" || {
    echo "pam --version printed '${actual}', expected 'pam ${release_tag#v}'" >&2
    exit 1
}
# The PHP the archive actually carries: sury's libphp (shared) or the pinned
# source (static, pgo).
engine_php=$("${build_directory}/bin/pam" -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION, ".", PHP_RELEASE_VERSION, PHP_EXTRA_VERSION;')
"${php_floor[@]}" --source "the built engine (${target})" "${engine_php}"

log "package"
# The libraries built from source here, checked for full RELRO with the
# engine (scripts/check-elf-hardening.sh): libavif in every bundle, libgd
# where it is shared.
PAM_ELF_HARDENED_LIBS=libavif.so.16
test -z "${gd_prefix}" || PAM_ELF_HARDENED_LIBS="libgd.so.3 ${PAM_ELF_HARDENED_LIBS}"
export PAM_ELF_HARDENED_LIBS
(cd "${repository_root}" && PAM_THIRD_PARTY_NOTICES=required \
    scripts/package-runtime.sh "${build_directory}" "${release_tag}" "${target}" "${output_directory}")
