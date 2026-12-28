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
#                 src:TARBALL-GLOB:PATH, doc:PACKAGE or repo:PATH, a repo
#                 copy as repo:PATH@TARBALL when it holds that tarball's
#                 text), version
#                 ("-" takes it from the first src or deb item matched,
#                 define:PATH:MACRO from `#define MACRO "x"` in PATH, or
#                 the src or deb item's version when it is that x plus a
#                 Debian revision).
#                 Lines starting with # and empty lines are ignored.
#   --used        one "KIND NAME" per line, KIND being src (a source tarball
#                 file name), deb (a .deb file name: package_version_arch.deb),
#                 a (a static archive), so (a shared library file name), dir
#                 (a vendored directory, relative to --repo) or redist
#                 (TARBALL:PATH, a php-src path of --php-redist the build
#                 compiled; written by scripts/php-bundled-third-party.sh).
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
#   --php-redist FILE  the blocks of PHP's README.REDIST.BINS and the php-src
#                 paths each covers (default: c/tools/php-redist-blocks.tsv).
#                 When --used has redist items, a README.REDIST.BINS text keeps
#                 only the blocks of compiled paths and the blocks the file
#                 does not list; without redist items it stays whole.
#   --noassertion FILE  components (name, tab, reason) whose SPDX field is
#                 NOASSERTION (no single SPDX id fits the package's mix of
#                 licenses) and whose copyright file was reviewed: no copyleft
#
# License gate (card #566): PAM is Apache-2.0, so a component the archive
# ships (an a, so, src or dir item; a deb alone is only a build input) must
# have an SPDX alternative without GPL or AGPL, unless a known exception
# (GCC's runtime library exception) lifts it. Every SPDX term must be on the
# gate's allow list (below), whatever the alternative. LGPL is accepted for a
# shared library the user can replace; linked statically (an a, src or dir
# item) it needs a line in --static-lgpl. NOASSERTION needs a line in
# --noassertion. A broken rule stops the build.
set -euo pipefail

components=
used=
out=
sources=
docroots=()
includes=()
unknown_version_ok=
static_lgpl=
noassertion=
repo=$(cd "$(dirname "$0")/.." && pwd)
php_redist=$repo/c/tools/php-redist-blocks.tsv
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
        --noassertion) noassertion=$2 ;;
        --php-redist) php_redist=$2 ;;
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
unclaimed=() redist=()
while read -r kind item rest || [ -n "${kind:-}" ]; do
    case ${kind:-} in '' | '#'*) continue ;; esac
    [ -n "${item:-}" ] && [ -z "${rest:-}" ] || fail "$used: malformed line: $kind ${item:-} ${rest:-}"
    case $kind in src | deb | a | so | dir) ;; redist)
        # Not a component of its own: it narrows the PHP component's text.
        case $item in *.tar.*:?*) redist+=("${item#*:}") ;; *) fail "$used: malformed redist item $item (TARBALL:PATH)" ;; esac
        continue
        ;;
    *) fail "$used: unknown kind $kind" ;; esac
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
    # TARBALL:PATH names a library bundled inside a source tarball (PHP's
    # ext/mbstring/libmbfl), shipped as source-built code (src) or inside
    # a distribution's shared library (so): its version is the tarball's.
    version_kind=$kind
    case $kind:$item in so:*.tar.*:*) version_kind=src ;; esac
    case $version_kind in
        src)
            stem=${item%.tar.*} flavour=
            stem=${stem%.tgz}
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

# The license gate is an allow list: every term of an SPDX expression must be
# one of these exact ids (case-sensitive, single spaces around AND, OR and
# WITH), so a typo, a lowercase operator or a license nobody reviewed stops
# the build instead of passing. Adding an id here is a licensing decision:
# permissive ones need no more than their text in the notices.
permissive_ids=" 0BSD Apache-1.0 Apache-2.0 blessing BSD-2-Clause BSD-3-Clause BSD-4-Clause-UC BSD-Source-Code BSL-1.0
    bzip2-1.0.6 CC0-1.0 curl FTL GD ICU IJG ISC libpng-2.0 libtiff MIT MIT-open-group OLDAP-2.8 PHP-3.01 PostgreSQL TCL
    X11 Zend-2.0 Zlib LicenseRef-AOM-Patent-License-1.0 "
