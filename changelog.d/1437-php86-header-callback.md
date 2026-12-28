- **Fixed:** the C core builds against the PHP 8.6 Embed SDK. PHP 8.6 keeps the
  `header_register_callback()` callback as a counted call cache
  (`SG(send_header_fcc)`) instead of `SG(callback_func)` and `SG(fci_cache)`,
  so `native/pam_php.c` no longer compiled. A worker still puts the callback it
  booted with back after each request that registered one, and releases the
  request's own, on PHP 8.2 to 8.6 (board #1437).
