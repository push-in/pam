- **Security:** process state a request changes goes back to the worker's
  first-request values when the request ends, as PHP-FPM resets it: a seed set
  with `mt_srand()` or `srand()` (it made the next requests' `mt_rand()`,
  `rand()`, `shuffle()`, `str_shuffle()` and `array_rand()` predictable), the
  default stream context of `stream_context_set_default()` (a disabled
  `verify_peer` or a proxy applied to the next requests' `file_get_contents()`),
  the context of `libxml_set_streams_context()` (the same for the next
  requests' remote XML loads), the libxml entity loader and error mode,
  variables set with `putenv()` and `$_ENV`, the working directory of
  `chdir()`, the `umask()`, the error and exception handlers,
  `error_get_last()` and the `header_register_callback()` callback. What the
  bootstrap script set stays. The state still belongs to the worker process: a
  change applies to the requests running at the same time until the last
  request that changed it ends (docs/async-runtime.md).
