#!/bin/sh
# Static nghttp2 and brotli for the macOS build of `pam` (c/mk/darwin.inc).
# On Linux the shared PAM bundle provides both; macOS has no public copy.
#
#   c/tools/build-darwin-deps.sh [OUT]     # default c/third_party/darwin-deps
# OUT also gets THIRD-PARTY-NOTICES for the two.
#   CC=cc  ARCHS="arm64 x86_64"  (default: the host architecture)
#
# Pinned sources (sha256 checked). nghttp2 is the version of the vendored
# headers in c/third_party/nghttp2 and of the Linux bundle's libnghttp2.so.14.
set -eu

here=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
OUT=${1:-$here/../third_party/darwin-deps}
CC=${CC:-cc}
ARCHS=${ARCHS:-$(uname -m)}
NGHTTP2_VERSION=1.43.0
NGHTTP2_SHA256=f7d54fa6f8aed29f695ca44612136fa2359013547394d5dffeffca9e01a26b0f
BROTLI_VERSION=1.1.0
BROTLI_SHA256=e720a6ca29428b803f4ad165371771f5398faba397edf6778837a18599ea13ff

work=$(mktemp -d "${TMPDIR:-/tmp}/pam-darwin-deps.XXXXXX")
trap 'rm -rf "$work"' EXIT

fetch() { # url sha256 file
    curl --fail --silent --show-error --location "$1" --output "$work/$3"
    if command -v sha256sum >/dev/null 2>&1; then
        actual=$(sha256sum "$work/$3" | cut -d' ' -f1)
    else
        actual=$(shasum -a 256 "$work/$3" | cut -d' ' -f1)
    fi
    test "$actual" = "$2" || { echo "checksum mismatch: $3" >&2; exit 1; }
}

# Saved under names that carry the version (scripts/third-party-notices.sh
# reads it there).
fetch "https://github.com/nghttp2/nghttp2/releases/download/v$NGHTTP2_VERSION/nghttp2-$NGHTTP2_VERSION.tar.xz" \
    "$NGHTTP2_SHA256" "nghttp2-$NGHTTP2_VERSION.tar.xz"
fetch "https://github.com/google/brotli/archive/refs/tags/v$BROTLI_VERSION.tar.gz" "$BROTLI_SHA256" \
    "brotli-$BROTLI_VERSION.tar.gz"
tar -xJf "$work/nghttp2-$NGHTTP2_VERSION.tar.xz" -C "$work"
tar -xzf "$work/brotli-$BROTLI_VERSION.tar.gz" -C "$work"
nghttp2=$work/nghttp2-$NGHTTP2_VERSION
brotli=$work/brotli-$BROTLI_VERSION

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
FLAGS="-DBUILDING_NGHTTP2 -DNGHTTP2_STATICLIB -DHAVE_ARPA_INET_H=1 -DHAVE_NETINET_IN_H=1 -DHAVE_UNISTD_H=1 -I$nghttp2/lib/includes -I$nghttp2/lib"
archive libnghttp2 "$nghttp2"/lib/*.c
FLAGS="-I$brotli/c/include"
archive libbrotlicommon "$brotli"/c/common/*.c
archive libbrotlienc "$brotli"/c/enc/*.c
archive libbrotlidec "$brotli"/c/dec/*.c   # the edge unit test decodes
cp -R "$brotli/c/include/brotli" "$OUT/include/"
cp "$nghttp2"/lib/includes/nghttp2/*.h "$OUT/include/nghttp2/"
printf 'nghttp2 %s\nbrotli %s\narchs %s\n' "$NGHTTP2_VERSION" "$BROTLI_VERSION" "$ARCHS" > "$OUT/BUILD-INFO"
# Their THIRD-PARTY-NOTICES sections, while the sources are here; the macOS
# packaging appends them (scripts/package-runtime-macos.sh).
printf 'src %s\n' "nghttp2-$NGHTTP2_VERSION.tar.xz" "brotli-$BROTLI_VERSION.tar.gz" \
    "a libnghttp2.a" "a libbrotlicommon.a" "a libbrotlienc.a" "a libbrotlidec.a" | sed 's/^src a /a /' > "$work/used.txt"
"$here/../../scripts/third-party-notices.sh" --components "$here/third-party.tsv" --used "$work/used.txt" \
    --sources "$work" --out "$OUT/THIRD-PARTY-NOTICES"
echo "darwin deps in $OUT"
