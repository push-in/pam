- **Fixed:** PHP settings a request changes with `ini_set()`, `set_time_limit()`,
  `error_reporting()`, `set_include_path()` or `ini_restore()` go back to the
  worker's boot values when the request ends, as under PHP-FPM. Before, they
  leaked into every later request of the worker, and the CPU timer of
  `set_time_limit(2)` kept counting until an unrelated request failed with
  "Maximum execution time of 2 seconds exceeded" (500) and the worker
  restarted. Settings still belong to the worker process: a change applies to
  the requests running at the same time until the last request that changed it
  ends (docs/async-runtime.md).
