- **Security:** the response headers of a request's last outgoing HTTP call
  (`file_get_contents()`, `fopen()` or `get_headers()` on an `http://` URL) are
  dropped when the request ends, as PHP-FPM drops them:
  `http_get_last_response_headers()` in the next request of the worker returned
  them, `Set-Cookie` or tokens of an API response included. A call made by the
  destructor of a handler the end of the request releases is dropped too, and
  so is an error that destructor raises (`error_get_last()`).
