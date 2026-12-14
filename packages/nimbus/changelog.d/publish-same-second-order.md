### Fixed

- `ArcanoMigrationManager::publish()` numbers the files it writes in the same second
  (`{timestamp}_0_…`, `_1_…`), so migrations published one after the other run in that order.
  Every call used to restart at `_0_`, and `migrate()` then ran same-second files in an
  arbitrary order: `add_webauthn_credential_kind` of nimbus-2fa, published right after
  `create_two_factor_tables` as its documentation says, ran first on a new database and failed
  (`Undefined column 'subject' in 'webauthn_credentials'`). Files published before this release
  keep their name: when two migrations of `database/migrations` share the timestamp and the
  `_0_` and one depends on the other, rename the later one to `_1_`.
