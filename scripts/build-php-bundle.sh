#!/bin/sh
# Assemble the shared PHP bundle the C `pam` links and ships on Linux:
#
#   <output>/lib/libphp.so              PHP Embed (from libphpX.Y-embed)
#   <output>/lib/php/extensions/*.so    the reviewed extension surface
#   <output>/lib/*.so*                  their non-libc dependencies
#   <output>/etc/php.ini, etc/conf.d/   one ini per extension
#
# Every ELF gets a RUNPATH relative to itself, so nothing needs
# LD_LIBRARY_PATH. Build the shared `pam` against it with
#   make -C c PHP_DIST=<output> PHP_INCLUDE=$(php-config --include-dir)
# and hand the same directory to c/tools/build-static-php.sh (PHP_DIST) for
# the static build. Needs php-config, ldd and patchelf; runs on the Ubuntu
# 22.04 + packages.sury.org build image of the release workflow.
#
# Provenance (#354): every file copied in (libphp, the extensions, each of
# their dependencies) must be a file of an installed dpkg package, unchanged
# (scripts/check-dpkg-provenance.sh). PAM_BUNDLE_PROVENANCE=strict refuses
# any other, `warn` (the default) names it on stderr and goes on, `off` skips
# the check. scripts/build-release-linux.sh, the published runtime, is strict.

set -eu

test "$#" -eq 1 || {
    echo "Usage: build-php-bundle.sh <output-directory>" >&2
    exit 64
}

bundle_root=$1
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
        echo "Refusing to bundle $1: not an unchanged file of an installed package (PAM_BUNDLE_PROVENANCE=strict)." >&2
        exit 69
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
check_provenance "${php_library}"
cp -L "${php_library}" "${bundle_root}/lib/libphp.so"
patchelf --set-soname libphp.so "${bundle_root}/lib/libphp.so"

copy_dependencies() {
    # A tracer (CodeQL) preloads its own library into every process, ldd
    # included, and re-adds LD_PRELOAD on exec: ldd lists it by path, while
    # every NEEDED entry is a bare soname. Only sonames are bundled.
    env -u LD_PRELOAD ldd "$1" | awk '$2 == "=>" { print $1 "|" $3 }' |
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

# This is the reviewed extension surface shipped by PAM. It does not inherit
# arbitrary extensions enabled on the build machine.
modules='timezonedb opcache bcmath calendar ctype curl dom exif ffi fileinfo ftp gd gettext iconv intl mbstring mysqlnd mysqli pdo pdo_mysql pdo_pgsql pdo_sqlite pgsql phar posix shmop simplexml soap sockets sqlite3 sysvmsg sysvsem sysvshm tokenizer xml xmlreader xmlwriter xsl zip'
priority=10
for module in ${modules}; do
    module_file="${extension_directory}/${module}.so"
    test -f "${module_file}" || continue
    check_provenance "${module_file}"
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
echo "PHP bundle ready at ${bundle_root}"
