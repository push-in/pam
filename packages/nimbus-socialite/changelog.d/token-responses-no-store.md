### Security

- The `SocialLogin` routes answer `Cache-Control: no-store` and `Pragma: no-cache`, as RFC 6749
  section 5.1 requires (CWE-525). With `bindStateToClient: false` the callback sets no cookie, so
  a `ResponseCacheMiddleware` on the routes stored the token response: repeating the callback
  URL, which leaks through history, proxy logs or `Referer`, returned the same login token with
  `x-cache: HIT`. The start route, which carries a fresh state, is not cached either
  (push-in/pam-team#1133).
