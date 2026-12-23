#!/bin/sh
# Package a C `pam` build directory as the Linux release archive
#
#   pam-<version>-<target>/
#     bin/pam                 the C core (shared PHP), or the small static front
#     libexec/pam-engine      the static build's engine (PHP linked in)
#     share/pam/icu           the static build's ICU data
#     bin/pam-run, bin/php    launchers (regular files: installers reject links)
#     lib/                    libphp.so + extensions (shared build) or the
#                             libraries the static build loads lazily
#     etc/php.ini, etc/conf.d
#     share/pam/cli           the PHP tooling (c/cli)
#     share/pam/cli-text      pre-rendered completion and catalog texts
#     share/pam/runtime       the runtime prelude, catalog.json, ios-runtimes.json
#     share/pam/native        the pinned PAM Native SDK (./pam-native checkout)
#     share/pam/install.sh, share/pam/update-authority.json   self-update
#     THIRD-PARTY-NOTICES     what the archive includes and its licenses (also
#                             share/pam/, where `pam --version` points);
#                             required with PAM_THIRD_PARTY_NOTICES=required
#                             (scripts/build-release-linux.sh), left out of a
#                             development build's archive that has none (a
#                             bundle from a distribution's PHP with GPL code)
#
# <build-directory> is c/build (shared), c/build-static or c/build-pgo: the
# layout `make` leaves there (with links into the checkout) is copied with
# every link resolved.

set -eu

test "$#" -eq 4 || {
    echo "Usage: package-runtime.sh <c-build-directory> <version> <target> <output-directory>" >&2
    exit 64
}

build_directory=$1
pam_version=$2
pam_target=$3
output_directory=$4
package="pam-${pam_version}-${pam_target}"
package_root="${output_directory}/${package}"
repository_root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)

test -x "${build_directory}/bin/pam" || {
    echo "PAM binary is not executable: ${build_directory}/bin/pam" >&2
    exit 66
}
for required in lib etc share/pam/cli/bin/pam-cli.php share/pam/cli-text/catalog-json \
    share/pam/runtime/bootstrap.php share/pam/install.sh share/pam/update-authority.json; do
    test -e "${build_directory}/${required}" || {
        echo "The C build layout is incomplete (run make): ${build_directory}/${required}" >&2
        exit 66
    }
done
notices=
if test -f "${build_directory}/share/pam/THIRD-PARTY-NOTICES"; then
    notices=${build_directory}/share/pam/THIRD-PARTY-NOTICES
elif test "${PAM_THIRD_PARTY_NOTICES:-optional}" = required; then
    echo "The C build layout is incomplete (run make): ${build_directory}/share/pam/THIRD-PARTY-NOTICES" >&2
    exit 66
else
    echo "package-runtime: warning: no THIRD-PARTY-NOTICES in ${build_directory}; a release archive needs one" >&2
fi
test -d pam-native/engine || test -d pam-native/native || {
    echo "Pam Native SDK source is missing from the release checkout (./pam-native)." >&2
    exit 66
}
command -v patchelf >/dev/null 2>&1 || {
    echo "patchelf is required to package the runtime." >&2
    exit 69
}

rm -rf "${package_root}"
mkdir -p \
    "${package_root}/bin" \
    "${package_root}/share/pam/native" \
    "${package_root}/share/pam/runtime"

cp "${build_directory}/bin/pam" "${package_root}/bin/pam"
# Debug sections only: .dynsym stays, PHP's symbols remain exported for dl()
# and FFI.
strip --strip-debug "${package_root}/bin/pam"
# The static bundle: bin/pam is a small C front that execs libexec/pam-engine
# (PHP and everything linked with it) and ICU's data is share/pam/icu.
if test -e "${build_directory}/libexec/pam-engine"; then
    mkdir -p "${package_root}/libexec"
    cp "${build_directory}/libexec/pam-engine" "${package_root}/libexec/pam-engine"
    strip --strip-debug "${package_root}/libexec/pam-engine"
    chmod 0755 "${package_root}/libexec/pam-engine"
fi
if test -d "${build_directory}/share/pam/icu"; then
    cp -RL "${build_directory}/share/pam/icu" "${package_root}/share/pam/icu"
fi
cp -RL "${build_directory}/lib" "${package_root}/lib"
cp -RL "${build_directory}/etc" "${package_root}/etc"
mkdir -p "${package_root}/etc/conf.d"

# Tooling: the PHP sources, schemas and templates (not its tests).
mkdir -p "${package_root}/share/pam/cli"
for part in bin src schemas templates; do
    cp -RL "${build_directory}/share/pam/cli/${part}" "${package_root}/share/pam/cli/${part}"
done
cp -RL "${build_directory}/share/pam/cli-text" "${package_root}/share/pam/cli-text"
cp -L "${build_directory}/share/pam/install.sh" "${build_directory}/share/pam/update-authority.json" \
    ${notices:+"${notices}"} "${package_root}/share/pam/"
