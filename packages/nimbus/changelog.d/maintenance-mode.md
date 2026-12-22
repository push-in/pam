### Added

- Maintenance mode (push-in/pam-team#6, from push-in/pam#247): `bin/nimbus down` writes a state
  file (`storage/framework/down`, or `NIMBUS_MAINTENANCE_FILE`) and `bin/nimbus up` removes it.
  `MaintenanceMiddleware`, registered first, then answers every request with 503
  (`ProblemCode::ServiceUnavailable`; `--status` picks another 4xx or 5xx), `Retry-After` from
  `--retry` and `Cache-Control: no-store`. `/health`, `/ready`, `/metrics` and `/metrics/*` stay
  up, and so do the `--allow` paths. With `--secret`, a request gets through with the
  `X-Maintenance-Bypass` header, or with the `nimbus_maintenance` cookie (`HttpOnly`,
  `SameSite=Lax`, `Secure` over HTTPS, 12 hours) that a visit to `/<secret>` sets. Only the
  SHA-256 of the secret is stored, the cookie carries an expiry and an HMAC, and every comparison
  uses `hash_equals`. The file is written under a temporary name and renamed into place, so a
  worker never reads half a state. Each persistent worker stats it at most once a second and
  parses it only when it changed (or while its mtime is still the current second, since two
  `down` in one second can produce the same inode, size and mtime), so `down` and `up` reach
  running workers without a reload. A state file that cannot be parsed still means maintenance.
  Register it with `MaintenanceMiddleware::fromEnvironment($root)`: `bin/nimbus` writes under the
  application root, whatever directory the server was started from. Guide: `docs/nimbus/manutencao.md`.
- `ProblemCode::ServiceUnavailable` (code `14`, type
  `https://pamphp.com/problems/service-unavailable/`). An exhaustive `match` over `ProblemCode`
  without a `default` arm needs the new case.
