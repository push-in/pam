- **Security:** a response from a PSR-15 handler follows the rules of `Pam\Http\Response`: a status
  outside 100-599, a header name that is not an HTTP token or a header value with CR, LF or NUL
  makes the request fail with 500 (logged as `Unhandled request exception`) instead of reaching the
  client. A PSR-7 implementation that does not validate header names let a name such as
  `"X-A\r\nSet-Cookie: ..."` add a header to the response (response splitting), a NUL in a value
  went out as it was and status 700 was written as `HTTP/1.1 700`. The HTTP/1.1, HTTP/2 and HTTP/3
  writers also drop any header whose name is not a token or whose value has CR, LF or NUL,
  whichever PHP code produced it.