lgpl_ids=" LGPL-2.0-only LGPL-2.0-or-later LGPL-2.1-only LGPL-2.1-or-later LGPL-3.0-only LGPL-3.0-or-later "
gpl_ids=" GPL-2.0-only GPL-2.0-or-later GPL-3.0-only GPL-3.0-or-later AGPL-3.0-only AGPL-3.0-or-later "
permissive_ids=${permissive_ids//$'\n'/ }
# term_class TERM: ok, lgpl, gpl, noassertion or unknown. The only exceptions
# are PCRE2's (on its BSD-3-Clause) and GCC's runtime library exception (on
# GCC's GPL-3.0 runtime: it does not lift any other GPL).
term_class() {
    case $1 in
        'BSD-3-Clause WITH PCRE2-exception' | 'GPL-3.0-or-later WITH GCC-exception-3.1' | \
            'GPL-3.0-only WITH GCC-exception-3.1') echo ok ;;
        NOASSERTION) echo noassertion ;;
        '' | *' '*) echo unknown ;;
        *)
            if [[ $permissive_ids == *" $1 "* ]]; then
                echo ok
            elif [[ $lgpl_ids == *" $1 "* ]]; then
                echo lgpl
            elif [[ $gpl_ids == *" $1 "* ]]; then
                echo gpl
            else
                echo unknown
            fi
            ;;
    esac
}
# verdict_rank VERDICT: lower is better.
verdict_rank() {
    case $1 in ok) echo 0 ;; lgpl) echo 1 ;; noassertion) echo 2 ;; *) echo 3 ;; esac
}
# license_verdict SPDX: prints "ok", "lgpl" (acceptable only as a replaceable
# shared library), "noassertion" (only for a component the reviewed list
# names), "gpl", or "unknown TERM" (a term outside the allow list, anywhere in
# the expression). The best SPDX alternative wins; within one, the most
# restrictive term does.
license_verdict() {
    local expression=$1 best=gpl alternative alternatives term terms worst class
    case $expression in *'('* | *')'* | *'|'* | *'^'*)
        echo "unknown $expression"
        return
        ;;
    esac
    expression=${expression// OR /|}
    expression=${expression// AND /^}
    # An empty operand ("MIT OR ", "AND MIT") is a malformed expression.
    case "|$expression|" in *'||'* | *'|^'* | *'^|'* | *'^^'*)
        echo "unknown $1"
        return
        ;;
    esac
    IFS='|' read -r -a alternatives <<< "$expression"
    for alternative in "${alternatives[@]}"; do
        worst=ok
        IFS='^' read -r -a terms <<< "$alternative"
        for term in "${terms[@]}"; do
            class=$(term_class "$term")
            if [ "$class" = unknown ]; then
                echo "unknown $term"
                return
            fi
            [ "$(verdict_rank "$class")" -le "$(verdict_rank "$worst")" ] || worst=$class
        done
        [ "$(verdict_rank "$worst")" -ge "$(verdict_rank "$best")" ] || best=$worst
    done
    echo "$best"
}
# read_reviewed FILE: the names of a reviewed list (name, a tab, the reason),
# one per line.
read_reviewed() {
    local name reason
    [ -f "$1" ] || fail "reviewed list not found: $1"
    while IFS=$'\t' read -r name reason || [ -n "$name" ]; do
        case $name in '' | '#'*) continue ;; esac
        [ -n "${reason:-}" ] || fail "$1: '$name' needs a reason after a tab"
        echo "$name"
    done < "$1"
}
# listed NAME FILE: whether the reviewed list FILE (may be empty: none) names NAME.
listed() {
    [ -n "$2" ] || return 1
    read_reviewed "$2" | grep -qxF -- "$1"
}
for list in "$static_lgpl" "$noassertion"; do
    [ -z "$list" ] || read_reviewed "$list" > /dev/null
