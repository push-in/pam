- **Behaviour change:** a function a request registers with `register_shutdown_function()`
  runs when that request ends, in order, and leaves the worker's list, as under
  PHP-FPM; before, every such function ran only when the worker exited, holding
  what it captured, and the list grew by one entry per request (ADR 0050). A
  function the bootstrap script registered still runs when the worker exits.
  Its output is dropped, since the response is already sent, and an uncaught
  exception is logged without stopping the next function.
- **Security:** stream wrappers a request registers or unregisters
  (`stream_wrapper_register()`, `stream_wrapper_unregister()`,
  `stream_wrapper_restore()`), stream filters it registers and its
  `pcntl_signal()` handlers go back to the worker's first-request state when the
  request ends: a request could replace `phar://` or `http://` for every later
  request of the worker.
