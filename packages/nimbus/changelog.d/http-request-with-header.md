### Added

- `HttpRequest::withHeader($name, $value)` returns a copy with the header set (replacing the same
  name in any case) and every other field kept, `resolve` included. The header is validated like
  the constructor's (`InvalidArgumentException`). Decorators that add a header use it instead of
  rebuilding the request, which dropped the fields they did not copy.
