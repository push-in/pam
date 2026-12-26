- **Fixed:** `Pam\Async\delay()`, `readable()`/`writable()` and socket waits with
  a timeout past the `int` range in microseconds (`delay(1e15)`,
  `delay(PHP_FLOAT_MAX)`) no longer log a PHP 8.5 "not representable as an int"
  warning, and `delay(PHP_FLOAT_MAX)` no longer returns at once: the wait now
  lasts until `requestTimeoutMs`. Outside a request, `delay()` sleeps with
  `time_nanosleep()`, so long sleeps are not truncated to 32 bits.
