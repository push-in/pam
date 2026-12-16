# Changelog

All notable changes to `pushinbr/nimbus-tenancy` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.2 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`ArcanoTenancy`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.1 - 2026-12-08

Requires `pushinbr/nimbus` ^0.8.2.

### Security

- Queries through `ArcanoManager::select()` were not limited to the current tenant and did not
  fail without a `TenantContext`. The scope is applied there by `pushinbr/nimbus` 0.8.2, which
  this release requires.
- An update could move an entity to another tenant, and an entity loaded under one tenant could
  be updated or deleted under another one or without a `TenantContext`. Updates and deletes now
  require the entity to belong to the current tenant, refuse a change of its tenant column, and
  carry the tenant in their `WHERE`.
- With an entity field named differently from the tenant column (`#[Column(name: 'tenant_id')]
  public ?string $tenantId`), new entities were not stamped with the tenant and a different
  tenant set on them was not refused. The tenant column is now resolved to its entity field;
  `ArcanoTenancy::protect()` also accepts the field name, and a column the role does not map
  fails on the first write.

### Added

- `ArcanoTenantScope::column()`, `owned()` and `keep()`, and the optional `$field` argument of
  `assign()`, which `ArcanoTenantMapper` uses.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Tenancy`, `Nimbus\Middleware\ResolveTenantMiddleware`, `Nimbus\Database\ArcanoTenantScope` and `ArcanoTenantMapper` (and `ArcanoManager::protectTenant()`, now `ArcanoTenancy::protect()`) from `pushinbr/nimbus`.
