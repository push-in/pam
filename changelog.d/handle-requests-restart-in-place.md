- **Performance:** the `maxRequests` option of `pam_handle_requests()` no longer
  replaces the worker process. The worker ends its PHP request (statics,
  objects and the directives the application changed go with it), starts a
  new one in the same process and runs the entrypoint again, keeping the
  listener and the open connections, as FrankenPHP runs its worker script
  again. A restart takes about 0.3 ms plus the entrypoint's boot; with a
  minimal handler and `maxRequests` 500, one worker on one CPU served 1.9×
  the requests per second of the process replacement; with symfony/runtime
  and `FRANKENPHP_LOOP_MAX=500`, a Symfony application served within 5% of
  the requests per second it serves with no limit. `--max-requests` still
  replaces the process, and `PAM_RESTART_IN_PLACE=0` brings the old
  behaviour back for `maxRequests`.
