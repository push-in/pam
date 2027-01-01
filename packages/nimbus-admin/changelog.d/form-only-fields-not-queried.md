### Security

- `q` and `filter` no longer go over a field only the form shows (a field a resource takes off
  the list with `onList(false)`). The list and the record already leave its value out for a user
  who may not update the record, but a search or a filter on it told that user the value from
  `meta.total`, one guess at a time (`?q=secret-48` matched, `?q=secret-49` did not). Such a
  field is now left out of the search and its filter is ignored, and `GET /meta` describes it
  as not filterable. A `belongsTo` field keeps its filter (the children of a `hasMany` use it,
  within the target resource's `query()`), and so does a field shown nowhere that the resource
  made `filterable()` on purpose. To search on a column again, show it on the list.
