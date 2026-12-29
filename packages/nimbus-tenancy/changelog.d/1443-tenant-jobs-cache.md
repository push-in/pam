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
  current tenant, and every operation throws without a `TenantContext`
  (push-in/pam-team#1443).

### Changed

- Requires `pushinbr/nimbus` 0.8.6 or newer (the cache's `WindowCounter`).
