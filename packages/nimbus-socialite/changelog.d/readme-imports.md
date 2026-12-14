### Fixed

- The README's "Start here" imports what it uses (`SocialLogin`, `RedisOAuthStateStore` and `AuthRoutes`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.
