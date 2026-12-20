- **Fixed:** the JSON records that the C runtime writes itself (`php_request_timeout`
  and `php_request_timeout_ignored` from the watchdog, `runtime_internal_error` and
  `trusted_proxies_wildcard` from the edge) are written with one `write(2)` of at most
  4096 bytes, like the PHP runtime's records since 2.2.33. `fprintf` sent them to the
  unbuffered stderr in 128-byte pieces, so under load the lines of other workers
  landed inside the timeout record of a stuck worker and a log collector lost it. A
  record that would not fit keeps its fields, cuts its message on a character and
  adds `"truncated": true`.
