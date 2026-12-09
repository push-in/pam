#!/usr/bin/env bash
# Regression test: a bulk Composer publication tags every mirror with the
# package's own version (its changelog), never with the PAM release tag.
# Runs offline on a copy of the release metadata with a fake PAM version.

set -euo pipefail

repository_root=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
work=$(mktemp -d "${TMPDIR:-/tmp}/pam-package-tags.XXXXXX")
trap 'rm -rf -- "${work}"' EXIT

fail() {
    printf 'test-package-release-tags: %s\n' "$*" >&2
    exit 1
}

fixture() {
    local root=$1
    mkdir -p "${root}/scripts" "${root}/.github/workflows" "${root}/c/src" "${root}/packages"
    cp "${repository_root}/scripts/package-release.sh" "${root}/scripts/"
    cp "${repository_root}/packages/packages.json" "${root}/packages/"
    cp "${repository_root}"/.github/workflows/composer-packages.yml \
        "${repository_root}"/.github/workflows/composer-package-release.yml \
        "${root}/.github/workflows/"
    local path
    for path in $(jq -r '.packages[].path' "${repository_root}/packages/packages.json"); do
        mkdir -p "${root}/${path}"
        cp "${repository_root}/${path}/CHANGELOG.md" "${root}/${path}/"
    done
    # A PAM version no package uses: any mirror tag equal to it came from PAM.
    printf '#define PAMC_VERSION "%s"\n' 97.0.0 >"${root}/c/src/pamc.h"
}

root="${work}/ok"
fixture "${root}"
pam_tag=v97.0.0

matrix=$("${root}/scripts/package-release.sh" matrix)
test "$(jq 'length' <<<"${matrix}")" -eq "$(jq '.packages | length' "${root}/packages/packages.json")" ||
    fail "matrix does not list every package"

while IFS=$'\t' read -r name path tag; do
    test "${tag}" != "${pam_tag}" || fail "${name} would be tagged with the PAM release tag ${pam_tag}"
    expected=v$(sed -n -E 's/^## \[?v?([0-9]+\.[0-9]+\.[0-9]+[^ ]*)\]? - [0-9]{4}-[0-9]{2}-[0-9]{2}$/\1/p' \
        "${root}/${path}/CHANGELOG.md" | head -n 1)
    test "${tag}" = "${expected}" || fail "${name} tag ${tag}, expected its changelog version ${expected}"
    test "$("${root}/scripts/package-release.sh" package-version "${name}")" = "${tag}" ||
        fail "package-version disagrees with the matrix for ${name}"
done < <(jq -r '.[] | [.name, .path, .tag] | @tsv' <<<"${matrix}")

"${root}/scripts/package-release.sh" plan | grep -Fq "${pam_tag}" &&
    fail "the dry-run plan mentions the PAM release tag"

# The real workflow pushes the matrix tag, never the PAM release tag.
workflow="${repository_root}/.github/workflows/composer-packages.yml"
grep -Fq 'PACKAGE_TAG: ${{ matrix.tag }}' "${workflow}" ||
    fail "composer-packages.yml does not publish matrix.tag"
grep -Fq '"${split_sha}:refs/tags/${PACKAGE_TAG}"' "${workflow}" ||
    fail "composer-packages.yml does not push the package tag"
grep -Fq 'git ls-remote --exit-code --tags "${remote}" "refs/tags/${PACKAGE_TAG}"' "${workflow}" ||
    fail "composer-packages.yml does not skip versions the mirror already has"

# Negative cases: the guards must reject the regressions.
bad="${work}/pam-tag"
fixture "${bad}"
sed -i 's|refs/tags/${PACKAGE_TAG}"|refs/tags/${RELEASE_TAG}"|' "${bad}/.github/workflows/composer-packages.yml"
if "${bad}/scripts/package-release.sh" matrix >/dev/null 2>&1; then
    fail "a workflow that pushes the PAM release tag passed validation"
fi

undated="${work}/undated"
fixture "${undated}"
first_path=$(jq -r '.packages[0].path' "${undated}/packages/packages.json")
printf '# Changelog\n\n## [Unreleased]\n' >"${undated}/${first_path}/CHANGELOG.md"
if "${undated}/scripts/package-release.sh" matrix >/dev/null 2>&1; then
    fail "a package without a dated changelog release got a tag"
fi

printf 'package release tags: ok (%s packages, none tagged %s)\n' \
    "$(jq 'length' <<<"${matrix}")" "${pam_tag}"
