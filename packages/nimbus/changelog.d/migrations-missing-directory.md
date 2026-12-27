### Changed

- Asking the container for `ArcanoMigrationManager` when `ArcanoServiceProvider` was registered
  without `migrations:` now says what is missing: "it needs the application's migration
  directory: pass migrations: to ArcanoServiceProvider in bootstrap/app.php, as in …". The
  message used to suggest binding the class or registering a provider, without naming the
  argument (push-in/pam-team#1303). Nothing is bound in that case, as before, so
  `RefreshDatabase` and `bin/nimbus migrate` behave the same.
