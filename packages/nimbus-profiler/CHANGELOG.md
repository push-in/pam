# Changelog

All notable changes to `pushinbr/nimbus-profiler` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.1 - 2026-12-10

### Security

- The debug panel masks two-factor recovery codes (`recovery_code`, `recovery_codes`,
  `two_factor_recovery_codes`) in recorded query strings and bodies, and every name of
  `Nimbus\Database\EntityFields::SECRETS` on top of the existing pattern. Requires
  `pushinbr/nimbus` 0.8.4, the first release with `EntityFields`.
- An `application/x-www-form-urlencoded` request body is recorded as its fields with the same
  masking, instead of as text with the password in it.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Profiler` from `pushinbr/nimbus`.
