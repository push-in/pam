#!/bin/sh
# Fail when the PAM Native SDK copied into a release package (share/pam/native)
# carries VCS metadata or build output: a `.git` entry anywhere (the
# checkout's history was 25 MB of every macOS archive up to v2.2.38) or a
# `build`/`build-*` directory. The packaging scripts leave both out when they
# copy the checkout; this check keeps a missing exclusion from reaching a
# release. Files named build-* (scripts/build-ios-engine.sh) are not output.
#
#   scripts/check-native-tree.sh <share/pam/native directory>

set -eu

test "$#" -eq 1 || {
    echo "Usage: check-native-tree.sh <native-directory>" >&2
    exit 64
}
native=$1
test -d "${native}" || {
    echo "check-native-tree: ${native} is not a directory" >&2
    exit 66
}

found=$(
    find "${native}" \
        \( -name .git -o \( -type d \( -name build -o -name 'build-*' \) \) \) \
        -print | sort
)
if test -n "${found}"; then
    echo "check-native-tree: the packaged PAM Native SDK must not carry VCS metadata or build output:" >&2
    printf '%s\n' "${found}" | sed 's/^/  /' >&2
    exit 65
fi
