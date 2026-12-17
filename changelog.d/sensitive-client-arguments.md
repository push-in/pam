- **Security:** an exception from `Pam\Http\Client` (refused connection, timeout, TLS, cancellation)
  no longer carries the URL, the request headers or the body in its trace arguments: a token in the
  path or the query and an `Authorization` header used to reach error reporters (Sentry, Flare) and
  debug pages that read `getTrace()`. The same `#[\SensitiveParameter]` now covers the data given to
  `Pam\Async\write()`, the context options of `Pam\Async\connect()`, the response head and body the
  client parses, the passwords and tokens of `Pam\Redis\Client`, `Pam\WS\RedisStreamsAdapter` and
  `Pam\WS\NatsAdapter` (and its `CONNECT` frame), and the DSN and password of
  `Pam\Database\IsolatedPdoPool`.
