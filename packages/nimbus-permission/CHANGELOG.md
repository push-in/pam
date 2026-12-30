# Changelog

All notable changes to `pushinbr/nimbus-permission` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.4 - 2026-12-30

### Fixed

- "Start here" shows how to register `ArcanoServiceProvider` with `migrations:` in
  `bootstrap/app.php` before publishing the migration. A new `pam init --template api`
  application registers neither, and the README only said "With the `ArcanoServiceProvider`
  registered".

## 0.8.3 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (the app's `PostController` in the route example). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.2 - 2026-12-14

### Fixed

- The README's "Start here" publishes and runs the permission tables migration and takes
  `Permissions` from the container; the snippet as it was failed with `no such table: roles`.
  The route example is a `routes.php` line, since routes cannot be added after boot.

## 0.8.1 - 2026-12-10

### Security

- `role:` and the role branch of `role_or_permission:` honour the scope of a token principal: a role counts only
  when the token's abilities cover `role:<name>` (`role:admin`, `role:*` or `*`). A token issued for a narrow scope
  (`orders:read`) used to pass `role:admin` routes because its owner had the role, while `PermissionGate` promised
  that a role never widens what a narrowly scoped token may do (CWE-863). Sessions and other principals do not
  change, nor do tokens issued with `*`.

  **Upgrading:** a narrow token that must still reach `role:` routes needs the role in its scope, e.g.
  `$tokens->issue('user:42', ['orders:read', 'role:admin'])`. Tokens with `*` need nothing.

## 0.8.0 - 2026-12-02

First release, for `pushinbr/nimbus` ^0.8.1.

### Added

- `Permissions`: roles, permissions, direct grants and teams over the tables of `PermissionTablesMigration`, cached per request and, with a shared `Cache\Repository`, across workers with version-based invalidation.
- `HasRoles` trait and `PermissionSubject`; `TeamContext` for the request's team.
- `PermissionGate`: Gate `before()` hook; token principals also need a covering scope.
- `RoleMiddleware`, `PermissionMiddleware`, `RoleOrPermissionMiddleware` and the `role:`, `permission:` and `role_or_permission:` aliases.
- Console: `permission:create-role`, `permission:create-permission`, `permission:assign-role`, `permission:show`, `permission:cache-reset`.
