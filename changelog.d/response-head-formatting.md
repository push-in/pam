- **Performance:** the HTTP/1 server writes the status line, `content-length`
  and request ids without `snprintf()`, and on PHP 8.5+ the runtime resolves
  the output handler of each request's capture buffer once instead of on every
  dispatch (its name in `ob_list_handlers()` stays
  `Pam\Internal\Runtime::captureOutput`): about 4.8k fewer instructions per request
  for a minimal request (60.6k to 55.8k under callgrind, two runs).
