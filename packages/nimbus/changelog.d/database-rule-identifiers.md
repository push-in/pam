### Security

- The `unique` and `exists` validation rules refuse a table, column, id column or `where()`
  column that is not a plain identifier (letters, digits and `_`, up to three dot-separated
  parts), with an `InvalidArgumentException` before any query runs (CWE-89, push-in/pam-team#1034).
  The query builder quotes names but passes expressions through, so an application that built a
  string rule from request input, the Laravel habit `'unique:users,email,' . $id`, let a comma
  in `$id` put an SQL expression in the id column slot, and the outcome of the validation could
  leak columns of the matched row. Affected: 0.7.0 to 0.8.19. The same check covers
  `exists:table` with the column taken from a client-chosen key (`'meta.*'`) and the
  `ArcanoPresenceVerifier` for any other caller; the entity-class check no longer hands a rule's
  table name to the autoloaders unless it is shaped like a class name.

  **For applications:** rules with literal names keep working. A rule whose table or column was
  not an identifier now throws where it used to build SQL; build it with
  `Rule::unique($table, $column)->ignore($id)` and keep request values out of rule strings.
