- **Added:** `pam_handle_requests(callable $handler, array $options = [])`, a
  small public API for framework runtimes (the counterpart of FrankenPHP's
  worker function). The entrypoint registers a native handler once
  (superglobals in, `header()`/`echo` out) and may then return or `exit()`:
  the worker keeps serving. Each worker serves one request at a time, as
  PHP-FPM and FrankenPHP do, even while the handler waits on PAM. The
  `maxRequests` option recycles a `pam start` worker gracefully, as
  `--max-requests` does. `pam start` sets `PAM_WORKER=1` for its workers and
  their post-boot zygote, and the new `pam start --listen IP:PORT` gives the
  address to a server that listens without a port (`PAM_HOST` and `PAM_PORT`,
  127.0.0.1:3000 by default). `Pam\Http\Server::listen()` now takes an
  optional port; a port given in code still wins.
