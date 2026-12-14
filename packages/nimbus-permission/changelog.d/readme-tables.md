### Fixed

- The README's "Start here" publishes and runs the permission tables migration and takes
  `Permissions` from the container; the snippet as it was failed with `no such table: roles`.
  The route example is a `routes.php` line, since routes cannot be added after boot.
