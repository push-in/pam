- **Security:** `pam start` keeps the loopback port of the task pool
  (`--task-workers`) and of each `--pool` for the whole life of the server. The
  master reserved the port, released it and let the first worker bind it after the
  application booted, and released it again while the only worker of the address
  waited for its restart (`--restart-backoff`). In either window another local user
  could bind the port and receive the task token with every task (whose answer the
  Octane task dispatcher unserializes) or the pool's requests. The master now hands
  its reserved socket to the first worker that claims the address, and holds the
  port with a bound socket that does not listen while no worker serves it, so
  connections are still refused as before.
