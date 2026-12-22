### Fixed

- The `unique` and `exists` validation rules, and `ArcanoPresenceVerifier`, refuse a table,
  column, id column or `where()` column with three dot-separated parts (`app.users.email`)
  instead of querying the wrong column (push-in/pam-team#1043). The query builder quotes only
  `table.column` and dropped the rest without an error. `users.email` and `connection.users`
  keep working.
