#!/usr/bin/env bash
# A social login does not stall the PAM worker while the provider answers
# (push-in/pam-team#433), with nimbus-socialite from this checkout.
#
# league/oauth2-client talks to the provider with Guzzle, which blocks the whole
# worker inside PAM. With `OAuthHttpHandler::client()` as the provider's
# `httpClient`, the code exchange goes through PAM's client and suspends only the
# login request. This runs a `pam init --template api` project for real, one worker,
# against a local provider whose token endpoint answers after 2 seconds:
#
#   PAM_BIN=~/pam-team/tools/pam/bin/pam tests/nimbus/social-login-nonblocking.sh
#   CLIENT=guzzle tests/nimbus/social-login-nonblocking.sh   # the provider's own Guzzle client
#
# Checks:
#   - GET /api/ping sent 0.3 s after the callback answers in less than 200 ms while
#     the callback waits on the provider (with CLIENT=guzzle it waits for the callback,
#     and the script fails on that check: the counter-proof);
#   - the callback then answers 200 with the user the provider returned, after the
#     PKCE verifier reached the provider.
# Needs python3, curl and network access for Composer. Exits 1 when a check fails.
set -euo pipefail

repo=$(cd "$(dirname "$0")/../.." && pwd)
pam_bin=${PAM_BIN:-pam}
client=${CLIENT:-nimbus}
port=${PORT:-$((20000 + RANDOM % 20000))}
provider_port=$((port + 1))
work=$(mktemp -d -t pam-social-login.XXXXXXXX)
server=
provider=
cleanup() {
    for pid in $server $provider; do
        kill "$pid" 2>/dev/null || true
        wait "$pid" 2>/dev/null || true
    done
    rm -rf -- "$work"
}
trap cleanup EXIT

# The provider: the token endpoint takes 2 s and checks the PKCE verifier against
# the challenge of the authorization URL; the profile endpoint answers at once.
cat > "$work/provider.py" <<'PY'
import base64, hashlib, json, sys, time, urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

challenges = {}

