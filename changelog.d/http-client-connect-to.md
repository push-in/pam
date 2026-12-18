- **Security:** `Pam\Http\Client::request()`, `get()` and `post()` take `connectTo:`, a list of IP
  addresses to connect to instead of resolving the URL host (DNS pinning, as curl's
  `CURLOPT_RESOLVE`). They are tried in order, each with an even share of the time left, so an
  address that never answers does not take the whole timeout. A caller that checked a destination,
  such as a webhook limited to public addresses, connects to what it checked, so a DNS answer that
  changes in between (DNS rebinding) cannot move the request. TLS still verifies the certificate
  against the URL host, which also stays the SNI name and the `Host` header. A name, an address
  with a port or an empty list throws `InvalidArgumentException` before connecting, and a redirect
  to another host is not followed: the 3xx response is returned, so the server that was checked
  cannot send the request to an address that was not.
