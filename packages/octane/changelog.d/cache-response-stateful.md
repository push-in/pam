### Fixed

- `CacheResponse::STATEFUL` lists `Illuminate\Foundation\Http\Middleware\PreventRequestForgery`, the
  CSRF middleware the `web` group of Laravel 13 runs. `withoutMiddleware()` matches class names
  exactly, so a cached web route that removed `STATEFUL` as documented still ran it without a
  session and answered every request with 500 "Session store not set on request.".
