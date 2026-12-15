#!/usr/bin/env bash

set -euo pipefail

script_dir=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
pam_root=$(CDPATH= cd -- "${script_dir}/../.." && pwd)
catalog=${pam_root}/runtime/catalog.json
runtime_selector=${PAM_PHP_VERSION:-8.5}
slice_selector=all

while (($# > 0)); do
    case "$1" in
        --php)
            runtime_selector=${2:?--php requires 8.4, 8.5, or an exact runtime id}
            shift 2
            ;;
        all|ios|device|simulator|macos|tvos|tvos-device|tvos-simulator)
            slice_selector=$1
            shift
            ;;
        *)
            echo "Usage: $0 [--php 8.4|8.5|EXACT-rN] [all|ios|device|simulator|macos|tvos|tvos-device|tvos-simulator]" >&2
            exit 64
            ;;
    esac
done

for command in python3 curl shasum tar make perl xcrun xcodebuild lipo; do
    command -v "${command}" >/dev/null || {
        echo "Required iOS build command is missing: ${command}" >&2
        exit 1
    }
done

runtime_values=$(python3 - "${catalog}" "${runtime_selector}" <<'PY'
import json
import sys

with open(sys.argv[1], encoding="utf-8") as stream:
    catalog = json.load(stream)
selector = sys.argv[2]
runtime_id = catalog["channels"].get(selector, selector)
release = catalog["releases"].get(runtime_id)
if release is None:
    raise SystemExit(f"Unknown PHP runtime {selector!r}")
print(runtime_id)
print(release["phpVersion"])
print(release["runtimeRevision"])
print(release["sourceUrl"])
print(release["sourceSha256"])
print(release.get("iosMinimumVersion", "15.0"))
print(",".join(release["extensions"]))
PY
)
runtime_values_array=()
while IFS= read -r value; do
    runtime_values_array+=("${value}")
done <<<"${runtime_values}"
runtime_id=${runtime_values_array[0]}
php_version=${runtime_values_array[1]}
runtime_revision=${runtime_values_array[2]}
php_url=${runtime_values_array[3]}
php_sha256=${runtime_values_array[4]}
ios_minimum=${runtime_values_array[5]}
# The PAM Native renderer runs on tvOS 15 and later.
tvos_minimum=${PAM_TVOS_MINIMUM:-15.0}
php_extensions=${runtime_values_array[6]}

# The iOS slices link the PAM Native engine: fail before the long PHP build
# instead of after it when that checkout is missing.
if [[ ${slice_selector} != macos && ! -d ${pam_root}/pam-native/engine/src ]]; then
    echo "PAM Native checkout is missing: expected the C engine in ${pam_root}/pam-native/engine/src" >&2
    exit 1
fi

# fetch URL SHA256 FILE [FALLBACK_URL...]: downloads FILE with a retry window of
# minutes, then from each fallback in turn, and keeps it only with its pinned
# SHA-256. A runner's DNS can drop for a minute: on 2026-12-09, www.php.net and
# github.com did not resolve twice in one hour, and `curl --retry 3` gave up
# after 7 s (push-in/pam-team#370). A fallback is a second host for the same
# file: a SHA-256 mismatch stops the build and never moves on to another URL.
# A URL with a fallback after it retries refused connections, DNS failures,
# timeouts and 408/429/5xx for the whole window, and moves on at once on any
# other error (a 404); the last URL retries every error (push-in/pam-team#1063,
# as in c/tools/sources.sh).
# PAM_FETCH_RETRIES and PAM_FETCH_RETRY_DELAY shorten the window in tests.
fetch() {
    local url=$1 sha256=$2 file=$3 source retry_on
    shift 3
    if [[ ! ${sha256} =~ ^[0-9a-f]{64}$ ]]; then
        echo "Refusing ${file##*/}: no pinned SHA-256" >&2
        return 1
    fi
    set -- "${url}" "$@"
    while [ "$#" -gt 0 ]; do
        source=$1
        shift
        retry_on=--retry-connrefused
        [ "$#" -gt 0 ] || retry_on=--retry-all-errors
        rm -f -- "${file}.part"
        if curl --fail --location \
            --retry "${PAM_FETCH_RETRIES:-8}" --retry-delay "${PAM_FETCH_RETRY_DELAY:-15}" \
            --retry-max-time 300 "${retry_on}" \
            --output "${file}.part" "${source}"; then
            if echo "${sha256}  ${file}.part" | shasum -a 256 --check --status; then
                mv -- "${file}.part" "${file}"
                return 0
            fi
            echo "${file##*/} from ${source} does not match its pinned SHA-256 ${sha256}" \
                "(got $(shasum -a 256 "${file}.part" | cut -d' ' -f1)); stopping" >&2
            rm -f -- "${file}.part"
            return 1
        fi
        echo "Cannot download ${file##*/} from ${source}" >&2
    done
    rm -f -- "${file}.part"
    echo "Cannot download ${file##*/}: every source failed" >&2
    return 1
}

