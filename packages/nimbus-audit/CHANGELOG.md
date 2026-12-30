# Changelog

All notable changes to `pushinbr/nimbus-audit` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.8 - 2026-12-30

### Security

- Fields named as PINs, one-time codes and wallet keys (`passcode`, `pinHash`, `otpCode`,
  `verificationCode`, `resetCode`, `seedPhrase`, `privKey`…) are recorded as `***`, by the
  wider `EntityFields::isSecretName()` of nimbus. A field or JSON key
  named as a code (`otp`, `otpCode`, `smsCode`, `walletPin`, `verification_code`;
  `EntityFields::isSecretCodeName()`) masks a number as well: `otpCode = 481516` was recorded
  in clear, since a number under a secret name was kept. Counters such as `otpAttempts` are
  still recorded. Run `pam bin/nimbus audit:scrub` after upgrading to mask the entries already
  in the log. Requires `pushinbr/nimbus` 0.8.22.

### Fixed

- "Start here" shows how to register `ArcanoServiceProvider` with `migrations:` in
  `bootstrap/app.php` before publishing the migration. A new `pam init --template api`
  application registers neither, and the README only said "With the `ArcanoServiceProvider`
  registered".

## 0.8.7 - 2026-12-23

### Security

- Manual entries mask secrets like entity changes do (CWE-532). `withProperties()` and
  `withProperty()` recorded their values in clear, so the common
  `activity('auth')->withProperties(['input' => $request->json()])->log('Password changed')`
  kept the new password, or a reset or API token, in `activity_log` for good, against the
  README's "secrets are never recorded". The value of every secret-named key
  (`AuditLog::SECRET_NAME_PARTS`), at any depth, is now recorded as `***`: in arrays, in
  objects as `json_encode()` writes them (a `JsonSerializable` holding a `token`) and inside
  JSON text under any key (a request body). `null`, numbers, booleans and dates stay, as for
  entities; properties with no secret are written byte for byte as before. `audit:scrub` now
  applies the same rule to the manual entries already in the log: run it after updating.

## 0.8.6 - 2026-12-14

### Fixed

- The README's "Start here" publishes and runs the `activity_log` migration, imports the
  namespaced `activity()` function and takes `AuditLog` from the container: the snippet as it was
  failed with `Call to undefined function activity()`, then `no such table: activity_log`.

## 0.8.5 - 2026-12-10

### Security

- The secret-name list is the one of nimbus-admin's panel: `AuditLog::SECRET_NAME_PARTS` is
  `Nimbus\Database\EntityFields::SECRET_NAME_PARTS`, matched by `EntityFields::isSecretName()`,
  so a name the panel hides is also masked in the log. The list gains `recoverycode`
  (`two_factor_recovery_codes`). Requires `pushinbr/nimbus` 0.8.9: the release raises the
  floor to `^0.8.9`.

## 0.8.4 - 2026-12-10

### Security

- The masking of `password*` fields (0.8.3) covers every field whose property or column name
  contains `password`, `passwd`, `pwd`, `secret`, `token`, `apikey`, `privatekey`, `credential`,
  `authorization`, `cookie`, `session`, `jwt`, `csrf`, `xsrf`, `dsn`, `signingkey`,
  `encryptionkey`, `hmackey` or `accesskey` (lowercase, without `_` or `-`):
  `accessToken`, `refresh_token`, `clientSecret`, `webhook_secret`, `apiKey`, `privateKey`,
  `smtpPassword` and `oauthCredentials` were recorded in clear unless the entity listed them in
  `auditMask()` (CWE-532). Dates and numbers under those names (`tokenExpiresAt`, `tokenCount`)
  are still recorded as they are. Inside a value recorded as JSON (an array or `json` column, a
  `JsonSerializable`, JSON text, also after a byte order mark or with invalid UTF-8), keys named the same way are
  masked at any depth (`{"smtp":{"password":"***"}}`), and nesting deeper than 32 levels is masked whole. The match
  is by substring on purpose, so a text `tokenizer` or `secretary` field is masked too
  (`AuditLog::SECRET_NAME_PARTS`). `audit:scrub` applies both rules to the entries already in
  the log.

## 0.8.3 - 2026-12-10

### Security

- Fields whose property or column name starts with `password` (`passwordResetToken`,
  `password_history`) are recorded as `***`, like the fields of `auditMask()`: the entry says
  they changed, not what they hold. Only null, numbers, booleans, dates and enums
  (`passwordChangedAt`) are recorded as before; text, lists and any other object (a
  `Stringable` or `JsonSerializable` token) are masked. The `EntityFields::SECRETS` names are
  still never recorded. `audit:scrub` applies the rule to the entries already in the log; run
  it after updating. Since an enum or a date is text in the log, it goes by the declared type of
  the entity property: a property whose type only takes null, numbers, booleans, dates or enums
  is left as recorded, any type that takes text, a list or another class is masked, and without
  a declared type a recorded date stays.

## 0.8.2 - 2026-12-08

### Changed

- `AuditLog::ALWAYS_EXCLUDED` is `Nimbus\Database\EntityFields::SECRETS`, the floor nimbus-admin also applies, and the property and column matching comes from `EntityFields`. The floor adds `totp_secret` and `recovery_codes`, the columns of nimbus-2fa, so they are never recorded either. Requires `pushinbr/nimbus` 0.8.4, the first release with `EntityFields`.

## 0.8.1 - 2026-12-08

### Security

- Entities with properties named differently from their columns
  (`#[Column(name: 'password_hash')] public string $passwordHash`, the usual camelCase style)
  had their secrets recorded in `activity_log`: the always excluded fields and the names in
  `auditExclude()`/`auditMask()` were compared with the property names only. A field now
  matches by its property name or its column name (snake_case of the property without the
  Arcano schema), and the always excluded secrets also match by their normalized name
  (lowercase, without `_` or `-`), so `passwordHash`, `apiToken` and `twoFactorSecret` are
  never recorded.

**Upgrade:** run `bin/nimbus audit:scrub --dry-run`, then `bin/nimbus audit:scrub`, to clean
the entries already recorded, and rotate the API tokens, remember tokens and second-factor
secrets of the entities that may have been written to the log.

### Added

- `AuditLog::scrub()` and the `audit:scrub` command (`--dry-run`): apply the current rules
  to the `old` and `attributes` of the entries already in the log. Idempotent.
- `AuditObserver::isAuditableClass()`.

## 0.8.0 - 2026-12-02

First release, for `pushinbr/nimbus` ^0.8.1.

### Added

- `AuditLog`: writes, queries (`forSubject()`, `causedBy()`, `inLog()`) and `prune()` over `activity_log`.
- `Auditable` trait (and `AuditedEntity`) with `auditExclude()`, `auditMask()` and `auditLogName()`.
- `AuditObserver`: the `ArcanoManager::observe()` observer that records entity changes.
- `activity()` and `PendingActivity` for manual entries.
- `AuditTablesMigration`, `AuditServiceProvider` and `audit:prune`.
