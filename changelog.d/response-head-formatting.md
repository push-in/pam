- **Performance:** the HTTP/1 server writes the status line, `content-length`
  and request ids without `snprintf()`, and the runtime reuses one output
  handler object for each request's capture buffer instead of resolving a
  callable string on every dispatch: about 4.8k fewer instructions per request
  for a minimal request (60.6k to 55.8k under callgrind, two runs).