build_root=$(mktemp -d "${TMPDIR:-/tmp}/pam-php-ios.XXXXXX")
trap '[[ -n ${PAM_KEEP_BUILD:-} ]] || rm -rf -- "${build_root}"' EXIT
archive=${build_root}/php-${php_version}.tar.xz
# php.net is the only host of the release tarballs (php-src's GitHub releases
# have none), so PHP gets the retry window without a fallback.
fetch "${php_url}" "${php_sha256}" "${archive}"
tar -xf "${archive}" -C "${build_root}"
source_root=${build_root}/php-${php_version}
# The iOS and tvOS slices keep lexbor to its Unicode encodings (ADR 0041,
# runtime-builder/lexbor/README.md): they have no ext/dom, and ext/uri only
# uses UTF-8, so ~1 MB of legacy encoding tables leaves every app. The patch
# changes nothing without -DLXB_ENCODING_UTF8_ONLY, which only the slices pass:
# the macOS SDK below builds ext/dom from the same tree and keeps them all.
lexbor_tool=${pam_root}/runtime-builder/lexbor/utf8_only.py
lexbor_patch=$(python3 "${lexbor_tool}" apply "${source_root}")
destination=${pam_root}/runtime/ios/${runtime_id}
mkdir -p "${destination}"

openssl_version=3.5.10
openssl_url=https://github.com/openssl/openssl/releases/download/openssl-${openssl_version}/openssl-${openssl_version}.tar.gz
# The same tarball (same SHA-256), served by openssl.org.
openssl_fallback_url=https://www.openssl.org/source/openssl-${openssl_version}.tar.gz
openssl_sha256=809c73022dfbda5dc7c6c6908cb838d59cbbace61c02f4e6b5cbf0b3c456ca03
openssl_source_root=
macos_openssl_install=

prepare_openssl_source() {
    [[ -n ${openssl_source_root} ]] && return
    local openssl_archive=${build_root}/openssl-${openssl_version}.tar.gz
    fetch "${openssl_url}" "${openssl_sha256}" "${openssl_archive}" "${openssl_fallback_url}"
    tar -xf "${openssl_archive}" -C "${build_root}"
    openssl_source_root=${build_root}/openssl-${openssl_version}
}

build_macos_openssl() {
    local host_arch=$1
    local sdk_path=$2
    local target
    local install=${build_root}/openssl-macos-${host_arch}
    prepare_openssl_source
    case "${host_arch}" in
        arm64) target=darwin64-arm64-cc ;;
        x86_64) target=darwin64-x86_64-cc ;;
        *) echo "Unsupported macOS OpenSSL architecture: ${host_arch}" >&2; return 1 ;;
    esac
    (
        cd "${openssl_source_root}"
        make clean >/dev/null 2>&1 || true
        CC="$(xcrun --sdk macosx --find clang)" \
        CFLAGS="-O2 -fPIC -arch ${host_arch} -isysroot ${sdk_path}" \
        ./Configure "${target}" no-shared no-tests no-module \
            --prefix="${install}" --openssldir="${install}/ssl" --libdir=lib
        make -j"${PAM_BUILD_JOBS:-$(sysctl -n hw.logicalcpu)}"
        make install_sw
    )
    test -f "${install}/lib/libssl.a"
    test -f "${install}/lib/libcrypto.a"
    macos_openssl_install=${install}
}

# libsodium for ext/sodium on macOS: the C CLI signs and verifies Ed25519
# distribution evidence with it, as on Linux.
sodium_version=1.0.22
sodium_url=https://github.com/jedisct1/libsodium/releases/download/${sodium_version}-RELEASE/libsodium-${sodium_version}.tar.gz
# The same tarball (same SHA-256), served by libsodium.org.
sodium_fallback_url=https://download.libsodium.org/libsodium/releases/libsodium-${sodium_version}.tar.gz
sodium_sha256=adbdd8f16149e81ac6078a03aca6fc03b592b89ef7b5ed83841c086191be3349
macos_sodium_install=

build_macos_sodium() {
    local host_arch=$1
    local sdk_path=$2
    local install=${build_root}/sodium-macos-${host_arch}
    local archive=${build_root}/libsodium-${sodium_version}.tar.gz
    fetch "${sodium_url}" "${sodium_sha256}" "${archive}" "${sodium_fallback_url}"
    rm -rf "${build_root}/libsodium-${sodium_version}"
    tar -xf "${archive}" -C "${build_root}"
    (
        cd "${build_root}/libsodium-${sodium_version}"
        CC="$(xcrun --sdk macosx --find clang)" \
        CFLAGS="-O2 -fPIC -arch ${host_arch} -isysroot ${sdk_path}" \
        ./configure --prefix="${install}" --disable-shared --enable-static \
            --disable-dependency-tracking --with-pic
        make -j"${PAM_BUILD_JOBS:-$(sysctl -n hw.logicalcpu)}"
        make install
    )
    test -f "${install}/lib/libsodium.a"
    macos_sodium_install=${install}
}

# iOS forbids the writable/executable memory transitions used by PHP's JIT.
# PHP 8.5 made OPcache part of the core build, so disable JIT on every series
# and disable the optional extension itself only where that switch still exists.
opcache_options=(--disable-opcache-jit)
opcache_enabled=yes
if [[ ${php_version} == 8.4.* ]]; then
    opcache_options=(--disable-opcache --disable-opcache-jit)
    opcache_enabled=no
fi

