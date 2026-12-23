### Added

- `RedisJobQueue` implements `Nimbus\Jobs\InspectableQueue` (push-in/pam-team#1039): counts by
  state with `ZCOUNT`/`ZCARD`, and job lists from one Lua script per sorted set that returns
  at most `$limit` jobs with the first 192 bytes of each payload. Redis keeps no availability
  time for a reserved job, so running jobs report `availableAt` 0, and an expired reservation
  lists as pending with the end of its lease. Needs the `pushinbr/nimbus` release that adds
  `InspectableQueue`; that release raises the constraint here.
