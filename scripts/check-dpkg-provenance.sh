#!/bin/sh
# Check that files come from installed Debian packages, unchanged:
#
#   scripts/check-dpkg-provenance.sh FILE...
#
# For each FILE, and for the file a symlink resolves to, dpkg must name the
# package that installed that path, and the file's MD5 must equal the one the
# package recorded (/var/lib/dpkg/info/<package>.md5sums). A library that a
# setup step unpacked into /usr/lib outside dpkg (#354: PCRE2 10.47 from
# setup-php reached the published linux-aarch64 runtime), or one that replaced
# a packaged file, fails with the path and the reason. Paths compare with and
# without the /usr prefix (merged /usr).
#
# DPKG_ADMINDIR selects another dpkg database (tests). Exits 0 when every file
# checks out, 1 when any does not (one line per problem on stderr), 69 without
# dpkg-query.

set -eu

admindir=${DPKG_ADMINDIR:-/var/lib/dpkg}
command -v dpkg-query >/dev/null 2>&1 || {
    echo "check-dpkg-provenance: dpkg-query is required" >&2
    exit 69
}

# The package that installed exactly this path ("name" or "name:arch"), if any.
owner_of() {
    for candidate in "$1" "/usr$1" "${1#/usr}"; do
        case ${candidate} in /*) ;; *) continue ;; esac
        owner=$(dpkg-query --admindir="${admindir}" -S "${candidate}" 2>/dev/null |
            awk -v path="${candidate}" '!/^diversion by / && index($0, ": " path) && substr($0, length($0) - length(path) + 1) == path {
                sub(/: .*/, ""); sub(/, .*/, ""); print; exit }') || true
        if test -n "${owner}"; then
            printf '%s|%s\n' "${owner}" "${candidate}"
            return 0
        fi
    done
    return 1
}

# The MD5 the package recorded for a path (empty when it records none).
recorded_md5() {
    package=$1
    path=${2#/}
    for list in "${admindir}/info/${package}.md5sums" "${admindir}/info/${package%%:*}.md5sums"; do
        if test -f "${list}"; then
            awk -v path="${path}" '{ hash = $1; $1 = ""; sub(/^ +/, ""); if ($0 == path) { print hash; exit } }' "${list}"
            return 0
        fi
    done
}

check_path() {
    path=$1
    found=$(owner_of "${path}") || {
        echo "${path}: not installed by any dpkg package" >&2
        return 1
    }
    package=${found%%|*}
    packaged_path=${found#*|}
    test -L "${path}" && return 0 # a symlink has no MD5; its target is checked too
    expected=$(recorded_md5 "${package}" "${packaged_path}")
    test -n "${expected}" || {
        echo "${path}: package ${package} records no MD5 for it" >&2
        return 1
    }
    actual=$(md5sum < "${path}" | cut -d' ' -f1)
    test "${actual}" = "${expected}" || {
        echo "${path}: md5 mismatch with package ${package} (${actual}, expected ${expected})" >&2
        return 1
    }
}

status=0
for file in "$@"; do
    test -e "${file}" || {
        echo "${file}: no such file" >&2
        status=1
        continue
    }
    check_path "${file}" || status=1
    real=$(readlink -f "${file}")
    if test "${real}" != "${file}"; then
        check_path "${real}" || status=1
    fi
done
exit "${status}"
