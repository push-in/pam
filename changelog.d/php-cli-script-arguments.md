- **Fixed:** `pam -r` passes script arguments as `php -r` does. The `--` that
  separates the code from its arguments no longer reaches `$argv` (and
  `$argc`), and `$argv[0]` is `Standard input code` instead of
  `<cwd>/Command line code`, so a tool that runs `php -r '…' -- args` through
  the `bin/php` launcher no longer gets its arguments shifted by one. In the
  same way, `pam -f script.php -- args` drops that `--`, and `pam -- args` runs
  the script read from stdin with `args`. Composer autoload for `-r` code is
  still found from the current directory.
