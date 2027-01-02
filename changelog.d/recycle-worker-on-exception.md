- **Security:** `pam start --recycle-worker-on-exception` (or
  `PAM_RECYCLE_WORKER_ON_EXCEPTION=1`) replaces a worker after an exception
  reaches the runtime unhandled: in the request handler, out of a request's
  Fiber, in a WebSocket event or `disconnect` handler, or in a
  `register_shutdown_function()` callback. A protocol client the
  application keeps across requests (a Redis connection, a socket in a static
  property) may be left halfway through a reply, and without the option the
  next request, of another user, can read that reply as its own. The worker
  runs no more PHP: the failed request keeps its 500, the requests it was
  still running are cancelled (their `finally` blocks run) and get 503 with
  `Retry-After`, and so does a new request on a connection it already has,
  which closes after the response. A WebSocket event that reaches the worker
  then runs no PHP either: its socket is closed with 1012 (Service Restart),
  so the client reconnects to a sibling, and the `disconnect` handlers of the
  sessions it still holds do not run. The master starts its replacement at once;
  meanwhile the connections the worker accepts go to its siblings, and it
  drains once the replacement is ready. One warning names the exception
  class. An exception the application turns into a response (a framework's
  error page) does not recycle. Off by default: FrankenPHP 1.14 and Swoole 6.3
  keep the worker in the same case. **Not covered:** a client that
  disconnects cancels its request, which does not recycle the worker; a
  protocol client should close its connection on any `Throwable` (as
  `Pam\Redis\Client` does), which also covers this case. **Cost:** each
  recycle boots a worker, about 16 ms of CPU on a 4-worker server (Linux
  x86-64); a client that sends only failing requests, one after another, keeps
  about one core busy, and with no sibling left (a single worker, or all of
  them recycling at once) new requests get 503 until a replacement is ready.
