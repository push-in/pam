- **Security:** a request with more than one `Host`, an HTTP/1.1 request without
  `Host` and a `Host` that is not `host[:port]` (RFC 9112 section 3.2, RFC 3986)
  are answered with 400, as nginx and Apache do; HTTP/1.0 may still omit it. The
  same rule applies to `:authority` and `host` over HTTP/2 and HTTP/3. Until now
  PHP received any value: `Host: app.test@evil.example` passed a check such as
  `str_starts_with($host, 'app.test')` while the URL built from it
  (`scheme://HTTP_HOST` + path) named `evil.example`, and two `Host` fields
  reached PHP as `app.test, evil.example`. A host is a non-empty name of letters,
  digits, `-._~!$&'()*+;=` and `%XX` escapes, an IPv4 address or a bracketed IPv6
  address; the port has at most 5 digits.
