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
#                 ("-" takes it from the first src or deb item matched,
#                 define:PATH:MACRO from `#define MACRO "x"` in PATH).
#                 Lines starting with # and empty lines are ignored.
#   --used        one "KIND NAME" per line, KIND being src (a source tarball
#                 file name), deb (a .deb file name: package_version_arch.deb),
#                 a (a static archive), so (a shared library file name) or dir
#                 (a vendored directory, relative to --repo).
#   --sources     where the src tarballs are (for src: texts)
#   --docroot     a root whose usr/share/doc/PACKAGE/copyright holds a doc:
#                 text; repeat it to search several roots in order
#   --repo        the checkout repo: texts are relative to (default: this one)
#   --include     a THIRD-PARTY-NOTICES an earlier build step wrote (which
#                 had the sources): its sections are appended; repeatable
#   --unknown-version-ok  a component no package or source names a version for
#                 (a library unpacked outside dpkg) says so instead of failing
#   --static-lgpl FILE  components (name, tab, reason) allowed to be linked
#                 into the archive statically under an LGPL license
#
# License gate (card #566): PAM is Apache-2.0, so a component the archive
# ships (an a, so, src or dir item; a deb alone is only a build input) must
# have an SPDX alternative without GPL or AGPL, unless a known exception
# (GCC's runtime library exception) lifts it. LGPL is accepted for a shared
# library the user can replace; linked statically (an a, src or dir item) it
# needs a line in --static-lgpl. A broken rule stops the build.
set -euo pipefail

components=
used=
out=
sources=
docroots=()
includes=()
unknown_version_ok=
static_lgpl=
repo=$(cd "$(dirname "$0")/.." && pwd)
while [ "$#" -gt 0 ]; do
    case $1 in
        --components) components=$2 ;;
        --used) used=$2 ;;
        --out) out=$2 ;;
        --sources) sources=$2 ;;
        --docroot) docroots+=("$2") ;;
        --include) includes+=("$2") ;;
        --repo) repo=$2 ;;
        --static-lgpl) static_lgpl=$2 ;;
        --unknown-version-ok)
            unknown_version_ok=1
            shift
            continue
            ;;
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
# Indexed by component number: bash 3.2 (macOS) has no associative arrays.
claimed=() shipped=() linked_in=() seen_version=() seen_kind=()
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
    claimed[owner]=1
    case $kind in
        so) shipped[owner]=1 ;;
        a | src | dir) shipped[owner]=1 linked_in[owner]=1 ;;
    esac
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
                if [ "$flavour" = debian ] || [ "${seen_kind[owner]:-}" != src ]; then
                    seen_version[owner]=$version seen_kind[owner]=src
                fi
            fi
            ;;
        deb)
            if [ -z "${seen_kind[owner]:-}" ]; then
                version=$(cut -d_ -f2 <<< "$item")
                seen_version[owner]=${version//%3a/:} seen_kind[owner]=deb
            fi
            ;;
    esac
done < "$used"
[ "${#unclaimed[@]}" -eq 0 ] ||
    fail "no component in ${components##*/} for: ${unclaimed[*]} (add it, with its license, before shipping it)"

# license_verdict SPDX LINKED_IN: prints "ok", "lgpl" (acceptable only as a
# replaceable shared library) or "gpl". The best SPDX alternative wins; within
# one, the most restrictive term does.
license_verdict() {
    local expression=$1 best=gpl alternative alternatives term terms worst id rest
    case $expression in *'('* | *')'*)
        echo "unsupported"
        return
        ;;
    esac
    expression=${expression// OR /|}
    IFS='|' read -r -a alternatives <<< "$expression"
    for alternative in "${alternatives[@]}"; do
        worst=ok
        alternative=${alternative// AND /|}
        IFS='|' read -r -a terms <<< "$alternative"
        for term in "${terms[@]}"; do
            id=${term%% WITH *} rest=${term#"$id"}
            case $id in
                LGPL-*) [ "$worst" = gpl ] || worst=lgpl ;;
                GPL-* | AGPL-*)
                    case $rest in
                        ' WITH GCC-exception-3.1') ;;
                        *) worst=gpl ;;
                    esac
                    ;;
            esac
        done
        case $worst in
            ok)
                echo ok
                return
                ;;
            lgpl) best=lgpl ;;
        esac
    done
    echo "$best"
}
allowed_static=()
if [ -n "$static_lgpl" ]; then
    [ -f "$static_lgpl" ] || fail "static LGPL list not found: $static_lgpl"
    while IFS=$'\t' read -r name reason || [ -n "$name" ]; do
        case $name in '' | '#'*) continue ;; esac
        [ -n "${reason:-}" ] || fail "$static_lgpl: '$name' needs a reason after a tab"
        allowed_static+=("$name")
    done < "$static_lgpl"
fi
refusals=()
for index in "${!names[@]}"; do
    [ -n "${shipped[$index]:-}" ] || continue
    verdict=$(license_verdict "${spdxs[$index]}")
    case $verdict in
        ok) ;;
        lgpl)
            [ -n "${linked_in[$index]:-}" ] || continue
            for name in ${allowed_static[@]+"${allowed_static[@]}"}; do
                [ "$name" != "${names[$index]}" ] || continue 2
            done
            refusals+=("${names[$index]} (${spdxs[$index]}) is linked in statically")
            ;;
        unsupported) refusals+=("${names[$index]}: SPDX expression with parentheses (${spdxs[$index]})") ;;
        *) refusals+=("${names[$index]} (${spdxs[$index]}) is GPL") ;;
    esac
