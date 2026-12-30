# Changelog

All notable changes to `pushinbr/nimbus-admin` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.8 - 2026-12-30

### Security

- Fields named as PINs, one-time codes and wallet keys (`passcode`, `pin_hash`, `otp_code`,
  `verification_code`, `seed_phrase`…) are hidden by default, by the wider
  `EntityFields::isSecretName()` of nimbus, and a number column named
  as a code (`otp_code`, `pin`, `verification_code`; `EntityFields::isSecretCodeName()`) is
  hidden too, keeping its number widget. Counters such as `otp_attempts` stay shown. Requires `pushinbr/nimbus` 0.8.22.

### Added

- `AdminField::file($name, $disk)` and `AdminField::image($name, $disk)`:
  uploads kept on a `Nimbus\Storage` disk (the default disk when `$disk` is null), with
  `accept(list<string>)`, `maxBytes(int)` (10 MiB by default) and `directory(string)`. The
  column holds the path on the disk. The server names the file (random, with the extension of
  the type read from the content by `UploadedFile`); the client's name and `Content-Type`
  never decide the path or the type. `image` takes PNG, JPEG, WebP and GIF unless `accept()`
  says otherwise (no SVG). A file over the limit, of a type the field does not take, or cut
  short by `upload_max_filesize` is a 422 on the field. Saving without a file, or with the
  path the record already has, keeps it; `null` clears it (a validation error when the field
  is `required()`); any other path from the client is ignored. A replaced or cleared file is
  deleted after the record is saved, and the new file is deleted when the save fails. `GET
  /meta` describes the fields with `file: {accept, maxBytes}` (`null` on other fields), items
  of a resource with file fields carry `files: {field: {url, name}}` with a temporary URL of
  the disk (15 minutes; the public URL on a disk without temporary URLs), and the Vue app
  shows a file input with a preview, a thumbnail or link in the list, and sends the form as
  `multipart/form-data` when a file is chosen. An edit with a file goes to the new
  `POST /api/resources/{resource}/{id}/update` (saved like `PUT`), so PAM streams the upload
  and a file over the limit is a 422 on the field when editing too, not the runtime 413 a
  buffered `PUT` body over the listener limit gets. A file field on a panel without
  `StorageServiceProvider`, or on `pushinbr/nimbus` before 0.8.22, fails `GET /meta` with a
  `LogicException`.
- `AdminPanel::allowImagesFrom(...$origins)`: origins the panel's CSP lets images load from,
  for thumbnails on a disk in another domain (an S3 bucket).
- `AdminField::hasMany($relation, ChildEntity::class)`: the children of
  a has-many relation on the parent's detail. Each row of the list gets a **View** button that
  opens a panel with one table per `hasMany` field: the child resource's own list filtered by
  its `belongsTo` field back to the parent (`filter[field]={id}`), paginated with its `perPage`,
  with its list columns, an **Edit** button per child and a **New** button that opens the
  child's form with the parent already chosen. `EntityMetadata` now reads `HAS_MANY` relations.
  `GET /meta` describes the field with `relation: {resource, field}` and leaves it out for a
  user without `viewAny` on the child. A field without a child resource, without the relation
  or whose child resource has no filterable `belongsTo` back to the parent fails `GET /meta`
  with a `LogicException` naming what is missing. The resource page opens its create form with
  `?new=1&with.<field>=<value>` and a record's edit form with `?edit=<id>`.
