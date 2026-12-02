# Changelog

All notable changes to `pushinbr/nimbus-admin` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

## 0.8.2 - 2026-12-02

The panel is now a Vue 3 application shipped pre-built in `resources/dist` and served by
the package itself, over a JSON API. Applications still need no Node.

### Added

- JSON API under `{prefix}/api`: `GET /meta` (texts, CSRF token, user, the resources the
  user may list with their fields, actions and rights, and the tools), `GET|POST
  /resources/{resource}` (list with `page`, `perPage`, `q`, `sort`, `dir`,
  `filter[field]`; create), `GET|PUT|PATCH|DELETE /resources/{resource}/{id}`,
  `POST /resources/{resource}/bulk` (`{action, ids}`) and
  `GET /resources/{resource}/options/{field}` (relation choices, `q`, at most 500).
  Invalid input answers 422 problem+json with `errors`, like any `ValidationException`.
- `AdminPanel::tool(string $name, string $label, \Closure $routes, string $ability = 'viewAdmin')`:
  other packages add screens with their own routes under `{prefix}/api/tools/{name}`,
  behind the panel's middleware and the tool's ability. `GET /api/meta` lists the tools
  the user may open; an ability other than `viewAdmin` must be granted by a Gate rule or
  a before() hook. The app has a built-in view for the `queues` tool of
  `pushinbr/nimbus-queue-dashboard` (polls every 5 s only while the page is visible).
- Vue app (`ui/`, built with Vite from a lockfile, deterministic output): soybean-admin
  layout and theme tokens (vendored, MIT, see NOTICE), fast-crud over Naive UI for lists
  and forms, light and dark themes, en and pt_BR texts from the server. 357 KB gzip in
  total (JS + CSS), 126 KB on the first screen; the CI fails above 438,000 bytes.
- The shell sends a Content-Security-Policy without inline scripts (`script-src 'self'`);
  styles allow `'unsafe-inline'` because Naive UI injects its CSS at runtime.

### Changed

- `pushinbr/nimbus-view` is no longer required.
- Guests get 401 JSON on `{prefix}/api` and the redirect to `loginUrl` on the screens.
- Assets are served from `{prefix}/assets/{file}` (hashed names, immutable cache, gzip
  once per worker when the client accepts it); they were under `{prefix}/_assets/`.
- The Composer archive no longer carries `ui/` (the sources); `resources/dist` stays.

### Removed

- The server-rendered pages, the `.nim.php` templates, `admin.css` and `admin.js`.

### Deprecated

- The `$views` argument of `Admin::panel()` (and of the `AdminPanel` constructor) is
  ignored and emits a deprecation notice; it will be removed in 0.9.

### Upgrade

- HTML routes such as `/admin/{resource}/create` or `/admin/{resource}/{id}/edit` are
  gone; every path under the prefix opens the Vue app, which routes on the client
  (`/admin/resources/{resource}`, `/admin/tools/{name}`). Links into the panel should
  point to the prefix or to those paths.
- Template overrides passed in `views:` no longer apply. Change texts with `messages()`
  and add screens with `tool()`.
- Tests that posted forms with `_token` now send JSON with the `X-CSRF-TOKEN` header
  (the token is in `GET {prefix}/api/meta`, `csrf.token`).
- A reverse proxy that cached `/admin/_assets/*` can drop that rule; `/admin/assets/*`
  files never change for a given name.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Admin` and the panel templates in `resources/admin` from `pushinbr/nimbus`.
