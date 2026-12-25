#!/bin/sh
# Assemble the shared PHP bundle the C `pam` links and ships on Linux:
#
#   <output>/lib/libphp.so              PHP Embed (from libphpX.Y-embed)
#   <output>/lib/php/extensions/*.so    the reviewed extension surface
#   <output>/lib/*.so*                  their non-libc dependencies
#   <output>/etc/php.ini, etc/conf.d/   one ini per extension
#   <output>/THIRD-PARTY-NOTICES        what the bundle includes and its licenses
#
# Every ELF gets a RUNPATH relative to itself, so nothing needs
# LD_LIBRARY_PATH. Build the shared `pam` against it with
#   make -C c PHP_DIST=<output> PHP_INCLUDE=$(php-config --include-dir)
# and hand the same directory to c/tools/build-static-php.sh (PHP_DIST) for
# the static build. Needs php-config, ldd and patchelf; runs on the Ubuntu
# 22.04 + packages.sury.org build image of the release workflow.
#
#   PAM_THIRD_PARTY_NOTICES=required   fail when THIRD-PARTY-NOTICES cannot be
#                   written (the release build); by default a bundle without
#                   them is only a warning
#   GD_PREFIX=dir   ship dir/lib/libgd.so.3 and libavif.so.16 (built by
#                   c/tools/build-gd.sh shared) instead of the distribution's
#                   libgd and its HEIF and AVIF codec chain; the released
#                   aarch64 bundle does (scripts/build-release-linux.sh)
#   PCRE2_PREFIX=dir  ship dir/lib/libpcre2-8.so.0 (built by
#                   c/tools/build-pcre2.sh shared, the static engine's pinned
#                   PCRE2) instead of the distribution's, which can lag a
#                   security release (card #348); the released aarch64 bundle
#                   does
#
# Provenance (#354): every file copied in (libphp, the extensions, each of
# their dependencies) must be a file of an installed dpkg package, unchanged
# (scripts/check-dpkg-provenance.sh). PAM_BUNDLE_PROVENANCE=strict refuses
# any other (it names them all, then exits 69 without a bundle), `warn` (the
# default) names it on stderr and goes on, `off` skips the check. scripts/build-release-linux.sh, the published runtime, is strict.
# The libgd, PCRE2 and timezonedb we build from pinned sources are exempt.

set -eu

test "$#" -eq 1 || {
    echo "Usage: build-php-bundle.sh <output-directory>" >&2
    exit 64
}

bundle_root=$1
repository_root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
php_config=${PHP_CONFIG:-php-config}
command -v "${php_config}" >/dev/null 2>&1 || {
    echo "php-config is required (set PHP_CONFIG)." >&2
    exit 69
}
command -v patchelf >/dev/null 2>&1 || {
    echo "patchelf is required to build the PHP bundle." >&2
    exit 69
}
provenance=${PAM_BUNDLE_PROVENANCE:-warn}
provenance_check=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)/check-dpkg-provenance.sh
case ${provenance} in
    strict | warn | off) ;;
    *)
        echo "PAM_BUNDLE_PROVENANCE must be strict, warn or off (got ${provenance})." >&2
        exit 64
        ;;
esac
if test "${provenance}" != off && ! command -v dpkg-query >/dev/null 2>&1; then
    if test "${provenance}" = strict; then
        echo "PAM_BUNDLE_PROVENANCE=strict needs dpkg-query." >&2
        exit 69
    fi
    echo "warning: no dpkg-query; the provenance of the bundled files is not checked." >&2
    provenance=off
fi

# Whether a file from the build machine may enter the bundle (see Provenance).
check_provenance() {
    test "${provenance}" = off && return 0
    "${provenance_check}" "$1" && return 0
    if test "${provenance}" = strict; then
        # Listed now, refused after the copies (see below), so one build
        # names every such file, not only the first.
        echo "Refusing to bundle $1: not an unchanged file of an installed package (PAM_BUNDLE_PROVENANCE=strict)." >&2
        printf '%s\n' "$1" >> "${refused}"
        return 0
    fi
    echo "warning: bundling $1 anyway (PAM_BUNDLE_PROVENANCE=warn)." >&2
}

