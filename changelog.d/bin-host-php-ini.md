- CLI: a package's `bin` command (`extra.pam.commands.*.bin`, such as `pam mobile`, `pam ios:*`
  and `pam desktop`) gets the host's PHP configuration back, as the docs say. It received
  `PHP_INI_SCAN_DIR=""`, and an empty scan directory turns `conf.d` off: a system `php`, Composer
  or phpstan the tool started loaded 22 modules instead of 61 on Ubuntu (no `pdo_mysql`,
  `mbstring`, `curl`, `intl`). Now `PHPRC` and `PHP_INI_SCAN_DIR` are what the user had before
  the `pam` launcher pinned PAM's (it saves them as `PAM_HOST_PHPRC` and
  `PAM_HOST_PHP_INI_SCAN_DIR`), or absent. `script` commands keep PAM's own `php.ini` and
  `conf.d`.
