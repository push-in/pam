- **Changed:** the HTTP access log (`accessLog`, and the 5xx lines logged
  without it) writes `[FILTERED]` in place of the values of the query
  parameters `token`, `access_token`, `code`, `state`, `password`, `signature`
  and `secret` (case-insensitive, after percent-decoding, PHP array keys
  included). Until 2.2.38 the target was logged with its raw query string,
  OAuth codes and reset tokens included. The new `accessLogRedactQuery` server
  option takes a list of names (replacing the default list), `true` (log the
  path only) or `false` (log the query as received).
