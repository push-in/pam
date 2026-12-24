- `pam bin/console` and any other `symfony/runtime` front controller run again: `pam <script>`
  no longer preloads `vendor/autoload.php` when the project has `vendor/autoload_runtime.php` and
  the script names it in its first 8 KiB. `autoload_runtime.php` returns without running the
  application when the autoloader is already loaded, so the command printed nothing and exited
  with 0. `pam start` with such a front controller still preloads, and the worker that exits
  with 0 before it is ready is now reported as PAM-E004 with the cause and the
  `pushinbr/pam-symfony-runtime` fix (push-in/pam-team#1117).
