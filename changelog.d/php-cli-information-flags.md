- **Fixed:** the install's `bin/php` answers the PHP CLI flags that IDEs and
  tools use to detect and check the interpreter: `-v`, `-m`, `-i`, `--ini`,
  `-l` (one or more files, or stdin) and their long forms, with the PHP CLI's
  output and exit codes (`-l` exits 255 on a syntax error and, like the PHP
  CLI, opens only local files without an `include_path` search; it also
  honours `open_basedir`; a directory is reported as a file it cannot open,
  where the PHP CLI says it has no syntax errors). PhpStorm's CLI interpreter and VS Code's
  `php.validate` work with it. They failed with `PAM-E001 cannot open -v`
  before. `bin/php --version` prints the PHP version line (`PHP 8.5.x (cli)
  …`); `pam --version` still prints the PAM version, and `pam -v`, `-m`, `-i`,
  `--ini` and `-l` answer like `bin/php`.
