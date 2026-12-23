#!/bin/sh
# Packages the macOS release archive of the C `pam`:
#
#   pam-<version>-macos-<arch>/
#     bin/pam            the C core (rpath @loader_path/../lib)
#     bin/pam-run, bin/php   launchers (regular files: installers refuse links)
#     lib/libphp.dylib   the verified PHP embed SDK (extensions and OpenSSL inside)
#     etc/php.ini, etc/conf.d/
#     share/pam/{cli,cli-text,runtime,native,update-authority.json,install.sh}
#     THIRD-PARTY-NOTICES   what the archive includes and its licenses (also in
#                           share/pam/, where `pam --version --verbose` points)
#
# <pam-build> is the C build directory (c/build after
# `make -C c PHP_DIST=<php-sdk> PHP_INCLUDE=<php-sdk>/include/php`), <php-sdk>
# the runtime/macos/<id> directory runtime-builder/ios/build.sh made.

set -eu

test "$#" -eq 5 || {
    echo "Usage: package-runtime-macos.sh <pam-build> <php-sdk> <version> <target> <output-directory>" >&2
    exit 64
}

pam_build=$1
php_sdk=$2
pam_version=$3
pam_target=$4
output_directory=$5
package="pam-${pam_version}-${pam_target}"
package_root="${output_directory}/${package}"

test -x "${pam_build}/bin/pam" || {
    echo "PAM binary is not executable: ${pam_build}/bin/pam" >&2
    exit 66
}
for generated in cli/bin/pam-cli.php cli-text update-authority.json install.sh; do
    test -e "${pam_build}/share/pam/${generated}" || {
        echo "The C build is incomplete: share/pam/${generated} is missing from ${pam_build}." >&2
        exit 66
    }
done
test -f "${php_sdk}/lib/libphp.dylib" || {
    echo "The verified macOS PHP Embed library is missing from ${php_sdk}." >&2
    exit 69
}
test -f runtime/catalog.json || {
    echo "PAM runtime catalog is missing from the release checkout." >&2
    exit 66
}
test -f pam-native/composer.json || {
    echo "PAM Native SDK source is missing from the release checkout." >&2
    exit 66
}

rm -rf "${package_root}"
mkdir -p \
    "${package_root}/bin" \
    "${package_root}/etc/conf.d" \
    "${package_root}/lib" \
    "${package_root}/share/pam/native" \
    "${package_root}/share/pam/runtime"

cp "${pam_build}/bin/pam" "${package_root}/bin/pam"
cp "${php_sdk}/lib/libphp.dylib" "${package_root}/lib/libphp.dylib"

# share/pam of the build links into the checkout: copy what it points at.
cp -RL "${pam_build}/share/pam/cli" "${package_root}/share/pam/cli"
rm -rf "${package_root}/share/pam/cli/tests"
cp -RL "${pam_build}/share/pam/cli-text" "${package_root}/share/pam/cli-text"
cp "${pam_build}/share/pam/update-authority.json" "${pam_build}/share/pam/install.sh" "${package_root}/share/pam/"
# The PHP runtime prelude, the catalog and where pam-native downloads each
# verified iOS PHP runtime (URL + SHA-256); the macOS slot itself stays empty.
cp runtime/*.php runtime/catalog.json runtime/ios-runtimes.json "${package_root}/share/pam/runtime/"
if test -d runtime/ios; then
    cp -R runtime/ios "${package_root}/share/pam/runtime/ios"
fi

cat > "${package_root}/etc/php.ini" <<'EOF'
expose_php=Off
display_errors=Off
log_errors=On
variables_order=GPCS
zend.assertions=-1
; The static OpenSSL looks for CA certificates in its build directory; every
; macOS ships this bundle, so HTTPS from PHP verifies on a fresh Mac.
openssl.cafile=/etc/ssl/cert.pem
EOF

tar \
    --exclude='./target' \
    --exclude='./examples' \
    --exclude='./runtime-builder' \
    --exclude='*/build' \
    --exclude='*/DerivedData' \
    --exclude='*/.build' \
    --exclude='*/.swiftpm' \
    --exclude='*/.gradle' \
    --exclude='*/.kotlin' \
    --exclude='*/.cxx' \
    --exclude='*/local.properties' \
    --exclude='./.git' \
    -C pam-native -cf - . |
    tar -C "${package_root}/share/pam/native" -xf -
scripts/check-native-tree.sh "${package_root}/share/pam/native"

