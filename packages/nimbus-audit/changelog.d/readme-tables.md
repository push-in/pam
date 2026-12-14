### Fixed

- The README's "Start here" publishes and runs the `activity_log` migration, imports the
  namespaced `activity()` function and takes `AuditLog` from the container: the snippet as it was
  failed with `Call to undefined function activity()`, then `no such table: activity_log`.
