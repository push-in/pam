### Fixed

- "Start here" shows how to register `ArcanoServiceProvider` with `migrations:` in
  `bootstrap/app.php` before publishing the migrations. A new `pam init --template api`
  application registers neither, and the README only said "With the `ArcanoServiceProvider`
  registered" (push-in/pam-team#1303).
