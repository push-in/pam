# Changelog

All notable changes to `pushinbr/nimbus-2fa` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.9 - 2026-12-30

### Security

- `composer.json` conflicts with `spomky-labs/pki-framework` `<1.6.5`. PKSA-5fcg-ymjr-sx1z
  (X.509 name constraints not bound) affects `>=1.6.2,<1.6.5`, and every older release has
  open advisories too (name constraints never enforced before 1.6.2, twelve more fixed in
  1.6.4); 1.6.5 and 1.7.0 are fixed. The library reaches an app through
  `web-auth/webauthn-lib`, which `Passkeys` uses. `Passkeys` asks for no attestation and
  registers no attestation statement support, so it does not run the vulnerable code; an app
  that also uses `webauthn-lib` directly with `packed` or `tpm` attestation would. Composer
  now refuses the vulnerable versions, as it already does for `cbor-php`, `otphp` and
  `webauthn-lib`.
- The login routes of `TwoFactorRoutes` (`/two-factor/challenge`, `/two-factor/passkey/options`
  and `/two-factor/passkey`) answer `Cache-Control: no-store` and `Pragma: no-cache`, like the
  management routes that return secrets, as RFC 6749 section 5.1 requires of token responses
  (CWE-525).

### Fixed

- "Start here" shows how to register `ArcanoServiceProvider` with `migrations:` in
  `bootstrap/app.php` before publishing the migrations. A new `pam init --template api`
  application registers neither, and the README only said "With the `ArcanoServiceProvider`
  registered".

## 0.8.8 - 2026-12-23

### Security

- Locks of a subject no longer renew forever with the same length (CWE-307). Ten wrong codes
  locked the subject for 15 minutes and reset the count, so someone who knew the password got
  10 more guesses every 15 minutes: 960 a day, about 65% chance to pass the second factor in a
  year. Each lock in a row now lasts twice as long as the one before, up to `$maxLockSeconds`
  (24 hours by default), and only a right code ends the series: at most 70 codes are checked
  in the first day and 10 a day after that. The series is stored in
  `two_factor_credentials.lock_count`: publish and run the new `add_two_factor_lock_count`
  migration (`TwoFactorLockCountMigration`). Until it runs, every lock lasts `$lockSeconds`,
  as before.

### Added

- `TwoFactor` takes `maxLockSeconds` (the longest lock, `86_400` by default; at least
  `lockSeconds`) and `onLocked`, a `Closure(string $subject, int $lockedUntil, int $lockCount)`
  that runs once per lock, after it is stored, so the application can tell the owner that
  someone who knows the password is guessing codes. The README shows how to bind it.

## 0.8.7 - 2026-12-14

### Fixed

- The README's "Start here" publishes and runs the package migrations
  (`create_two_factor_tables`, `add_webauthn_credential_kind`); without them the first login
  failed with `no such table: two_factor_credentials`. Publishing both in the same second needs
  `pushinbr/nimbus` 0.8.16, which keeps them in publication order: the release raises the floor
  to `^0.8.16`.

## 0.8.6 - 2026-12-12

### Fixed

- Without `web-auth/webauthn-lib` (only suggested), `new Passkeys(...)` and
  `Passkeys::forRestoreKeys(...)` throw the `LogicException` that says to run
  `composer require web-auth/webauthn-lib`, instead of
  `Error: Class "Webauthn\AuthenticatorSelectionCriteria" not found`: the default user
  verification and the restore-key argument named a class of the library, evaluated before
  the constructor could check for it.

## 0.8.5 - 2026-12-11

### Security

