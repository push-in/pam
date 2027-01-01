### Security

- `q` only goes over the columns the list shows, and `filter` only over a list column, a field
  the resource made `filterable()` itself, or a `belongsTo` a `hasMany` of its target lists the
  children by. A field off the list (`onList(false)`, with or without `onForm(false)`) reaches
  only the user who may update the record, or nobody: the list and the record leave its value
  out for a user with `viewAny` alone, but a search or a filter on it told that user the value
  from `meta.total`, one guess at a time (`?q=secret-48` matched, `?q=secret-49` did not;
  `?filter[author]=2` counted the posts of that author). Such a field is now left out of the
  search, its filter is ignored, and `GET /meta` describes it as not filterable. To search on a
  column again, show it on the list.
- The options search of a `belongsTo` still finds a target row by the name, title, label, email
  or slug its option label shows, when the target's resource keeps that column off its list.
  Such a column matches only on the rows whose label shows it, in the database query, so rows
  that match only on a hidden value no longer fill the 500 options. A target resource that
  overrides `title()` is searched on its list columns only, and the label search stops at a
  name the label may show but the query cannot check: a virtual or hooked property, a property
  that is not a column, or a name the entity answers through `__isset()`.