# The launchers pin the install root like the Linux ones (and the old Rust
# launcher): PAM_HOME, PAM_EXTENSION_DIR, PHPRC and PATH, plus
# PAM_PHP_INI_SCAN_DIR appended to the bundled conf.d. bin/pam finds lib/
# through its rpath.
cat > "${package_root}/bin/pam-run" <<'EOF'
#!/bin/sh
set -eu
launcher=$0
while test -L "${launcher}"; do
    launcher_directory=$(CDPATH= cd -- "$(dirname -- "${launcher}")" && pwd)
    launcher_target=$(readlink "${launcher}")
    case "${launcher_target}" in
        /*) launcher=${launcher_target} ;;
        *) launcher=${launcher_directory}/${launcher_target} ;;
    esac
done
pam_install_root=$(CDPATH= cd -- "$(dirname -- "${launcher}")/.." && pwd)
export PAM_HOME="${pam_install_root}/share/pam"
export PAM_EXTENSION_DIR="${pam_install_root}/lib/php/extensions"
# The host's own PHPRC and PHP_INI_SCAN_DIR (when set), for the package
# commands that run host tools (c/cli/src/RegisteredCommand.php). A launcher
# started under PAM (PAM_HOST_PHP_SAVED) keeps what the first one saved: its
# PHPRC and PHP_INI_SCAN_DIR are PAM's own by then.
if test -z "${PAM_HOST_PHP_SAVED:-}"; then
    export PAM_HOST_PHP_SAVED=1
    unset PAM_HOST_PHPRC PAM_HOST_PHP_INI_SCAN_DIR
    if test -n "${PHPRC+set}"; then export PAM_HOST_PHPRC="${PHPRC}"; fi
    if test -n "${PHP_INI_SCAN_DIR+set}"; then export PAM_HOST_PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR}"; fi
fi
export PHPRC="${pam_install_root}/etc/php.ini"
export PHP_INI_SCAN_DIR="${pam_install_root}/etc/conf.d${PAM_PHP_INI_SCAN_DIR:+:${PAM_PHP_INI_SCAN_DIR}}"
export PATH="${pam_install_root}/bin:${PATH}"
exec "${pam_install_root}/bin/pam" "$@"
EOF
chmod 0755 "${package_root}/bin/pam" "${package_root}/bin/pam-run"
# bin/php is that launcher with PAM_AS_PHP=1 on the exec, so `php --version`
# answers like the PHP CLI for IDEs and tools (#528); the engine drops the
# marker before it runs any PHP.
sed 's|^exec |PAM_AS_PHP=1 exec |' "${package_root}/bin/pam-run" >"${package_root}/bin/php"
grep -q '^PAM_AS_PHP=1 exec ' "${package_root}/bin/php"
chmod 0755 "${package_root}/bin/php"

cp LICENSE LICENSING.md README.md "${package_root}/"
# THIRD-PARTY-NOTICES: the PHP SDK's (PHP, OpenSSL, libsodium, PCRE2; written by
# runtime-builder/ios/build.sh), the static nghttp2 and brotli's
# (c/tools/build-darwin-deps.sh) and the C core's vendored code. The vendored
# nghttp2 headers are the darwin deps' nghttp2, listed once.
darwin_deps=${DARWIN_DEPS:-c/third_party/darwin-deps}
for notices in "${php_sdk}/THIRD-PARTY-NOTICES" "${darwin_deps}/THIRD-PARTY-NOTICES"; do
    test -f "${notices}" || {
        echo "THIRD-PARTY-NOTICES is missing: ${notices} (rebuild it with this checkout's scripts)." >&2
        exit 66
    }
done
vendored=$(mktemp)
git ls-files c/third_party | cut -d/ -f1-3 | sort -u | grep -v '^c/third_party/nghttp2$' | sed 's/^/dir /' > "${vendored}"
scripts/third-party-notices.sh --components c/tools/third-party.tsv --used "${vendored}" \
    --include "${php_sdk}/THIRD-PARTY-NOTICES" --include "${darwin_deps}/THIRD-PARTY-NOTICES" \
    --out "${package_root}/share/pam/THIRD-PARTY-NOTICES"
rm -f "${vendored}"
cp "${package_root}/share/pam/THIRD-PARTY-NOTICES" "${package_root}/THIRD-PARTY-NOTICES"

if find "${package_root}" -type l -print -quit | grep -q .; then
    echo "The package must not contain symbolic links (installers refuse them)." >&2
    find "${package_root}" -type l >&2
    exit 70
fi

tar -C "${output_directory}" -czf "${output_directory}/${package}.tar.gz" "${package}"
(
    cd "${output_directory}"
    shasum -a 256 "${package}.tar.gz" > "${package}.tar.gz.sha256"
)
