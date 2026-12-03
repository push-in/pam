# Changelog

All notable changes to `pushinbr/nimbus-2fa` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.0 - 2026-12-02

First release, for `pushinbr/nimbus` ^0.8.1.

### Added

- `TwoFactor`: TOTP enrollment with confirmation, verification with replay protection and lockout, recovery codes.
- `Passkeys`: WebAuthn registration and authentication with server-side, single-use ceremony options (requires web-auth/webauthn-lib).
- `TwoFactorLogin`: `LoginTokenIssuer` decorator that answers with a challenge for subjects with a second factor.
- `TwoFactorRoutes`: `AuthRouteExtension` with the challenge and management routes.
- `TwoFactorTablesMigration`, `TwoFactorServiceProvider` and `two-factor:prune`.
