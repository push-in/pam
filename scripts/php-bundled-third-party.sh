#!/usr/bin/env bash
# Lists, as scripts/third-party-notices.sh --used lines, the libraries PHP's
# source tarball bundles under their own license (c/tools/php-bundled.tsv)
# that a PHP build compiled, so each gets its own license text and its own
# place in the license gate (libmbfl and libbcmath are LGPL-2.1).
#
# Usage: php-bundled-third-party.sh --tarball php-X.Y.Z.tar.xz
#            (--objects DIR | --extensions "NAME...") [--source DIR]
#
#   --tarball     the PHP source tarball's file name (the items name it)
#   --objects     a PHP build tree: a directory counts when it holds an
#                 object file (*.o or *.lo); prints src items. A "core"
#                 directory without one is an error. Also prints a redist
#                 item for each path of --redist with an object file (a
#                 directory holding one, or PATH.o / PATH.lo), so the notices
#                 keep only those blocks of PHP's README.REDIST.BINS.
#   --extensions  the extensions a distribution's PHP ships (shared modules
#                 or built in): a directory counts when its extension is
#                 "core" or one of these; prints so items
#   --source      the unpacked PHP source: fail if it has a license file
#                 (LICENSE*, LICENCE*, COPYING*) outside the top directory
#                 that no listed directory covers, and skip the listed
#                 directories this PHP version does not have (8.4 bundles
#                 Lexbor in ext/dom/lexbor, 8.5 in ext/lexbor)
#   --map         the directory list (default: c/tools/php-bundled.tsv)
#   --redist      the README.REDIST.BINS blocks (default:
#                 c/tools/php-redist-blocks.tsv)
set -euo pipefail

here=$(cd "$(dirname "$0")" && pwd)
map=$here/../c/tools/php-bundled.tsv
redist=$here/../c/tools/php-redist-blocks.tsv
tarball=
objects=
extensions=
have_extensions=
source=
while [ "$#" -gt 0 ]; do
    case $1 in
        --tarball) tarball=$2 ;;
        --objects) objects=$2 ;;
        --extensions) extensions=$2 have_extensions=1 ;;
        --source) source=$2 ;;
        --map) map=$2 ;;
        --redist) redist=$2 ;;
        *)
            echo "php-bundled-third-party: unknown argument $1" >&2
            exit 64
            ;;
    esac
    shift 2
done
fail() {
    echo "php-bundled-third-party: $*" >&2
    exit 1
}
[ -n "$tarball" ] || fail "--tarball is required"
[ -n "$objects" ] || [ -n "$have_extensions" ] || fail "--objects or --extensions is required"
[ -f "$map" ] || fail "no directory list at $map"

directories=() owners=()
while IFS=$'\t' read -r directory owner extra || [ -n "$directory" ]; do
    case $directory in '' | '#'*) continue ;; esac
    [ -n "${owner:-}" ] && [ -z "${extra:-}" ] || fail "$map: '$directory' needs exactly 2 tab-separated fields"
    directories+=("$directory") owners+=("$owner")
done < "$map"

if [ -n "$source" ]; then
    [ -d "$source" ] || fail "no PHP source at $source"
    uncovered=()
    while IFS= read -r file; do
        file=${file#./}
        covered=
        for directory in "${directories[@]}"; do
            case $file in "$directory"/*) covered=1 ;; esac
        done
        [ -n "$covered" ] || uncovered+=("$file")
    done < <(cd "$source" && find . -mindepth 2 -type f \( -name 'LICENSE*' -o -name 'LICENCE*' -o -name 'COPYING*' \) | sort)
    [ "${#uncovered[@]}" -eq 0 ] ||
        fail "PHP bundles code under a license $map does not list: ${uncovered[*]} (add its directory there and a component to c/tools/third-party.tsv)"
fi

for index in "${!directories[@]}"; do
    directory=${directories[$index]} owner=${owners[$index]}
    [ -z "$source" ] || [ -d "$source/$directory" ] || continue
    if [ -n "$objects" ]; then
        compiled=
        if [ -d "$objects/$directory" ] &&
            [ -n "$(find "$objects/$directory" -type f \( -name '*.o' -o -name '*.lo' \) -print -quit)" ]; then
            compiled=1
        fi
        # Every PHP build compiles the core ones: none means --objects is
        # not the build tree, and the notices would silently lack them.
        [ -n "$compiled" ] || [ "$owner" != core ] || fail "no object file under $objects/$directory (not a PHP build tree?)"
        [ -n "$compiled" ] || continue
        [ "$owner" != - ] || fail "$directory was compiled, but $map says PAM never ships it"
        echo "src $tarball:$directory"
    else
        case " core $extensions " in *" $owner "*) echo "so $tarball:$directory" ;; esac
    fi
done

# Only a build tree tells what was compiled; a distribution's PHP keeps the
# whole README.REDIST.BINS.
[ -n "$objects" ] || exit 0
[ -f "$redist" ] || fail "no README.REDIST.BINS block list at $redist"
while IFS=$'\t' read -r title paths extra || [ -n "$title" ]; do
    case $title in '' | '#'*) continue ;; esac
    [ -n "${paths:-}" ] && [ -z "${extra:-}" ] || fail "$redist: '$title' needs exactly 2 tab-separated fields"
    for path in $paths; do
        if [ -d "$objects/$path" ]; then
            [ -n "$(find "$objects/$path" -type f \( -name '*.o' -o -name '*.lo' \) -print -quit)" ] || continue
        elif [ ! -f "$objects/$path.o" ] && [ ! -f "$objects/$path.lo" ]; then
            continue
        fi
        echo "redist $tarball:$path"
    done
done < "$redist"
