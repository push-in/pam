- **Fixed:** a `HEAD` response whose body the application emptied without declaring a length (Laravel
  through Symfony's `prepare()`, the Nimbus router) no longer carries `content-length: 0`, which is not
  the size of the `GET` body (RFC 9110 §8.6): it has no `content-length`, on HTTP/1.1, HTTP/2 and
  HTTP/3. A declared length and the length of a body PAM drops are kept as before. HTTP/3 now keeps
  the declared length too; it used to send `content-length: 0`.
