# pushinbr/nimbus-2fa

TOTP, recovery codes and passkeys (WebAuthn) for Nimbus logins.

TOTP through spomky-labs/otphp (secrets encrypted with the application key, codes accepted
once per time step, constant-time comparison), single-use hashed recovery codes, a lockout
after repeated wrong codes, passkeys through web-auth/webauthn-lib (optional), and the
login challenge: `TwoFactorLogin` wraps the application's token issuer and `TwoFactorRoutes`
adds the `/two-factor` routes under the account routes.

## Start here

Install PAM first (`curl -fsSL https://pamphp.com/install | sh`), then
add the package to a Nimbus application (Nimbus 0.8.16 or later):

```bash
pam composer require pushinbr/nimbus-2fa
```

The package stores its data in tables that ship as migrations (`two_factor_credentials`,
`two_factor_challenges`, `webauthn_credentials`); without them the first login fails with
`no such table: two_factor_credentials`.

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

Then publish
the migrations into the application's migration directory and run them, once, from a booted
application (a setup script, or `pam exec bin/nimbus tinker`, which starts with `$app`):

```php
use Nimbus\Database\ArcanoMigrationManager;
use Nimbus\TwoFactor\TwoFactorLockCountMigration;
use Nimbus\TwoFactor\TwoFactorTablesMigration;
use Nimbus\TwoFactor\WebauthnCredentialKindMigration;

$migrations = $app->container()->get(ArcanoMigrationManager::class);
$migrations->publish('create_two_factor_tables', TwoFactorTablesMigration::class);
$migrations->publish('add_webauthn_credential_kind', WebauthnCredentialKindMigration::class);
$migrations->publish('add_two_factor_lock_count', TwoFactorLockCountMigration::class);
$migrations->migrate();
```

`publish()` writes each migration to the directory once (`null` when it is already there):
commit the files, and other environments only run `migrate()`. An application that already
has the 0.8.4 tables publishes `add_webauthn_credential_kind` alone: it adds
`webauthn_credentials.kind`, which restore keys require. One that already has the 0.8.7
tables publishes `add_two_factor_lock_count` alone: it adds `two_factor_credentials.lock_count`,
which makes each lock in a row last longer (see "Wrong codes" below). Until it runs, every
lock lasts 15 minutes, as in 0.8.7.

Register the provider in `bootstrap/app.php`, after the `ArcanoServiceProvider` and your
`TokenPairIssuer` (`$pairs`). `APP_KEY` must be set: it encrypts the TOTP secrets.

```php
// bootstrap/app.php
use Nimbus\TwoFactor\TwoFactorAppProvider;

$app->provider(new TwoFactorAppProvider($pairs));
```

At boot it builds the `TwoFactorLogin` around `$pairs`, binds it in the container, and registers
the `/auth/two-factor/...` routes (login challenge, TOTP, recovery codes, passkeys, step-up)
with the account throttle of `AuthRoutes`. Your login route takes it as a parameter and issues
through it once the password checks out:

```php
// routes.php
$router->post('auth/login', function (Request $request, Response $response, TwoFactorLogin $login): Response {
    // ... check the password of $user
    return $response->header('cache-control', 'no-store')
        ->json($login->issueLoginToken('user:' . $user->id, ['orders:read']));
});
```

A subject without a second factor gets its tokens; one with a factor gets a `challenge_token`
to send to `POST /auth/two-factor/challenge` (or the passkey routes). Either answer carries a
token, so keep it out of every cache with `Cache-Control: no-store`; the package's own login
routes already answer that way. To change the challenge
lifetime or attempts, or to share one `AuthRoutes` with other account routes, write your own
provider: the documentation shows it. The wiring has to run in a provider's `boot()`. In
`bootstrap/app.php`, `TwoFactor` is not bound yet, and after `$app->boot()` routes are frozen.

For a subject that already has a second factor, adding or removing a passkey and starting TOTP
need a current factor in the request: a TOTP `code`, a `recovery_code` or a `step_up_token`
from `POST /two-factor/step-up` (a passkey assertion, single use, bound to the action, 5
minutes). A stolen access token alone cannot remove the last factor or add another one.

