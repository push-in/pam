- **Changed:** `pam start` takes the first argument that is not an option as
  the script wherever it comes, so `pam start --workers 2 app.php` serves
  `app.php`. Before, a script after an option was silently passed to
  `index.php` as `$argv[1]` (or failed with PAM-E001 when there was no
  `index.php`). A second script-like argument before `--`, as in
  `pam start a.php --workers 2 b.php`, now stops with PAM-E004 and the hint
  `pam start <script.php> [options] -- [args]`: arguments for the script go
  after `--`, as `pam start --help` shows.
