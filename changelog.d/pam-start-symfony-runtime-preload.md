- **Fixed:** `pam start` no longer preloads the Composer autoload in workers whose
  script is a symfony/runtime front controller (the project has
  `vendor/autoload_runtime.php` and the first 8 KiB of the script name it), as
  `pam <script>` already did. `vendor/autoload_runtime.php` used to return
  without running anything, so `public/index.php` could not be served by a
  runtime that listens in the worker. `PAM-E004` now says that the runner of the
  front controller returned without listening.