- Passkeys and Android restore keys no longer stand in for each other. `webauthn_credentials`
  gets a `kind` column (`passkey` or `restore`), and a `Passkeys` instance only registers,
  lists, deletes and accepts credentials of its kind; its ceremonies do not finish on the other
  kind either. Before, every credential of the table was a passkey: a restore key (signed
  without user verification, kept in the device's cloud backup) completed a two-factor login
  when the passkeys accepted the app's origin, and a second-factor passkey signed in without a
  password on a restore endpoint built with the same `Passkeys`. `TwoFactorLogin` refuses a
  restore-key instance. Any `restore` instance, the constructor's included, accepts only
  Android app origins and asks for no user verification: a restore key never signs in from a
  web origin.
- A right code that takes a subject's last attempt while a concurrent wrong code finds none
  left no longer leaves the subject locked. The wrong code locked it for 15 minutes and the
  sign-in reset only the failure count, so the user who had just signed in was locked out of
  the next login. A right TOTP or recovery code now also clears `locked_until`; while a lock is
  in place no code is checked, so this cannot end a lock early.
- `TwoFactorLogin::complete()` answers 429 when another request locks the subject between its
  lock check and the code check, instead of 422 "The code is not valid." for a code that was
  never checked, and gives the challenge its attempt back. The step-up checks of
  `TwoFactorRoutes` answer 429 the same way.

### Added

- `Passkeys::forRestoreKeys()`: the restore keys of Android's Restore Credentials
  (`pushinbr/pam-native-credentials`), accepted only from Android app origins
  (`android:apk-key-hash:…`) and with `userVerification: discouraged`. `Passkeys::kind()`,
  `Passkeys::KIND_PASSKEY`, `Passkeys::KIND_RESTORE`, and an optional `kind` constructor
  argument (`passkey` by default).
- `Passkeys::deleteAll($subject)`: deletes the subject's credentials of the instance's kind
  (restore keys on a sign-out everywhere or a password reset), and
  `TwoFactorStore::deleteWebauthnCredentials($subject, $kind)` for one kind or all.
- `TwoFactorStore::hasCredentialKind()`: whether `webauthn_credentials` has the `kind` column.
- `TwoFactor::check()` and `checkRecoveryCode()` return a `CodeCheck` (`Accepted`, `Rejected`,
  or `Locked` when the code was not checked); `verify()` and `useRecoveryCode()` are unchanged.
  `TwoFactor::assertNotLocked()` and `lockedError()` give the `TwoFactorLockedException`
  (an `HttpException` 429 with `retryAfter`, the seconds until the lock ends), and
  `TwoFactorStore::releaseChallengeAttempt()` gives back an attempt whose code was not checked.
- The 429 of a locked subject on the `TwoFactorRoutes` routes carries `Retry-After`.

### Upgrade

- Publish and run the new migration:
  `$migrations->publish('add_webauthn_credential_kind', WebauthnCredentialKindMigration::class);`
  then `$migrations->migrate()`. It is required for restore keys and recommended for everyone
  else. Existing credentials become `passkey` and keep working. Without it, passkeys (sign-in and
  second factor) work as in 0.8.4, and a restore-key instance throws `\LogicException` from its
  ceremonies instead of storing a restore key that the table could not tell from a passkey. A
  running worker sees the column once the migration has run. Rolling it back deletes the restore
  keys (0.8 has none, and they would come back as passkeys); devices register new ones at their
  next sign-in.

## 0.8.4 - 2026-12-10

### Security

- Composer `conflict` with the releases that have published security advisories:
  `spomky-labs/cbor-php` <3.3.5 and 3.4.0–3.4.2, `web-auth/webauthn-lib` <5.3.13 and
  5.3.14–5.3.17, and `spomky-labs/otphp` <11.4.5 and 11.5.0–11.5.1. Passkeys decode the
  client's CBOR before the user is authenticated, so a vulnerable decoder in the lock was
  reachable by anyone. An application whose lock holds one of them updates it first:
  `pam composer update web-auth/webauthn-lib -W` for passkeys (with `cbor-php`), and
  `pam composer require pushinbr/nimbus-2fa -W` for otphp. `composer audit` already flagged
  them; the conflict holds with the audit off.

## 0.8.3 - 2026-12-10

### Added

- `TwoFactorAppProvider`: two-factor login in one line of `bootstrap/app.php`,
  `$app->provider(new TwoFactorAppProvider($pairs))`. At boot it builds the `TwoFactorLogin`
  around the application's token issuer (or a closure that takes it from the container), binds
  it in the container for the login route, and registers the two-factor routes, step-up
  included, with the account throttle of `AuthRoutes` (`path`, `label`, `throttleStore`,
  `throttleBurst` and `clientIp` options). Without `TwoFactor` (no `APP_KEY` or no database),
  the boot fails and says what is missing.

### Fixed

- The wiring in the README and in `docs/nimbus/dois-fatores.md` did not work where readers put
  it: in `bootstrap/app.php`, `TwoFactor` is not bound yet ("Unable to resolve parameter
  $database"), and after `$app->boot()` routes are frozen. Both now show
  `TwoFactorAppProvider`, and the guide shows an application provider for full control. A test
  runs those code blocks as written.

## 0.8.2 - 2026-12-10

### Security

- Factor management now requires a current factor. For a subject that already has a second
  factor, `POST /totp` (start a TOTP enrollment), `POST /passkeys/options` (add a passkey) and
  `DELETE /passkeys/{id}` take a TOTP `code`, a `recovery_code` (spent) or a `step_up_token`
  of that action, and answer `403` without one. The first factor of a subject needs nothing, as
  before. Disabling TOTP and replacing the recovery codes already required a current code.

### Added

- `POST /two-factor/step-up/options` (`action`) and `POST /two-factor/step-up` (`action`,
  `token`, `credential`): a passkey assertion that returns a `step_up_token` for one change of
  one action (`totp.enroll`, `passkey.add` or `passkey.remove`), single use and valid for 5
  minutes (`TwoFactorRoutes::STEP_UP_SECONDS`). Constants `TwoFactorRoutes::ACTION_*`.
- `TwoFactorRoutes::allowFactorChangesWithoutCurrentFactor()`, which restores the behaviour of
  0.8.1. It is unsafe; use it only with a check of your own in a middleware of these routes.
### Upgrading

Clients that add or remove passkeys, or start TOTP for a user who has a passkey, send `code`,
`recovery_code` or a `step_up_token` in the JSON body (a body on `DELETE` too). A `403` with
"needs a current one" means the field is missing. See the route table in
[docs/nimbus/dois-fatores.md](https://github.com/push-in/pam/blob/main/docs/nimbus/dois-fatores.md).

## 0.8.1 - 2026-12-08

### Security

- Concurrent second-factor attempts could check more codes than the limits allow. The subject
  lockout (`$maxFailures`) and the attempts of a login challenge (`$maxAttempts`) were counted
  from a value read before the code was checked, so requests that interleaved there (database
  calls suspend the request Fiber under PAM, or several workers) counted as one, and a right
  guess in a large enough batch was accepted. Each attempt is now counted with a conditional
  update before its code is checked.

### Added

- `TwoFactorStore::reserveChallengeAttempt()` and `TwoFactorStore::challengeHasAttemptsLeft()`.

### Deprecated

- `TwoFactorStore::failChallenge()`: it counts from a value read before the code was checked;
  use `reserveChallengeAttempt()` before checking a code and `challengeHasAttemptsLeft()` after
  a wrong one.

## 0.8.0 - 2026-12-02

First release, for `pushinbr/nimbus` ^0.8.1.

### Added

- `TwoFactor`: TOTP enrollment with confirmation, verification with replay protection and lockout, recovery codes.
- `Passkeys`: WebAuthn registration and authentication with server-side, single-use ceremony options (requires web-auth/webauthn-lib).
- `TwoFactorLogin`: `LoginTokenIssuer` decorator that answers with a challenge for subjects with a second factor.
- `TwoFactorRoutes`: `AuthRouteExtension` with the challenge and management routes.
- `TwoFactorTablesMigration`, `TwoFactorServiceProvider` and `two-factor:prune`.
