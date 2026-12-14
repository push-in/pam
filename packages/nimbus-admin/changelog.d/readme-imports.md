### Fixed

- The README's "Start here" imports what it uses (`Nimbus\Admin\Admin` (and the app's own resource)). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.
