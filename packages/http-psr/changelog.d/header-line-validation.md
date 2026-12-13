- **Security:** a header name with a final line feed (`"X-A\n"`) is rejected: the name pattern
  lacked the `D` modifier, so `$` matched before that newline and the name went out as a malformed
  header line. A header value with a NUL byte, or with a CR, LF or NUL at either end, is rejected
  like one with a line break inside, instead of the outer ones being trimmed away; only spaces and
  tabs around a value are trimmed. The reason phrase given to `new Response()` or
  `createResponse()` is checked like the one given to `withStatus()`: a CR, LF or NUL is rejected.
