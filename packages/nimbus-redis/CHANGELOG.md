# Changelog

All notable changes to `pushinbr/nimbus-redis` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

### Fixed

- `RedisSchedulerLock` keeps the `RedisLock` of a key only until it expires. The Scheduler never
  releases its minute claims, so the lock kept every claim a process ever made and a task worker
  (`pam start --task-workers`) grew for its whole life (push-in/pam-team#1108). A long-lived
  worker now holds about an hour of claims per task. `release()` still frees only a lock the
  instance owns. New API: an optional trailing `$clock` parameter on
  `RedisSchedulerLock::__construct()` (seconds since the epoch, `time()` by default).

## 0.8.3 - 2026-12-23

### Added

- `RedisJobQueue` implements `Nimbus\Jobs\InspectableQueue` (push-in/pam-team#1039): counts by
  state with `ZCOUNT`/`ZCARD`, and job lists from one Lua script per sorted set that returns
  at most `$limit` jobs with the first 192 bytes of each payload. Redis keeps no availability
  time for a reserved job, so running jobs report `availableAt` 0, and an expired reservation
  lists as pending with the end of its lease.

### Changed

- Requires `pushinbr/nimbus` ^0.8.21, the first release with `InspectableQueue`
  (push-in/pam-team#1060). With an older core, loading `RedisJobQueue` failed with
  `Interface "Nimbus\Jobs\InspectableQueue" not found`.

## 0.8.2 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`Repository` (`Nimbus\Cache\Repository`), `RedisCacheStore` and `RedisPool`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.1 - 2026-12-09

### Security

- `RedisCacheStore` implements `Nimbus\Cache\WindowCounter` (nimbus 0.8.6) with a Lua script: `INCRBY`, then a lifetime only on a counter that has none. `throttle()` and `rateLimit()` with this store now hold their limit under a concurrent burst (3 of 100 with `throttle(3, 1)`, one or eight workers) instead of letting most of it through. The release needs `pushinbr/nimbus` ^0.8.6.

### Fixed

- `RedisIdempotencyStore` implements `Nimbus\Idempotency\IdempotencyLock` (nimbus 0.8.6): `IdempotencyMiddleware` reserves each key with `SET NX EX` and releases only its own lease through a compare-and-delete (`RedisLock`), across every worker and server. Twenty concurrent repeats of one payment now run the handler once, with 1 and with 8 workers, instead of twenty times. The release needs `pushinbr/nimbus` ^0.8.6.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Redis`, `Nimbus\Jobs\RedisJobQueue` and `Nimbus\Scheduling\RedisSchedulerLock` from `pushinbr/nimbus`.