The package refuses the releases of its libraries with published security advisories
(Composer `conflict`): use `spomky-labs/otphp` 11.4.5 or 11.5.2 and later, and for passkeys
`web-auth/webauthn-lib` 5.3.18 or later with `spomky-labs/cbor-php` 3.4.3 or later (3.3.5 on
the 3.3 line). When Composer reports the conflict for a lock that holds an older one, update
it first: `pam composer update web-auth/webauthn-lib -W` (it brings `cbor-php` along);
otphp, a dependency of this package, follows `pam composer require pushinbr/nimbus-2fa -W`.

Documentation: [docs/nimbus/dois-fatores.md](https://github.com/push-in/pam/blob/main/docs/nimbus/dois-fatores.md).

## Wrong codes

Ten wrong TOTP or recovery codes in a row lock the subject, across workers. The first lock
lasts 15 minutes, and each further lock in a row twice as long (30 minutes, 1 hour, ...), up to
24 hours. Only a right code ends the series. So someone who knows the password gets at most 70
codes checked in the first day and 10 a day after that (about 1% chance in a year with the
default one-step drift window), instead of 960 a day, every day. While a subject is locked, its
TOTP and recovery codes are not checked; passkeys still sign in.

A lock means that someone who knows the password is guessing codes. Pass `onLocked` to tell the
owner, so they change the password. It runs once per lock, after the lock is stored, with the
subject, the end of the lock (Unix seconds) and the number of locks in the series; its
exceptions are not caught. Bind your own `TwoFactor` in a provider's `register()`, and the
package provider keeps it:

```php
use Nimbus\Database\ArcanoDatabaseProvider;
use Nimbus\Security\Crypt;
use Nimbus\TwoFactor\TwoFactor;
use Nimbus\TwoFactor\TwoFactorStore;

$app->container()->singleton(TwoFactor::class, static fn ($container): TwoFactor => new TwoFactor(
    new TwoFactorStore($container->get(ArcanoDatabaseProvider::class)),
    Crypt::fromEnvironment(),
    'Acme',
    maxFailures: 10,          // wrong codes before a lock
    lockSeconds: 900,         // the first lock
    maxLockSeconds: 86_400,   // the longest lock
    onLocked: static function (string $subject, int $lockedUntil, int $lockCount) use ($container): void {
        // e.g. queue an e-mail to the owner of $subject: "someone is trying to sign in to your account"
    },
));
```

## Evaluated packages

Checked on Packagist on 2026-12-02 (downloads: total / last month).

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `spomky-labs/otphp` | 61.9M / 3.2M | MIT | 11.5.1 (2026-11-07) | Used for TOTP (secret generation, `otpauth://` URI, codes per time step). Takes a PSR-20 clock, which the replay check and the tests need. |
| `pragmarx/google2fa` | 150M / 16.9M | MIT | 9.1.0 (2026-08-15) | Not used: equivalent TOTP, but no PSR clock and no per-step code API; otphp covers the same with fewer workarounds. |
| `scheb/2fa-totp` | 5.0M / 546k | MIT | 8.9.0 (2026-11-28) | Not usable: requires `scheb/2fa-bundle` (Symfony bundle); it wraps otphp itself. |
| `web-auth/webauthn-lib` | 42.9M / 10.4M | MIT | 5.3.17 (2026-11-23) | Used (suggested) for passkeys: attestation and assertion ceremonies, COSE keys, counters, backup flags. |
| `lbuchs/webauthn` | 3.0M / 745k | MIT | 2.2.0 (2024-07-04) | Not used: no release since 2024 and a smaller verification surface. |
| `bacon/bacon-qr-code` | 246M / 19.5M | BSD-2-Clause | 3.1.1 (2026-04-05) | Used (suggested) for the SVG QR code of the enrollment URI. |

## Development

The package is developed in the [push-in/pam](https://github.com/push-in/pam)
monorepo (`packages/nimbus-2fa`); `push-in/nimbus-2fa` is a read-only split. Its
tests share the runtime stubs and fixtures of `packages/nimbus/tests`:

```bash
scripts/nimbus-package-test.sh nimbus-2fa
```

## License

Apache-2.0. See [LICENSE](LICENSE).
