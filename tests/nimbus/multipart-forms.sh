#!/usr/bin/env bash
# Multipart forms on PAM's real server, with Nimbus from this checkout
# (push-in/pam-team#535). The server streams a multipart/form-data body to
# disk and hands the request no raw body, which Nimbus' test client never
# reproduces, so this runs a `pam init --template web` project for real:
#
#   PAM_BIN=~/pam-team/tools/pam/bin/pam tests/nimbus/multipart-forms.sh
#   NIMBUS=packagist tests/nimbus/multipart-forms.sh   # the released Nimbus
#
# Checks, with a file uploaded next to the fields:
#   - the hidden `_token` of a multipart form passes CSRF (200, not 419);
#   - `_method=PUT` in a multipart form reaches the PUT route;
#   - a FormRequest and an Input validate the multipart fields (the file stays
#     in $_FILES).
# The last two send the token as X-CSRF-TOKEN, so each fails on its own point.
# Needs curl and network access for Composer. Exits 1 when a check fails.
set -euo pipefail

repo=$(cd "$(dirname "$0")/../.." && pwd)
pam_bin=${PAM_BIN:-pam}
nimbus=${NIMBUS:-checkout}
port=${PORT:-$((20000 + RANDOM % 20000))}
work=$(mktemp -d -t pam-multipart-forms.XXXXXXXX)
server=
cleanup() {
    if [ -n "$server" ]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    rm -rf -- "$work"
}
trap cleanup EXIT

(cd "$work" && "$pam_bin" init app --template web --no-interaction) > "$work/init.log" 2>&1 ||
    { tail -n 30 "$work/init.log"; exit 1; }
app=$work/app

if [ "$nimbus" = checkout ]; then
    # The committed and uncommitted files of packages/nimbus, without its dev vendor/,
    # installed as the next patch of the last release.
    mkdir -p "$work/nimbus"
    tar -C "$repo/packages/nimbus" --exclude=./vendor --exclude='./composer.local.*' -cf - . | tar -C "$work/nimbus" -xf -
    released=$(sed -n 's/^## \([0-9][0-9.]*\) .*/\1/p' "$repo/packages/nimbus/CHANGELOG.md" | head -n 1)
    version=${released%.*}.$((${released##*.} + 1))
    (cd "$app" &&
        "$pam_bin" composer config repositories.nimbus-checkout \
            "{\"type\":\"path\",\"url\":\"$work/nimbus\",\"options\":{\"symlink\":false,\"versions\":{\"pushinbr/nimbus\":\"$version\"}}}" &&
        "$pam_bin" composer require "pushinbr/nimbus:$version" --with-all-dependencies --no-interaction) \
        > "$work/composer.log" 2>&1 || { tail -n 30 "$work/composer.log"; exit 1; }
fi
installed=$(cd "$app" && "$pam_bin" composer show pushinbr/nimbus 2>/dev/null | sed -n 's/^versions *: *\** *//p')

cat > "$app/routes-multipart.php" <<'PHP'
<?php

declare(strict_types=1);

use Nimbus\Http\FormData;
use Nimbus\Validation\FormRequest;
use Nimbus\Validation\Input;
use Pam\Http\Request;
use Pam\Http\Response;

/** @var \Nimbus\RouteRegistrar $router */

$files = static fn (): array => array_map(static fn (array $file): array => [$file['name'], $file['size']], $_FILES);

$router->post('multipart/echo', static fn (Request $request, Response $response): Response => $response->json([
    'fields' => FormData::parse($request),
    'files' => $files(),
]));

$router->put('multipart/method', static fn (Request $request, Response $response): Response => $response->json([
    'method' => $request->method,
    'note' => FormData::field($request, 'note'),
]));

$router->post('multipart/validate', static function (Request $request, Response $response) use ($files): Response {
    $form = new class($request) extends FormRequest {
        public function rules(): array
        {
            return ['email' => ['required', 'string', 'email'], 'name' => ['required', 'string']];
        }
    };
    $input = new class($request) extends Input {
        public string $email;
        public string $name;
    };
    return $response->json(['formRequest' => $form->validated(), 'input' => $input->toArray(), 'files' => $files()]);
});
PHP
printf '\nrequire __DIR__ . %s;\n' "'/routes-multipart.php'" >> "$app/routes.php"

(cd "$app" && APP_ENV=local PAM_PORT=$port exec "$pam_bin" index.php) > "$work/server.log" 2>&1 &
server=$!
base=http://127.0.0.1:$port
for _ in $(seq 1 100); do
    curl -fsS -o /dev/null "$base/login" 2>/dev/null && break
    kill -0 "$server" 2>/dev/null || { cat "$work/server.log"; exit 1; }
    sleep 0.2
done

jar=$work/cookies
token=$(curl -fsS -c "$jar" -b "$jar" "$base/register" | sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' | head -n 1)
[ -n "$token" ] || { echo "no _token in GET /register" >&2; exit 1; }
printf 'PNG-BYTES-%.0s' $(seq 1 8) > "$work/avatar.png"

failed=0
# check NAME EXPECTED_STATUS EXPECTED_BODY_SUBSTRING CURL_ARGS...
check() {
    local name=$1 status=$2 needle=$3 code
    shift 3
    code=$(curl -sS -b "$jar" -c "$jar" -o "$work/body" -w '%{http_code}' "$@") || code=000
    if [ "$code" = "$status" ] && grep -qF -- "$needle" "$work/body"; then
        printf 'PASS %s (%s)\n' "$name" "$code"
    else
        printf 'FAIL %s: HTTP %s, expected %s with %s\n  %s\n' "$name" "$code" "$status" "$needle" "$(head -c 400 "$work/body")"
        failed=1
    fi
}

check 'multipart _token passes CSRF' 200 '"fields":{"_token":"'"$token"'","a":"b","tags":["x","y"]}' \
    -F "_token=$token" -F a=b -F 'tags[]=x' -F 'tags[]=y' -F "avatar=@$work/avatar.png" "$base/multipart/echo"
check 'multipart without _token is still refused' 419 '' \
    -F a=b -F "avatar=@$work/avatar.png" "$base/multipart/echo"
# The token goes in the header below, so each check fails on its own point.
check 'multipart _method=PUT reaches the PUT route' 200 '"method":"PUT","note":"hi"' \
    -H "x-csrf-token: $token" -F _method=PUT -F note=hi -F "avatar=@$work/avatar.png" "$base/multipart/method"
check 'FormRequest and Input validate multipart fields' 200 \
    '"formRequest":{"email":"ana@example.test","name":"Ana"},"input":{"email":"ana@example.test","name":"Ana"},"files":{"avatar":["avatar.png",80]}' \
    -H 'accept: application/json' -H "x-csrf-token: $token" -F email=ana@example.test -F name=Ana \
    -F "avatar=@$work/avatar.png" "$base/multipart/validate"
check 'a missing multipart field fails validation' 422 '"name"' \
    -H 'accept: application/json' -H "x-csrf-token: $token" -F email=ana@example.test "$base/multipart/validate"

printf 'pam: %s; nimbus: %s (%s)\n' "$("$pam_bin" --version)" "$installed" "$nimbus"
if [ "$failed" -ne 0 ]; then
    printf '\nserver log:\n'
    tail -n 30 "$work/server.log"
fi
exit "$failed"
