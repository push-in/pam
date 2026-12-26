- **Fixed:** `Pam\Async\delay()`, the deadline of `Pam\Async\socketReady()`
  (used by the Nimbus PostgreSQL connection) and the timeout of
  `Pam\Process\Command::run()` no longer end early when the request ran PHP
  since it last resumed. The server counted them from the event loop's clock
  reading taken before PHP ran, so 20 ms of work cut a 50 ms delay to ~30 ms
  (pam 2.2.29 to 2.2.43). They now count from the moment PHP waits and never
  end before the time asked for; `delay(0)` still returns at once.
