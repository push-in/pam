- **Added:** `fastcgi_finish_request()` in the native handler
  (`Pam\Http\Server::createNative()`), with PHP-FPM semantics: the output
  buffers, `header()` and `http_response_code()` go to the client as a complete
  response (HTTP/1.1, HTTP/2 and HTTP/3, also after a stream started), and the
  handler runs on with its `maxConcurrentRequests` slot, its timeout, its body
  and its uploads. A plain response goes out during the call and the handler
  goes on at once, without suspending; ending a stream that already started is a
  wait, like a `Pam\Async` one, so a request that is ready in the same worker
  may run before the handler goes on. Later output is dropped. Symfony's
  `Response::send()` calls it, so `kernel.terminate` listeners no longer add to
  the response time. It returns `false` outside a native handler's request.
