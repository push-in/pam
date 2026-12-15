#!/usr/bin/env bash

set -euo pipefail

SCRIPT_DIR="$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
PAM_ROOT="$(CDPATH= cd -- "${SCRIPT_DIR}/../.." && pwd)"
CATALOG="${PAM_ROOT}/runtime/catalog.json"
ANDROID_SDK="${ANDROID_HOME:-${ANDROID_SDK_ROOT:-}}"

runtime_selector="${PAM_PHP_VERSION:-8.5}"
abi_selector="all"
while (($# > 0)); do
    case "$1" in
        --php)
            runtime_selector="${2:?--php requires a version such as 8.5}"
            shift 2
            ;;
        all|arm64-v8a|armeabi-v7a|x86|x86_64)
            abi_selector="$1"
            shift
            ;;
        *)
            echo "Usage: $0 [--php 8.4|8.5|EXACT-rN] [all|arm64-v8a|armeabi-v7a|x86|x86_64]" >&2
            exit 64
            ;;
    esac
done

command -v python3 >/dev/null || {
    echo "Required build command is missing: python3" >&2
    exit 1
}
mapfile -t runtime_values < <(python3 - "${CATALOG}" "${runtime_selector}" <<'PY'
import json
import sys

with open(sys.argv[1], encoding="utf-8") as stream:
    catalog = json.load(stream)
selector = sys.argv[2]
release_id = catalog["channels"].get(selector, selector)
try:
    release = catalog["releases"][release_id]
except KeyError:
    raise SystemExit(f"Unknown PHP runtime {selector!r}")
print(release_id)
print(release["phpVersion"])
print(release["runtimeRevision"])
print(release["sourceUrl"])
print(release["sourceSha256"])
print(release["androidApi"])
print(release["ndkVersion"])
print(",".join(release["extensions"]))
PY
)
readonly RUNTIME_ID="${runtime_values[0]}"
readonly PHP_VERSION="${runtime_values[1]}"
readonly RUNTIME_REVISION="${runtime_values[2]}"
readonly PHP_URL="${runtime_values[3]}"
readonly PHP_SHA256="${runtime_values[4]}"
readonly ANDROID_API="${runtime_values[5]}"
readonly NDK_VERSION="${runtime_values[6]}"
readonly PHP_EXTENSIONS="${runtime_values[7]}"
readonly PHP_ARCHIVE="php-${PHP_VERSION}.tar.xz"
opcache_options=()
if [[ "${PHP_VERSION}" == 8.4.* ]]; then
    opcache_options+=(--disable-opcache)
else
    # OPcache ships as the bytecode cache only, on every ABI. The PAM Native
    # host turns the JIT off at startup (pam-native
    # android/app/src/main/cpp/pam_android_bridge.cpp, apply_php_ini_defaults:
    # opcache.jit=disable and opcache.jit_buffer_size=0, W^X), so a compiled-in
    # JIT is ~0.8 MB of dead code in every app; on 32-bit ABIs it cannot run
    # at all (it only knows 32-bit integers there, and patches/0002 keeps
    # 64-bit ones). Turning the JIT back on takes both this build and the host.
    # huge-code-pages remaps a server binary's code onto 2 MiB pages; Android
    # never does that, and its 2 MiB-aligned .remap_stub section padded the
    # host library with ~600 KB of zeros.
    opcache_options+=(--disable-opcache-jit --disable-huge-code-pages)
fi
# PHP 8.6 changed two configure switches of the embed build: Libtool 2.5
# refuses the old --with-pic ("obsolete, use --enable-pic"), and the embed SAPI
# now links the CLI objects into libphp (do_php_cli()), so --enable-embed
# refuses --disable-cli. 8.4 and 8.5 keep their switches.
pic_options=(--enable-pic)
cli_options=()
if [[ "${PHP_VERSION}" == 8.4.* || "${PHP_VERSION}" == 8.5.* ]]; then
    pic_options=(--with-pic)
    cli_options=(--disable-cli)
fi

if [[ -z "${ANDROID_SDK}" ]]; then
    echo "ANDROID_HOME must point to an Android SDK installation." >&2
    exit 1
fi

readonly NDK_ROOT="${ANDROID_SDK}/ndk/${NDK_VERSION}"
readonly TOOLCHAIN="${NDK_ROOT}/toolchains/llvm/prebuilt/linux-x86_64"
if [[ ! -x "${TOOLCHAIN}/bin/llvm-ar" ]]; then
    echo "Android NDK ${NDK_VERSION} was not found in ${ANDROID_SDK}." >&2
    exit 1
fi

for command in curl sha256sum tar bzip2 patch make; do
    command -v "${command}" >/dev/null || {
        echo "Required build command is missing: ${command}" >&2
        exit 1
    }
