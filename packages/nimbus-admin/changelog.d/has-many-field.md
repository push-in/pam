### Added

- `AdminField::hasMany($relation, ChildEntity::class)` (push-in/pam-team#1388): the children of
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

### Changed

- A `belongsTo` list filter with an id the field would not offer (a deleted record, an unknown
  id, a row outside the target resource's `query()`) matches no row instead of being ignored,
  so the children panel of a parent that is gone is empty rather than the whole child list
  (push-in/pam-team#1388).
