#!/usr/bin/env bash
# The locked dependencies without dev ones and an authoritative class map, with
# the worker-runtime changes proposed to Leaf applied to vendor/ for every
# server (pam-leaf needs App::handleWorkerRequest(); PHP-FPM and FrankenPHP run
# the same patched code), until a Leaf release has them:
# - patches/leaf-worker-runtimes.patch: leafsphp/leaf#344, v5.2.0 to its head;
# - patches/leaf-session-worker-reset.patch: the leafs/session change pam-leaf
#   tests with (a session closed with close() opens again on the next request).
set -euo pipefail
cd "$(dirname "$0")"
php=${PHP_BIN:-pam}
if [ -n "${COMPOSER_BIN:-}" ]; then composer=("$COMPOSER_BIN"); else composer=("$php" composer); fi
"${composer[@]}" install --no-dev --no-interaction --no-progress --classmap-authoritative -q
apply() { # package marker patch
    grep -rqF "$2" "vendor/$1/src" && return 0
    patch --batch --forward --silent -d "vendor/$1" -p1 <"patches/$3"
    grep -rqF "$2" "vendor/$1/src"
}
apply leafs/leaf 'function handleWorkerRequest' leaf-worker-runtimes.patch
apply leafs/session 'function resetRequestState' leaf-session-worker-reset.patch
"${composer[@]}" dump-autoload --no-dev --no-interaction --classmap-authoritative -q
mkdir -p sessions
