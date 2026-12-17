### Security

- `CacheResponse` adds `Vary: Accept, X-Requested-With, X-PJAX` to every response it marks, after
  the names the response already lists. Laravel answers JSON or HTML by those headers
  (`expectsJson()` in the exception handler, `wantsJson()` in controllers), and PAM's edge cache key
  does not include them: the first request with `Accept: application/json` or
  `X-Requested-With: XMLHttpRequest` stored its JSON (a 404 from the default handler is enough), and
  the cache served that JSON to every browser on the URL until it expired. Likewise, one XHR with
  `X-PJAX` stored HTML for every XHR that expected JSON. The cache now keeps one variant per value,
  within its 16 variants per URL.
