### Added

- `Background::afterEachJob(Closure $reset)` runs `$reset` after every job of a `queue()`
  task and after every task, and `JobWorker::work()` takes it as `afterEach:`. A reset that
  throws is reported like a failing task and does not stop the others.
