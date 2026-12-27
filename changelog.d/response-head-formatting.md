- **Performance:** the HTTP/1 server writes the status line, `content-length`
  and request ids without `snprintf()`, and on PHP 8.5 the runtime reuses one
  closure as each request's capture-buffer handler instead of resolving a
  callable string on every dispatch (`ob_list_handlers()` still names it
  `Pam\Internal\Runtime::captureOutput`): about 4.8k fewer instructions per
  request for a minimal request (60.6k to 55.8k under callgrind, two runs).
