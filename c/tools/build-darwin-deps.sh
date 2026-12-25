#!/bin/sh
# Static nghttp2 and brotli for the macOS build of `pam` (c/mk/darwin.inc).
# On Linux the shared PAM bundle provides both; macOS has no public copy.
#
#   c/tools/build-darwin-deps.sh [OUT]     # default c/third_party/darwin-deps
# OUT also gets THIRD-PARTY-NOTICES for the two.
#   CC=cc  ARCHS="arm64 x86_64"  (default: the host architecture)
#   VERIFY_SOURCES_ONLY=1  stop once the sources match their pinned SHA-256
#                  and Ubuntu's nghttp2 patches apply; OUT is left alone
#                  (c/tools/test-darwin-deps-sources.sh, on Linux too)
#
# Pinned sources (sha256 checked). nghttp2 is the version of the vendored
# headers in c/third_party/nghttp2 and the same Ubuntu source package as the
# Linux builds' libnghttp2 (jammy-security): the orig tarball plus Ubuntu's
# debian/ directory, whose security patches are applied here too, so macOS
# gets the same fixes (scripts/check-ubuntu-source-pins.py checks the pin).
set -eu

here=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
OUT=${1:-$here/../third_party/darwin-deps}
CC=${CC:-cc}
ARCHS=${ARCHS:-$(uname -m)}
NGHTTP2_VERSION=1.43.0
NGHTTP2_UBUNTU=1ubuntu0.5
NGHTTP2_SHA256=556f24653397c71ebb8270b3c5e5507f0893e6eac2c6eeda6be2ecf6e1f50f62
NGHTTP2_DEBIAN_SHA256=9a35b6839f9d5e17dc3448cdf861a10ca9b0124bbaf7f8f1da48c9d7e546e8f5
# debian/patches/series of that revision, in order: the build stops when the
# series differs, so a new revision's patches are read before they ship.
# 0001-0003 and CVE-2026-58055 touch only the tools and nghttpx (not built
# here); the others fix lib/.
NGHTTP2_PATCHES='0001-Make-fetch-ocsp-response-use-python3.patch
0002-Workaround-for-963648.patch
0003-beutify-theme.js-to-show-better-what-it-does.patch
CVE-2023-44487.patch
CVE-2024-28182-1.patch
CVE-2024-28182-2.patch
CVE-2026-27135-pre1.patch
CVE-2026-27135-pre2.patch
CVE-2026-27135.patch
CVE-2026-27135-post1.patch
CVE-2026-58055-pre1.patch
CVE-2026-58055-pre2.patch
CVE-2026-58055.patch'
BROTLI_VERSION=1.1.0
BROTLI_SHA256=e720a6ca29428b803f4ad165371771f5398faba397edf6778837a18599ea13ff

work=$(mktemp -d "${TMPDIR:-/tmp}/pam-darwin-deps.XXXXXX")
trap 'rm -rf "$work"' EXIT

# Downloads retry as fetch() in c/tools/sources.sh (push-in/pam-team#1063):
# the URL before a fallback retries refused connections, DNS failures, timeouts
# and 408/429/5xx only (a 404 from Ubuntu's pool goes to launchpad at once), the
# last URL every error. PAM_FETCH_RETRIES and PAM_FETCH_RETRY_DELAY shorten the window.
download() { # url file --retry-connrefused|--retry-all-errors
    curl --fail --silent --show-error --location --retry "${PAM_FETCH_RETRIES:-8}" \
        --retry-delay "${PAM_FETCH_RETRY_DELAY:-15}" --retry-max-time 300 "$3" "$1" --output "$work/$2"
}
fetch() { # url sha256 file [fallback-url]
    if [ -z "${4:-}" ]; then
        download "$1" "$3" --retry-all-errors || { echo "cannot download $3" >&2; exit 1; }
    elif ! download "$1" "$3" --retry-connrefused; then
        download "$4" "$3" --retry-all-errors
    fi
    if command -v sha256sum >/dev/null 2>&1; then
        actual=$(sha256sum "$work/$3" | cut -d' ' -f1)
    else
        actual=$(shasum -a 256 "$work/$3" | cut -d' ' -f1)
    fi
    test "$actual" = "$2" || { echo "checksum mismatch: $3" >&2; exit 1; }
}

# Saved under names that carry the version (scripts/third-party-notices.sh
# reads it there).
nghttp2_orig=nghttp2_$NGHTTP2_VERSION.orig.tar.bz2
nghttp2_debian=nghttp2_$NGHTTP2_VERSION-$NGHTTP2_UBUNTU.debian.tar.xz
nghttp2_pool=http://archive.ubuntu.com/ubuntu/pool/main/n/nghttp2
nghttp2_launchpad=https://launchpad.net/ubuntu/+archive/primary/+sourcefiles/nghttp2/$NGHTTP2_VERSION-$NGHTTP2_UBUNTU
fetch "$nghttp2_pool/$nghttp2_orig" "$NGHTTP2_SHA256" "$nghttp2_orig" "$nghttp2_launchpad/$nghttp2_orig"
fetch "$nghttp2_pool/$nghttp2_debian" "$NGHTTP2_DEBIAN_SHA256" "$nghttp2_debian" "$nghttp2_launchpad/$nghttp2_debian"
fetch "https://github.com/google/brotli/archive/refs/tags/v$BROTLI_VERSION.tar.gz" "$BROTLI_SHA256" \
    "brotli-$BROTLI_VERSION.tar.gz"
