- **Fixed:** a native handler (`Pam\Http\Server::createNative()`) that throws
  after its response started (`$response->writeChunk()`, or `echo` and
  `flush()`) no longer appends the JSON error body to the stream and ends it as
  a success. The status and part of the body are already out, so the response
  is now cut, as under PHP-FPM and FrankenPHP: HTTP/1.1 closes the connection
  without the final chunk (or before the announced `content-length`), and
  HTTP/2 and HTTP/3 reset the stream with `INTERNAL_ERROR`. Clients and proxies
  then see an incomplete transfer instead of accepting a corrupted body. The
  exception is still logged as `Unhandled request exception`, the worker keeps
  serving, and a failure before the first byte still answers 500 with the error
  body (board #1477).
