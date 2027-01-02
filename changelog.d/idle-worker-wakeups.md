- An idle `pam start` cluster no longer wakes up 30 times a second. On Linux,
  a worker with no connection and no request parks the 50 ms tick that
  publishes its liveness heartbeat, checks for a drain and trims the heap
  after a burst; a signal, a drain request, a new connection or a request
  wakes it at once. The master waits for its next supervision deadline
  instead of polling every 100 ms, except while workers boot, recycle or
  restart and when `--admin-address` is set. macOS workers keep the tick,
  which their accept balancing reads. The event loop lag probe stops with
  the tick, so `pam_event_loop_lag_seconds` reads 0 while a worker is idle.
