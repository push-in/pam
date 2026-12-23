# Changelog

All notable changes to the Nimbus skeleton are documented in this file.

## 0.5.3 - 2026-12-23

### Security

- The application sends `Content-Security-Policy: SecurityHeadersMiddleware::DEFAULT_CSP` (scripts,
  styles and form targets from its own origin, no framing, no plugins). It sent none: the policy is
  off by default in `SecurityHeadersMiddleware`, and the skeleton did not turn it on.

### Added

- `AGENTS.md` ([agents.md](https://agents.md/)) and a `CLAUDE.md` that imports it: the `pam` commands,
  the layout of the application and the runtime rules, for code agents. PAM's test suite checks
  that every command it cites exists and runs each generator example in a copy of the skeleton.

### Changed

- The image's `ARG PAM_VERSION` follows the PAM release: `v2.2.43` instead of `v2.2.42`.

## 0.5.2 - 2026-12-16

### Security

- **Security:** the `Dockerfile` builds on the current PAM release (2.2.39) by default instead of 2.2.26, which
  lacked the security fixes of 2.2.27 to 2.2.38 (among them libssh2, curl and OpenLDAP).
  `docker build .` without `--build-arg PAM_VERSION=…` installed 2.2.26. The default now
  follows every PAM release.
- The image's health check works with a read-only root filesystem (`docker run --read-only`, as
  documented). The image sets `PAM_OPCACHE_FILE_CACHE=0`: one-shot `pam` runs on PAM 2.2.29 to
  2.2.38 stopped with "opcache.file_cache must be a full path of an accessible directory" when
  `$HOME/.cache` could not be created, so `pam -r` in `HEALTHCHECK` failed and the container
  never turned healthy.

## 0.5.1 - 2026-12-10

### Fixed
- The README's "Start here" works as written with only PAM installed: it creates the project
  with `pam composer create-project pushinbr/nimbus-skeleton my-app` (`pam init my-app` creates
  the PAM CLI's smaller API starter, which has no `migrate` script), and `pam composer dev`
  exists (it runs `pam dev index.php`, without Composer's process timeout).
- `bin/nimbus` and `bin/migrate` start with `#!/usr/bin/env pam`, so they run directly where
  PAM is the only PHP (the official installer puts only `pam` on `PATH`). The README runs them
  as `pam bin/nimbus …`, which also works.
- `homepage` and the documentation link point to the Nimbus page of the PAM docs
  (`push-in.github.io/pam-docs`, while pamphp.com moves to the same site) instead of the
  retired `pam-skeleton` guide.

## 0.5.0 - 2026-12-02

### Changed
- Requires `pushinbr/nimbus` `^0.8`, the lean core, plus the two packages the skeleton
  uses: `pushinbr/nimbus-otel` (`Telemetry`, metrics and OpenTelemetry) and
  `pushinbr/nimbus-sentry` (`SentryReporter`). Both stay off until `NIMBUS_METRICS`,
  `OTEL_*` or `SENTRY_DSN` are set. Other Nimbus packages are added with
  `pam composer require pushinbr/nimbus-<name>` (see the Nimbus UPGRADE.md).

## 0.4.0 - 2026-11-24

### Added
- `bootstrap/app.php` builds the `Nimbus\App` without listening; `index.php` requires it and
  `bin/nimbus tinker` (or `composer tinker`) opens a PsySH shell over the same application.
  `psy/psysh` is a dev dependency.
- `GET /health` and `GET /ready` (database check, 503 while draining), telemetry and Sentry
  switched on by environment (`NIMBUS_METRICS`, `OTEL_*`, `SENTRY_DSN`).
- `PAM_HOST` selects the listen address (containers use `0.0.0.0`).
- Production `Dockerfile`: official PAM release, Composer install without dev packages,
  distroless non-root runtime with a health check.

### Changed
- Requires `pushinbr/nimbus` `^0.7`.

## 0.3.2 - 2026-11-21

### Changed
- Requires `pushinbr/arcano` `^0.2.8` and `pushinbr/nimbus` `^0.6`.

## 0.3.1 - 2026-11-19

### Changed
- Requires `pushinbr/arcano` `^0.2.6`.

## 0.3.0 - 2026-11-19

### Changed
- Requires `pushinbr/nimbus` `^0.5` and `pushinbr/arcano` `^0.2.5`.

## 0.2.0 - 2026-11-19

### Changed
- Requires `pushinbr/nimbus` `^0.3` and `pushinbr/arcano` `^0.2.4`.
- `tests/ApplicationTest.php` extends `Nimbus\Testing\TestCase` with `RefreshDatabase`
  (in-memory SQLite, one rolled-back transaction per test).

### Added
- `database/factories/ProductFactory.php` and `database/seeders/DatabaseSeeder.php`;
  `pam composer seed` (`bin/migrate seed`) runs the seeder. `fakerphp/faker` is a dev dependency.

## 0.1.0 - 2026-11-19

`pushinbr/pam-skeleton` is now `pushinbr/nimbus-skeleton`.

### Changed
- Requires `pushinbr/nimbus` instead of `pushinbr/pam-http`.
- Application code lives in `app/` (`App\Controllers`, `App\Requests`, `App\Resources`,
  `App\Models`, `App\Data`, ...) and every route in `routes.php`.

