- **Fixed:** The time zone set with `date_default_timezone_set()`, the locale
  set with `setlocale()` and the encoding set with `mb_internal_encoding()` go
  back to the worker's boot values when the request ends, as under PHP-FPM.
  Before, they leaked into the later requests of the worker, so a per-user
  time zone or locale set in a middleware applied to the next user's request
  (wrong dates and formats, no error). The forgotten time zone lets
  `date.timezone` apply again. Like INI settings, they belong to the worker
  process while the request that changed them runs (docs/async-runtime.md).
