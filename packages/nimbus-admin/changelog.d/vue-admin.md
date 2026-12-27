### Added

- The panel is now a Vue 3 application shipped pre-built in `resources/dist` and served by
  the package itself, over a JSON API (push-in/pam-team#1294, from push-in/pam#247).
  Applications still need no Node. API under `{prefix}/api`: `GET /meta` (texts, CSRF token,
  user, the resources the user may list with their fields, actions and rights, and the tools),
  `GET|POST /resources/{resource}` (list with `page`, `perPage`, `q`, `sort`, `dir`,
  `filter[field]`; create), `GET|PUT|PATCH|DELETE /resources/{resource}/{id}`,
  `POST /resources/{resource}/bulk` (`{action, ids}`) and
  `GET /resources/{resource}/options/{field}` (choices, `q`, at most 500; `record` keeps the
  row an editable record points to). Invalid input answers 422 problem+json with `errors`,
  like any `ValidationException`.
- `AdminPanel::tool(string $name, string $label, \Closure $routes, string $ability = 'viewAdmin')`:
  other packages add screens with their own routes under `{prefix}/api/tools/{name}`, behind
  the panel's middleware and the tool's ability. `GET /api/meta` lists the tools the user may
  open. The app has a built-in view for the `queues` tool of `pushinbr/nimbus-queue-dashboard`
  (`QueueDashboard::admin($panel)`), which polls every 5 s only while the page is visible.
- Vue app (`ui/`, built with Vite from a lockfile, deterministic output): soybean-admin layout
  and theme tokens (vendored, MIT, see NOTICE), fast-crud over Naive UI for lists and forms,
  light and dark themes, en and pt_BR texts from the server. 352 KB gzip in total (JS + CSS),
  125 KB on the first screen.
- The shell sends a Content-Security-Policy without inline scripts (`script-src 'self'`);
  styles allow `'unsafe-inline'` because Naive UI injects its CSS at runtime.

### Changed

- The API keeps every rule of the server-rendered panel: credentials never reach it, a
  password field is never sent (neither in `values` nor in `display`) and left blank keeps its
  value, each resource has its own copy of the fields, dates are read and shown in one zone
  with their seconds, JSON is checked against the property's type, and a `belongsTo` field
  offers, filters and accepts only the target rows its resource's `query()` and `viewAny`
  allow, plus the row the edited record points to. A list or an object sent for a field that
  takes one value is a validation error.
- `pushinbr/nimbus-view` is no longer required.
- Guests get 401 JSON on `{prefix}/api` and the redirect to `loginUrl` on the screens.
- Assets are served from `{prefix}/assets/{file}` (hashed names, immutable cache, gzip once
  per worker when the client accepts it).
- The Composer archive no longer carries `ui/` (the sources); `resources/dist` stays.
- **Upgrade:** HTML routes such as `/admin/{resource}/create` or `/admin/{resource}/{id}/edit`
  are gone; every path under the prefix opens the Vue app, which routes on the client
  (`/admin/resources/{resource}`, `/admin/tools/{name}`). Template overrides passed in
  `views:` no longer apply: change texts with `messages()` and add screens with `tool()`.
  Tests that posted forms with `_token` now send JSON with the `X-CSRF-TOKEN` header (the
  token is in `GET {prefix}/api/meta`, `csrf.token`). The PHP configuration API
  (`AdminPanel::resource()`, `AdminResource`, `AdminField`, `AdminAction`) is unchanged.

### Fixed

- A `NOT NULL` column with a `default` (`#[Column(type: 'integer', default: 0)]`) left blank
  takes its default, on create and on update: the property's default, or the column's when the
  property has none. The meta and the form already showed it as optional, but the save failed
  with "The Price field is required." for a number, date or select column.

### Deprecated

- The `$views` argument of `Admin::panel()` (and of the `AdminPanel` constructor) is ignored
  and emits a deprecation notice.

### Removed

- The server-rendered pages, the `.nim.php` templates, `admin.css` and `admin.js`.
