### Fixed

- Searching the list or a relation's options for text holding `%` or `_` (`100%`, `a_b`) found
  nothing on SQLite and SQL Server: the pattern was escaped with a backslash, which only MySQL
  and PostgreSQL read by default. The search now writes `LIKE ... ESCAPE '!'` on every driver, so
  `%`, `_`, a backslash and, on SQL Server, `[` match themselves (push-in/pam-team#1396).
