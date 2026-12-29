### Added

- `Nimbus\Cache\SharedTableCacheStore`: a cache store in a named PAM shared table
  (`Pam\Shared\Table`), so the workers of one `pam start` server share the cache without
  Redis: `remember()` computes once, `forget()` in one worker is seen by the others, and
  `add()` and `lock()` hold across workers (push-in/pam-team#1450). `add()` is atomic through
  the table's `incr()` (one increment returns 1), never read-then-write. Integers are table
  integers: every `increment()` adds through `incr()`, so concurrent increments, including
  the ones that create a counter, are never lost. It is also a `WindowCounter`, so the
  `RateLimiter`'s windows count through the same atomic path (a burst at the start of a
  window counts every hit); other values are serialized into a fixed `valueBytes`
  column (8 KiB by default, 8,192 rows); a larger value is not stored and logs a warning.
  Objects come back only for `allowedClasses`, as in `RedisCacheStore`. A full table drops
  expired entries, then the least recently written ones.
- `CACHE_STORE=shared` makes the `Cache` facade's default repository use it
  (`SharedTableCacheStore::orMemoryStore()`: a `MemoryStore` with a warning where the runtime
  has no shared tables). Other values keep the per-worker `MemoryStore`, as before.
