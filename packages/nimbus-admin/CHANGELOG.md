# Changelog

All notable changes to `pushinbr/nimbus-admin` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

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