php_prefix=$("${php_config}" --prefix)
php_library=
for candidate in \
    "$("${php_config}" --lib-dir 2>/dev/null || true)/libphp.so" \
    "${php_prefix}/lib/libphp$("${php_config}" --version | cut -d. -f1,2).so" \
    "${php_prefix}/lib/libphp.so" \
    /usr/lib/libphp"$("${php_config}" --version | cut -d. -f1,2)".so; do
    if test -f "${candidate}"; then
        php_library=${candidate}
        break
    fi
done
test -n "${php_library}" || {
    echo "The PHP Embed library could not be found (install libphpX.Y-embed)." >&2
    exit 69
}

php_api=$("${php_config}" --phpapi)
extension_directory="/usr/lib/php/${php_api}"
if test ! -d "${extension_directory}"; then
    extension_directory=$("${php_config}" --extension-dir)
fi
test -d "${extension_directory}" || {
    echo "PHP extension directory could not be found." >&2
    exit 69
}

rm -rf "${bundle_root}"
mkdir -p "${bundle_root}/etc/conf.d" "${bundle_root}/lib/php/extensions"
# Where each bundled library was copied from (soname|path), for the notices.
origins=$(mktemp)
# Files PAM_BUNDLE_PROVENANCE=strict refuses (check_provenance).
refused=$(mktemp)
trap 'rm -rf -- "${origins}" "${origins}.used" "${origins}.vendored" "${origins}.sources" "${refused}"' EXIT
check_provenance "${php_library}"
cp -L "${php_library}" "${bundle_root}/lib/libphp.so"
patchelf --set-soname libphp.so "${bundle_root}/lib/libphp.so"

gd_prefix=${GD_PREFIX:-}
if test -n "${gd_prefix}"; then
    for library in libgd.so.3 libavif.so.16; do
        test -f "${gd_prefix}/lib/${library}" || {
            echo "GD_PREFIX has no lib/${library} (c/tools/build-gd.sh shared)." >&2
            exit 66
        }
    done
fi

pcre2_prefix=${PCRE2_PREFIX:-}
if test -n "${pcre2_prefix}"; then
    test -f "${pcre2_prefix}/lib/libpcre2-8.so.0" || {
        echo "PCRE2_PREFIX has no lib/libpcre2-8.so.0 (c/tools/build-pcre2.sh shared)." >&2
        exit 66
    }
fi

