- **Behaviour change:** a function a request registers with `register_shutdown_function()`
  runs when that request ends, in order, and leaves the worker's list, as under
  PHP-FPM; before, every such function ran only when the worker exited, holding
  what it captured, and the list grew by one entry per request (ADR 0050). A
  function the bootstrap script registered still runs when the worker exits.
  Its output is dropped, since the response is already sent, and an uncaught
  exception is logged without stopping the next function.
- **Security:** a stream wrapper scheme the worker has, built in (`phar://`,
  `http://`) or registered earlier, gets its wrapper back when a request that
  unregistered or replaced it ends: a request could take one over for every
  later request of the worker. A scheme a request registers stays, as under
  other worker runtimes, since libraries register theirs once per process
  (`laravel/serializable-closure`). `pcntl_signal()` handlers a request sets go
  back to the worker's first-request ones when it ends.