done
refusals=()
for index in "${!names[@]}"; do
    [ -n "${shipped[$index]:-}" ] || continue
    verdict=$(license_verdict "${spdxs[$index]}")
    case $verdict in
        ok) ;;
        lgpl)
            [ -z "${linked_in[$index]:-}" ] || listed "${names[$index]}" "$static_lgpl" ||
                refusals+=("${names[$index]} (${spdxs[$index]}) is linked in statically")
            ;;
        noassertion)
            listed "${names[$index]}" "$noassertion" ||
                refusals+=("${names[$index]} (${spdxs[$index]}) has no reviewed license")
            ;;
        unknown*) refusals+=("${names[$index]} (${spdxs[$index]}): '${verdict#unknown }' is not a reviewed SPDX id") ;;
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
            rest=${rest%@*}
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

# README.REDIST.BINS on stdin, without the blocks (index line and text) of
# the php-src code the build did not compile ($out.redist: one compiled path
# per line). A block is a line "N. TITLE" of the index, then, in the text,
# the line "N. TITLE" (or the start of TITLE, as "19. xxHash") that begins
# it, in index order; numbered lists inside a block never match an index
# title. A title --php-redist does not list stays.
filter_redist() {
    awk -F '\t' -v table="$php_redist" -v compiled="$out.redist" '
        BEGIN {
            while ((getline line < compiled) > 0) built[line] = 1
            close(compiled)
            while ((getline line < table) > 0) {
                if (line == "" || substr(line, 1, 1) == "#") continue
                tab = index(line, "\t")
                if (tab == 0) continue
                title = substr(line, 1, tab - 1)
                known[title] = 1
                n = split(substr(line, tab + 1), paths, " ")
                for (i = 1; i <= n; i++) if (paths[i] in built) wanted[title] = 1
            }
            close(table)
            index_part = 1
            current = -1
        }
        function numbered(text) {
            if (match(text, /^ ?[0-9]+\. /) == 0) return -1
            heading = substr(text, RLENGTH + 1)
            return substr(text, 1, RLENGTH - 2) + 0
        }
        index_part {
            if ($0 == "") { index_part = 0; print; next }
            number = numbered($0)
            if (number < 0) { print; next }
            titles[number] = heading
            keep[number] = !(heading in known) || (heading in wanted)
            if (keep[number]) print
            next
        }
        {
            number = numbered($0)
            if (number > current && (number in titles) && heading != "" && index(titles[number], heading) == 1) current = number
            if (current < 0 || keep[current]) print
        }
    '
}

trap 'rm -f -- "$out.tmp" "$out.text" "$out.why" "$out.redist"' EXIT
if [ "${#redist[@]}" -gt 0 ]; then
    [ -f "$php_redist" ] || fail "no README.REDIST.BINS block list at $php_redist"
    printf '%s\n' "${redist[@]}" > "$out.redist"
fi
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
                # A package or Ubuntu source package of that same upstream
                # version names the patched build (1.43.0-1ubuntu0.5).
                seen=${seen_version[$index]:-}
                upstream=${seen#*:}
                upstream=${upstream%-*}
                [ -z "$seen" ] || [ "$upstream" != "$version" ] || version=$seen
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
                    found=$alternative
                    break
                fi
                reasons+="${reasons:+; }$(cat "$out.why")"
            done
            [ -n "$found" ] || fail "'${names[$index]}': $reasons"
            # A repo: copy stands in for a source text where the build has no
            # source (a distribution's package): it must not fall behind it.
            # A copy of one tarball's text (repo:PATH@TARBALL) is checked
            # against that tarball only: another PHP version (8.4 on macOS)
            # has its own text.
            case $found in src:*)
                glob=${found#src:} glob=${glob%%:*}
                tarball=$(find "$sources" -maxdepth 1 -name "$glob" -print | sort | head -n 1)
                for alternative in "${alternatives[@]}"; do
                    case $alternative in repo:*) ;; *) continue ;; esac
                    case $alternative in *@*) [ "${alternative##*@}" = "${tarball##*/}" ] || continue ;; esac
                    if ! license_text "$alternative" > "$out.why" 2>&1 || ! cmp -s "$out.text" "$out.why"; then
                        fail "'${names[$index]}': ${alternative#repo:} is not the same text as $found (refresh the copy)"
                    fi
                done
                ;;
            esac
            case $found in
                *README.REDIST.BINS | *README.REDIST.BINS@*)
                    if [ "${#redist[@]}" -gt 0 ]; then filter_redist < "$out.text"; else cat "$out.text"; fi
                    ;;
                *) cat "$out.text" ;;
            esac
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
