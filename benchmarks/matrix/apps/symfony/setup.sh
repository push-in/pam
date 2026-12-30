#!/usr/bin/env bash
# Symfony in production mode, as its deployment guide says: the locked
# dependencies without dev ones, an authoritative class map, a warm cache.
# APP_ENV=prod comes from composer.json (extra.runtime.env).
#
# SYMFONY_RUNTIME_SRC: a symfony/runtime checkout (src/Symfony/Component/Runtime
# of a symfony/symfony branch) that replaces the locked one for every server,
# before the class map is built; SYMFONY_PAM=runner serves PAM with its
# PamWorkerRunner (pam.php).
set -euo pipefail
cd "$(dirname "$0")"
php=${PHP_BIN:-pam}
if [ -n "${COMPOSER_BIN:-}" ]; then composer=("$COMPOSER_BIN"); else composer=("$php" composer); fi
"${composer[@]}" install --no-dev --no-interaction --no-progress --classmap-authoritative -q
if [ -n "${SYMFONY_RUNTIME_SRC:-}" ]; then
    [ -f "$SYMFONY_RUNTIME_SRC/Runner/PamWorkerRunner.php" ] \
        || { echo "setup.sh: SYMFONY_RUNTIME_SRC=$SYMFONY_RUNTIME_SRC has no Runner/PamWorkerRunner.php" >&2; exit 1; }
    rm -rf vendor/symfony/runtime
    mkdir vendor/symfony/runtime
    tar -C "$SYMFONY_RUNTIME_SRC" --exclude=./Tests -cf - . | tar -C vendor/symfony/runtime -xf -
    "${composer[@]}" dump-autoload --no-dev --no-interaction --classmap-authoritative -q
fi
rm -rf var
"$php" bin/warmup.php >/dev/null
mkdir -p var/sessions
