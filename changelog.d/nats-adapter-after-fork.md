- **Fixed:** `Pam\WS\NatsAdapter` no longer turns off the post-boot zygote of `pam start`. The connection
  it opened at boot stayed open, so `pam start` printed `post-boot zygote disabled (the application left 1
  connection open after boot ...)` and every worker booted the application again. The adapter still
  subscribes at boot, then closes that connection before the zygote forks, and each worker subscribes on
  its own connection right after its fork, before it accepts a socket: NATS keeps no history, so
  subscribing on first use would lose what other workers publish in between. A worker that cannot reach
  NATS at its fork still starts, logs a warning and reconnects on first use.
