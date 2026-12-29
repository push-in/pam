- **Added:** `flush()` in a native handler (`Pam\Http\Server::createNative()`,
  the path of frameworks that read the superglobals and answer with `echo` and
  `header()`) now sends what the request printed as a response chunk, as under
  PHP-FPM: the headers set with `header()`, `setcookie()` and
  `http_response_code()` leave with the first one, and the response is chunked
  (HTTP/1.1) or sent in data frames (HTTP/2) instead of buffered whole. Symfony's
  `StreamedResponse` and `EventStreamResponse` reach the client in parts. Before,
  `flush()` did nothing and the first byte came at the end of the handler. A
  response without `flush()` is unchanged, and `flush()` leaves the
  application's own output buffers alone. Once the headers are out, `header()`,
  `setcookie()` and `http_response_code()` warn "headers already sent" and change
  nothing, as under PHP-FPM; this applies to `streamOutput()`, `stream()` and
  `sse()` too (board #1466).
