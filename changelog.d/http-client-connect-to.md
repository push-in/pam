- **Security:** `Pam\Http\Client::request()`, `get()` and `post()` take `connectTo:`, a list of IP
  addresses to connect to instead of resolving the URL host, tried in order (DNS pinning, as curl's
  `CURLOPT_RESOLVE`). A caller that checked a destination, such as a webhook limited to public
  addresses, connects to what it checked, so a DNS answer that changes in between (DNS rebinding)
  cannot move the request. TLS still verifies the certificate against the URL host, which also
  stays the SNI name and the `Host` header. A name, an address with a port or an empty list throws
  `InvalidArgumentException` before connecting, and a redirect to another host resolves that host.
