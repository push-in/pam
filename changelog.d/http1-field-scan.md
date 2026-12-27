- **Performance:** the HTTP/1 server checks header values for control
  characters eight bytes at a time, and checks and lowercases header names in
  one pass: about 6% fewer instructions per request for a request with 20
  headers (113.3k to 106.2k under callgrind), with the same answers for every
  head, malformed ones included.
