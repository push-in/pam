#!/usr/bin/env bash
# Builds the Laravel benchmark app once into DIR (default
# ~/.cache/pam-rustless-bench/laravel): Laravel 13 skeleton + pushinbr/pam-laravel,
# the overlay (controller, model, routes/api.php, pam.php), a throwaway SQLite
# file with 1000 rows, production .env, optimized autoloader and Laravel caches.
#   benchmarks/rustless/laravel/setup.sh [--octane] [DIR]
# --octane also installs laravel/octane (the app every stack of run.sh's `stacks`
# phase serves: PHP-FPM, Octane/FrankenPHP, Rust and C `pam`).
# Needs network on the first run (composer). Uses the host `php` for composer
# and artisan. Never touches any database but DIR/database/bench.sqlite.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd -P)
OCTANE=0
if [ "${1:-}" = --octane ]; then OCTANE=1; shift; fi
DIR=${1:-${BENCH_CACHE:-$HOME/.cache/pam-rustless-bench}/laravel}
if [ -f "$DIR/.bench-ready" ]; then
    echo "laravel app ready: $DIR"
    exit 0
fi
rm -rf "$DIR"
mkdir -p "$(dirname "$DIR")"
export COMPOSER_NO_INTERACTION=1
composer create-project --no-scripts --prefer-dist --quiet laravel/laravel:^13.0 "$DIR"
cd "$DIR"
composer require --no-scripts --quiet pushinbr/pam-laravel
if [ "$OCTANE" = 1 ]; then composer require --no-scripts --quiet laravel/octane; fi
cp -a "$HERE/overlay/." "$DIR/"
# Laravel 11+ skeletons register no API routes: add routes/api.php (prefix /api).
if ! grep -q "routes/api.php" bootstrap/app.php; then
    sed -i "s#web: __DIR__.'/../routes/web.php',#web: __DIR__.'/../routes/web.php',\n        api: __DIR__.'/../routes/api.php',#" bootstrap/app.php
fi
grep -q "routes/api.php" bootstrap/app.php || { echo "setup: could not register routes/api.php" >&2; exit 1; }
php "$HERE/seed.php" "$DIR/database/bench.sqlite"
cat > .env <<ENV
APP_NAME=PamBench
APP_ENV=production
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
APP_DEBUG=false
APP_URL=http://127.0.0.1
LOG_CHANNEL=stderr
LOG_LEVEL=error
DB_CONNECTION=sqlite
DB_DATABASE=$DIR/database/bench.sqlite
SESSION_DRIVER=array
CACHE_STORE=array
QUEUE_CONNECTION=sync
BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
ENV
composer install --no-dev --no-scripts --quiet --optimize-autoloader --classmap-authoritative
php artisan package:discover --ansi > /dev/null
php artisan config:cache > /dev/null
php artisan route:cache > /dev/null
php artisan event:cache > /dev/null
php artisan view:cache > /dev/null
php artisan route:list --path=api | grep -q 'api/db' || { echo "setup: api routes missing" >&2; exit 1; }
touch .bench-ready
echo "laravel app ready: $DIR"
