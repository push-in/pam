### Fixed

- `RedisSchedulerLock` keeps the `RedisLock` of a key only until it expires. The Scheduler never
  releases its minute claims, so the lock kept every claim a process ever made and a task worker
  (`pam start --task-workers`) grew for its whole life (push-in/pam-team#1108). A long-lived
  worker now holds about an hour of claims per task, swept at most once a minute. `release()`
  frees only a lock the instance owns and that has not expired. New API: an optional trailing
  `$clock` parameter on `RedisSchedulerLock::__construct()` (seconds since the epoch, `time()` by
  default).
