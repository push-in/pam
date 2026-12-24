### Fixed

- `CacheSchedulerLock` and `DatabaseSchedulerLock` keep the lock or owner token of a key only
  until it expires. The Scheduler never releases its minute claims, so both kept every claim a
  process ever made: a task worker (`pam start --task-workers`) grew about 16 MiB a day with 20
  tasks due every minute (push-in/pam-team#1108). A long-lived worker now holds about an hour of
  claims per task, as `MemorySchedulerLock` already did. `release()` still frees only a lock the
  instance owns. New API: an optional trailing `$clock` parameter on
  `CacheSchedulerLock::__construct()` (seconds since the epoch, `time()` by default), as the other
  scheduler locks have.
- `MemorySchedulerLock` sweeps its expired claims at most once a minute instead of on every
  `acquire()`, as `DatabaseSchedulerLock` does and `CacheSchedulerLock` now does too.
  `Scheduler::runDue()` claims every due task in the same second, so each sweep walked all held
  claims once per task: with 500 tasks due every minute a tick spent about 0.2 s sweeping, and the
  last tasks of the minute started that late (push-in/pam-team#1108).