done

BUILD_ROOT="$(mktemp -d "${TMPDIR:-/tmp}/pam-php-android.XXXXXX")"
trap 'rm -rf -- "${BUILD_ROOT}"' EXIT

# One URL: retry every error for up to five minutes, as fetch() in
# c/tools/sources.sh does for a last URL (push-in/pam-team#1063); `--retry 3`
# alone gives up at once on a refused connection and after 7 s on a DNS failure.
curl --fail --location --retry "${PAM_FETCH_RETRIES:-8}" --retry-delay "${PAM_FETCH_RETRY_DELAY:-15}" \
    --retry-max-time 300 --retry-all-errors "${PHP_URL}" --output "${BUILD_ROOT}/${PHP_ARCHIVE}"
echo "${PHP_SHA256}  ${BUILD_ROOT}/${PHP_ARCHIVE}" | sha256sum --check --strict
tar -xf "${BUILD_ROOT}/${PHP_ARCHIVE}" -C "${BUILD_ROOT}"

readonly SOURCE="${BUILD_ROOT}/php-${PHP_VERSION}"
PCRE2_PIN="$(sed -n 's/^PCRE2_VERSION=//p' "${PAM_ROOT}/c/tools/build-static-php.sh")"
readonly PCRE2_PIN
for android_patch in "${SCRIPT_DIR}"/patches/*.patch; do
    patch --directory "${SOURCE}" --strip 1 < "${android_patch}"
done
# lexbor keeps its Unicode encodings only (ADR 0041, runtime-builder/lexbor/):
# the runtime has no ext/dom, and ext/uri only uses UTF-8, so the ~1 MB of
# legacy encoding tables would be dead weight in every app.
readonly LEXBOR_TOOL="${PAM_ROOT}/runtime-builder/lexbor/utf8_only.py"
LEXBOR_PATCH="$(python3 "${LEXBOR_TOOL}" apply "${SOURCE}")"
readonly LEXBOR_PATCH

# Runs runtime-builder/smoke/pcre.php, the regex contract, in the runtime just
# built, on every ABI this host can execute: a static NDK executable runs natively on
# an x86_64 host (x86, x86_64) or an aarch64 one (arm64-v8a), and the ARM ABIs
# under qemu-user when qemu-arm or qemu-aarch64 is on PATH. 32-bit bionic
# aborts in a process whose pid is above 65535 (its mutexes keep the owner in
# 16 bits; 32-bit Android caps pid_max at 32768), so x86 and armeabi-v7a run
# in a new pid namespace, where the host allows unprivileged ones.
smoke_abi() {
    local android_abi="$1"
    local clang_prefix="$2"
    local destination="$3"
    local smoke="${BUILD_ROOT}/smoke-${android_abi}"
    local runner=()
    local qemu=""

    case "${android_abi}:$(uname -m)" in
        x86_64:x86_64 | x86:x86_64 | arm64-v8a:aarch64) ;;
        arm64-v8a:*) qemu="qemu-aarch64" ;;
        armeabi-v7a:*) qemu="qemu-arm" ;;
        *)
            echo "Skipped the regex contract of ${android_abi}: this host cannot run it."
            return 0
            ;;
    esac
    if [[ "${android_abi}" == x86 || "${android_abi}" == armeabi-v7a ]]; then
        if ! unshare --user --pid --fork true 2>/dev/null; then
            echo "Skipped the regex contract of ${android_abi}: 32-bit bionic needs a pid <= 65535, and this host has no unprivileged pid namespaces."
            return 0
        fi
        runner=(unshare --user --pid --fork)
    fi
    if [[ -n "${qemu}" ]]; then
        if ! command -v "${qemu}" >/dev/null; then
            echo "Skipped the regex contract of ${android_abi}: ${qemu} is not on PATH."
            return 0
        fi
        runner+=("${qemu}")
    fi

    # -fno-emulated-tls: below API 29 the NDK emulates TLS, and the aligned
    # variable of smoke.c must be a real TLS one.
    local include="${destination}/include/php"
    "${TOOLCHAIN}/bin/${clang_prefix}${ANDROID_API}-clang" -static -O1 -fno-emulated-tls \
        -I"${include}" -I"${include}/main" -I"${include}/Zend" \
        -I"${include}/TSRM" -I"${include}/sapi/embed" \
        "${PAM_ROOT}/runtime-builder/smoke/smoke.c" -o "${smoke}" \
        "${destination}/lib/libphp.a" "${destination}/lib/libpcre2-8.a" -lm -ldl
    "${runner[@]}" "${smoke}" "${PAM_ROOT}/runtime-builder/smoke/pcre.php" "${PCRE2_PIN}"
}

build_abi() {
    local android_abi="$1"
    local host="$2"
    local clang_prefix="$3"
    local build="${BUILD_ROOT}/build-${android_abi}"
    local install="${BUILD_ROOT}/install-${android_abi}"
    local destination="${PAM_ROOT}/runtime/android/${RUNTIME_ID}/${android_abi}"
    local pcre2="${BUILD_ROOT}/pcre2-${android_abi}"

    # PCRE2 from the pin of c/tools/build-static-php.sh, not the pcre2lib
    # copy inside php-src: PHP releases lag PCRE2's security releases (PHP
    # 8.5.14 still bundles 10.44; 10.45-10.50 fix out-of-bounds writes that
    # preg_* reaches with a pattern from the app's input, card #862).
    HOST="${host}" \
    CC="${TOOLCHAIN}/bin/${clang_prefix}${ANDROID_API}-clang" \
    AR="${TOOLCHAIN}/bin/llvm-ar" \
    RANLIB="${TOOLCHAIN}/bin/llvm-ranlib" \
    STRIP="${TOOLCHAIN}/bin/llvm-strip" \
    WORK="${BUILD_ROOT}/pcre2-work-${android_abi}" \
    SRC_CACHE="${BUILD_ROOT}/sources" \
    JOBS="${PAM_BUILD_JOBS:-$(getconf _NPROCESSORS_ONLN)}" \
        "${PAM_ROOT}/c/tools/build-pcre2.sh" static "${pcre2}"

    mkdir -p "${build}"
    (
        cd "${build}"
        CC="${TOOLCHAIN}/bin/${clang_prefix}${ANDROID_API}-clang" \
        CXX="${TOOLCHAIN}/bin/${clang_prefix}${ANDROID_API}-clang++" \
        AR="${TOOLCHAIN}/bin/llvm-ar" \
        RANLIB="${TOOLCHAIN}/bin/llvm-ranlib" \
        STRIP="${TOOLCHAIN}/bin/llvm-strip" \
        CFLAGS="-O2 -fPIC -fvisibility=hidden -ffunction-sections -fdata-sections -DLXB_ENCODING_UTF8_ONLY" \
        CPPFLAGS="-D__ANDROID__ -DANDROID" \
        ac_cv_c_bigendian_php=no \
        ac_cv_func_getentropy=no \
        ac_cv_func_arc4random_buf=no \
        ac_cv_func_getrandom=no \
        php_cv_sizeof_intmax_t=8 \
        PCRE2_CFLAGS="-I${pcre2}/include" \
        PCRE2_LIBS="-L${pcre2}/lib -lpcre2-8" \
        "${SOURCE}/configure" \
            --build=x86_64-pc-linux-gnu \
            --host="${host}" \
            --prefix="${install}" \
            "${pic_options[@]}" \
            --enable-embed=static \
            ${cli_options[@]+"${cli_options[@]}"} \
            --disable-cgi \
            --disable-phpdbg \
            --disable-fpm \
            --disable-all \
            --enable-ctype \
            --enable-filter \
            --enable-session \
            --enable-tokenizer \
            --enable-phar \
            --without-pear \
            --without-iconv \
            --without-libxml \
            --without-openssl \
            --without-zlib \
            --without-curl \
            --without-sqlite3 \
            --without-pdo-sqlite \
            "${opcache_options[@]}" \
            --with-external-pcre \
            --with-pcre-jit=no

        # PHP's cross checks see part of Android's private resolver surface and
        # register dns_get_* even though the implementation requires APIs that
        # bionic does not expose. Network access is provided by Pam's native
        # HTTP module, so keep those unsupported resolver hooks out entirely.
        sed -i \
            -e '/^#define HAVE_RES_SEARCH 1$/d' \
            -e '/^#define HAVE_RES_NSEARCH 1$/d' \
            -e '/^#define HAVE_DN_SKIPNAME 1$/d' \
            -e '/^#define HAVE_RES_NDESTROY 1$/d' \
            main/php_config.h

        # configure only warns about an option it does not know: a renamed
        # flag in a future PHP must not bring the JIT or the stub back.
        if grep -E '^#define (HAVE_JIT|HAVE_HUGE_CODE_PAGES) ' main/php_config.h; then
            echo "The Android runtime must not compile in the opcache JIT or huge code pages." >&2
            exit 1
        fi
        # Nor fall back to the pcre2lib inside php-src.
        if grep -E '^#define (HAVE_BUNDLED_PCRE|HAVE_PCRE_JIT_SUPPORT) ' main/php_config.h; then
            echo "The Android runtime must link the pinned PCRE2, without JIT." >&2
            exit 1
        fi
        # Nor take ext/dom: Dom\HTMLDocument reads the encodings lexbor lost.
        python3 "${LEXBOR_TOOL}" guard main/php_config.h

        make -j"${PAM_BUILD_JOBS:-$(getconf _NPROCESSORS_ONLN)}"
        make install
    )

    mkdir -p "${destination}/lib"
    rm -rf -- "${destination}/include"
    cp -a "${install}/include" "${destination}/include"
    cp "${install}/lib/libphp.a" "${destination}/lib/libphp.a"
    "${TOOLCHAIN}/bin/llvm-strip" --strip-debug "${destination}/lib/libphp.a"
    # Only lexbor's own encoders may still reference a legacy encoding: then
    # the app's --gc-sections drops them all.
    if [[ "${LEXBOR_PATCH}" == patched ]]; then
        python3 "${LEXBOR_TOOL}" verify --nm "${TOOLCHAIN}/bin/llvm-nm" "${destination}/lib/libphp.a"
    fi
    # pam-native's CMakeLists.txt links every other lib/*.a of the runtime
    # after libphp.a; pcre2.h is what php_pcre.h includes.
    cp "${pcre2}/lib/libpcre2-8.a" "${destination}/lib/libpcre2-8.a"
    cp "${pcre2}/include/pcre2.h" "${destination}/include/pcre2.h"
    smoke_abi "${android_abi}" "${clang_prefix}" "${destination}"

    # Every app links libphp.a and libpcre2-8.a into its own library, so the
    # app has to carry the license texts of what they hold: PHP, the pinned
    # PCRE2 (not PHP's bundled copy, so PHP's README.REDIST.BINS does not
    # cover it) and the libraries PHP bundles that this build compiled. The
    # PAM Native build copies this file into the app's notices. Same gate as
    # the desktop archives: a bundled library no component claims, or one
    # under a license the gate refuses, stops the build.
    {
        printf 'src %s\n' "${PHP_ARCHIVE}"
        cat "${pcre2}/third-party/used.txt"
        "${PAM_ROOT}/scripts/php-bundled-third-party.sh" --tarball "${PHP_ARCHIVE}" \
            --objects "${build}" --source "${SOURCE}"
    } > "${build}/third-party-used.txt"
    cp "${pcre2}"/third-party/sources/* "${BUILD_ROOT}/"
    "${PAM_ROOT}/scripts/third-party-notices.sh" --components "${PAM_ROOT}/c/tools/third-party.tsv" \
        --used "${build}/third-party-used.txt" --sources "${BUILD_ROOT}" \
        --static-lgpl "${PAM_ROOT}/c/tools/third-party-static-lgpl.tsv" \
        --noassertion "${PAM_ROOT}/c/tools/third-party-noassertion.tsv" \
        --out "${destination}/THIRD-PARTY-NOTICES"

    python3 - "${destination}/runtime.json" <<PY
import json

manifest = {
    "schemaVersion": 2,
    "runtimeId": "${RUNTIME_ID}",
    "phpVersion": "${PHP_VERSION}",
    "runtimeRevision": ${RUNTIME_REVISION},
    "sourceUrl": "${PHP_URL}",
    "sourceSha256": "${PHP_SHA256}",
    "androidAbi": "${android_abi}",
    "androidApi": ${ANDROID_API},
    "ndkVersion": "${NDK_VERSION}",
    "extensions": "${PHP_EXTENSIONS}".split(","),
}
with open("${destination}/runtime.json", "w", encoding="utf-8") as stream:
    json.dump(manifest, stream, indent=4)
    stream.write("\n")
PY
    echo "Built verified PHP runtime ${RUNTIME_ID} for ${android_abi}."
}

case "${abi_selector}" in
    all)
        build_abi "arm64-v8a" "aarch64-linux-android" "aarch64-linux-android"
        build_abi "armeabi-v7a" "armv7a-linux-androideabi" "armv7a-linux-androideabi"
        build_abi "x86" "i686-linux-android" "i686-linux-android"
        build_abi "x86_64" "x86_64-linux-android" "x86_64-linux-android"
        ;;
    arm64-v8a)
        build_abi "arm64-v8a" "aarch64-linux-android" "aarch64-linux-android"
        ;;
    armeabi-v7a)
        build_abi "armeabi-v7a" "armv7a-linux-androideabi" "armv7a-linux-androideabi"
        ;;
    x86)
        build_abi "x86" "i686-linux-android" "i686-linux-android"
        ;;
    x86_64)
        build_abi "x86_64" "x86_64-linux-android" "x86_64-linux-android"
        ;;
    *)
        echo "Usage: $0 [--php 8.4|8.5|EXACT-rN] [all|arm64-v8a|armeabi-v7a|x86|x86_64]" >&2
        exit 64
        ;;
esac
