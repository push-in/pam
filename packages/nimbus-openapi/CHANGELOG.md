# Changelog

All notable changes to `pushinbr/nimbus-openapi` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.4 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`OpenApiGenerator`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.3 - 2026-12-10

### Security

- The client stubs (`OpenApiGenerator::client()`, `ClientGenerator`) keep each path parameter
  one path segment. The Swift stub encoded it with `.urlPathAllowed`, which lets `/` through:
  `orders_show(id: "1/../../admin")` sent the application's credentials to another path. The
  Kotlin stub used `java.net.URLEncoder` (form encoding: a space became `+`). Now every
  language percent-encodes all but the RFC 3986 unreserved characters (`/` is `%2F`, a space
  `%20`) and refuses `.` and `..`, which a URL resolver reads as dot segments, and an empty value,
  which the router would match to the collection's static route (`DELETE /api/orders/` is
  `DELETE /api/orders`). The Kotlin stub also refuses text that is not valid UTF-16 instead of
  sending `?`. Only the methods of a path item (`get`, `put`, `post`, `delete`, `options`,
  `head`, `patch`, `trace`) become operations: another key of a third-party document, written
  into the stub as the method, could inject code.

### Changed

- An operation with a request body (`->input()`) takes a `body` argument, and the `request`
  function the application passes gets it as a third argument: TypeScript
  `(method, path, body?) => Promise<unknown>`, Kotlin `suspend (String, String, Any?) -> Any?`,
  Swift `(String, String, (any Encodable)?) async throws -> Any`. Before, a POST or PUT stub could
  not send its input. Migration: add the third parameter to your `request` function and pass it
  on as the request body. The TypeScript stub uses only erasable syntax (Node runs it with type
  stripping), and the Swift one starts with `import Foundation`.
- The README and the docs call these minimal client stubs, not typed clients; for types,
  `docs/nimbus/openapi.md` shows `openapi-typescript` + `openapi-fetch`, `openapi-generator`
  and `swift-openapi-generator` on `/docs/openapi.json`.

## 0.8.2 - 2026-12-10

### Fixed

- The document now says what the routes do, so community client generators (`openapi-typescript`, `openapi-generator`, `swift-openapi-generator`) type them:
  - a path parameter constrained with `RouteConstraint` gets its schema (`Integer` → `integer`; `Uuid` → `format: uuid`; `Ulid`, `Slug`, `Alpha` and `AlphaNumeric` → their `pattern`). It was always `string`.
  - The `200` of a `JsonResource` output describes the `{"data": …}` envelope the resource answers with. It was the bare resource. A resource can declare `public static function openApiSchema(): array` to type `data`; without it, `data` stays `{"type": "object"}`.
  - `422 Validation failed` is documented only for operations with an input, not for every `GET` and `DELETE`.
  - The `422` and `500` responses carry their `application/problem+json` body (`components.schemas.ProblemDetails` and `ValidationProblemDetails`, the format of `Nimbus\Http\ProblemDetailsRenderer`).

## 0.8.1 - 2026-12-10

### Security

- `OpenApiDocs`: the `/docs` page loaded `@scalar/api-reference` from jsDelivr with no version
  and no integrity, so any version published to npm, legitimate or not, ran at once on the
  application's origin, where it could read what the browser of whoever opened the page had
  there (session cookies, the CSRF token of a logged-in admin) and act as them. The page now
  loads exactly 1.87.1 with its SHA-384 (`integrity`, `crossorigin`), and the response carries a
  `Content-Security-Policy` that allows that script only (nothing inline, `connect-src 'self'`,
  `frame-ancestors 'none'`), plus `X-Content-Type-Options: nosniff` and
  `Referrer-Policy: no-referrer`.

### Added

- `OpenApiDocs::register(..., assetUrl:, assetIntegrity:)`: Scalar served by the application (a
  path, allowed as `'self'`) or by another `https://` host (with its integrity).

### Fixed

- `/docs` and `/docs/openapi.json` are no longer part of the document they serve.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\OpenApi` (and `App::openApi()`, now `OpenApiGenerator::forApp($app)`) from `pushinbr/nimbus`.
