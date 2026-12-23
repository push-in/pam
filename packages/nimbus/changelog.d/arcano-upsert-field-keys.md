### Security

- `ArcanoManager::firstOrCreate()`, `createOrFirst()` and `updateOrCreate()` accept only field
  names of the entity (and of its inheritance parents) as `$attributes` keys, plus relation
  names in `$values`, and throw `InvalidArgumentException` before any query for any other key
  (push-in/pam-team#1050). The keys reached `Select::where()` as identifiers, and the query
  builder kept a key with an expression (`id*0+(substr(secret,1,1)='S')`) as raw SQL: an app
  that passed request data whole as `$attributes` let the client read any column of the table
  one bit per request, and `updateOrCreate()` wrote `$values` into the row the client picked.
  A column name that differs from its field name (`owner_id` for `ownerId`) or a relation path
  (`owner.name`) is now refused too; use the field name.