class Provider(BaseHTTPRequestHandler):
    def answer(self, status, body):
        data = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("content-type", "application/json")
        self.send_header("content-length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_POST(self):
        form = urllib.parse.parse_qs(self.rfile.read(int(self.headers.get("content-length", 0))).decode())
        if self.path == "/challenge":
            challenges[form["code"][0]] = form["challenge"][0]
            return self.answer(200, {})
        time.sleep(2)
        verifier = form.get("code_verifier", [""])[0]
        digest = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()
        if challenges.get(form.get("code", [""])[0]) != digest:
            return self.answer(400, {"error": "invalid_grant"})
        self.answer(200, {"access_token": "provider-token", "token_type": "bearer"})

    def do_GET(self):
        ok = self.headers.get("authorization") == "Bearer provider-token"
        self.answer(200 if ok else 401, {"id": 42, "email": "ada@example.test"} if ok else {"error": "invalid_token"})

    def log_message(self, *args):
        pass

ThreadingHTTPServer(("127.0.0.1", int(sys.argv[1])), Provider).serve_forever()
PY
python3 -I "$work/provider.py" "$provider_port" &
provider=$!

(cd "$work" && "$pam_bin" init app --template api --no-interaction) > "$work/init.log" 2>&1 ||
    { tail -n 30 "$work/init.log"; exit 1; }
app=$work/app

# The committed and uncommitted files of packages/nimbus-socialite, without its
# dev vendor/, installed as the next patch of the last release.
mkdir -p "$work/socialite"
tar -C "$repo/packages/nimbus-socialite" --exclude=./vendor --exclude='./composer.local.*' --exclude=./.build \
    -cf - . | tar -C "$work/socialite" -xf -
released=$(sed -n 's/^## \([0-9][0-9.]*\) .*/\1/p' "$repo/packages/nimbus-socialite/CHANGELOG.md" | head -n 1)
version=${released%.*}.$((${released##*.} + 1))
(cd "$app" &&
    "$pam_bin" composer config repositories.socialite-checkout \
        "{\"type\":\"path\",\"url\":\"$work/socialite\",\"options\":{\"symlink\":false,\"versions\":{\"pushinbr/nimbus-socialite\":\"$version\"}}}" &&
    "$pam_bin" composer require "pushinbr/nimbus-socialite:$version" --with-all-dependencies --no-interaction) \
    > "$work/composer.log" 2>&1 || { tail -n 30 "$work/composer.log"; exit 1; }

cat > "$app/routes-social.php" <<PHP
<?php

declare(strict_types=1);

use League\OAuth2\Client\Provider\GenericProvider;
use Nimbus\Auth\LoginTokenIssuer;
use Nimbus\Auth\OAuth\MemoryOAuthStateStore;
use Nimbus\Auth\OAuth\OAuthHttpHandler;
use Nimbus\Auth\OAuth\SocialIdentity;
use Nimbus\Auth\OAuth\SocialLogin;
use Nimbus\Auth\OAuth\SocialUserResolver;
use Pam\Http\Request;
use Pam\Http\Response;

/** @var \Nimbus\RouteRegistrar \$router */

\$provider = new GenericProvider([
    'clientId' => 'client',
    'clientSecret' => 'secret',
    'redirectUri' => 'http://127.0.0.1:$port/social/callback',
    'urlAuthorize' => 'http://127.0.0.1:$provider_port/authorize',
    'urlAccessToken' => 'http://127.0.0.1:$provider_port/token',
    'urlResourceOwnerDetails' => 'http://127.0.0.1:$provider_port/user',
], '$client' === 'guzzle' ? [] : ['httpClient' => OAuthHttpHandler::client(['timeout' => 10])]);
\$social = new SocialLogin(
    ['local' => \$provider],
    new MemoryOAuthStateStore(),
    new class implements SocialUserResolver {
        public function resolve(SocialIdentity \$identity): string
        {
            return 'user-' . \$identity->id;
        }
    },
    new class implements LoginTokenIssuer {
        public function issueLoginToken(string \$subject, array \$abilities = ['*']): array
        {
            return ['subject' => \$subject];
        }
    },
);

\$router->get('social/start', static function (Request \$request, Response \$response) use (\$social): Response {
    \$start = \$social->authorizationUrl('local');
    parse_str((string) parse_url(\$start['authorization_url'], PHP_URL_QUERY), \$query);
    return \$response->json(['state' => \$start['state'], 'challenge' => \$query['code_challenge']]);
});
\$router->get('social/callback', static fn (Request \$request, Response \$response): Response => \$response->json(
    \$social->callback('local', (string) (\$request->query()['state'] ?? ''), (string) (\$request->query()['code'] ?? '')),
));
PHP
printf '\nrequire __DIR__ . %s;\n' "'/routes-social.php'" >> "$app/routes.php"

(cd "$app" && PAM_PORT=$port exec "$pam_bin" index.php) > "$work/server.log" 2>&1 &
server=$!
base=http://127.0.0.1:$port
for _ in $(seq 1 100); do
    curl -fsS -o /dev/null "$base/api/ping" 2>/dev/null && break
    kill -0 "$server" 2>/dev/null || { cat "$work/server.log"; exit 1; }
    sleep 0.2
done

start=$(curl -fsS "$base/social/start")
state=$(printf '%s' "$start" | python3 -I -c 'import json, sys; print(json.load(sys.stdin)["state"])')
challenge=$(printf '%s' "$start" | python3 -I -c 'import json, sys; print(json.load(sys.stdin)["challenge"])')
curl -fsS -o /dev/null -d code=the-code -d "challenge=$challenge" "http://127.0.0.1:$provider_port/challenge"

curl -sS -o "$work/callback.json" -w '%{http_code} %{time_total}\n' \
    "$base/social/callback?state=$state&code=the-code" > "$work/callback.out" &
callback=$!
sleep 0.3
ping=$(curl -sS -o /dev/null -w '%{http_code} %{time_total}' "$base/api/ping")
wait "$callback"
read -r callback_status callback_time < "$work/callback.out"
read -r ping_status ping_time <<< "$ping"

failed=0
if [ "$ping_status" = 200 ] && python3 -I -c "import sys; sys.exit(0 if float('$ping_time') < 0.2 else 1)"; then
    printf 'PASS /api/ping during the callback: %s in %ss\n' "$ping_status" "$ping_time"
else
    printf 'FAIL /api/ping during the callback: %s in %ss (expected 200 in less than 0.2 s)\n' "$ping_status" "$ping_time"
    failed=1
fi
if [ "$callback_status" = 200 ] && grep -qF '"subject":"user-42"' "$work/callback.json"; then
    printf 'PASS callback after the 2 s provider: %s in %ss, %s\n' "$callback_status" "$callback_time" "$(cat "$work/callback.json")"
else
    printf 'FAIL callback: %s in %ss, %s\n' "$callback_status" "$callback_time" "$(head -c 400 "$work/callback.json")"
    failed=1
fi

printf 'pam: %s; client: %s; nimbus-socialite: %s (checkout)\n' "$("$pam_bin" --version)" "$client" "$version"
if [ "$failed" -ne 0 ]; then
    printf '\nserver log:\n'
    tail -n 30 "$work/server.log"
fi
exit "$failed"
