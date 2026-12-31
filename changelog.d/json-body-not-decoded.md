- **Performance:** a request sent as `application/json` is no longer decoded
  by the runtime before the application runs. Every such request paid a
  `json_decode()` of its whole body, whether or not anything read it: 334 µs
  for a 16 KiB body on PHP 8.5, which made a 16 KiB JSON POST about 4× slower
  than the same body sent as `text/plain` (about 7,400 against 32,000 req/s on
  4 workers). **Changes for users:** `$_POST` and PSR-7's `getParsedBody()`
  are now empty for a JSON body, as they are under PHP-FPM, FrankenPHP,
  RoadRunner and Swoole, and as the docs already said; before, they held the
  decoded object. Read JSON with
  `json_decode(file_get_contents('php://input'), true)`, `Request::json()`,
  Nimbus' `FormData`/`Input` (unchanged), or the framework's own body parsing
  (Laravel's `$request->input()`, Slim's `addBodyParsingMiddleware()`,
  Mezzio's `BodyParamsMiddleware`).
  URL-encoded and multipart bodies are parsed into `$_POST` as before.
