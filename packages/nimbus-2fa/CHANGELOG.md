# Changelog

All notable changes to `pushinbr/nimbus-2fa` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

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
