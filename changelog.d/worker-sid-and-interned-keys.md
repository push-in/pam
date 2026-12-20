- **Security:** a worker no longer hands ext/session's `SID` constant from one request to the next.
  PHP defines `SID` on the first `session_start()` and keeps it until the end of the PHP request,
  which a PAM worker never reaches between requests, so with `session.use_only_cookies=0` a page
  that printed `SID` without starting a session showed the previous client's session ID (the
  analogue of FrankenPHP's GHSA-6ch7-hcgm-ch56). The runtime empties `SID` after each request and
  gives a suspended request its own value back when it resumes.
- **Security:** without OPcache, parsing query strings and form bodies no longer grows a worker's
  memory for good. `parse_str()` interns the variable names, and the request's interned strings
  are only freed when the PHP request ends, so every unique key stayed in memory (8 MiB per
  100,000 keys; the analogue of FrankenPHP's GHSA-m453-c8jm-qhv7). The runtime now parses them
  with PHP's own rules (`arg_separator.input`, `max_input_vars`, `max_input_nesting_level`, the
  input filter) without interning the names. OPcache is on by default, and its own handler already
  avoided this; `opcache.enable=0` and engines built without OPcache were affected.
