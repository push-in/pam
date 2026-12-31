- **Security:** `pam start --recycle-worker-on-exception` (or
  `PAM_RECYCLE_WORKER_ON_EXCEPTION=1`) replaces a worker after an exception
  reaches the runtime unhandled: in the request handler, out of a request's
  Fiber, or in a `register_shutdown_function()` callback. A protocol client the
  application keeps across requests (a Redis connection, a socket in a static
  property) may be left halfway through a reply, and without the option the
  next request, of another user, can read that reply as its own. The worker
  answers the failed request with its 500, lets the requests it already runs
  finish, answers a new one with 503 and `Retry-After`, closes its connections
  after their responses and drains; the master starts its replacement and
  logs one warning with the exception class. An exception the application
  turns into a response (a framework's error page) does not recycle. Off by
  default: FrankenPHP 1.14 and Swoole 6.3 keep the worker in the same case.
