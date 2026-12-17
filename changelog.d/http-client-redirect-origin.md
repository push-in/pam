- **Security:** `Pam\Http\Client` no longer sends credentials to another origin when it follows a
  redirect. It used to compare only the host and drop only `Authorization`, so `Cookie` and
  `Proxy-Authorization` went to a redirect's other host, and all three went to the same host on
  another port or over plain `http` after an `https` redirect (the class of curl CVE-2022-27776
  and Guzzle CVE-2022-31042/31043). The client now compares the origin (scheme, lowercase host,
  effective port) and, when it changes, drops `Authorization`, `Proxy-Authorization`, `Cookie`
  and a `Host` the caller set, in any case of the name. A 303, or a 301/302 after a `POST`, also
  drops the `Content-*` and `Transfer-Encoding` headers of the discarded body. This covers
  Nimbus' `Http` client on PAM (`PamTransport`), which follows up to 5 redirects by default.