# PHP 8.6 changed two configure switches of the embed build: Libtool 2.5
# refuses the old --with-pic ("obsolete, use --enable-pic"), and the embed SAPI
# now links the CLI objects into libphp (do_php_cli()), so --enable-embed
# refuses --disable-cli. 8.4 and 8.5 keep their switches.
pic_options=(--enable-pic)
cli_options=()
if [[ ${php_version} == 8.4.* || ${php_version} == 8.5.* ]]; then
    pic_options=(--with-pic)
    cli_options=(--disable-cli)
fi

# tvOS runs no other process: fork, exec and posix_spawn are not even declared
# as available. PHP keeps compiling its process functions; on tvOS they fail
# with ENOTSUP, like a sandbox refusing them.
write_tvos_compat_header() {
    local header=${build_root}/pam-tvos-compat.h
    {
        # Assembly sources (Zend fibers) get the -include too.
        printf '#pragma once\n#ifndef __ASSEMBLER__\n#include <errno.h>\n#include <signal.h>\n#include <spawn.h>\n#include <unistd.h>\n'
        printf 'static inline int pam_tvos_unavailable(void) { errno = ENOTSUP; return -1; }\n'
        for function in fork vfork execl execle execlp execv execve execvp sigaltstack \
            posix_spawn_file_actions_init posix_spawn_file_actions_destroy posix_spawn_file_actions_addclose \
            posix_spawn_file_actions_adddup2 posix_spawn_file_actions_addopen posix_spawn_file_actions_addinherit_np \
            posix_spawn_file_actions_addchdir posix_spawn_file_actions_addchdir_np \
            posix_spawn_file_actions_addfchdir posix_spawn_file_actions_addfchdir_np \
            posix_spawnattr_init posix_spawnattr_destroy posix_spawnattr_setflags posix_spawnattr_getflags \
            posix_spawnattr_setpgroup posix_spawnattr_getpgroup posix_spawnattr_setsigmask posix_spawnattr_getsigmask \
            posix_spawnattr_setsigdefault posix_spawnattr_getsigdefault posix_spawn posix_spawnp; do
            printf '#define %s(...) pam_tvos_unavailable()\n' "${function}"
        done
        printf '#endif\n'
    } > "${header}"
    echo "${header}"
}

# PCRE2 from the pin of c/tools/build-static-php.sh (PCRE2_VERSION, checked
# by SHA-256), not the pcre2lib copy inside php-src: PHP releases lag PCRE2's
# security releases (PHP 8.5.14 and 8.4.29 still bundle 10.44; 10.45 to 10.50
# fix out-of-bounds writes that preg_* reaches with a pattern from the app's
# input, card #862). The same static build as the Android runtime's: 8-bit,
# Unicode, no JIT, hidden symbols.
pcre2_pin=$(sed -n 's/^PCRE2_VERSION=//p' "${pam_root}/c/tools/build-static-php.sh")

# build_pcre2 NAME SDK HOST TARGET_CFLAGS: builds it into
# ${build_root}/pcre2-NAME with the SDK's tools; an empty HOST builds for the
# Mac itself. HOST is the PHP slice's, with the same --build, so configure
# cross-compiles exactly when PHP's does.
build_pcre2() {
    local name=$1
    local sdk=$2
    local host=$3
    local target_cflags=$4
    HOST="${host}" \
    BUILD="${host:+$(uname -m)-apple-darwin}" \
    CC="$(xcrun --sdk "${sdk}" --find clang)" \
    AR="$(xcrun --sdk "${sdk}" --find ar)" \
    RANLIB="$(xcrun --sdk "${sdk}" --find ranlib)" \
    STRIP="$(xcrun --sdk "${sdk}" --find strip)" \
    TARGET_CFLAGS="${target_cflags}" \
    WORK="${build_root}/pcre2-work-${name}" \
    SRC_CACHE="${build_root}/pcre2-sources" \
    JOBS="${PAM_BUILD_JOBS:-$(sysctl -n hw.logicalcpu)}" \
        "${pam_root}/c/tools/build-pcre2.sh" static "${build_root}/pcre2-${name}"
}

# verify_pcre2 INSTALL NAME: configure took the pinned PCRE2, not the bundled
# copy, and no PCRE JIT (iOS code signing forbids it; PHP runs it off).
verify_pcre2() {
    local config=$1/include/php/main/php_config.h
    if grep -E '^#define (HAVE_BUNDLED_PCRE|HAVE_PCRE_JIT_SUPPORT) ' "${config}"; then
        echo "The $2 PHP runtime must link the pinned PCRE2 ${pcre2_pin}, without JIT." >&2
        return 1
    fi
}