# The cli-text files must stay newer than the PHP sources they were rendered
# from (cli_text.c falls back to PHP otherwise): copy preserves nothing, so
# touch them after the sources.
touch "${package_root}"/share/pam/cli-text/*

# Runtime prelude and catalogs; the per-platform PHP SDKs under runtime/
# (android, ios, macos) are build inputs, not part of the CLI bundle.
cp -L "${build_directory}"/share/pam/runtime/*.php "${package_root}/share/pam/runtime/"
cp "${repository_root}/runtime/catalog.json" "${package_root}/share/pam/runtime/catalog.json"
# Where pam-native downloads each verified iOS PHP runtime (URL + SHA-256).
cp "${repository_root}/runtime/ios-runtimes.json" "${package_root}/share/pam/runtime/ios-runtimes.json"

tar \
    --exclude='./target' \
    --exclude='./examples' \
    --exclude='./runtime-builder' \
    --exclude='*/build' \
    --exclude='*/build-*' \
    --exclude='*/.gradle' \
    --exclude='*/.kotlin' \
    --exclude='*/.cxx' \
    --exclude='*/local.properties' \
    --exclude='./.git' \
    -C pam-native -cf - . |
    tar -C "${package_root}/share/pam/native" -xf -
"${repository_root}/scripts/check-native-tree.sh" "${package_root}/share/pam/native"

# The launcher of earlier releases, minus LD_LIBRARY_PATH (every ELF has a
# RUNPATH): the C core would derive the same defaults from its own path, but
# the launcher keeps pinning them, so a PHPRC or PHP_INI_SCAN_DIR exported by
# the host never reaches PAM and PAM_PHP_INI_SCAN_DIR still adds directories.
cat > "${package_root}/bin/pam-run" <<'LAUNCHER'
#!/bin/sh
set -eu
PAM_LAUNCHER=$(readlink -f -- "$0")
PAM_INSTALL_ROOT=$(CDPATH= cd -- "$(dirname -- "$PAM_LAUNCHER")/.." && pwd)
export PAM_HOME="$PAM_INSTALL_ROOT/share/pam"
export PAM_EXTENSION_DIR="$PAM_INSTALL_ROOT/lib/php/extensions"
# The host's own PHPRC and PHP_INI_SCAN_DIR (when set), for the package
# commands that run host tools (c/cli/src/RegisteredCommand.php). A launcher
# started under PAM (PAM_HOST_PHP_SAVED) keeps what the first one saved: its
# PHPRC and PHP_INI_SCAN_DIR are PAM's own by then.
if test -z "${PAM_HOST_PHP_SAVED:-}"; then
    export PAM_HOST_PHP_SAVED=1
    unset PAM_HOST_PHPRC PAM_HOST_PHP_INI_SCAN_DIR
    if test -n "${PHPRC+set}"; then export PAM_HOST_PHPRC="$PHPRC"; fi
    if test -n "${PHP_INI_SCAN_DIR+set}"; then export PAM_HOST_PHP_INI_SCAN_DIR="$PHP_INI_SCAN_DIR"; fi
fi
export PHPRC="$PAM_INSTALL_ROOT/etc/php.ini"
export PHP_INI_SCAN_DIR="$PAM_INSTALL_ROOT/etc/conf.d${PAM_PHP_INI_SCAN_DIR:+:$PAM_PHP_INI_SCAN_DIR}"
export PATH="$PAM_INSTALL_ROOT/bin:$PATH"
exec "$PAM_INSTALL_ROOT/bin/pam" "$@"
LAUNCHER
chmod 0755 "${package_root}/bin/pam" "${package_root}/bin/pam-run"
# bin/php is that launcher with PAM_AS_PHP=1 on the exec, so `php --version`
# answers like the PHP CLI for IDEs and tools (#528); the engine drops the
# marker before it runs any PHP.
sed 's|^exec |PAM_AS_PHP=1 exec |' "${package_root}/bin/pam-run" >"${package_root}/bin/php"
grep -q '^PAM_AS_PHP=1 exec ' "${package_root}/bin/php"
chmod 0755 "${package_root}/bin/php"

for elf in "${package_root}/bin/pam" "${package_root}/libexec/pam-engine"; do
    # A fully static ELF (the small front) has no dynamic section to patch.
    test -f "${elf}" || continue
    if readelf -d "${elf}" 2>/dev/null | grep -q NEEDED; then
        patchelf --set-rpath '$ORIGIN/../lib' "${elf}"
    fi
done
for elf in "${package_root}/bin/pam" "${package_root}/libexec/pam-engine" "${package_root}"/lib/*.so* \
    "${package_root}"/lib/php/extensions/*.so; do
    test -f "${elf}" || continue
    if env -u LD_LIBRARY_PATH ldd "${elf}" 2>&1 | grep -q 'not found'; then
        echo "Bundled dependency not resolvable without LD_LIBRARY_PATH: ${elf}" >&2
        env -u LD_LIBRARY_PATH ldd "${elf}" | grep 'not found' >&2
        exit 69
    fi
done

# PIE and full RELRO for the code that runs PHP (and the libraries the
# release build names in PAM_ELF_HARDENED_LIBS).
"${repository_root}/scripts/check-elf-hardening.sh" "${package_root}"

# The installers reject archives with links or special files.
if find "${package_root}" ! -type f ! -type d -print -quit | grep -q .; then
    echo "The package contains a link or special file:" >&2
    find "${package_root}" ! -type f ! -type d >&2
    exit 70
fi

cp "${repository_root}/LICENSE" "${repository_root}/LICENSING.md" "${repository_root}/README.md" "${package_root}/"
test -z "${notices}" || cp "${package_root}/share/pam/THIRD-PARTY-NOTICES" "${package_root}/THIRD-PARTY-NOTICES"
tar -C "${output_directory}" -czf "${output_directory}/${package}.tar.gz" "${package}"
(
    cd "${output_directory}"
    sha256sum "${package}.tar.gz" > "${package}.tar.gz.sha256"
)
echo "Packaged ${output_directory}/${package}.tar.gz"
