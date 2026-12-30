#!/usr/bin/env bash
# Laravel in production mode, as its deployment guide says: the locked
# dependencies without dev ones, an authoritative class map, and the config,
# routes and views cached (`php artisan optimize`), with server.env's values.
set -euo pipefail
cd "$(dirname "$0")"
php=${PHP_BIN:-pam}
if [ -n "${COMPOSER_BIN:-}" ]; then composer=("$COMPOSER_BIN"); else composer=("$php" composer); fi
set -a
# shellcheck source=server.env
. ./server.env
set +a
mkdir -p bootstrap/cache storage/framework/{cache/data,sessions,views} storage/logs
"${composer[@]}" install --no-dev --no-interaction --no-progress --classmap-authoritative -q
"$php" artisan optimize:clear -q
"$php" artisan optimize -q
