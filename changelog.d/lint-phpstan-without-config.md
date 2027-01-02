- **Fixed:** `pam lint` no longer fails with "At least one path must be
  specified to analyse" in a new app that installs `phpstan/phpstan`. Without
  a `phpstan.neon` (or `.neon.dist`, `.dist.neon`), it passes PHPStan the
  template paths that exist (`app`, `bootstrap`, `database`, `routes.php`,
  `src`, `tests`) and says so; with a config, nothing changes.