copy_dependencies() {
    # A tracer (CodeQL) preloads its own library into every process, ldd
    # included, and re-adds LD_PRELOAD on exec: ldd lists it by path, while
    # every NEEDED entry is a bare soname. Only sonames are bundled.
    # ldd lists the whole closure, so it resolves through the bundle first,
    # as the bundle loads: a library already shipped (the source-built libgd)
    # does not pull the system copy's dependencies in.
    env -u LD_PRELOAD LD_LIBRARY_PATH="${bundle_root}/lib" ldd "$1" | awk '$2 == "=>" { print $1 "|" $3 }' |
        while IFS='|' read -r library_name library_path; do
            case "${library_name}" in
                */*)
                    continue
                    ;;
                libc.so.*|libm.so.*|libpthread.so.*|libdl.so.*|librt.so.*|\
                libresolv.so.*|libutil.so.*|libanl.so.*|libnss_*.so.*|libphp*.so*)
                    continue
                    ;;
            esac

            test "${library_path}" != "not" && test -f "${library_path}" || {
                echo "Runtime dependency not found for $1: ${library_name}" >&2
                exit 69
            }

            bundled_library="${bundle_root}/lib/${library_name}"
            test -f "${bundled_library}" && continue
            check_provenance "${library_path}"
            cp -L "${library_path}" "${bundled_library}"
            printf '%s|%s\n' "${library_name}" "${library_path}" >> "${origins}"
            copy_dependencies "${bundled_library}"
        done
}

cat > "${bundle_root}/etc/php.ini" <<'INI'
expose_php=Off
display_errors=Off
log_errors=On
variables_order=GPCS
zend.assertions=-1
INI

# The source-built libgd and PCRE2 go in first: copy_dependencies keeps a
# library already in the bundle and resolves through it, so gd.so, libphp.so
# and the extensions then get these, not the system's.
if test -n "${pcre2_prefix}"; then
    cp -L "${pcre2_prefix}/lib/libpcre2-8.so.0" "${bundle_root}/lib/libpcre2-8.so.0"
    patchelf --set-rpath '$ORIGIN' "${bundle_root}/lib/libpcre2-8.so.0"
fi
if test -n "${gd_prefix}"; then
    for library in libavif.so.16 libgd.so.3; do
        cp -L "${gd_prefix}/lib/${library}" "${bundle_root}/lib/${library}"
        patchelf --set-rpath '$ORIGIN' "${bundle_root}/lib/${library}"
        copy_dependencies "${bundle_root}/lib/${library}"
    done
fi

# This is the reviewed extension surface shipped by PAM. It does not inherit
# arbitrary extensions enabled on the build machine.
modules='timezonedb opcache bcmath calendar ctype curl dom exif ffi fileinfo ftp gd gettext iconv intl mbstring mysqlnd mysqli pdo pdo_mysql pdo_pgsql pdo_sqlite pgsql phar posix shmop simplexml soap sockets sqlite3 sysvmsg sysvsem sysvshm tokenizer xml xmlreader xmlwriter xsl zip'
priority=10
for module in ${modules}; do
    module_file="${extension_directory}/${module}.so"
    test -f "${module_file}" || continue
    # timezonedb is no package file: .github/scripts/install-c-build-deps.sh
    # builds it from a sha256-pinned source, as c/tools builds libgd and PCRE2.
    if test "${module}" != timezonedb; then
        check_provenance "${module_file}"
    fi
    cp "${module_file}" "${bundle_root}/lib/php/extensions/${module}.so"
    if test "${module}" = opcache; then
        directive="zend_extension=\${PAM_EXTENSION_DIR}/${module}.so"
    else
        directive="extension=\${PAM_EXTENSION_DIR}/${module}.so"
    fi
    copy_dependencies "${bundle_root}/lib/php/extensions/${module}.so"
    printf '%s\n' "${directive}" > \
        "${bundle_root}/etc/conf.d/$(printf '%02d' "${priority}")-${module}.ini"
    priority=$((priority + 1))
done

copy_dependencies "${bundle_root}/lib/libphp.so"

if test -s "${refused}"; then
    echo "PAM_BUNDLE_PROVENANCE=strict refused $(wc -l < "${refused}" | tr -d ' ') file(s); the bundle is not built:" >&2
    sed 's/^/  /' "${refused}" >&2
    rm -rf -- "${bundle_root}"
    exit 69
fi

# Every bundled ELF finds its bundled dependencies through its own RUNPATH,
# so no launcher exports LD_LIBRARY_PATH. An exported LD_LIBRARY_PATH leaks
# into every process PAM starts (curl, git, a package's host tool) and makes
# the host's programs load PAM's private libraries: on a newer distribution
# than the build host, `curl` then fails with "undefined symbol".
for bundled_library in "${bundle_root}"/lib/*.so*; do
    patchelf --set-rpath '$ORIGIN' "${bundled_library}"
done
for extension in "${bundle_root}"/lib/php/extensions/*.so; do
    patchelf --set-rpath '$ORIGIN/../..' "${extension}"
done
for elf in "${bundle_root}"/lib/*.so* "${bundle_root}"/lib/php/extensions/*.so; do
    if env -u LD_LIBRARY_PATH -u LD_PRELOAD ldd "${elf}" | grep -q 'not found'; then
        echo "Bundled dependency not resolvable without LD_LIBRARY_PATH: ${elf}" >&2
        env -u LD_LIBRARY_PATH -u LD_PRELOAD ldd "${elf}" | grep 'not found' >&2
        exit 69
    fi
done
# The source-built libgd has no HEIF, TIFF (whose jbigkit is GPL) nor
# libimagequant (GPL); none of them may reach the bundle another way.
if test -n "${gd_prefix}"; then
    for library in "${bundle_root}"/lib/libheif.so.* "${bundle_root}"/lib/libavif.so.1[0-5] \
        "${bundle_root}"/lib/libtiff.so.* "${bundle_root}"/lib/libjbig.so.* "${bundle_root}"/lib/libimagequant.so.*; do
        test ! -e "${library}" || {
            echo "The bundle still ships ${library##*/} next to the source-built libgd." >&2
            exit 70
        }
    done
