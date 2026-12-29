- **Security:** like the PHP CLI, `pam` no longer looks for `php.ini`, `php-embed.ini` or
  `php-cli.ini` in the current directory. With `PHPRC` set to a directory (or empty), running
  `pam -r`, `pam composer` or a script inside an untrusted checkout loaded the checkout's ini
  file and its `auto_prepend_file`. The default `PHPRC` (the installation's `etc/php.ini`) was
  not affected. If you relied on a `php.ini` next to your project, pass it with `-c` or `PHPRC`
  (push-in/pam-team#1493).
