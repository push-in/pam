#!/usr/bin/env bash
# Tests one Composer package of packages/ against the LOWEST published versions its
# constraints accept: the pushinbr/* siblings (the Nimbus core included) come from
# Packagist, not from this commit, and Composer resolves with --prefer-lowest.
# scripts/nimbus-package-test.sh and the package job of php-packages.yml always offer
# the siblings of the same commit, so a package that starts using a new core API while
# its constraint still accepts an older core passes there and breaks for whoever runs
# `pam composer update <package>` without -W (push-in/pam-team#1062).
#
# Usage: .github/php-packages/nimbus-package-lowest.sh <package directory> [phpunit args...]
#
# The package is copied to a temporary tree that mirrors the repository (its tests load
# the shared fixtures of packages/nimbus/tests and, for some, docs/ or runtime/), so the
# working copy and its vendor/ stay untouched. Tests run as in php-packages.yml:
# `composer test` when the package defines it, otherwise phpunit.xml; no PHPStan.
#
# A constraint whose floor is newer than every published version (the package already
# uses API of the next, unreleased sibling release) cannot resolve yet: that ends with a
# notice and exit 0. Any other resolution failure, or a failing test, exits non-zero.
#
# NIMBUS_LOWEST_REPOSITORY=<url or directory> replaces Packagist by that Composer
# repository (the script's own tests use a local packages.json).
set -euo pipefail

repository_root=$(cd "$(dirname "$0")/../.." && pwd)
package=${1:?usage: $0 <package directory under packages/> [phpunit args...]}
shift
source_directory="${repository_root}/packages/${package}"
test -f "${source_directory}/composer.json" || { echo "No composer.json in packages/${package}" >&2; exit 2; }

notice() {
    if [ -n "${GITHUB_ACTIONS:-}" ]; then
        echo "::notice title=${package} lowest::$1"
    else
        echo "notice: $1"
    fi
}

work=$(mktemp -d)
trap 'rm -rf "${work}"' EXIT

# Mirror the repository: every top-level entry and every other package is a symlink,
# the package under test a copy without its installed dependencies.
for entry in "${repository_root}"/* "${repository_root}"/.[!.]*; do
    name=$(basename "${entry}")
    if [ -e "${entry}" ] && [ "${name}" != packages ] && [ "${name}" != .git ]; then
        ln -s "${entry}" "${work}/${name}"
    fi
done
mkdir "${work}/packages"
for entry in "${repository_root}"/packages/*; do
    name=$(basename "${entry}")
    if [ "${name}" != "${package}" ]; then
        ln -s "${entry}" "${work}/packages/${name}"
    fi
done
directory="${work}/packages/${package}"
mkdir "${directory}"
tar -C "${source_directory}" \
    --exclude=./vendor --exclude=./.build --exclude=./composer.lock \
    --exclude='./composer.local.*' -cf - . | tar -C "${directory}" -xf -
cd "${directory}"
export COMPOSER=composer.json

if [ -n "${NIMBUS_LOWEST_REPOSITORY:-}" ]; then
    composer config repositories.lowest --json \
        "$(python3 -c 'import json, sys; print(json.dumps({"type": "composer", "url": sys.argv[1]}))' "${NIMBUS_LOWEST_REPOSITORY}")"
    composer config repositories.packagist.org false
fi

# Only the pushinbr/* packages go to their floor: a global --prefer-lowest also takes the
# oldest third-party releases, whose PHP 8.4+ deprecations and Composer plugins fail the
# run for reasons this check is not about. First the usual resolution, then the pushinbr/*
# packages alone downgraded to the lowest versions the constraints accept.
if ! composer update --no-interaction --no-progress --quiet 2>"${work}/resolve.err" ||
    ! composer update 'pushinbr/*' --prefer-lowest --prefer-stable \
        --no-interaction --no-progress 2>"${work}/resolve.err"; then
    cat "${work}/resolve.err" >&2
    # Which pushinbr/* floor is newer than everything published?
    unreleased=""
    while IFS=$'\t' read -r name constraint; do
        versions=$(composer show --all --format=json "${name}" 2>/dev/null || echo '{}')
        if floor=$(python3 - "${constraint}" "${versions}" <<'EOF'
import json, re, sys

constraint, metadata = sys.argv[1], json.loads(sys.argv[2] or "{}")


def key(version):
    match = re.fullmatch(r"v?(\d+)(?:\.(\d+))?(?:\.(\d+))?", version.strip())
    return tuple(int(part or 0) for part in match.groups()) if match else None


# The floor of each alternative (`^0.8.21 || ^1.0` takes the lowest of them).
floors = []
for alternative in re.split(r"\s*\|\|?\s*", constraint):
    match = re.match(r"^\s*(?:\^|~|>=)?\s*v?(\d+(?:\.\d+){0,2})", alternative)
    if match is None:
        sys.exit(1)
    floors.append(key(match.group(1)))
floor = min(floors)
published = [key(v) for v in metadata.get("versions", [])]
published = [v for v in published if v is not None]
if not published or max(published) < floor:
    print(".".join(map(str, floor)))
    sys.exit(0)
sys.exit(1)
EOF
        ); then
            unreleased="${unreleased}${name} ${constraint} (floor ${floor}) "
        fi
    done < <(python3 -c '
import json
manifest = json.load(open("composer.json"))
for section in ("require", "require-dev"):
    for name, constraint in manifest.get(section, {}).items():
        if name.startswith("pushinbr/"):
            print(f"{name}\t{constraint}")
')
    if [ -n "${unreleased}" ]; then
        notice "not resolvable yet: ${unreleased}is not published; the constraint already points at the next release."
        exit 0
    fi
    echo "packages/${package}: the lowest dependencies its constraints accept do not resolve." >&2
    exit 1
fi

echo "packages/${package}: lowest pushinbr/* resolved:"
python3 -c '
import json
lock = json.load(open("composer.lock"))
for entry in lock.get("packages", []) + lock.get("packages-dev", []):
    if entry["name"].startswith("pushinbr/"):
        print("  " + entry["name"] + " " + entry["version"])
'

if composer run-script --list 2>/dev/null | grep -Eq '^ *test( |$)'; then
    composer test -- "$@"
elif [ -f phpunit.xml ]; then
    vendor/bin/phpunit --configuration=phpunit.xml "$@"
else
    find src -name '*.php' -print0 | xargs -0 -n1 php -l
fi
