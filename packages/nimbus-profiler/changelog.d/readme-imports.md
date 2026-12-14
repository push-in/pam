### Fixed

- The README's "Start here" imports `Nimbus\Profiler\DebugPanel` (copied as it was, it stopped
  every worker at boot with `Class "DebugPanel" not found`) and lists the three conditions the
  panel needs: a development `APP_ENV`/`PAM_ENV` (otherwise `register()` returns `null`), a bound
  `Nimbus\Auth\Authenticator` (otherwise 403) and the `viewDebugPanel` ability, with a link to
  the panel's documentation.
