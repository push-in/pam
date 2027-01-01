- `pam start` workers on Linux no longer wake up every 50 ms while they have
  no connection and no request: the tick that publishes the liveness
  heartbeat, checks for a drain and trims the heap after a burst now runs
  only while the worker is busy. A signal, a drain request, a new connection
  or a request wakes an idle worker at once. macOS keeps the tick, which its
  accept balancing reads.