done
if [ "${#refusals[@]}" -gt 0 ]; then
    for refusal in "${refusals[@]}"; do
        echo "third-party-notices: license: $refusal" >&2
    done
    fail "PAM is Apache-2.0: drop these components from the build, or ship an LGPL one as a shared library"
fi

# license_text SOURCE: prints one license text; on failure prints why on
# stderr and returns 1 (the caller may have another source to try).
license_text() {
    local source=$1 kind=${1%%:*} rest=${1#*:} glob path tarball entry root dir link target_root
    case $kind in
        src)
            glob=${rest%%:*} path=${rest#*:}
            if [ -z "$sources" ]; then
                echo "$source needs --sources" >&2
                return 1
            fi
            tarball=$(find "$sources" -maxdepth 1 -name "$glob" -print | sort | head -n 1)
            if [ -z "$tarball" ]; then
                echo "no source tarball $glob in $sources" >&2
                return 1
            fi
            # TOP/PATH, found by listing: GNU tar and macOS's bsdtar both
            # list and extract to stdout, but only GNU tar has --wildcards.
            entry=$(tar -tf "$tarball" 2>/dev/null | grep -m 1 -xE "[^/]+/$path" || true)
            if [ -z "$entry" ] || ! tar -xOf "$tarball" "$entry" 2>/dev/null; then
                echo "${tarball##*/} has no $path" >&2
                return 1
            fi
            ;;
        doc)
            # PACKAGE may be a glob (libphp8.*-embed). A -dev package often
            # points at its library's copyright (usr/share/doc/libssl-dev/
            # copyright -> ../libssl3/copyright, or the whole directory as a
            # link), which an extracted -dev package does not have: look the
            # target package up in every root.
            for root in ${docroots[@]+"${docroots[@]}"}; do
                for dir in "$root"/usr/share/doc/$rest; do
                    if [ -f "$dir/copyright" ]; then
                        cat "$dir/copyright"
                        return
                    fi
                done
            done
            for root in ${docroots[@]+"${docroots[@]}"}; do
                for dir in "$root"/usr/share/doc/$rest; do
                    link=
                    if [ -L "$dir" ]; then
                        link=$(readlink "$dir")
                    elif [ -L "$dir/copyright" ]; then
                        link=$(readlink "$dir/copyright")
                        link=${link%/copyright}
                    fi
                    link=${link%/}
                    link=${link##*/}
                    [ -n "$link" ] && [ "$link" != "${dir##*/}" ] || continue
                    for target_root in ${docroots[@]+"${docroots[@]}"}; do
                        if [ -f "$target_root/usr/share/doc/$link/copyright" ]; then
                            cat "$target_root/usr/share/doc/$link/copyright"
                            return
                        fi
                    done
                    echo "usr/share/doc/${dir##*/} points at $link, whose copyright is under none of ${docroots[*]:-}" >&2
                    return 1
                done
            done
            echo "no usr/share/doc/$rest/copyright under ${docroots[*]:-(no --docroot)}" >&2
            return 1
            ;;
        repo)
            if [ ! -f "$repo/$rest" ]; then
                echo "no $rest in $repo" >&2
                return 1
            fi
            cat "$repo/$rest"
            ;;
        *)
            echo "unknown license text source $source" >&2
            return 1
            ;;
    esac
}

trap 'rm -f -- "$out.tmp" "$out.text" "$out.why"' EXIT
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
        case $version in
            -) version=${seen_version[$index]:-} ;;
            define:*)
                # define:PATH:MACRO reads `#define MACRO "1.2.3"` from a
                # vendored header, so the notices follow the vendored copy.
                header=${version#define:} macro=${header##*:} header=${header%:*}
                version=$(sed -n "s/^#define $macro \"\(.*\)\"\$/\1/p" "$repo/$header" 2>/dev/null | head -n 1)
                [ -n "$version" ] || fail "'${names[$index]}': no #define $macro \"...\" in $header"
                ;;
        esac
        if [ -z "$version" ]; then
            [ -n "$unknown_version_ok" ] ||
                fail "'${names[$index]}' has no version (no src or deb item, and the components file says -)"
            echo "third-party-notices: warning: no version for '${names[$index]}'" >&2
            version="(version not recorded)"
        fi
        printf '\n%s\n%s %s\nLicense: %s\n%s\n\n' "$rule" "${names[$index]}" "$version" "${spdxs[$index]}" "$rule"
        # Each text is one or more sources separated by |, tried in order:
        # the static build has the upstream tarball, the shared one the
        # distribution's package.
        for text in ${texts[$index]}; do
            found=
            reasons=
            IFS='|' read -r -a alternatives <<< "$text"
            for alternative in "${alternatives[@]}"; do
                if license_text "$alternative" > "$out.text" 2> "$out.why"; then
                    found=1
                    break
                fi
                reasons+="${reasons:+; }$(cat "$out.why")"
            done
            [ -n "$found" ] || fail "'${names[$index]}': $reasons"
            cat "$out.text"
            printf '\n'
        done
    done
    for include in ${includes[@]+"${includes[@]}"}; do
        [ -f "$include" ] || fail "no notices to include at $include"
        grep -qx "$rule" "$include" || fail "$include has no component section"
        printf '\n'
        sed -n "/^$rule\$/,\$p" "$include"
    done
} > "$out.tmp"
mv "$out.tmp" "$out"
