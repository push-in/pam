# Changelog

All notable changes to `pushinbr/nimbus-redis` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.2 - 2026-12-02

### Added

- `RedisJobQueue` implements `Nimbus\Jobs\InspectableQueue`.

### Changed

- Requires `pushinbr/nimbus` ^0.8.2.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Redis`, `Nimbus\Jobs\RedisJobQueue` and `Nimbus\Scheduling\RedisSchedulerLock` from `pushinbr/nimbus`.