- The panel is now a Vue 3 application shipped pre-built in `resources/dist` and served by
  the package itself, over a JSON API (from push-in/pam#247).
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

- The panel's CSP allows `blob:` images (`img-src 'self' data: blob:`), for the preview of a
  picked image before it is uploaded.
- A `belongsTo` list filter with an id the field would not offer (a deleted record, an unknown
  id, a row outside the target resource's `query()`) matches no row instead of being ignored,
  so the children panel of a parent that is gone is empty rather than the whole child list.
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

### Deprecated

- The `$views` argument of `Admin::panel()` (and of the `AdminPanel` constructor) is ignored
  and emits a deprecation notice.

### Removed

- The server-rendered pages, the `.nim.php` templates, `admin.css` and `admin.js`.

### Fixed

- A save the database refuses (a duplicate on a unique index, a foreign key to a missing row,
  null in a `NOT NULL` column, a `CHECK`) answered 500 and the Vue app showed "Internal Server
  Error". It is now a 422 with the panel's `conflict` message under
  `errors._`, about the record rather than a field, and the Vue app shows it on the form. The
  body carries no SQL, table, constraint or value; the driver's message is logged as a
  `warning`. Files uploaded for that save are still deleted.
- Searching the list or a relation's options for text holding `%` or `_` (`100%`, `a_b`) found
  nothing on SQLite and SQL Server: the pattern was escaped with a backslash, which only MySQL
  and PostgreSQL read by default. The search now writes `LIKE ... ESCAPE '!'` on every driver, so
  `%`, `_`, a backslash and, on SQL Server, `[` match themselves.
- A `NOT NULL` column with a `default` (`#[Column(type: 'integer', default: 0)]`) left blank
  takes its default, on create and on update: the property's default, or the column's when the
  property has none. The meta and the form already showed it as optional, but the save failed
  with "The Price field is required." for a number, date or select column.

## 0.8.7 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`Nimbus\Admin\Admin` (and the app's own resource)). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.6 - 2026-12-14

### Security

- A `belongsTo` field follows the target entity's own rules. Its options on the form and in the
  list filter, and the id the form may send, are limited to the rows the target resource's
  `query()` returns, and to none when the user lacks `viewAny` on the target. Before, the options
  listed up to 500 rows of the target with no scope or policy, and the form accepted any id: an
  admin the application had scoped to some records (a `query()` on the resource, or a policy that
  denies `viewAny`) saw the titles of the others in every relation select, and could link a record
  to one of them. The record the edited row already points to stays available, so saving another
  field never unlinks it. The edit form now loads belongsTo relations, so it preselects the
  current one: it used to show "Choose..." and make every save pick the relation again.

## 0.8.5 - 2026-12-10

### Security

- Fields with a secret name are hidden by default, by the rule of the audit log
  (`Nimbus\Database\EntityFields::isSecretName()`): a property or column whose name contains
  `password`, `secret`, `token`, `apikey`, `credential`, `session` or another part of
  `EntityFields::SECRET_NAME_PARTS`. Only names starting with `password` were hidden, so a string
  `accessToken`, `client_secret`, `webhook_secret`, `api_key` or `smtp_password` was shown in
  clear on the list and the edit form to anyone with access to the panel. Numbers, booleans,
  dates and times under such names (`tokenExpiresAt`, `tokenCount`) stay shown, and a resource
  that shows one of these fields again with `onForm()` still keeps its value on save. Requires
  `pushinbr/nimbus` 0.8.9 (`EntityFields::isSecretName()`): the release raises the floor to `^0.8.9`.

## 0.8.4 - 2026-12-10

### Fixed

- A resource that shows a `password*` field again (`$fields['passwordHistory']->onForm()`, as
  the docs describe) no longer erases its value on save. Since 0.8.2 those fields were
  `password` inputs whatever their column, rendered empty, so saving the form wrote `NULL` over
  a `text`, `json` or `enum` column. They now keep the widget of their column (textarea, JSON
  editor, select) and stay hidden by default; only a `string` column is a `password` input, and
  a `password` input left blank when editing keeps the stored value.
- A `json` field whose JSON the property cannot hold (text for an `array` property, `"x"` or
  `12`) is a validation error on the field, not an HTTP 500 (`TypeError`). A property typed
  `string` and not `array` (a `json` column without a typecast) receives the JSON as typed, so
  `"dark"` and `null` are no longer written back as `dark` and SQL `NULL`.

## 0.8.3 - 2026-12-09

### Security

- Resources of the same entity no longer share their fields. The panel built every resource's
  fields from the same `AdminField` objects, which it keeps for the worker's life, so in the
  persistent PAM runtime a resource that showed fields again or lifted `readonly()` changed
  the other resources of the entity too: once anyone opened such a resource, a restricted
  resource listed and searched `api_token` and `totp_secret` values and wrote them on save,
  and any field another resource made writable (a `role` the support resource shows
  read-only) could be written through the restricted resource. Each resource now gets its own
  copies of the default fields. Credentials are no longer panel fields at all, and saving
  checks again that no credential is written, whatever a resource changes in its fields, then
  or later. PHP-FPM, which builds the panel on every request, was not affected. Panels that
  ran 0.8.2 or earlier with two resources over one entity, one of them showing fields again,
  should rotate the API tokens and two-factor secrets of that entity.

## 0.8.2 - 2026-12-08

### Security

- Credential fields never reach the panel. A field whose property or column name is in `Nimbus\Database\EntityFields::SECRETS` (`password`, `password_hash`, `remember_token`, `api_token`, `token_hash`, `secret`, `two_factor_secret`, `two_factor_recovery_codes`, `totp_secret` and `recovery_codes`, in any spelling such as `apiToken`) is a hidden field whatever its column type: it stays out of the list, search, filters, sorting and form, and the panel never writes it, even when a resource's `fields()` shows it again. Up to 0.8.1 the panel compared a shorter list with property names only, so camelCase properties (`rememberToken`, `apiToken`, `twoFactorSecret`) and `text` or `json` columns (`secret`, `two_factor_recovery_codes`) were listed and editable. Panels that ran 0.8.0 or 0.8.1 over such entities should rotate those tokens and secrets.
- Other fields whose property or column name starts with `password` (`passwordConfirmation`,
  a `text` or `json` `password_history`) are hidden by default, as the documentation says,
  unless they hold a number, a boolean, a date or a time (`passwordChangedAt`); a resource's
  `fields()` can still show them. Up to 0.8.1 that rule came after the column types, so a
  `text`, `json` or `enum` column named `password*` was listed and editable.
- Requires `pushinbr/nimbus` 0.8.4, the first release with `EntityFields`.

## 0.8.1 - 2026-12-08

### Fixed

- Saving a form no longer moves its dates. The panel showed a `datetime` in the zone of the
  database connection (UTC by default) and read the submitted value in the PHP default zone,
  so every save shifted it by the offset between the two (+3 hours per save in
  `America/Sao_Paulo`), even when nobody touched the field. A `datetime` is now shown, in the
  list and in the form, and read back in the PHP default zone (`date_default_timezone_get()`).
  A `date` was read at midnight of the PHP default zone, which moved it back one day per save
  east of UTC (`Asia/Tokyo`). `date` and `time` values are now shown and read in the zone of
  the connection, where Arcano reads and writes them, also when the resource validates with
  an `Input` class.
- Saving a form keeps the seconds of `datetime` and `time` values. The form shows them when
  there are any, with `step="1"`, which browsers need to submit seconds.
- Saving an entity with a `time` column read as `DateTimeImmutable` (Arcano's default cast
  for `time` columns) failed with HTTP 500. The typed time is now written on the day the
  property already had, or on 1970-01-01 for a new record.

Records saved through the panel while the PHP default zone was not UTC may hold shifted
`datetime` values, and east of UTC shifted `date` values too. The panel cannot tell a shifted
value from a correct one, so nothing repairs them automatically: check those columns on the
entities edited through the panel. Panels that override `field.nim.php` need the new
`step="1"` condition on the date and time inputs to submit values with seconds.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\Admin` and the panel templates in `resources/admin` from `pushinbr/nimbus`.
