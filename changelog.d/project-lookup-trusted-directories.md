- **Security:** the CLI's project lookup follows the rule of the Composer
  preload. Walking up from the working directory (or the path given to
  `pam doctor`, `pam clean`), it stops at the first directory owned by another
  user, writable by others (a sticky `/tmp` included) or writable by a group
  other than the user's own, and ignores any `pam.json`, `pam-native.json`,
  `artisan` or `composer.json` in or above it. The commands a `pam.json` or a
  `vendor/composer/installed.json` registers are also ignored when others could
  write that file, and the Composer autoload `pam doctor` loads follows the same
  walk. Before, a `pam.json` (or a `composer.json` plus an `installed.json`)
  planted in `/tmp` replaced `pam doctor`, `pam test`, `pam lint` and the other
  overridable built-ins with the attacker's script for anyone who ran them in a
  directory of their own under `/tmp` with no project file.
  **Changes for users:** a project outside the rule is no longer found, and
  `pam` says why on stderr, for instance
  `pam: ignoring /srv/app/pam.json: the project lookup stops at /srv/app, which is owned by uid 1001, not by you or root (fix the owner or permissions, or add it to PAM_TRUSTED_DIRS)`.
  The same cases as the preload apply: a service user running another user's
  checkout, root on a volume owned by the host user (`docker run -v $PWD:/app`),
  and projects writable by a foreign group or by everyone. Give the project to
  the user that runs `pam` (or to root), remove the extra write permission, or
  list the directory in the new `PAM_TRUSTED_DIRS` environment variable
  (absolute paths separated by `:`, `*` for all, like git's `safe.directory`):
  `docker run -e PAM_TRUSTED_DIRS=/app …`, or
  `sudo -u www-data env PAM_TRUSTED_DIRS=/srv/app pam …`. `pam` reads it from
  its own environment only, never from the project's `pam.json`, `.env` or
  `composer.json`.
