# Changelog

All notable changes to `pushinbr/nimbus-tenancy` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.3 - 2026-12-30

### Security

- The README and `docs/nimbus/tenancy.md` warn that, with Arcano 0.2.15 and older, a scope
  given to a query of a protected role (`select()->scope(...)`, `select()->scope()`, the
  `scope` option of `load()`) replaces the tenant scope and reads every tenant's rows. Add filters with `where()`, which keeps the tenant scope.
- A worker running jobs of several tenants kept the entities of one tenant's job in Arcano's
  identity map after `endScope()`, and a lazy relation (a `belongsTo` with the default load) of
  the next tenant's job resolved to them without the tenant condition: an invoice of tenant B
  pointing at an order of tenant A returned A's order. The new
  `ArcanoTenancy::run($arcano, $tenant, $work)` opens the tenant scope, empties the identity map,
  runs `$work` and, even when it throws, ends the scope and empties the map again, so it is also
  safe after a job that still opens the scope by hand; the documented job pattern now uses it.
  The docs also warn that the `exists` and `unique` rules do not apply the tenant scope and
  show the rule with the tenant column.

### Added

- Tenant-aware jobs: `TenantJobDispatcher` wraps a job dispatched inside a tenant in a
  `TenantJob` (the tenant identifier and the job, as its own `JobCodec` envelope in
  persistent queues), and `TenantJobHandler` finds the tenant again by that identifier
  (a `TenantRepository` or a callable) and runs the job inside `ArcanoTenancy::run()` (or a
  container scope of the tenant without Arcano). A tenant deleted before the job runs, or
  a lookup that returns a tenant with another identifier, fails the job with
  `TenantNotFoundException`, retried and dead-lettered as any failure; jobs dispatched
  outside a tenant are not wrapped. The core `JobEnvelope` is unchanged.
- Tenant cache: `TenantCacheStore` namespaces every key, tag version, lock and counter of
  a shared store by the current tenant, and `TenantCache` is the `Repository` over it for
  services to type-hint, bound next to the central one. Its `flush()` clears only the
  current tenant, and every operation throws without a `TenantContext`.
- Ready tenant resolvers over an application's `TenantRepository`
  (`findByIdentifier(string): ?Tenant`): `SubdomainTenantResolver` takes the one label left
  of a configured base domain and never guesses from another host; `HeaderTenantResolver`
  reads a header such as `X-Tenant` and needs a membership check, without which the request
  has no tenant (404); `PrincipalTenantResolver` maps the authenticated principal;
  `ChainTenantResolver` returns the first tenant found; `MemberTenantResolver` applies a
  membership check to the tenant any other resolver found, for authenticated routes where a
  subdomain alone would let a member of one tenant pick another through the `Host`. The docs
  use them instead of the hand-written subdomain example.

### Changed

- Requires `pushinbr/nimbus` 0.8.22, whose task-worker tick runs outside the request scope:
  `ArcanoTenancy::run()` works in queued jobs under `pam start --task-workers` too, where it
  threw `LogicException: A Nimbus container scope is already active.` for every job.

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
