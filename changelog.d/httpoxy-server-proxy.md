- **Security:** a request's `Proxy` header no longer becomes
  `$_SERVER['HTTP_PROXY']` (httpoxy, CVE-2016-5385). PHP HTTP clients read
  `HTTP_PROXY` as the operator's proxy setting, so in a long-running PAM worker
  a client could pick where the application's outgoing requests, and the
  credentials they carry, were sent (Guzzle GHSA-jxpx-53gf-mvvw is one such
  client). As in Apache, nginx and Go's CGI fixes, the header stays out of
  `$_SERVER`, in the native server and in the embedder entry points. It is
  still in the request's header list (`Request::getHeader('proxy')`, PSR-7),
  and the `HTTP_PROXY` environment variable (`getenv()`) is unchanged.
