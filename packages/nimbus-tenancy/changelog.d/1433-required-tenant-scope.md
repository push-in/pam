### Security

- The tenant scope of `ArcanoTenancy::protect()` is an Arcano required scope
  (push-in/pam-team#1433). A scope given to a query of a protected role
  (`select()->scope(new SoftDeleteScope())`, `select()->scope()`, the `scope` option of
  `load()`) replaced it and read every tenant's rows; it now adds to the tenant scope, and
  only `Select::withoutRequiredScope()` lifts it. Requires `pushinbr/arcano` 0.2.16 (a
  `conflict` refuses older releases).
