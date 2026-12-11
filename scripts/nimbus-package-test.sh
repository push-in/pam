#!/usr/bin/env bash
# Tests one Composer package of packages/ against the monorepo versions of the others,
# as the PHP packages workflow does: path repository over packages/*, offered at the
# first released version of each CHANGELOG.md, then tests and PHPStan at level max.
#
# Usage: scripts/nimbus-package-test.sh <package directory> [--no-analyse] [phpunit args...]
# PHPStan comes from PHPSTAN_BIN, or from packages/nimbus/vendor (installed on first use).
# The manifest is copied to composer.local.json, so composer.json stays untouched.
set -euo pipefail

repository_root=$(cd "$(dirname "$0")/.." && pwd)
package=${1:?usage: $0 <package directory under packages/> [--no-analyse] [phpunit args...]}
shift
analyse=1
if [ "${1:-}" = --no-analyse ]; then
    analyse=0
    shift
fi
directory="${repository_root}/packages/${package}"
test -f "${directory}/composer.json" || { echo "No composer.json in packages/${package}" >&2; exit 2; }
cd "${directory}"

python3 - <<'EOF'
import json, pathlib, re
root = pathlib.Path("..")
versions = {}
for manifest in sorted(root.glob("*/composer.json")):
    changelog = manifest.parent / "CHANGELOG.md"
    if not changelog.is_file():
        continue
    match = re.search(r"^## \[?v?(\d+\.\d+\.\d+)", changelog.read_text(), re.M)
    if match:
        versions[json.loads(manifest.read_text())["name"]] = match.group(1)
manifest = json.loads(pathlib.Path("composer.json").read_text())
manifest["repositories"] = [{"type": "path", "url": "../*", "options": {"symlink": True, "versions": versions}}]
pathlib.Path("composer.local.json").write_text(json.dumps(manifest, indent=4) + "\n")
EOF

export COMPOSER=composer.local.json
composer update --no-interaction --no-progress --quiet
if [ -f phpunit.xml ]; then
    vendor/bin/phpunit --configuration=phpunit.xml "$@"
fi
if [ "${analyse}" = 1 ] && [ -d src ]; then
    phpstan="${PHPSTAN_BIN:-${repository_root}/packages/nimbus/vendor/bin/phpstan}"
    if [ -z "${PHPSTAN_BIN:-}" ] && [ ! -x "${phpstan}" ]; then
        # A fresh clone has no packages/nimbus/vendor: take PHPStan from the core's lock.
        echo "Installing packages/nimbus (dev) for PHPStan..." >&2
        COMPOSER=composer.json composer install --working-dir="${repository_root}/packages/nimbus" \
            --no-interaction --no-progress --quiet
    fi
    config=$(mktemp --suffix=.neon)
    trap 'rm -f "${config}"' EXIT
    cat >"${config}" <<EOF
parameters:
  level: max
  paths:
    - ${directory}/src
  scanDirectories:
    - ${repository_root}/runtime
  excludePaths:
    analyseAndScan:
      - ${repository_root}/runtime/android (?)
  tmpDir: ${directory}/.build/phpstan
EOF
    "${phpstan}" analyse --configuration="${config}" --autoload-file=vendor/autoload.php --no-progress --memory-limit=1G
fi
