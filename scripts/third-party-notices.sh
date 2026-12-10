#!/usr/bin/env bash
# Writes THIRD-PARTY-NOTICES for what a PAM build put in its archive: every
# upstream source, Ubuntu package, static archive, shared library and vendored
# directory the build used must belong to a component of the components file,
# whose license text goes into the notices. Anything the build used that no
# component claims stops the build, so the notices cannot fall behind it.
#
# Usage: third-party-notices.sh --components FILE --used FILE --out FILE
#            [--sources DIR] [--docroot DIR]... [--repo DIR]
#
#   --components  tab-separated: name, SPDX expression, match patterns
#                 (space-separated KIND:GLOB), license texts (space-separated
#                 src:TARBALL-GLOB:PATH, doc:PACKAGE or repo:PATH), version
#                 ("-" takes it from the first src or deb item matched).
#                 Lines starting with # and empty lines are ignored.
#   --used        one "KIND NAME" per line, KIND being src (a source tarball
#                 file name), deb (a .deb file name: package_version_arch.deb),
#                 a (a static archive), so (a shared library file name) or dir
#                 (a vendored directory, relative to --repo).
#   --sources     where the src tarballs are (for src: texts)
#   --docroot     a root whose usr/share/doc/PACKAGE/copyright holds a doc:
#                 text; repeat it to search several roots in order
#   --repo        the checkout repo: texts are relative to (default: this one)
set -euo pipefail

components=
used=
out=
sources=
docroots=()
repo=$(cd "$(dirname "$0")/.." && pwd)
while [ "$#" -gt 0 ]; do
    case $1 in
        --components) components=$2 ;;
        --used) used=$2 ;;
        --out) out=$2 ;;
        --sources) sources=$2 ;;
        --docroot) docroots+=("$2") ;;
        --repo) repo=$2 ;;
        *)
            echo "third-party-notices: unknown argument $1" >&2
            exit 64
            ;;
    esac
    shift 2
done
fail() {
    echo "third-party-notices: $*" >&2
    exit 1
}
[ -n "$components" ] && [ -n "$used" ] && [ -n "$out" ] ||
    fail "usage: third-party-notices.sh --components FILE --used FILE --out FILE [--sources DIR] [--docroot DIR]... [--repo DIR]"
[ -f "$components" ] || fail "components file not found: $components"
[ -f "$used" ] || fail "used list not found: $used"

names=() spdxs=() matches=() texts=() versions=()
while IFS=$'\t' read -r name spdx match text version extra || [ -n "$name" ]; do
    case $name in '' | '#'*) continue ;; esac
    [ -n "$spdx" ] && [ -n "$match" ] && [ -n "$text" ] && [ -n "$version" ] && [ -z "${extra:-}" ] ||
        fail "$components: '$name' needs exactly 5 tab-separated fields"
    names+=("$name") spdxs+=("$spdx") matches+=("$match") texts+=("$text") versions+=("$version")
done < "$components"
[ "${#names[@]}" -gt 0 ] || fail "$components lists no component"

