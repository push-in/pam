### Fixed

- `DatabaseSchedulerLock` no longer grows `scheduler_locks` forever. The scheduler claims each
  minute of each task under its own key and never releases it, and `acquire()` only cleared the
  expired row of the key it tried, so every claim stayed (an `everyMinute()` task left 1,440 rows
  a day). At most once a minute per process, `acquire()` now clears the expired rows of every
  key, which keeps the table at about an hour of claims per task. Live locks are untouched.
