- **Security:** `pam <script>` and `pam start` preload a Composer autoload only
  from directories that nobody but the user (or root) could have written. The
  walk up from the script stops at a directory owned by another user, writable
  by others (a sticky `/tmp` included) or writable by a group other than the
  user's own, and the `composer.json`, the `autoload.php` and the directories
  of its `vendor-dir` follow the same rule. Before, a `composer.json` and a
  `vendor/autoload.php` planted in `/tmp` ran, with the victim's uid, before
  any script under `/tmp` started with `pam`. A script in a project another
  user owns (root running a deploy user's app, say) is no longer preloaded
  either; it still loads its own autoload, as with `php`.
