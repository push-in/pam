- **Fixed:** `Pam\WS\RedisStreamsAdapter` works with the official builds, which do not have the phpredis
  extension: without it, the adapter talks to Redis through the runtime's own RESP client
  (`Pam\Redis\Client`), and with it, through `\Redis` as before. Both write the same stream entries, so
  workers of either kind share a stream. Before, every worker died at boot with
  `The redis PHP extension is required for RedisStreamsAdapter`, and WebSocket events sent with
  `pam start --workers N` reached only the sockets of the worker that sent them. An unreachable Redis at
  boot now names the address (`Unable to connect to Redis at tcp://host:port: ...`) with a single stack
  trace. `Pam\Redis\Client` also accepts `username:` (Redis 6 ACL) and `tls:`.
- **Added:** `pam start` with WebSocket handlers, more than one worker and no adapter logs one warning: events reach
  only the sockets of the worker that emits them, with the line that registers an adapter. The
  application sees the cluster size in `PAM_WORKER_COUNT`.
