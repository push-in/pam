# pushinbr/nimbus-integrity

[Documentation](https://github.com/push-in/pam/blob/main/docs/nimbus/integridade.md)

Server-side verification of Play Integrity tokens (Android) and App Attest keys (iOS) for
Nimbus: one-time nonces, Google's `decodeIntegrityToken` with a verdict policy, App Attest
attestations and assertions with replay protection, and a route middleware.

The client side is the [`pushinbr/pam-native-integrity`](https://github.com/push-in/pam-native-integrity)
plugin. A token, an attestation or an assertion proves nothing until a server checks it: this
package is that check.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then add the package to a
Nimbus application:

```bash
pam composer require pushinbr/nimbus-integrity
```

Configure it in `.env`; the package's provider is discovered from Composer and binds what is
configured:

```dotenv
# Android: the application ID and a service account key of the Cloud project linked in the Play Console.
PLAY_INTEGRITY_PACKAGE=com.example.app
GOOGLE_APPLICATION_CREDENTIALS=/run/secrets/play-integrity.json
# iOS: TEAMID.bundle.id. Needs the application's database (ArcanoServiceProvider).
APP_ATTEST_APP_ID=ABCDE12345.com.example.app
```

For App Attest, the keys live in the `app_attest_keys` table.

Migrations need the application's database and migration directory, which come from the
`ArcanoServiceProvider` and its `migrations:` argument. A new application
(`pam init --template api`) registers neither: add it to `bootstrap/app.php`, before
`return $app;`. The connection is read from `DB_CONNECTION`, `DB_DATABASE` and the other
[database variables](https://github.com/push-in/pam/blob/main/docs/nimbus/banco.md):

```php
use Nimbus\Database\ArcanoServiceProvider;
use Nimbus\Database\DatabaseConfig;

$app->provider(new ArcanoServiceProvider(
    DatabaseConfig::fromEnvironment(),
    [], // the entity schema: none in a new application
    migrations: dirname(__DIR__) . '/database/migrations',
));
```

Then publish its migration into the application's migration directory and run it, once,
from a booted application (a setup script, or `pam exec bin/nimbus tinker`, which starts with
`$app`); commit the published file, and other environments only run `migrate()`:

```php
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\Integrity\AppAttestKeysMigration;

$migrations = $app->container()->get(ArcanoMigrationManager::class);
$migrations->publish('create_app_attest_keys', AppAttestKeysMigration::class);
$migrations->migrate();
```

The nonces need no setup on one server: under `pam start`, which runs one worker per CPU, they
live in a PAM shared table that every worker sees, so a nonce issued by one worker is spent on
any other. With several servers, bind a shared cache before boot, and the nonces go there:

```php
use Nimbus\Cache\Repository;
use Nimbus\Redis\RedisCacheStore;
use Nimbus\Redis\RedisPool;

$app->container()->instance(Repository::class, new Repository(new RedisCacheStore(RedisPool::fromEnvironment())));
```

Then give out nonces and protect routes:

```php
// routes.php
use Nimbus\Integrity\AppAttestVerifier;
use Nimbus\Integrity\IntegrityException;
use Nimbus\Integrity\IntegrityNonces;
use Pam\Http\Request;
use Pam\Http\Response;

// A one-time nonce for the app to put in the request it protects. Keep the throttle: each
// nonce takes room in the store and, on Android, a call from Google's daily quota (see Limits).
$router->post('integrity/nonce', fn (Request $request, Response $response, IntegrityNonces $nonces): Response
    => $response->json(['nonce' => $nonces->issue('payment')]))->throttle(10, 1);

// iOS, once per install: a challenge, then the attestation of the key that the app generated.
$router->post('integrity/app-attest/challenge', fn (Request $request, Response $response, IntegrityNonces $nonces): Response
    => $response->json(['challenge' => $nonces->issue('attest')]))->throttle(5, 1);
$router->post('integrity/app-attest', function (Request $request, Response $response, IntegrityNonces $nonces, AppAttestVerifier $appAttest): Response {
    $input = $request->json();
    $challenge = is_array($input) && is_string($input['challenge'] ?? null) ? $input['challenge'] : '';
    if (!$nonces->consume($challenge, 'attest')) {
        return $response->json(['error' => 'invalid challenge'], 401);
    }
    try {
        $appAttest->attest((string) ($input['keyId'] ?? ''), (string) ($input['attestation'] ?? ''), $challenge);
    } catch (IntegrityException) {
        return $response->json(['error' => 'attestation refused'], 401);
    }
    return $response->json(['attested' => true], 201);
})->throttle(5, 1);

// Only requests with a valid proof over their body reach the handler.
$router->post('payments', fn (Request $request, Response $response): Response
    => $response->json(['paid' => true]))->middleware('integrity:payment');
```

When the protected action needs a login, put the nonce route behind it too and bind the nonce
to the user: `integrity:<purpose>` after `auth()` spends it only for the same principal, and
the throttle counts per user instead of per IP.

```php
// Behind login
use Nimbus\Auth\AuthContext;
use Nimbus\Integrity\IntegrityNonces;
use Pam\Http\Request;
use Pam\Http\Response;

$router->post('integrity/nonce', fn (Request $request, Response $response, IntegrityNonces $nonces, AuthContext $auth): Response
    => $response->json(['nonce' => $nonces->issue('payment', $auth->principal->identifier())]))->auth()->throttle(10, 1);

$router->post('payments', fn (Request $request, Response $response): Response
    => $response->json(['paid' => true]))->auth()->middleware('integrity:payment');
```

Documentation: [docs/nimbus/integridade.md](https://github.com/push-in/pam/blob/main/docs/nimbus/integridade.md).

## The app side

With `pushinbr/pam-native-integrity`, the body holds the nonce, and the proof is made over the
exact body that is sent:

```php
use Pam\Integrity\Integrity;

$body = json_encode(['amount' => 1500, 'nonce' => $nonce]);
// Android: send the token as X-Integrity-Token.
Integrity::requestToken(base64_encode(hash('sha256', $body, true)));
// iOS: send the key ID as X-App-Attest-Key-Id and the assertion as X-App-Attest-Assertion.
Integrity::generateAssertion($keyId, hash('sha256', $body, true));
```

## What `integrity:<purpose>` checks

1. The request carries `X-Integrity-Token` (Android) or `X-App-Attest-Key-Id` and
   `X-App-Attest-Assertion` (iOS), for a verifier that is configured.
2. The body is JSON with a `nonce` issued for `<purpose>`, not expired (5 minutes,
   `INTEGRITY_NONCE_TTL`) and not used before. The nonce is spent before the proof is checked,
   so a request can be sent once; a refused request spends its nonce too.
3. Android: Google decodes the token, and the verdict must be for this package, for
   `requestHash = base64(SHA-256(body))`, at most 5 minutes old, `PLAY_RECOGNIZED` and
   `MEETS_DEVICE_INTEGRITY`. iOS: the assertion is signed by the stored key over the body,
   and its counter is above the stored one (the replay guard).

Anything else answers 401 (`problem+json`, without the reason). The reason
(`request_hash_mismatch`, `device_integrity_failed`, `counter_not_increased`...) goes to the
application's PSR-3 logger, with the purpose, the method and the path; never the token, the
assertion, the nonce or the body. An unreachable Google, or one that answers with an error, also
refuses: the check fails closed.

## Using the verifiers directly

```php
use Nimbus\Integrity\PlayIntegrityPolicy;
use Nimbus\Integrity\PlayIntegrityVerifier;

$verdict = $play->verify($token, base64_encode(hash('sha256', $body, true)));
$verdict->deviceRecognitionVerdict; // ['MEETS_BASIC_INTEGRITY', 'MEETS_DEVICE_INTEGRITY']
$verdict->payload;                  // the whole tokenPayloadExternal

// A stricter policy: hardware-backed devices, licensed installs, your signing certificate.
new PlayIntegrityPolicy(
    deviceLabels: ['MEETS_STRONG_INTEGRITY'],
    appLicensingVerdicts: ['LICENSED'],
    certificateSha256Digests: ['<base64url SHA-256 from the Play Console>'],
);
```

Bind your own `PlayIntegrityVerifier`, `AppAttestVerifier` (for another category policy, or an
`AppAttestKeyStore` of your own) or `IntegrityNonces` in the container before boot, and the
provider leaves it alone. Every refusal is an `IntegrityException` with a stable `$reason`; do
not show it to the client.

`APP_ATTEST_ENVIRONMENT=development` accepts development keys of Xcode builds instead of
production keys of App Store and TestFlight builds, never both at once. Devices before iOS 27
do not report how the app was signed; they are accepted in both.

## Limits

- Where the nonces live (`IntegrityServiceProvider::defaultNonceStore()`): the application's
  cache when the container has a `Repository` (or `Cache::useRepository()` set one that is not
  the per-worker `MemoryStore`); otherwise, under PAM, the shared table `nimbus_integrity_nonces`
  (`SharedTableIntegrityNonceStore`, `INTEGRITY_NONCE_TABLE_ROWS` rows, 65,536 by default),
  which every worker of the server sees and which empties when the server stops; otherwise a
  per-process memory store, with a warning in the error log in production. A per-worker cache
  refuses most valid requests with `invalid_nonce`: a nonce issued by one worker is unknown to
  the others.
- Nonces cost the server, so the routes that issue them are throttled above. A shared table
  full of unexpired nonces refuses to issue more (`issue()` throws) instead of dropping one a
  client is about to spend: without a limit, about 220 requests a second from anyone keep
  the 65,536 rows full within the 5-minute lifetime, and no user gets a nonce (in a
  shared cache, the same flood grows its memory instead). And every nonce lets a request reach
  Google: `integrity:<purpose>` spends the nonce and then asks Google to decode the token, so
  free nonces let anyone use up the Play Integrity quota, after which every Android request is
  refused until the quota resets. `throttle()` counts in the application's cache: without a
  shared one, each worker of `pam start` keeps its own count, so the limit is per IP (or per
  user, behind `auth()`) times the number of workers. Behind a proxy, set PAM's
  `PAM_TRUSTED_PROXIES`, or every client shares the proxy's address.
- A nonce issued with a binding is spent by `integrity:<purpose>` only for the principal whose
  identifier is the binding (the route needs `auth()` before it); `consume()` takes the binding
  directly.
- Play Integrity: 10,000 decodes a day per Cloud project by default. The access token of the
  service account is kept in memory per worker for its lifetime (an hour).
- App Attest: iPhone and iPad keys. The receipt for Apple's fraud metric is not checked (see
  [jewei/app-attest-php](https://github.com/jewei/app-attest-php#what-your-server-still-does)).
  On a device that does not report how the app was signed, a modified app can claim the
  validation category and the bundle version of the attestation: the category policy is a hint
  there, not a guarantee.

## Evaluated packages

Checked on Packagist on 2026-12-19 (downloads: total / last month). No advisory is known for
the packages used.

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `jewei/app-attest-php` | 4.0k / 1.6k | MIT | 1.0.1 (2026-11-27) | Used for App Attest: chain to the pinned Apple root, nonce, key ID, App ID, environment, validation category, signatures and counters, with Apple's 2024 and 2026 samples and real iOS 27 captures in its suite, and a test authority for integration tests. Only needs `ext-openssl`. Low adoption, so its source was read before use (no I/O besides its own root certificate file, no `exec`/`eval`/`unserialize`). |
| `oire/app-attest` | 822 / 521 | Apache-2.0 | 2.0.0 (2026-10-10) | Not used: requires `ext-gmp`, which PAM's runtime does not ship, and pulls `spomky-labs/cbor-php` with `brick/math`. |
| `google/auth` | 358M / 15.4M | Apache-2.0 | 1.56.1 (2026-12-16) | Not used: requires Guzzle and `firebase/php-jwt` for what is here one RS256 signature with `openssl_sign()` and one form POST through Nimbus's HTTP client (non-blocking in PAM). |
| `google/apiclient` | 245M / 9.0M | Apache-2.0 | 2.20.3 (2026-12-15) | Not used: `google/apiclient-services` brings thousands of generated classes for one JSON call (`decodeIntegrityToken`). |
| `psr/log` | 1.4B / 45.7M | MIT | 3.0.2 (2024-09-11) | Used for the logger interface of the middleware (PHP-FIG standard). |

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam) monorepo
(`packages/nimbus-integrity`); `push-in/nimbus-integrity` is a read-only split. Its tests share
the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-integrity
```

## License

Apache-2.0. See [LICENSE](LICENSE). The App Attest test vector in
`tests/Integrity/fixtures/app-attest-ios27.json` comes from `jewei/app-attest-php` (MIT, see
`tests/Integrity/fixtures/LICENSE-app-attest-ios27`).
