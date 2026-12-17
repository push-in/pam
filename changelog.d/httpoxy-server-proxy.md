- **Security:** a request's `Proxy` header no longer becomes
  `$_SERVER['HTTP_PROXY']` (httpoxy, CVE-2016-5385). Some HTTP clients and
  libraries read `HTTP_PROXY` as the operator's proxy setting, so a client
  could pick where the application's outgoing requests, and the credentials
  they carry, were sent. Guzzle before 7.19.1 and 8.8.1
  (GHSA-jxpx-53gf-mvvw) does this when `PHP_SAPI` is `cli`, which is the case
  for `pam artisan`, `pam start artisan` and Laravel Octane workers
  (`PAM_CLI_MODE`); update Guzzle as well. As in Apache, nginx and Go's CGI
  fixes, the header stays out of `$_SERVER`, in the native server and in the
  embedder entry points. `Pam\Http\Request::getHeader('proxy')`, Nimbus and
  PAM's PSR-7 requests still see it; Laravel and Symfony requests, built from
  `$_SERVER`, no longer see it either, as behind nginx or Apache with the
  httpoxy fix. The `HTTP_PROXY` environment variable (`getenv()`) is
  unchanged.
