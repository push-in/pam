- **Fixed:** a streamed response (`streamOutput()`, `stream()`, `sse()`) now
  sends what the handler set with `header()`, `setcookie()` and
  `http_response_code()`, with its first chunk, by the same rule as a buffered
  response. They were dropped without an error, so a native session cookie, a
  CORS or cache header from middleware, or a 201 status never reached the
  client. As under PHP-FPM after the first flush, `headers_sent()` is `true`
  from then on, and a later `header()` does not reach the client (board #1447).
