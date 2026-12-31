- **Performance:** the runtime does less fixed work per HTTP request. The
  session, SID and superglobals were cleared twice at the end of each request
  (once inside the request's Fiber, once by the dispatcher), and the logging
  context (request ID and `traceparent`) was written to the Fiber's context in
  a second step after the dispatcher's own values. Both now happen once. On a
  `Hello, World!` handler under `pam start` this is about 7% fewer instructions
  per request. **Changes for users:** destructors of the objects a request
  leaves behind now run before its superglobals are cleared, as under PHP-FPM.