build_php_slice() {
    local name=$1
    local sdk=$2
    local arch=$3
    local host=$4
    local deployment_flag=$5
    local sdk_path
    local build=${build_root}/build-${name}
    local install=${build_root}/install-${name}
    local platform_flags=
    local minimum=${ios_minimum}
    if [[ ${name} == tvos-* ]]; then
        platform_flags="-include $(write_tvos_compat_header)"
        minimum=${tvos_minimum}
    fi
    sdk_path=$(xcrun --sdk "${sdk}" --show-sdk-path)
    local pcre2=${build_root}/pcre2-${name}
    build_pcre2 "${name}" "${sdk}" "${host}" "-arch ${arch} -isysroot ${sdk_path} ${deployment_flag}=${minimum}"
    mkdir -p "${build}"
    (
        cd "${build}"
        CC="$(xcrun --sdk "${sdk}" --find clang)" \
        CXX="$(xcrun --sdk "${sdk}" --find clang++)" \
        AR="$(xcrun --sdk "${sdk}" --find ar)" \
        RANLIB="$(xcrun --sdk "${sdk}" --find ranlib)" \
        STRIP="$(xcrun --sdk "${sdk}" --find strip)" \
        CFLAGS="-O2 -fPIC -fvisibility=hidden -arch ${arch} -isysroot ${sdk_path} ${deployment_flag}=${minimum} -DLXB_ENCODING_UTF8_ONLY" \
        CPPFLAGS="-arch ${arch} -isysroot ${sdk_path} -D__APPLE__" \
        LDFLAGS="-arch ${arch} -isysroot ${sdk_path} ${deployment_flag}=${minimum}" \
        ac_cv_c_bigendian_php=no \
        ac_cv_func_getentropy=no \
        ac_cv_func_arc4random_buf=no \
        ac_cv_func_getrandom=no \
        php_cv_sizeof_intmax_t=8 \
        php_cv_shm_mmap_anon=${opcache_enabled} \
        php_cv_shm_ipc=no \
        php_cv_shm_mmap_posix=no \
        PCRE2_CFLAGS="-I${pcre2}/include" \
        PCRE2_LIBS="-L${pcre2}/lib -lpcre2-8" \
        "${source_root}/configure" \
            --build="$(uname -m)-apple-darwin" \
            --host="${host}" \
            --prefix="${install}" \
            "${pic_options[@]}" \
            --enable-embed=static \
            ${cli_options[@]+"${cli_options[@]}"} --disable-cgi --disable-phpdbg --disable-fpm --disable-all \
            --enable-ctype --enable-filter --enable-session --enable-tokenizer --enable-phar \
            --without-pear --without-iconv --without-libxml --without-openssl \
            --without-zlib --without-curl --without-sqlite3 --without-pdo-sqlite \
            "${opcache_options[@]}" --with-external-pcre --with-pcre-jit=no
        # Darwin headers expose desktop-only spawn helpers while marking them
        # unavailable for iOS. Configure cannot distinguish that availability
        # annotation during a cross build, so remove only those unsupported
        # feature probes before compilation.
        sed -i '' \
            -e '/^#define HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR 1$/d' \
            -e '/^#define HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDCHDIR_NP 1$/d' \
            -e '/^#define HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDFCHDIR 1$/d' \
            -e '/^#define HAVE_POSIX_SPAWN_FILE_ACTIONS_ADDFCHDIR_NP 1$/d' \
            main/php_config.h
        # Dom\HTMLDocument reads pages in the encodings the flag removes.
        python3 "${lexbor_tool}" guard main/php_config.h
        if [[ -n ${platform_flags} ]]; then
            # After configure: its function probes must see the real SDK.
            sed -i '' "s|^CFLAGS_CLEAN = |CFLAGS_CLEAN = ${platform_flags} |" Makefile
        fi
        if [[ ${name} == *simulator-x86_64 ]]; then
            # The distinct iOS host triplet is required to keep Autoconf in
            # cross-compilation mode, but PHP classifies only darwin* as
            # Mach-O when selecting its fiber assembly. Correct that generated
            # build rule without changing target CPU or calling convention.
            sed -i '' \
                's/x86_64_sysv_elf_gas/combined_sysv_macho_gas/g' \
                Makefile Makefile.objects
        fi
        make -j"${PAM_BUILD_JOBS:-$(sysctl -n hw.logicalcpu)}"
        make install
    )
    verify_ios_opcache "${install}" "${name}"
    verify_pcre2 "${install}" "iOS ${name}"
    # libphp.a takes PCRE2's objects in: PamPhp.xcframework stays one library
    # and pam-native links it as before. php_pcre.h includes "pcre2.h", found
    # next to it whatever include path the app uses.
    xcrun --sdk "${sdk}" libtool -static -o "${install}/lib/libphp-pcre2.a" \
        "${install}/lib/libphp.a" "${pcre2}/lib/libpcre2-8.a"
    mv -- "${install}/lib/libphp-pcre2.a" "${install}/lib/libphp.a"
    cp "${pcre2}/include/pcre2.h" "${install}/include/php/ext/pcre/pcre2.h"
    local members
    members=$(ar -t "${install}/lib/libphp.a")
    if ! grep -qx 'libpcre2_8_la-pcre2_compile.o' <<<"${members}" ||
        grep -qx 'pcre2_compile.o' <<<"${members}"; then
        echo "iOS ${name} libphp.a must hold the pinned PCRE2 ${pcre2_pin}, not php-src's pcre2lib." >&2
        return 1
    fi
    # Only encode.o, decode.o, multi.o and single.o may still reference a legacy
    # encoding: then the app's -dead_strip drops them all.
    if [[ ${lexbor_patch} == patched ]]; then
        python3 "${lexbor_tool}" verify --nm "$(xcrun --sdk "${sdk}" --find nm)" "${install}/lib/libphp.a"
    fi
}