tar -xjf "$work/$nghttp2_orig" -C "$work"
nghttp2=$work/nghttp2-$NGHTTP2_VERSION
tar -xJf "$work/$nghttp2_debian" -C "$nghttp2"
tar -xzf "$work/brotli-$BROTLI_VERSION.tar.gz" -C "$work"
brotli=$work/brotli-$BROTLI_VERSION

# Ubuntu's patches, in the series' order (quilt's format, `#` comments out a
# line). Any difference from NGHTTP2_PATCHES, or a patch that does not
# apply, stops the build.
series=$(sed -e 's/#.*//' -e 's/[[:space:]].*//' -e '/^$/d' "$nghttp2/debian/patches/series")
if [ "$series" != "$NGHTTP2_PATCHES" ]; then
    printf '%s\n' "nghttp2 $NGHTTP2_VERSION-$NGHTTP2_UBUNTU: debian/patches/series is not NGHTTP2_PATCHES:" \
        "$series" >&2
    exit 1
fi
for patch in $series; do
    (cd "$nghttp2" && patch -p1 --forward --silent < "debian/patches/$patch") ||
        { echo "nghttp2: debian/patches/$patch does not apply" >&2; exit 1; }
done
if [ "${VERIFY_SOURCES_ONLY:-0}" = 1 ]; then
    echo "darwin deps: sources match their pinned SHA-256; nghttp2 $NGHTTP2_VERSION-$NGHTTP2_UBUNTU patches apply"
    exit 0
fi

arch_flags=
if [ "$(uname -s)" = Darwin ]; then
    for arch in $ARCHS; do arch_flags="$arch_flags -arch $arch"; done
    arch_flags="$arch_flags -mmacosx-version-min=${MACOSX_DEPLOYMENT_TARGET:-11.0}"
fi
CFLAGS="-O2 -fPIC -fvisibility=hidden $arch_flags"

# archive NAME SOURCES... (compiled with $FLAGS)
archive() {
    name=$1
    shift
    mkdir -p "$work/obj-$name"
    for source in "$@"; do
        object="$work/obj-$name/$(basename "$source" .c).o"
        # shellcheck disable=SC2086
        $CC $CFLAGS $FLAGS -c "$source" -o "$object"
    done
    rm -f "$OUT/lib/$name.a"
    ar rcs "$OUT/lib/$name.a" "$work"/obj-"$name"/*.o
}

rm -rf "$OUT"
mkdir -p "$OUT/lib" "$OUT/include/nghttp2"
cp "$here/../third_party/nghttp2/nghttp2/nghttp2ver.h" "$nghttp2/lib/includes/nghttp2/"
# What nghttp2's configure finds on macOS and Linux. lib/nghttp2_time.c (from
# the CVE-2023-44487 patch) needs HAVE_TIME_H, and HAVE_CLOCK_GETTIME for the
# monotonic clock of the stream reset rate limit.
FLAGS="-DBUILDING_NGHTTP2 -DNGHTTP2_STATICLIB -DHAVE_ARPA_INET_H=1 -DHAVE_NETINET_IN_H=1 -DHAVE_UNISTD_H=1"
FLAGS="$FLAGS -DHAVE_TIME_H=1 -DHAVE_CLOCK_GETTIME=1 -Werror=implicit-function-declaration"
FLAGS="$FLAGS -I$nghttp2/lib/includes -I$nghttp2/lib"
archive libnghttp2 "$nghttp2"/lib/*.c
FLAGS="-I$brotli/c/include"
archive libbrotlicommon "$brotli"/c/common/*.c
archive libbrotlienc "$brotli"/c/enc/*.c
archive libbrotlidec "$brotli"/c/dec/*.c   # the edge unit test decodes
cp -R "$brotli/c/include/brotli" "$OUT/include/"
cp "$nghttp2"/lib/includes/nghttp2/*.h "$OUT/include/nghttp2/"
printf 'nghttp2 %s\nbrotli %s\narchs %s\n' "$NGHTTP2_VERSION-$NGHTTP2_UBUNTU" "$BROTLI_VERSION" "$ARCHS" \
    > "$OUT/BUILD-INFO"
# Their THIRD-PARTY-NOTICES sections, while the sources are here; the macOS
# packaging appends them (scripts/package-runtime-macos.sh).
printf 'src %s\n' "$nghttp2_orig" "$nghttp2_debian" "brotli-$BROTLI_VERSION.tar.gz" \
    "a libnghttp2.a" "a libbrotlicommon.a" "a libbrotlienc.a" "a libbrotlidec.a" | sed 's/^src a /a /' > "$work/used.txt"
"$here/../../scripts/third-party-notices.sh" --components "$here/third-party.tsv" --used "$work/used.txt" \
    --sources "$work" --out "$OUT/THIRD-PARTY-NOTICES"
echo "darwin deps in $OUT"
