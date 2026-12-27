- **Performance:** the HTTP/1 server finds the end of the request head and of
  each header line with `memchr()` for the LF instead of `memmem()`, and checks
  header-name characters against a lookup table: about 14% fewer instructions
  per request for a request with 20 headers (134.0k to 115.2k under
  callgrind), with the same answers for every head, malformed ones included.