# A cross build cannot run OPcache's shared memory probes, so Autoconf used to
# report no SHM model and OPcache refused to start on devices. iOS supports
# mmap(MAP_ANON | MAP_SHARED) (the configure cache values above). Fail the
# build if OPcache, its SHM model or the file cache is missing, or if JIT
# (forbidden by iOS code signing) slipped in.
verify_ios_opcache() {
    local install=$1
    local name=$2
    local config=${install}/include/php/main/php_config.h
    if grep -q '^#define HAVE_JIT 1' "${config}"; then
        echo "iOS ${name} PHP runtime must not enable the OPcache JIT." >&2
        return 1
    fi
    [[ ${opcache_enabled} == yes ]] || return 0
    if ! grep -q '^#define HAVE_SHM_MMAP_ANON 1' "${config}"; then
        echo "iOS ${name} PHP runtime has no OPcache shared memory model." >&2
        return 1
    fi
    # Read the symbol table first: `nm | grep -q` under pipefail fails the
    # check when grep exits early and nm dies of SIGPIPE.
    local symbols
    symbols=$(nm -g "${install}/lib/libphp.a" 2>/dev/null)
    if ! grep -q ' T _zend_file_cache_script_load$' <<<"${symbols}"; then
        echo "iOS ${name} PHP runtime is missing the OPcache file cache." >&2
        return 1
    fi
}

# The PAM Native engine is portable C11 (pam-native engine/src), compiled
# here with the flags of its Android build and of pam-native's
# scripts/build-ios-engine.sh: no FMA contraction, no fast math.
engine_archive() {
    printf '%s/engine/%s/libpam_native_engine.a' "${build_root}" "$1"
}

build_engine_slice() {
    local target=$1
    local sdk clang_target
    case ${target} in
        aarch64-apple-ios) sdk=iphoneos; clang_target=arm64-apple-ios${ios_minimum} ;;
        aarch64-apple-ios-sim) sdk=iphonesimulator; clang_target=arm64-apple-ios${ios_minimum}-simulator ;;
        x86_64-apple-ios) sdk=iphonesimulator; clang_target=x86_64-apple-ios${ios_minimum}-simulator ;;
        aarch64-apple-tvos) sdk=appletvos; clang_target=arm64-apple-tvos${tvos_minimum} ;;
        aarch64-apple-tvos-sim) sdk=appletvsimulator; clang_target=arm64-apple-tvos${tvos_minimum}-simulator ;;
        x86_64-apple-tvos) sdk=appletvsimulator; clang_target=x86_64-apple-tvos${tvos_minimum}-simulator ;;
        *) echo "Unknown engine slice: ${target}" >&2; return 1 ;;
    esac
    local engine_root=${pam_root}/pam-native
    test -d "${engine_root}/engine/src" || {
        echo "The PAM Native checkout has no C engine (engine/src): ${engine_root}" >&2
        return 1
    }
    local archive
    archive=$(engine_archive "${target}")
    local objects=${archive%/*}/obj
    rm -rf -- "${objects}" "${archive}"
    mkdir -p "${objects}"
    local source
    for source in "${engine_root}"/engine/src/*.c; do
        xcrun --sdk "${sdk}" clang -target "${clang_target}" -std=c11 -O3 \
            -ffp-contract=off -fno-fast-math \
            -I"${engine_root}/engine/include" -I"${engine_root}/native" \
            -c "${source}" -o "${objects}/$(basename "${source}" .c).o"
    done
    xcrun libtool -static -o "${archive}" "${objects}"/*.o
}

# The marker `pam mobile` compares with its pam-native sources (SDK version,
# protocol and engine fingerprints), as pam-native's scripts/build-ios-engine.sh
# writes it: without it the CLI looks for a prebuilt engine release asset.
write_engine_marker() {
    local engine_root=${pam_root}/pam-native
    local version protocol engine
    version=$(sed -n "s/.*SDK_VERSION = '\\([^']*\\)'.*/\\1/p" "${engine_root}/packages/native/src/Protocol.php")
    test -n "${version}" || {
        echo "Cannot read SDK_VERSION from ${engine_root}/packages/native/src/Protocol.php" >&2
        return 1
    }
    protocol=$(shasum -a 256 "${engine_root}/engine/include/pam_native_keys.h" | cut -c1-16)
    engine=$(cd "${engine_root}" && find engine/include engine/src native/pam_native_engine.h -type f \
        | LC_ALL=C sort | xargs shasum -a 256 | shasum -a 256 | cut -c1-16)
    printf '%s\nprotocol=%s\nengine=%s\n' "${version}" "${protocol}" "${engine}" \
        >"$1/pam-native-engine-version"
}

build_tvos_engine_slice() {
    build_engine_slice "$1"
}

