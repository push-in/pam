- **Security:** a release fails when the PHP of a Linux runtime is behind the PHP the release pins
  (`PHP_VERSION` in `c/tools/build-static-php.sh`). The linux-aarch64 runtime ships the
  packages.sury.org `libphp` of the day, which can lag a PHP security release; it used to publish
  with the previous PHP under notes that named the new one. Pull requests get a warning. See
  `docs/php-version-policy.md`.
