- **Changed:** the HTTP access log (`accessLog`, and the 5xx lines logged
  without it) writes `[FILTERED]` in place of the values of the query
  parameters `token`, `access_token`, `refresh_token`, `id_token`, `jwt`,
  `code`, `state`, `password`, `secret`, `client_secret`, `api_key`, `apikey`,
  `key`, `signature`, `sig`, `X-Amz-Signature`, `X-Amz-Security-Token` and
  `X-Amz-Credential` (case-insensitive, after percent-decoding, PHP array keys
  included, each name read the way PHP reads it). Until 2.2.39 the target was logged with its raw query string,
  OAuth codes and reset tokens included. The new `accessLogRedactQuery` server
  option takes a list of names (replacing the default list), `true` (log the
  path only) or `false` (log the query as received).
