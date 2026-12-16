# Changelog

All notable changes to `pushinbr/nimbus-admin` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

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
