### Fixed

- The README's "Start here" imports what it uses (`BroadcastManager`, `PusherBroadcaster` and `PamSocketBroadcaster`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.