build_macos_embed_sdk() {
    local host_arch
    local sdk_path
    local build=${build_root}/build-macos-host
    local install=${pam_root}/runtime/macos/${runtime_id}
    local openssl_install
    host_arch=$(uname -m)
    sdk_path=$(xcrun --sdk macosx --show-sdk-path)
    build_macos_openssl "${host_arch}" "${sdk_path}"
    openssl_install=${macos_openssl_install}
    build_macos_sodium "${host_arch}" "${sdk_path}"
    local pcre2=${build_root}/pcre2-macos
    build_pcre2 macos macosx "" "-arch ${host_arch} -isysroot ${sdk_path}"
    rm -rf -- "${install}"
    mkdir -p "${build}" "${install}"
    (
        cd "${build}"
        if ! CC="$(xcrun --sdk macosx --find clang)" \
        CXX="$(xcrun --sdk macosx --find clang++)" \
        AR="$(xcrun --sdk macosx --find ar)" \
        RANLIB="$(xcrun --sdk macosx --find ranlib)" \
        CFLAGS="-O2 -fPIC -arch ${host_arch} -isysroot ${sdk_path}" \
        CPPFLAGS="-arch ${host_arch} -isysroot ${sdk_path} -I${openssl_install}/include" \
        LDFLAGS="-arch ${host_arch} -isysroot ${sdk_path} -L${openssl_install}/lib" \
        PKG_CONFIG_PATH="${openssl_install}/lib/pkgconfig" \
        LIBSODIUM_CFLAGS="-I${macos_sodium_install}/include" \
        LIBSODIUM_LIBS="-L${macos_sodium_install}/lib -lsodium" \
        OPENSSL_CFLAGS="-I${openssl_install}/include" \
        OPENSSL_LIBS="-L${openssl_install}/lib -lssl -lcrypto" \
        LIBXML_CFLAGS="-I${sdk_path}/usr/include/libxml2" \
        LIBXML_LIBS="-lxml2" \
        XSL_CFLAGS="-I${sdk_path}/usr/include" \
        XSL_LIBS="-lxslt -lxml2" \
        SQLITE_CFLAGS="-I${sdk_path}/usr/include" \
        SQLITE_LIBS="-lsqlite3" \
        ZLIB_CFLAGS="-I${sdk_path}/usr/include" \
        ZLIB_LIBS="-lz" \
        CURL_CFLAGS="-I${sdk_path}/usr/include" \
        CURL_LIBS="-lcurl" \
        PCRE2_CFLAGS="-I${pcre2}/include" \
        PCRE2_LIBS="-L${pcre2}/lib -lpcre2-8" \
        "${source_root}/configure" \
            --prefix="${install}" \
            --enable-embed=shared \
            ${cli_options[@]+"${cli_options[@]}"} --disable-cgi --disable-phpdbg --disable-fpm --disable-all \
            --enable-ctype --enable-filter --enable-session --enable-tokenizer --enable-phar \
            --enable-mbstring --disable-mbregex --enable-fileinfo --enable-posix --enable-pcntl --enable-sockets \
            --enable-bcmath --enable-calendar --enable-exif --enable-ftp \
            --enable-shmop --enable-sysvmsg --enable-sysvsem --enable-sysvshm \
            --enable-pdo --with-sqlite3 --with-pdo-sqlite \
            --with-libxml --enable-dom --enable-xml --enable-xmlreader --enable-xmlwriter \
            --enable-simplexml --with-xsl \
            --without-pear --with-iconv="${sdk_path}/usr" --with-openssl \
            --with-zlib --with-curl --with-sodium \
            "${opcache_options[@]}" --with-external-pcre --with-pcre-jit=no; then
            tail -n 120 config.log >&2
            return 1
        fi
        make -j"${PAM_BUILD_JOBS:-$(sysctl -n hw.logicalcpu)}"
        make install
    )
    test -x "${install}/bin/php-config"
    test -f "${install}/lib/libphp.dylib"
    grep -q "^#define HAVE_OPENSSL_EXT 1" "${install}/include/php/main/php_config.h"
    grep -q "^#define HAVE_MBSTRING 1" "${install}/include/php/main/php_config.h"
    grep -q "^#define HAVE_LIBSODIUMLIB 1" "${install}/include/php/main/php_config.h"
    verify_pcre2 "${install}" "macOS"
    cp "${pcre2}/include/pcre2.h" "${install}/include/php/ext/pcre/pcre2.h"
    xcrun install_name_tool -id @rpath/libphp.dylib "${install}/lib/libphp.dylib"
    # The regex contract, in the libphp.dylib just built: PCRE_VERSION must be
    # the pin, and preg_* must behave (runtime-builder/smoke).
    local smoke=${build_root}/smoke-macos
    xcrun --sdk macosx clang -O1 -arch "${host_arch}" -isysroot "${sdk_path}" \
        -I"${install}/include/php" -I"${install}/include/php/main" \
        -I"${install}/include/php/Zend" -I"${install}/include/php/TSRM" \
        -I"${install}/include/php/sapi/embed" \
        "${pam_root}/runtime-builder/smoke/smoke.c" -o "${smoke}" \
        -L"${install}/lib" -lphp -Wl,-rpath,"${install}/lib"
    "${smoke}" "${pam_root}/runtime-builder/smoke/pcre.php" "${pcre2_pin}"
    # The C `pam` (c/mk/darwin.inc) compiles its TLS code against the OpenSSL
    # linked into libphp.dylib, and resolves it from there.
    mkdir -p "${install}/openssl" "${install}/etc/conf.d"
    cp -R "${openssl_install}/include" "${install}/openssl/include"
    cp -R "${openssl_install}/lib" "${install}/openssl/lib"
    rm -rf "${install}/openssl/lib/pkgconfig" "${install}/openssl/lib/cmake"
    cat > "${install}/etc/php.ini" <<'INI'
expose_php=Off
display_errors=Off
log_errors=On
variables_order=GPCS
zend.assertions=-1
; The static OpenSSL looks for CA certificates in its build directory; every
; macOS ships this bundle, so HTTPS from PHP verifies on a fresh Mac.
openssl.cafile=/etc/ssl/cert.pem
INI
    # THIRD-PARTY-NOTICES for what libphp.dylib links in (PHP, OpenSSL,
    # libsodium and PCRE2; the rest is the system's), written while the
    # sources are here; scripts/package-runtime-macos.sh appends it to the
    # archive's.
    {
        printf 'src %s\n' "php-${php_version}.tar.xz" "openssl-${openssl_version}.tar.gz" \
            "libsodium-${sodium_version}.tar.gz"
        cat "${pcre2}/third-party/used.txt"
        "${pam_root}/scripts/php-bundled-third-party.sh" --tarball "php-${php_version}.tar.xz" \
            --objects "${build}" --source "${source_root}"
    } > "${build_root}/third-party-used.txt"
    cp "${pcre2}"/third-party/sources/* "${build_root}/"
    "${pam_root}/scripts/third-party-notices.sh" --components "${pam_root}/c/tools/third-party.tsv" \
        --used "${build_root}/third-party-used.txt" --sources "${build_root}" \
        --static-lgpl "${pam_root}/c/tools/third-party-static-lgpl.tsv" \
        --noassertion "${pam_root}/c/tools/third-party-noassertion.tsv" \
        --out "${install}/THIRD-PARTY-NOTICES"
    python3 - "${install}/runtime.json" <<PY
import json
manifest = {
    "schemaVersion": 1,
    "runtimeId": "${runtime_id}",
    "phpVersion": "${php_version}",
    "runtimeRevision": ${runtime_revision},
    "sourceSha256": "${php_sha256}",
    "platform": "macos",
    "architecture": "${host_arch}",
    "opensslVersion": "${openssl_version}",
    "opensslSourceSha256": "${openssl_sha256}",
    "extensions": ["bcmath", "calendar", "ctype", "curl", "dom", "exif", "fileinfo", "filter", "ftp", "iconv", "mbstring", "openssl", "opcache", "pcntl", "PDO", "pdo_sqlite", "phar", "posix", "session", "shmop", "SimpleXML", "sockets", "sqlite3", "sysvmsg", "sysvsem", "sysvshm", "tokenizer", "uri", "xml", "xmlreader", "xmlwriter", "xsl", "zlib"],
}
with open("${install}/runtime.json", "w", encoding="utf-8") as stream:
    json.dump(manifest, stream, indent=4)
    stream.write("\n")
PY
}

if [[ ${slice_selector} == all || ${slice_selector} == macos ]]; then
    build_macos_embed_sdk
fi
if [[ ${slice_selector} == all || ${slice_selector} == ios || ${slice_selector} == device ]]; then
    build_php_slice device-arm64 iphoneos arm64 aarch64-apple-darwin -miphoneos-version-min
    build_engine_slice aarch64-apple-ios
fi
if [[ ${slice_selector} == all || ${slice_selector} == ios || ${slice_selector} == simulator ]]; then
    build_php_slice simulator-arm64 iphonesimulator arm64 aarch64-apple-darwin -mios-simulator-version-min
    # Keep host distinct from the x86_64 macOS build machine. Otherwise
    # Autoconf treats this as a native build and tries to execute an iOS
    # Simulator probe binary on macOS during configure.
    build_php_slice simulator-x86_64 iphonesimulator x86_64 x86_64-apple-ios -mios-simulator-version-min
    build_engine_slice aarch64-apple-ios-sim
    build_engine_slice x86_64-apple-ios
fi

if [[ ${slice_selector} == tvos || ${slice_selector} == tvos-device ]]; then
    build_php_slice tvos-device-arm64 appletvos arm64 aarch64-apple-darwin -mtvos-version-min
    build_tvos_engine_slice aarch64-apple-tvos
fi
if [[ ${slice_selector} == tvos || ${slice_selector} == tvos-simulator ]]; then
    # PAM_TVOS_SIMULATOR_ARCHS=x86_64 builds only the Intel slice (local checks).
    for arch in ${PAM_TVOS_SIMULATOR_ARCHS:-arm64 x86_64}; do
        if [[ ${arch} == arm64 ]]; then
            build_php_slice tvos-simulator-arm64 appletvsimulator arm64 aarch64-apple-darwin -mtvos-simulator-version-min
            build_tvos_engine_slice aarch64-apple-tvos-sim
        else
            # A tvOS host triplet keeps Autoconf cross-compiling on an x86_64 Mac, as for iOS.
            build_php_slice tvos-simulator-x86_64 appletvsimulator x86_64 x86_64-apple-tvos -mtvos-simulator-version-min
            build_tvos_engine_slice x86_64-apple-tvos
        fi
    done
fi
if [[ ${slice_selector} == tvos || ${slice_selector} == tvos-simulator ]]; then
    # The XCFrameworks take the slices this run built: device and simulator
    # for `tvos`, the simulator only for `tvos-simulator` (local checks).
    tv_destination=${pam_root}/runtime/tvos/${runtime_id}
    tv_simulator=${build_root}/tvos-simulator
    mkdir -p "${tv_destination}" "${tv_simulator}/php" "${tv_simulator}/engine"
    php_slices=()
    engine_slices=()
    tv_architectures=()
    if [[ ${slice_selector} == tvos ]]; then
        php_slices+=(-library "${build_root}/install-tvos-device-arm64/lib/libphp.a" -headers "${build_root}/install-tvos-device-arm64/include")
        engine_slices+=(-library "$(engine_archive aarch64-apple-tvos)" -headers "${pam_root}/pam-native/native")
        tv_architectures+=("tvos-arm64")
    fi
    simulator_php=()
    simulator_engine=()
    simulator_headers=
    for arch in ${PAM_TVOS_SIMULATOR_ARCHS:-arm64 x86_64}; do
        simulator_php+=("${build_root}/install-tvos-simulator-${arch}/lib/libphp.a")
        simulator_headers=${simulator_headers:-${build_root}/install-tvos-simulator-${arch}/include}
        if [[ ${arch} == arm64 ]]; then
            simulator_engine+=("$(engine_archive aarch64-apple-tvos-sim)")
        else
            simulator_engine+=("$(engine_archive x86_64-apple-tvos)")
        fi
    done
    lipo -create "${simulator_php[@]}" -output "${tv_simulator}/php/libphp.a"
    lipo -create "${simulator_engine[@]}" -output "${tv_simulator}/engine/libpam_native_engine.a"
    php_slices+=(-library "${tv_simulator}/php/libphp.a" -headers "${simulator_headers}")
    engine_slices+=(-library "${tv_simulator}/engine/libpam_native_engine.a" -headers "${pam_root}/pam-native/native")
    tv_architectures+=("tvos-simulator")
    rm -rf -- "${tv_destination}/PamPhp.xcframework" "${tv_destination}/PamNativeEngine.xcframework"
    xcodebuild -create-xcframework "${php_slices[@]}" -output "${tv_destination}/PamPhp.xcframework"
    xcodebuild -create-xcframework "${engine_slices[@]}" -output "${tv_destination}/PamNativeEngine.xcframework"
    write_engine_marker "${tv_destination}/PamNativeEngine.xcframework"
    python3 - "${tv_destination}/runtime.json" "${tv_architectures[*]}" <<PY
import json
import sys
manifest = {
    "schemaVersion": 1,
    "runtimeId": "${runtime_id}",
    "phpVersion": "${php_version}",
    "runtimeRevision": ${runtime_revision},
    "sourceUrl": "${php_url}",
    "sourceSha256": "${php_sha256}",
    "tvosMinimumVersion": "${tvos_minimum}",
    "architectures": sys.argv[2].split(),
    "extensions": [
        extension
        for extension in "${php_extensions}".split(",")
        if extension != "opcache" or "${opcache_enabled}" == "yes"
    ],
}
with open(sys.argv[1], "w", encoding="utf-8") as stream:
    json.dump(manifest, stream, indent=4)
    stream.write("\n")
PY
    echo "Built verified PAM tvOS runtime ${runtime_id} at ${tv_destination}."
fi
if [[ ${slice_selector} == all || ${slice_selector} == ios ]]; then
    simulator=${build_root}/simulator
    mkdir -p "${simulator}/php" "${simulator}/engine"
    lipo -create \
        "${build_root}/install-simulator-arm64/lib/libphp.a" \
        "${build_root}/install-simulator-x86_64/lib/libphp.a" \
        -output "${simulator}/php/libphp.a"
    lipo -create \
        "$(engine_archive aarch64-apple-ios-sim)" \
        "$(engine_archive x86_64-apple-ios)" \
        -output "${simulator}/engine/libpam_native_engine.a"
    rm -rf -- "${destination}/PamPhp.xcframework" "${destination}/PamNativeEngine.xcframework"
    xcodebuild -create-xcframework \
        -library "${build_root}/install-device-arm64/lib/libphp.a" -headers "${build_root}/install-device-arm64/include" \
        -library "${simulator}/php/libphp.a" -headers "${build_root}/install-simulator-arm64/include" \
        -output "${destination}/PamPhp.xcframework"
    xcodebuild -create-xcframework \
        -library "$(engine_archive aarch64-apple-ios)" -headers "${pam_root}/pam-native/native" \
        -library "${simulator}/engine/libpam_native_engine.a" -headers "${pam_root}/pam-native/native" \
        -output "${destination}/PamNativeEngine.xcframework"
    write_engine_marker "${destination}/PamNativeEngine.xcframework"
    python3 - "${destination}/runtime.json" <<PY
import json
manifest = {
    "schemaVersion": 1,
    "runtimeId": "${runtime_id}",
    "phpVersion": "${php_version}",
    "runtimeRevision": ${runtime_revision},
    "sourceUrl": "${php_url}",
    "sourceSha256": "${php_sha256}",
    "iosMinimumVersion": "${ios_minimum}",
    "architectures": ["ios-arm64", "ios-arm64_x86_64-simulator"],
    "extensions": [
        extension
        for extension in "${php_extensions}".split(",")
        if extension != "opcache" or "${opcache_enabled}" == "yes"
    ],
}
with open("${destination}/runtime.json", "w", encoding="utf-8") as stream:
    json.dump(manifest, stream, indent=4)
    stream.write("\n")
PY
    echo "Built verified PAM iOS runtime ${runtime_id} at ${destination}."
elif [[ ${slice_selector} != macos && ${slice_selector} != tvos* ]]; then
    echo "Built ${slice_selector} slices. Run with 'all' to create XCFrameworks."
else
    echo "Built verified PAM macOS runtime ${runtime_id} at ${pam_root}/runtime/macos/${runtime_id}."
fi
