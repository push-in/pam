- **Fixed:** `pam start --php-extension opcache` (and `"opcache"` in
  `php_extensions` of `pam.toml`, as the process manager docs showed) no longer
  logs `PHP Warning: Failed loading Zend extension 'opcache'` at every worker
  boot and recycle. OPcache is part of the PHP 8.5 engine, so the name is
  accepted and nothing is loaded for it; OPcache stays on as before.
