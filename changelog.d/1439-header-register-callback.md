- **Fixed:** in a worker, the `header_register_callback()` callback now runs, as
  under PHP-FPM: once per request, after the handler and before the response
  headers are read (before the first chunk of a streamed response), so a
  `header()` or `header_remove()` inside it applies to the response. It used to
  be kept and dropped without ever running, while the function returned `true`.
  The callback a request registers is only that request's, even while it waits
  and other requests run; the one the bootstrap registered runs for every
  request; what the callback throws fails the request with 500 (board #1439).
