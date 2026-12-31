#!/usr/bin/env bash

set -euo pipefail

script_directory=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
repository_root=$(CDPATH= cd -- "${script_directory}/.." && pwd)
package_map="${repository_root}/packages/packages.json"

fail() {
    printf 'package-release: %s\n' "$*" >&2
    exit 1
}

require_command() {
    command -v "$1" >/dev/null 2>&1 || fail "required command is unavailable: $1"
}

package_field() {
    local package_name=$1
    local field=$2

    jq -er \
        --arg package_name "${package_name}" \
        --arg field "${field}" \
        '.packages[] | select(.name == $package_name) | .[$field]' \
        "${package_map}" ||
        fail "unknown package or field: ${package_name}.${field}"
}

validate_map() {
    jq -e '
        .owner == "push-in"
        and (.packages | length >= 8)
        and ([.packages[].name] | length == (unique | length))
        and ([.packages[].path] | length == (unique | length))
        and ([.packages[].repository] | length == (unique | length))
        and ([.packages[].deploySecret] | length == (unique | length))
        and all(
            .packages[];
            (.name | test("^pushinbr/(pam|nimbus)(-[a-z0-9-]+)?$"))
            and (.path | test("^packages/[a-z0-9-]+$"))
            and (.repository | test("^(pam|nimbus)(-[a-z0-9-]+)?$"))
            and (.deploySecret | test("^(PAM|NIMBUS)_([A-Z0-9_]+_)?DEPLOY_KEY$"))
            and (.description | length > 0)
        )
    ' "${package_map}" >/dev/null || fail "packages/packages.json is invalid"

    # The mirror workflows map each deploy key explicitly instead of indexing
    # secrets dynamically, so a new package needs its secret listed there.
    local secret workflow
    for secret in $(jq -r '.packages[].deploySecret' "${package_map}"); do
        for workflow in composer-packages.yml composer-package-release.yml; do
            grep -Fq "matrix.deploySecret == '${secret}' && secrets.${secret}" \
                "${repository_root}/.github/workflows/${workflow}" ||
                fail "${workflow} does not map deploy secret ${secret}"
        done
    done
    if grep -Fq 'secrets[' "${repository_root}"/.github/workflows/*.yml; then
        fail "workflows must reference secrets explicitly, not with secrets[...]"
    fi

    # Each mirror has its own SemVer line. The PAM release tag selects the
    # monorepo commit to split; it must never become a mirror tag (the PAM
    # withdrawn v3.0.0 tag once tagged every 0.x Nimbus mirror v3.0.0).
    local bulk_workflow="${repository_root}/.github/workflows/composer-packages.yml"
    grep -Fq 'refs/tags/${PACKAGE_TAG}' "${bulk_workflow}" ||
        fail "composer-packages.yml must tag each mirror with its own package version"
    if grep -Eq 'refs/tags/(\$\{?(RELEASE_TAG|release_tag)|\$\{\{ *(inputs|needs)[.a-z_]*release_tag)' "${bulk_workflow}"; then
        fail "composer-packages.yml must never push the PAM release tag to a mirror"
    fi
}

# vX.Y.Z of the first dated release heading of the package changelog: the
# package's own version, the same one `pam init` offers for packages/*.
package_version() {
    local package_name=$1
    local package_path
    package_path=$(package_field "${package_name}" path)
    local changelog="${repository_root}/${package_path}/CHANGELOG.md"
    test -f "${changelog}" ||
        fail "${package_name} has no ${package_path}/CHANGELOG.md to read its version from"

    local version
    version=$(
        sed -n -E 's/^## \[?v?([0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?)\]? - [0-9]{4}-[0-9]{2}-[0-9]{2}$/\1/p' \
            "${changelog}" | head -n 1
    )
    test -n "${version}" ||
        fail "${package_name} changelog has no dated release heading"
    printf 'v%s\n' "${version}"
}

# The bulk matrix: every package with the tag of its own version.
release_matrix() {
    validate_map
    local entries='[]' package_name tag
    for package_name in $(jq -r '.packages[].name' "${package_map}"); do
        tag=$(package_version "${package_name}")
        validate_package_tag "${package_name}" "${tag}" >/dev/null
        entries=$(
            jq -c \
                --arg package_name "${package_name}" \
                --arg tag "${tag}" \
                --slurpfile map "${package_map}" \
                '. + [$map[0].packages[] | select(.name == $package_name) | . + {tag: $tag}]' \
                <<<"${entries}"
        )
    done
    printf '%s\n' "${entries}"
}

# Dry run of a bulk publication: which mirror gets which tag. With
# --remote, versions a mirror already has are reported as skipped.
release_plan() {
    local check_remote=${1:-}
    local owner matrix
    owner=$(jq -er '.owner' "${package_map}")
    matrix=$(release_matrix)
    printf '| Package | Mirror | Tag | Action |\n|---|---|---|---|\n'
    while IFS=$'\t' read -r package_name repository_name tag; do
        local action=publish
        if test "${check_remote}" = --remote; then
            require_command git
            if git ls-remote --exit-code --tags \
                "https://github.com/${owner}/${repository_name}.git" \
                "refs/tags/${tag}" >/dev/null 2>&1; then
                action='skip (exists)'
            fi
        fi
        printf '| %s | %s | %s | %s |\n' "${package_name}" "${repository_name}" "${tag}" "${action}"
    done < <(jq -r '.[] | [.name, .repository, .tag] | @tsv' <<<"${matrix}")
}

validate_packages() {
    require_command composer
    require_command git
    require_command jq
    validate_map

    test -f "${repository_root}/LICENSE" ||
        fail "root Apache 2.0 license is missing"
    test -f "${repository_root}/LICENSING.md" ||
        fail "root licensing guide is missing"
    grep -Fq 'Apache License' "${repository_root}/LICENSE" ||
        fail "root license is not Apache 2.0"
    grep -Fq 'Version 2.0, January 2004' "${repository_root}/LICENSE" ||
        fail "root Apache license version is not 2.0"
    local owner
    owner=$(jq -er '.owner' "${package_map}")

    while IFS=$'\t' read -r package_name package_path repository_name; do
        local directory="${repository_root}/${package_path}"
        local manifest="${directory}/composer.json"

        test -d "${directory}" || fail "package directory is missing: ${package_path}"
        test -f "${manifest}" || fail "composer.json is missing: ${package_path}"
        test -f "${directory}/README.md" || fail "README.md is missing: ${package_path}"
        grep -Fqx '## Start here' "${directory}/README.md" ||
            fail "${package_path}/README.md must contain the standard Start here section"
        grep -Fq 'pam composer' "${directory}/README.md" ||
            fail "${package_path}/README.md must install or initialize through pam composer"
        grep -Eq 'Install PAM|Install and.*PAM|install.*PAM|PAM Runtime' "${directory}/README.md" ||
            fail "${package_path}/README.md must explain that PAM is installed first"
        test -f "${directory}/LICENSE" || fail "LICENSE is missing: ${package_path}"
        cmp -s "${repository_root}/LICENSE" "${directory}/LICENSE" ||
            fail "${package_path}/LICENSE differs from the root Apache license"

        local manifest_name
        manifest_name=$(jq -er '.name' "${manifest}")
        test "${manifest_name}" = "${package_name}" ||
            fail "${package_path}/composer.json declares ${manifest_name}, expected ${package_name}"

        jq -e \
            --arg source "https://github.com/${owner}/${repository_name}" \
            --arg root_issues "https://github.com/${owner}/pam/issues" \
            --arg package_issues "https://github.com/${owner}/${repository_name}/issues" \
            '
                (has("version") | not)
                and .license == "Apache-2.0"
                and .type != null
                and .description != null
                and (.keywords | type == "array" and length > 0)
                and .support.source == $source
                and (.support.issues == $root_issues or .support.issues == $package_issues)
            ' "${manifest}" >/dev/null ||
            fail "${package_path}/composer.json has incomplete publication metadata"

        composer validate \
            --strict \
            --no-check-lock \
            --no-interaction \
            "${manifest}" >/dev/null

        if git -C "${repository_root}" ls-files "${package_path}" |
            grep -Eq '(^|/)(vendor|node_modules|\.git)(/|$)|(^|/)\.env$'; then
            fail "${package_path} tracks a generated or private path"
        fi
    done < <(
        jq -r '.packages[] | [.name, .path, .repository] | @tsv' "${package_map}"
    )
}

validate_release_tag() {
    local release_tag=$1

    [[ "${release_tag}" =~ ^v([0-9]+)\.([0-9]+)\.([0-9]+)(-[0-9A-Za-z.-]+)?$ ]] ||
        fail "release tag must use SemVer with a v prefix: ${release_tag}"

    # The C core is the only implementation: c/src/pamc.h holds the version
    # `pam --version` prints, and the PHP tooling repeats it.
    local runtime_version
    runtime_version=$(sed -n 's/^#define PAMC_VERSION "\([^"]*\)"$/\1/p' "${repository_root}/c/src/pamc.h" | head -n 1)
    test -n "${runtime_version}" || fail "unable to read PAMC_VERSION from c/src/pamc.h"
    test "v${runtime_version}" = "${release_tag}" ||
        fail "tag ${release_tag} does not match PAMC_VERSION ${runtime_version}"

    local tooling_version
    tooling_version=$(sed -n "s/^ *public const CURRENT = '\([^']*\)';$/\1/p" "${repository_root}/c/cli/src/Version.php" | head -n 1)
    test "${tooling_version}" = "${runtime_version}" ||
        fail "c/cli/src/Version.php CURRENT ${tooling_version} does not match ${runtime_version}"
    local scaffold_version
    scaffold_version=$(sed -n "s/^ *private const PAM_VERSION = '\([^']*\)';$/\1/p" "${repository_root}/c/cli/src/Init/Scaffold.php" | head -n 1)
    test "${scaffold_version}" = "${runtime_version}" ||
        fail "c/cli/src/Init/Scaffold.php PAM_VERSION ${scaffold_version} does not match ${runtime_version}"

    local release_heading="## ${runtime_version} - "
    grep -Eq "^${release_heading}[0-9]{4}-[0-9]{2}-[0-9]{2}$" \
        "${repository_root}/CHANGELOG.md" ||
        fail "CHANGELOG.md does not contain a dated ${runtime_version} release"
}

validate_package_tag() {
    local package_name=$1
    local release_tag=$2

    validate_map
    [[ "${release_tag}" =~ ^v([0-9]+)\.([0-9]+)\.([0-9]+)(-[0-9A-Za-z.-]+)?$ ]] ||
        fail "package release tag must use SemVer with a v prefix: ${release_tag}"

    local package_path
    package_path=$(package_field "${package_name}" path)
    local changelog="${repository_root}/${package_path}/CHANGELOG.md"
    test -f "${changelog}" ||
        fail "${package_name} requires ${package_path}/CHANGELOG.md for an independent release"

    local version=${release_tag#v}
    local heading="## ${version} - "
    local release_line
    release_line=$(grep -F "${heading}" "${changelog}" || true)
    test "$(printf '%s\n' "${release_line}" | grep -c . || true)" -eq 1 ||
        fail "${package_name} changelog must contain one ${version} release"
    test "${release_line#"${heading}"}" != "${release_line}" ||
        fail "${package_name} changelog release heading is invalid"
    local release_date=${release_line#"${heading}"}
    [[ "${release_date}" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] ||
        fail "${package_name} changelog does not contain a dated ${version} release"
}

package_matrix() {
    local package_name=$1

    validate_map
    jq -ce \
        --arg package_name "${package_name}" \
        '[.packages[] | select(.name == $package_name)] | if length == 1 then . else error("unknown package") end' \
        "${package_map}" || fail "unknown package: ${package_name}"
}

split_package() {
    require_command git

    local package_name=$1
    local source_ref=${2:-HEAD}
    local package_path
    package_path=$(package_field "${package_name}" path)

    git -C "${repository_root}" rev-parse --verify "${source_ref}^{commit}" >/dev/null ||
        fail "source ref does not resolve to a commit: ${source_ref}"

    git -C "${repository_root}" subtree split \
        --prefix="${package_path}" \
        "${source_ref}"
}

verify_split() (
    require_command composer
    require_command git
    require_command jq

    local package_name=$1
    local split_ref=$2
    local expected_files
    expected_files='^(LICENSE|README\.md|CHANGELOG\.md|changelog\.d/|UPGRADE\.md|RELEASE\.md|CONTRIBUTING\.md|CODE_OF_CONDUCT\.md|SECURITY\.md|NOTICE|AGENTS\.md|CLAUDE\.md|PROTOCOL\.md|api-surface\.json|composer\.json|composer\.lock|config/|app/|routes\.php|database/|docs/|src/|tests/|benchmarks/|resources/|bin/|\.github/|phpstan\.neon|phpstan/|index\.php|phpunit\.xml|\.env\.example|\.gitignore|bootstrap/|Dockerfile|\.dockerignore)'

    local temporary_directory
    temporary_directory=$(mktemp -d "${TMPDIR:-/tmp}/pam-package.XXXXXX")
    trap 'rm -rf -- "${temporary_directory}"' EXIT

    git -C "${repository_root}" archive "${split_ref}" | tar -x -C "${temporary_directory}"

    test -f "${temporary_directory}/composer.json" ||
        fail "${package_name} split does not contain composer.json at its root"
    test -f "${temporary_directory}/LICENSE" ||
        fail "${package_name} split does not contain LICENSE at its root"
    test "$(jq -er '.name' "${temporary_directory}/composer.json")" = "${package_name}" ||
        fail "${package_name} split contains the wrong Composer package"

    local unexpected_files
    unexpected_files=$(
        find "${temporary_directory}" -type f -printf '%P\n' |
            grep -Ev "${expected_files}" ||
            true
    )
    if test -n "${unexpected_files}"; then
        printf '%s\n' "${unexpected_files}" >&2
        fail "${package_name} split contains an unexpected file"
    fi

    composer validate \
        --strict \
        --no-check-lock \
        --no-interaction \
        "${temporary_directory}/composer.json" >/dev/null
)

command_name=${1:-}
case "${command_name}" in
    matrix)
        require_command jq
        release_matrix
        ;;
    package-version)
        test "$#" -eq 2 || fail "usage: $0 package-version <composer-package>"
        require_command jq
        package_version "$2"
        ;;
    plan)
        test "$#" -le 2 || fail "usage: $0 plan [--remote]"
        require_command jq
        release_plan "${2:-}"
        ;;
    package-matrix)
        test "$#" -eq 2 || fail "usage: $0 package-matrix <composer-package>"
        require_command jq
        package_matrix "$2"
        ;;
    validate)
        validate_packages
        ;;
    validate-tag)
        test "$#" -eq 2 || fail "usage: $0 validate-tag <vX.Y.Z>"
        validate_release_tag "$2"
        ;;
    validate-package-tag)
        test "$#" -eq 3 ||
            fail "usage: $0 validate-package-tag <composer-package> <vX.Y.Z>"
        require_command jq
        validate_package_tag "$2" "$3"
        ;;
    split)
        test "$#" -ge 2 && test "$#" -le 3 ||
            fail "usage: $0 split <composer-package> [git-ref]"
        split_package "$2" "${3:-HEAD}"
        ;;
    verify-split)
        test "$#" -eq 3 || fail "usage: $0 verify-split <composer-package> <git-ref>"
        verify_split "$2" "$3"
        ;;
    *)
        fail "usage: $0 {matrix|package-version|plan|package-matrix|validate|validate-tag|validate-package-tag|split|verify-split}"
        ;;
esac
