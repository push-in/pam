- Fix: on a build with every PHP extension built in (the Linux x86_64 release), `pam start
  --php-extension NAME` no longer loads a module from outside the install. PHP's `extension_dir`
  there was the distribution's `/usr/lib/php/20250925`, so a name that is not built in loaded the
  `php8.5-*` package of the machine, a module built for another PHP, right after `PAM-W001` said
  the option had no effect. Such names are no longer passed to PHP, and `PAM-W001` lists them as
  ignored. `extension_dir` now defaults to the install's `lib/php/extensions` on those builds;
  `php.ini`, a `PAM_PHP_INI_SCAN_DIR` file and `-d` still set it, and an `extension=` line of your
  own still loads what it names (give it an absolute path). Builds with shared modules (Linux
  aarch64) are unchanged.
