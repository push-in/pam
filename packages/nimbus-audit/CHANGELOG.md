# Changelog

All notable changes to `pushinbr/nimbus-audit` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.0 - 2026-12-02

First release, for `pushinbr/nimbus` ^0.8.1.

### Added

- `AuditLog`: writes, queries (`forSubject()`, `causedBy()`, `inLog()`) and `prune()` over `activity_log`.
- `Auditable` trait (and `AuditedEntity`) with `auditExclude()`, `auditMask()` and `auditLogName()`.
- `AuditObserver`: the `ArcanoManager::observe()` observer that records entity changes.
- `activity()` and `PendingActivity` for manual entries.
- `AuditTablesMigration`, `AuditServiceProvider` and `audit:prune`.
