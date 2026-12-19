- **Security:** an exception a handler creates no longer carries the incoming request in the trace
  arguments of the runtime frames that dispatched it: the `Authorization` and `Cookie` headers, the
  query string, the body and the prebuilt `$_SERVER` of an HTTP request (native server, embedders'
  `Runtime::beginHttpDispatch()` and PSR-15 dispatch), and the payload of a WebSocket event. Error
  reporters that export frame arguments (Sentry's `vars`) sent them out. `#[\SensitiveParameter]`
  also covers the headers, query and body given to `Pam\Http\Request`, the headers and body of a
  `Pam\Http\ClientResponse`, and the header values, cookie value and JSON data given to
  `Pam\Http\Response`. `Request::json()`, `ClientResponse::json()` and `Response::json()` throw
  their `JsonException` from their own frame, so `json_decode()`'s and `json_encode()`'s frame no
  longer shows the body; the message and code are unchanged.
