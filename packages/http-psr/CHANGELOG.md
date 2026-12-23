# Changelog

## 1.0.3 - 2026-12-23

- `new Request()`, `new ServerRequest()` and `new Response()` accept a header array with a numeric
  name such as `123`, a valid token that PHP stores as an int key, including the array
  `getHeaders()` returns. They threw a `TypeError` instead.

## 1.0.2 - 2026-12-13

- **Security:** a header name with a final line feed (`"X-A\n"`) is rejected: the name pattern
  lacked the `D` modifier, so `$` matched before that newline and the name went out as a malformed
  header line. A header value with a NUL byte, or with a CR, LF or NUL at either end, is rejected
  like one with a line break inside, instead of the outer ones being trimmed away; only spaces and
  tabs around a value are trimmed. The reason phrase given to `new Response()` or
  `createResponse()` is checked like the one given to `withStatus()`: a CR, LF or NUL is rejected.

## 1.0.1 - 2026-12-09

- **Security:** `Uri::getPath()` and the request target keep a single leading slash, and a URI
  without an authority prints one. A request for `//evil.example/x` used to reach the application
  with that path and request target, so redirecting to "the page asked for" sent
  `Location: //evil.example/x`, which browsers read as another host (an open redirect).
- `Uri` percent-encodes the path, query, fragment and user information it is given, without
  encoding an existing `%XX` again: `withUserInfo('foo@evil.example')` no longer makes other
  parsers read `evil.example` as the host. The standard port of the scheme is reported as `null`
  and left out of the authority. A host with `@` or `\` is rejected: browsers read `\` as `/`,
  PHP's `parse_url()` does not, so the two would see different hosts.
- The `Host` header a request takes from its URI is `host[:port]`, without the user information.
- `withHeader()`/`withAddedHeader()` with an empty list and `withParsedBody()` with a scalar throw
  `InvalidArgumentException` (the latter threw a `TypeError`).
- `composer test` runs the PSR-7 conformance suite of `php-http/psr7-integration-tests` (the one
  `nyholm/psr7`, `slim/psr7` and `laminas-diactoros` use): 183 tests, 0 failures. Before this
  release, 13 failed and 4 errored.

## 1.0.0 - 2026-08-22

- Publish the PSR HTTP interoperability layer under the permanent
  `pushinbr/pam-http-psr` product-family name.
- Preserve the existing `Pam\Http\Psr7` and `Pam\Http\Psr15` public namespaces.
