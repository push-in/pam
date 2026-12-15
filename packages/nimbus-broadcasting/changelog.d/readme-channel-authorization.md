### Fixed

- The README's "Start here" shows how private and presence channels are authorized (`channel()` rules,
  `routes($app)` and an `Authenticator` in the container) and that `PamSocketBroadcaster` needs `APP_KEY`.
  Followed as it was, a new application's `POST /broadcasting/auth` got a `404`, then a `500` once the route
  was added without an authenticator or without `APP_KEY`.
