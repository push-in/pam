- **Fixed:** settings a request changes with `ini_set()`, `error_reporting()`,
  `set_include_path()` or `ini_restore()` stay in the worker again, as in the
  workers of FrankenPHP, RoadRunner and Octane. Since 2.2.44 they went back to
  the boot values when the request ended. That undid the `ini_set()` that
  long-lived services make once, in the first request that uses them:
  Symfony's `NativeFileSessionHandler` and CodeIgniter's session set
  `session.save_path` and `session.name`, so with `pam start --workers 2` or
  more each worker wrote sessions to another directory, and a user signed in
  on one worker was signed out on the next request. Only the time limit of
  `set_time_limit()` (`max_execution_time`) still ends with its request, so
  the CPU time of one request never stops another one with "Maximum execution
  time" (board #1495, ADR 0055).
