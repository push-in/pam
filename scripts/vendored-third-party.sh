#!/bin/sh
# Lists, as scripts/third-party-notices.sh --used lines, the third-party code
# vendored in this checkout: the directories under c/third_party git tracks
# (builds put untracked SDKs there too).
#
# The release containers check the repository out as another user, and git
# refuses such a repository ("detected dubious ownership") unless
# safe.directory names it. Git reads that setting only from the system or
# global configuration (jammy's 2.34 ignores -c), so a private global file
# names this checkout alone. Any git failure stops the build: the notices
# would otherwise silently lack the vendored code (card #566).
set -eu

repository_root=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd -P)
config=$(mktemp "${TMPDIR:-/tmp}/pam-git-config.XXXXXX")
trap 'rm -f "${config}"' EXIT
printf '[safe]\n\tdirectory = %s\n' "${repository_root}" > "${config}"
files=$(GIT_CONFIG_GLOBAL=${config} git -C "${repository_root}" ls-files -- c/third_party) || {
    echo "vendored-third-party: git cannot list the files of ${repository_root}" >&2
    exit 1
}
test -n "${files}" || {
    echo "vendored-third-party: git tracks nothing under ${repository_root}/c/third_party" >&2
    exit 1
}
printf '%s\n' "${files}" | cut -d/ -f1-3 | sort -u | sed 's/^/dir /'
