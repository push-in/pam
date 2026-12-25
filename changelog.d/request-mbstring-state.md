- **Fixed:** What `mb_detect_order()`, `mb_regex_encoding()`,
  `mb_substitute_character()` and `mb_http_output()` set goes back to the
  worker's boot value when the request ends, as under PHP-FPM. Before, it
  leaked into the later requests of the worker: `mb_ereg*()` with another
  request's regex encoding, `mb_convert_encoding()` dropping characters
  instead of writing `?`, `mb_detect_encoding()` without an explicit order
  detecting something else, all without an error. Only a request that calls
  one of these setters pays for its restore.
