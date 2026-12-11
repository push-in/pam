- Runtime: a failed read or write on a stream (`Pam\Async\read()`/`write()`,
  `Pam\Stream`, `Pam\Http\Client`, `Pam\Task\ProcessPool`, the NATS adapter) no
  longer lets PHP's `fread()`/`fwrite()` notice through. Before, every write to a
  closed pipe or a refused connection logged `PHP Notice: fwrite(): … Broken pipe`
  next to the `RuntimeException`, and an application with an error handler that
  turns notices into `ErrorException` (Laravel, Symfony) got that instead of the
  `RuntimeException`, so `catch (\RuntimeException)` around `Pam\Http\Client`
  missed it and `ProcessPool::run()` threw when a child exited without reading
  its stdin. The exception now names the cause: `Unable to write to stream:
  Connection refused`.
