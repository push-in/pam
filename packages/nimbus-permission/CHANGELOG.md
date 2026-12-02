# Changelog

All notable changes to `pushinbr/nimbus-permission` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.0 - 2026-12-02

First release, for `pushinbr/nimbus` ^0.8.1.

### Added

- `Permissions`: roles, permissions, direct grants and teams over the tables of `PermissionTablesMigration`, cached per request and, with a shared `Cache\Repository`, across workers with version-based invalidation.
- `HasRoles` trait and `PermissionSubject`; `TeamContext` for the request's team.
- `PermissionGate`: Gate `before()` hook; token principals also need a covering scope.
- `RoleMiddleware`, `PermissionMiddleware`, `RoleOrPermissionMiddleware` and the `role:`, `permission:` and `role_or_permission:` aliases.
- Console: `permission:create-role`, `permission:create-permission`, `permission:assign-role`, `permission:show`, `permission:cache-reset`.
