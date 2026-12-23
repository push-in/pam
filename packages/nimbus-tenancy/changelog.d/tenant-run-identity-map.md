### Security

- A worker running jobs of several tenants kept the entities of one tenant's job in Arcano's
  identity map after `endScope()`, and a lazy relation (a `belongsTo` with the default load) of
  the next tenant's job resolved to them without the tenant condition: an invoice of tenant B
  pointing at an order of tenant A returned A's order (push-in/pam-team#1058). The new
  `ArcanoTenancy::run($arcano, $tenant, $work)` opens the tenant scope, empties the identity map,
  runs `$work` and, even when it throws, ends the scope and empties the map again, so it is also
  safe after a job that still opens the scope by hand; the documented job pattern now uses it.
  The docs also warn that the `exists` and `unique` rules do not apply the tenant scope and
  show the rule with the tenant column.
