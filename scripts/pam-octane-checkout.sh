#!/bin/sh
# Check out the PAM Octane bridge (pushinbr/pam-octane) at its pinned release
# and print the checkout's path.
#
#   scripts/pam-octane-checkout.sh [dir]     default dir: <repository>/.pam-octane
#
# The bridge is developed and released in its own repository,
# push-in/pam-octane (ADR 0007 of the team board). This repository tests the
# published driver against the runtime of each commit: the Octane workflows,
# benchmarks/octane and benchmarks/octane-readiness all use this checkout, so
# a runtime change that breaks the released driver fails here before a PAM
# release ships it. A new pam-octane release raises the pin below in a pull
# request of its own (the pam-octane release checklist ends with it).
#
#   PAM_OCTANE_REF=ref     another tag, branch or commit (the commit check is
#                          then skipped unless PAM_OCTANE_COMMIT is set too)
#   PAM_OCTANE_COMMIT=sha  the commit PAM_OCTANE_REF must resolve to
#   PAM_OCTANE_REPO=url    another repository (default the public one)
#   PAM_OCTANE_DIR=dir     use this existing checkout as is (for example a
#                          local branch of the driver) and only print it
set -eu

pinned_ref=v1.4.1
pinned_commit=0a3efa26f8c774c5d7170f3dc7045f311f74996a

if [ -n "${PAM_OCTANE_DIR:-}" ]; then
    test -f "${PAM_OCTANE_DIR}/composer.json" || {
        echo "PAM_OCTANE_DIR=${PAM_OCTANE_DIR} is not a pam-octane checkout" >&2
        exit 1
    }
    (cd "${PAM_OCTANE_DIR}" && pwd)
    exit 0
fi

root=$(cd "$(dirname "$0")/.." && pwd)
dir=${1:-${root}/.pam-octane}
repo=${PAM_OCTANE_REPO:-https://github.com/push-in/pam-octane}
if [ -n "${PAM_OCTANE_REF:-}" ]; then
    ref=${PAM_OCTANE_REF}
    commit=${PAM_OCTANE_COMMIT:-}
else
    ref=${pinned_ref}
    commit=${pinned_commit}
fi

if [ ! -d "${dir}/.git" ]; then
    mkdir -p "${dir}"
    git -C "${dir}" init -q
fi
# One fetch of the wanted ref, without the rest of the history; a tag is
# fetched as a tag so a moved tag cannot hide behind an old local one.
case ${ref} in
    v[0-9]*) refspec="+refs/tags/${ref}:refs/tags/${ref}" ;;
    *) refspec="+${ref}:refs/pam-octane/wanted" ;;
esac
git -C "${dir}" fetch -q --depth 1 --no-tags "${repo}" "${refspec}" >&2
case ${ref} in
    v[0-9]*) resolved=$(git -C "${dir}" rev-parse "refs/tags/${ref}^{commit}") ;;
    *) resolved=$(git -C "${dir}" rev-parse "refs/pam-octane/wanted^{commit}") ;;
esac
if [ -n "${commit}" ] && [ "${resolved}" != "${commit}" ]; then
    echo "pam-octane ${ref} is ${resolved}, expected ${commit}" >&2
    exit 1
fi
git -C "${dir}" -c advice.detachedHead=false checkout -q -f "${resolved}"
# Keep vendor/ (a Composer install is minutes) but nothing else from a
# previous ref.
git -C "${dir}" clean -qfdx -e /vendor/ -e /tests/Fixtures/laravel/vendor/ >&2
echo "pam-octane ${ref} (${resolved}) in ${dir}" >&2
printf '%s\n' "${dir}"
