### Fixed

- The README's "Start here" imports what it uses (`Repository` (`Nimbus\Cache\Repository`), `RedisCacheStore` and `RedisPool`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.