fi
# THIRD-PARTY-NOTICES (scripts/third-party-notices.sh, card #533): each
# bundled library with the distribution package it came from, libphp.so and
# the extensions with theirs, the source-built libgd, and the C core's
# vendored code. A library no line of c/tools/third-party.tsv claims stops
# the build. One unpacked outside dpkg (setup-php's PCRE2, card #354) has no
# package to name its version, so its section says so. The GPL components of
# earlier releases close the file (card #566).
owner_deb() {
    owner_package=$(dpkg -S "$(readlink -f "$1")" 2>/dev/null | head -n 1 | cut -d: -f1)
    if test -n "${owner_package}"; then
        dpkg-query -W -f 'deb ${Package}_${Version}_${Architecture}.deb\n' "${owner_package}"
    else
        echo "build-php-bundle: no package owns $1" >&2
    fi
}
# The vendored code first, on its own: a git failure must stop the build.
"${repository_root}/scripts/vendored-third-party.sh" > "${origins}.vendored"
{
    cat "${origins}.vendored"
    echo "so libphp.so"
    owner_deb "${php_library}"
    for extension in "${bundle_root}"/lib/php/extensions/*.so; do
        owner_deb "${extension_directory}/${extension##*/}"
    done
    while IFS='|' read -r library_name library_path; do
        echo "so ${library_name}"
        owner_deb "${library_path}"
    done < "${origins}"
    if test -n "${gd_prefix}"; then
        echo "so libgd.so.3"
        echo "so libavif.so.16"
        cat "${gd_prefix}/third-party/used.txt"
    fi
    if test -n "${pcre2_prefix}"; then
        echo "so libpcre2-8.so.0"
        cat "${pcre2_prefix}/third-party/used.txt"
    fi
} | sort -u > "${origins}.used"
# The source tarballs of the source-built libraries, in one directory.
mkdir "${origins}.sources"
for prefix in ${gd_prefix:+"${gd_prefix}"} ${pcre2_prefix:+"${pcre2_prefix}"}; do
    for tarball in "${prefix}"/third-party/sources/*; do
        ln -s "${tarball}" "${origins}.sources/${tarball##*/}"
    done
done
# The libraries PHP bundles under their own license, inside libphp.so and the
# extensions (OPcache is part of every PHP 8.5).
bundled_extensions=opcache
for extension in "${bundle_root}"/lib/php/extensions/*.so; do
    bundled_extensions="${bundled_extensions} $(basename "${extension}" .so)"
done
"${repository_root}/scripts/php-bundled-third-party.sh" --tarball "php-$("${php_config}" --version).tar.xz" \
    --extensions "${bundled_extensions}" >> "${origins}.used"
if ! "${repository_root}/scripts/third-party-notices.sh" --components "${repository_root}/c/tools/third-party.tsv" \
    --used "${origins}.used" --sources "${origins}.sources" --docroot / \
    --repo "${repository_root}" --unknown-version-ok \
    --noassertion "${repository_root}/c/tools/third-party-noassertion.tsv" \
    --include "${repository_root}/c/tools/third-party-earlier-releases.txt" \
    --out "${bundle_root}/THIRD-PARTY-NOTICES"; then
    # A release build (scripts/build-release-linux.sh) stops here; a
    # development bundle on another distribution goes on without the notices,
    # which only the release archive needs (scripts/package-runtime.sh).
    test "${PAM_THIRD_PARTY_NOTICES:-optional}" != required || exit 1
    echo "build-php-bundle: no THIRD-PARTY-NOTICES for this bundle (see above)" >&2
fi
echo "PHP bundle ready at ${bundle_root}"
