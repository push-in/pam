- **Security:** `pam <script>` and `pam start` preload a Composer autoload only
  from directories that nobody but the user (or root) could have written. The
  walk up from the script stops at a directory owned by another user, writable
  by others (a sticky `/tmp` included) or writable by a group other than the
  user's own, and the `composer.json`, the `autoload.php` and the directories
  of its `vendor-dir` follow the same rule. Before, a `composer.json` and a
  `vendor/autoload.php` planted in `/tmp` ran, with the victim's uid, before
  any script under `/tmp` started with `pam`.
  **Changes for users:** a project outside the rule is no longer preloaded, and
  `pam` says why on stderr, for instance
  `pam: not preloading the Composer autoload of /srv/app: /srv/app is owned by uid 1001, not by you or root (…)`.
  This happens when a service user runs code another user deployed (`www-data`
  running `deploy`'s checkout), when root runs a project on a volume owned by
  the host user (`docker run -v $PWD:/app`), and when the project is writable
  by a group the process is not in, or by everyone (`chmod 777`). A script that
  relies on the preload, like the `pam init` templates, then fails with a class
  not found. Give the project to the user that runs it (or to root), remove the
  extra write permission (`chmod o-w`), `require __DIR__.'/vendor/autoload.php'`
  in the script, as with `php`, or list the directory in the new
  `PAM_TRUSTED_DIRS` environment variable (absolute paths separated by `:`, `*`
  for all, like git's `safe.directory`): `docker run -e PAM_TRUSTED_DIRS=/app …`,
  or `sudo -u www-data env PAM_TRUSTED_DIRS=/srv/app pam start …`. `pam` reads it
  from its own environment only, never from a file of the project.
