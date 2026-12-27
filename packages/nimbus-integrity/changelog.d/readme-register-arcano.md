### Fixed

- The App Attest setup shows how to register `ArcanoServiceProvider` with `migrations:` in
  `bootstrap/app.php` before publishing the `app_attest_keys` migration. A new
  `pam init --template api` application registers neither (push-in/pam-team#1303).
