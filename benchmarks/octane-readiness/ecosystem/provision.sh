#!/usr/bin/env bash
# Stage 3 app: Laravel 12 + Octane + Livewire 3 + Inertia (Vue) + Filament 4 +
# Sanctum + Horizon + Reverb + queues + scheduler + storage + mail(log).
source "$(dirname "$0")/../lib.sh"
APP="${ECO_APP:-$WORK_DIR/eco}"
if [ -f "$APP/.readiness-provisioned" ]; then exit 0; fi
# Each step writes to this log, not to the job's output; when one fails, its
# end goes to stderr, so the job says which step broke and why.
PROVISION_LOG="$WORK_DIR/eco-provision.log"
: > "$PROVISION_LOG"
quiet() { "$@" >>"$PROVISION_LOG" 2>&1; }
report_failure() {
    local status=$?
    if [ "$status" -ne 0 ]; then
        printf 'ecosystem provisioning failed (exit %d); last lines of %s:\n' "$status" "$PROVISION_LOG" >&2
        tail -n 80 "$PROVISION_LOG" >&2
    fi
}
trap report_failure EXIT
rm -rf "$APP"
log "creating ecosystem app in $APP"
quiet "$PAM" composer create-project --no-interaction --prefer-dist "laravel/laravel:^12.0" "$APP"
cd "$APP"
# predis 3.8.1 is the first release without a known advisory (PKSA-2579-w4mt-p2q2,
# RESP3 set parsing, affects <3.8.1; PKSA-rsrk-k4fb-2km5, <3.7.0): require at least
# that one, so Composer's advisory blocking never needs an ignore for it.
quiet "$PAM" composer config repositories.pam-octane \
    "{\"type\":\"path\",\"url\":\"$PACKAGE_DIR\",\"options\":{\"symlink\":false,\"versions\":{\"pushinbr/pam-octane\":\"$PACKAGE_VERSION\"}}}"
# PKSA-fzw3-cjhk-3239 (openspout >=3.4.0,<=5.16.0: memory exhaustion reading a
# crafted ODS/XLSX file) covers every openspout 4.x, and filament/actions 4.x
# and 5.x require openspout ^4.23, so no constraint avoids it. Ignored by ID,
# in this disposable app only: it never reads a spreadsheet (no Filament
# import). Drop the ignore once Filament allows openspout >=5.16.1.
quiet "$PAM" composer config --json policy.advisories.ignore-id \
    '{"PKSA-fzw3-cjhk-3239":"openspout spreadsheet reader DoS; the readiness app reads no spreadsheet"}'
quiet "$PAM" composer require --no-interaction -W laravel/octane "pushinbr/pam-octane:$PACKAGE_VERSION" \
    'livewire/livewire:^3' 'inertiajs/inertia-laravel:^2' 'filament/filament:^4' 'laravel/sanctum:^4' \
    'laravel/horizon:^5' 'laravel/reverb:^1' 'predis/predis:^3.8.1'
cat >> .env <<'ENV'
REVERB_APP_ID=100001
REVERB_APP_KEY=readinesskey
REVERB_APP_SECRET=readinesssecret
REVERB_HOST=127.0.0.1
REVERB_PORT=8390
REVERB_SCHEME=http
REVERB_SERVER_PORT=8390
VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="${REVERB_HOST}"
VITE_REVERB_PORT="${REVERB_PORT}"
VITE_REVERB_SCHEME="${REVERB_SCHEME}"
ENV
sed -i 's/^BROADCAST_CONNECTION=.*/BROADCAST_CONNECTION=reverb/; s/^REDIS_CLIENT=.*/REDIS_CLIENT=predis/; s/^REDIS_PORT=.*/REDIS_PORT=6390/; s/^QUEUE_CONNECTION=.*/QUEUE_CONNECTION=redis/; s/^SESSION_DRIVER=.*/SESSION_DRIVER=file/; s/^CACHE_STORE=.*/CACHE_STORE=redis/; s/^MAIL_MAILER=.*/MAIL_MAILER=log/; s#^APP_URL=.*#APP_URL=http://127.0.0.1:8300#' .env
grep -q '^BROADCAST_CONNECTION' .env || echo 'BROADCAST_CONNECTION=reverb' >> .env
quiet "$PAM" artisan filament:install --panels --no-interaction || true
quiet "$PAM" artisan horizon:install
quiet "$PAM" artisan vendor:publish --provider='Laravel\Sanctum\SanctumServiceProvider'
quiet "$PAM" artisan vendor:publish --tag=reverb-config
quiet "$PAM" artisan install:broadcasting --reverb --without-node --no-interaction || true
quiet "$PAM" artisan vendor:publish --tag=laravel-mail || true
cp -R "$READINESS_DIR/ecosystem/overlay/." .
python3 - <<'PY'
import re
p = "bootstrap/app.php"
s = open(p).read()
s = s.replace("health: '/up',", "health: '/up',\n        then: fn () => \\Illuminate\\Support\\Facades\\Route::group([], base_path('routes/eco.php')),")
s = s.replace("->withMiddleware(function (Middleware $middleware): void {",
              "->withMiddleware(function (Middleware $middleware): void {\n        $middleware->web(append: [\\Inertia\\Middleware::class]);\n        $middleware->trustProxies(at: '*');")
open(p, "w").write(s)
web = "routes/web.php"
open(web, "w").write("<?php\n")
console = open("routes/console.php").read()
console += "\n\\Illuminate\\Support\\Facades\\Schedule::call(fn () => \\Illuminate\\Support\\Facades\\Cache::put('readiness-schedule', now()->toIso8601String(), 600))->everyMinute();\n"
open("routes/console.php", "w").write(console)
user = open("app/Models/User.php").read()
if "HasApiTokens" not in user:
    user = user.replace("use HasFactory, Notifiable;", "use HasFactory, Notifiable, \\Laravel\\Sanctum\\HasApiTokens;")
    open("app/Models/User.php", "w").write(user)
PY
touch database/database.sqlite
quiet "$PAM" artisan migrate --force
quiet "$PAM" artisan storage:link || true
quiet "$PAM" artisan tinker --execute='App\Models\User::firstOrCreate(["email"=>"admin@example.test"],["name"=>"Admin","password"=>bcrypt("password")]);'
quiet npm install --silent --no-audit --no-fund vue@3 @inertiajs/vue3@2 @vitejs/plugin-vue laravel-echo pusher-js
python3 - <<'PY'
p = "vite.config.js"
s = open(p).read()
if "plugin-vue" not in s:
    s = "import vue from '@vitejs/plugin-vue';\n" + s
    s = s.replace("plugins: [", "plugins: [\n        vue(),", 1)
    s = s.replace("input: ['resources/css/app.css', 'resources/js/app.js']", "input: ['resources/js/app.js']")
open(p, "w").write(s)
PY
quiet npx vite build
quiet "$PAM" artisan filament:assets || true
quiet "$PAM" artisan livewire:publish --assets || true
touch .readiness-provisioned
log "ecosystem app ready"
