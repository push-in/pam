#!/usr/bin/env bash
# The locked dependencies without dev ones and an authoritative class map;
# CI_ENVIRONMENT=production comes from server.env.
set -euo pipefail
cd "$(dirname "$0")"
php=${PHP_BIN:-pam}
if [ -n "${COMPOSER_BIN:-}" ]; then composer=("$COMPOSER_BIN"); else composer=("$php" composer); fi
"${composer[@]}" install --no-dev --no-interaction --no-progress --classmap-authoritative -q
mkdir -p writable/cache writable/logs writable/session writable/uploads
