# Changelog

All notable changes to `pushinbr/nimbus-profiler` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.6 - 2026-12-30

### Security

- The debug panel masks every field that the admin panel and the audit log treat as a secret
  (`EntityFields::isSecretName()` of nimbus), in request bodies, form fields and the query,
  nested keys included. `privateKey`, `seedPhrase`, `mnemonic`, `pin`, `otpCode`,
  `verificationCode`, `backupCodes` and `cvc` were recorded in clear in the worker's memory and
  shown in `/_debug`. With a nimbus core older than 0.8.9 the panel
  masks the exact secret names, as before. The full list needs
  `pushinbr/nimbus` 0.8.22, which this release requires.

## 0.8.5 - 2026-12-23

### Security

- The debug panel no longer shows the arguments of an exception's stack frames (CWE-532).
  PAM's runtime keeps them in traces (`zend.exception_ignore_args` is off, strings up to
  15 bytes), so a password or token passed to the failing call appeared unmasked next to
  the masked headers and bodies. Frames keep their file, line and function.

## 0.8.4 - 2026-12-16

### Fixed

- The README's "Start here" imports `Nimbus\Profiler\DebugPanel` (copied as it was, it stopped
  every worker at boot with `Class "DebugPanel" not found`) and lists the three conditions the
  panel needs: a development `APP_ENV`/`PAM_ENV` (otherwise `register()` returns `null`), a bound
  `Nimbus\Auth\Authenticator` (otherwise 403) and the `viewDebugPanel` ability, with a link to
  the panel's documentation.

## 0.8.3 - 2026-12-10

### Fixed

- A `multipart/form-data` request served by PAM's server, which streams the body to disk and hands the request none, is recorded with its fields (from `$_POST`, masked) and its files (name, type and size, from `$_FILES`), as a buffered multipart body is. Before, its body was `null` in the panel.

## 0.8.2 - 2026-12-10

### Security
- The debug panel no longer records a `multipart/form-data` body as raw text, where a password
  sent next to an upload (a registration with an avatar) showed in `/_debug/entries`. Its fields
  are masked like a urlencoded form's (`user[password]` nests and is masked too), an uploaded file
  is recorded as its name, type and size only, and a multipart body without a boundary is not
  recorded.

### Fixed
- A urlencoded form with more fields than `max_input_vars` no longer makes `parse_str()` warn on
  every request: the first `max_input_vars` fields are recorded, with the number left out.
- Recorded form and JSON values are cut at 4 KiB, like other bodies, so one large field no longer
  keeps its whole size in the worker's memory for every stored entry.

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