# Every used item belongs to exactly one component.
declare -A claimed=() seen_version=() seen_kind=()
unclaimed=()
while read -r kind item rest || [ -n "${kind:-}" ]; do
    case ${kind:-} in '' | '#'*) continue ;; esac
    [ -n "${item:-}" ] && [ -z "${rest:-}" ] || fail "$used: malformed line: $kind ${item:-} ${rest:-}"
    case $kind in src | deb | a | so | dir) ;; *) fail "$used: unknown kind $kind" ;; esac
    owner=
    for index in "${!names[@]}"; do
        for pattern in ${matches[$index]}; do
            # shellcheck disable=SC2053 # the glob is the point
            if [ "${pattern%%:*}" = "$kind" ] && [[ $item == ${pattern#*:} ]]; then
                [ -z "$owner" ] || [ "$owner" = "$index" ] ||
                    fail "$kind $item matches both '${names[$owner]}' and '${names[$index]}'"
                owner=$index
            fi
        done
    done
    if [ -z "$owner" ]; then
        unclaimed+=("$kind $item")
        continue
    fi
    claimed[$owner]=1
    # The version comes from the first source tarball, or else the first
    # package; an Ubuntu source package's .debian tarball wins over its .orig
    # one, as it names the patched version that was built.
    version=
    case $kind in
        src)
            stem=${item%.tar.*} flavour=
            case $stem in
                *.orig) stem=${stem%.orig} ;;
                *.debian) stem=${stem%.debian} flavour=debian ;;
            esac
            # Debian names split at the first _ (libgd2_2.3.3), upstream ones at
            # the first - before a digit (pcre2-10.49), and a GitHub tag
            # tarball is just the tag (v1.4.2).
            case $stem in
                *_*) stem=${stem#*_} ;;
                *) [[ $stem =~ ^v?[0-9] ]] || [[ ! $stem =~ -[0-9] ]] || stem=${stem#"${stem%%-[0-9]*}"-} ;;
            esac
            stem=${stem#v}
            if [[ $stem =~ ^[0-9][0-9A-Za-z.+~-]*$ ]]; then
                version=$stem
                if [ "$flavour" = debian ] || [ "${seen_kind[$owner]:-}" != src ]; then
                    seen_version[$owner]=$version seen_kind[$owner]=src
                fi
            fi
            ;;
        deb)
            if [ -z "${seen_kind[$owner]:-}" ]; then
                version=$(cut -d_ -f2 <<< "$item")
                seen_version[$owner]=${version//%3a/:} seen_kind[$owner]=deb
            fi
            ;;
    esac
done < "$used"
[ "${#unclaimed[@]}" -eq 0 ] ||
    fail "no component in ${components##*/} for: ${unclaimed[*]} (add it, with its license, before shipping it)"

license_text() {
    local source=$1 kind=${1%%:*} rest=${1#*:} glob path tarball root
    case $kind in
        src)
            glob=${rest%%:*} path=${rest#*:}
            [ -n "$sources" ] || fail "$source needs --sources"
            tarball=$(find "$sources" -maxdepth 1 -name "$glob" -print | sort | head -n 1)
            [ -n "$tarball" ] || fail "no source tarball $glob in $sources"
            tar -xOf "$tarball" --wildcards --no-wildcards-match-slash "*/$path" 2>/dev/null ||
                fail "${tarball##*/} has no $path"
            ;;
        doc)
            # A -dev package often points at its library's copyright
            # (usr/share/doc/libssl-dev/copyright -> ../libssl3/copyright, or
            # the whole directory as a link), which an extracted -dev package
            # does not have: look the target package up in every root.
            local package=$rest link target_root
            for root in "${docroots[@]}"; do
                if [ -f "$root/usr/share/doc/$package/copyright" ]; then
                    cat "$root/usr/share/doc/$package/copyright"
                    return
                fi
            done
            for root in "${docroots[@]}"; do
                link=
                if [ -L "$root/usr/share/doc/$package" ]; then
                    link=$(readlink "$root/usr/share/doc/$package")
                elif [ -L "$root/usr/share/doc/$package/copyright" ]; then
                    link=$(readlink "$root/usr/share/doc/$package/copyright")
                    link=${link%/copyright}
                fi
                link=${link%/}
                link=${link##*/}
                if [ -n "$link" ] && [ "$link" != "$package" ]; then
                    for target_root in "${docroots[@]}"; do
                        if [ -f "$target_root/usr/share/doc/$link/copyright" ]; then
                            cat "$target_root/usr/share/doc/$link/copyright"
                            return
                        fi
                    done
                    fail "usr/share/doc/$package points at $link, whose copyright is under none of ${docroots[*]}"
                fi
            done
            fail "no usr/share/doc/$package/copyright under ${docroots[*]:-(no --docroot)}"
            ;;
        repo)
            [ -f "$repo/$rest" ] || fail "no $rest in $repo"
            cat "$repo/$rest"
            ;;
        *) fail "unknown license text source $source" ;;
    esac
}

rule=$(printf '%.0s=' {1..78})
{
    cat <<'HEADER'
THIRD-PARTY NOTICES

This PAM archive includes third-party software, listed below with its license
terms. PAM itself is licensed under the Apache License 2.0 (LICENSE).

This product includes PHP software, freely available from
<http://www.php.net/software/>.
HEADER
    for index in "${!names[@]}"; do
        [ -n "${claimed[$index]:-}" ] || continue
        version=${versions[$index]}
        [ "$version" != - ] || version=${seen_version[$index]:-}
        [ -n "$version" ] || fail "'${names[$index]}' has no version (no src or deb item, and the components file says -)"
        printf '\n%s\n%s %s\nLicense: %s\n%s\n\n' "$rule" "${names[$index]}" "$version" "${spdxs[$index]}" "$rule"
        for text in ${texts[$index]}; do
            license_text "$text"
            printf '\n'
        done
    done
} > "$out.tmp"
mv "$out.tmp" "$out"
