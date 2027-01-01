- **Fixed:** on PHP 8.6, the first request of each worker no longer prints
  `Function mb_regex_encoding() is deprecated` and keeps its headers and
  session cookie. The worker reads `mb_regex_encoding()` to put it back after a
  request that changes it; PHP 8.6 deprecates the function, and those calls,
  which are the runtime's and not the application's, now run without the
  deprecation, so they also leave nothing in `error_get_last()`. A call from
  the application still gets PHP's deprecation.
