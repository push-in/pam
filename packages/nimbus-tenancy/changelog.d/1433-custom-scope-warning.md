### Security

- The README and `docs/nimbus/tenancy.md` warn that, with Arcano 0.2.15 and older, a scope
  given to a query of a protected role (`select()->scope(...)`, `select()->scope()`, the
  `scope` option of `load()`) replaces the tenant scope and reads every tenant's rows
  (push-in/pam-team#1433). Add filters with `where()`, which keeps the tenant scope.
