- **Performance:** the runtime does less fixed work per HTTP request. The
  SID and superglobals were cleared twice at the end of each request (once
  inside the request's Fiber, once by the dispatcher), and the logging context
  (request ID and `traceparent`) was written to the Fiber's context in a
  second step after the dispatcher's own values. Both now happen once. On a
  `Hello, World!` handler under `pam start` this is about 5% fewer
  instructions per request. **Changes for users:** as under PHP-FPM, the
  objects a request leaves behind (its response and what it holds) are now
  destroyed before the session is written and the superglobals are cleared,
  so their destructors still see `$_SERVER` and can write to `$_SESSION`. The
  session is still written inside the request, with its request ID in the
  log context.
