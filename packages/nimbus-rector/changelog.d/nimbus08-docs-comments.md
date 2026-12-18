### Fixed

- `NimbusSetList::NIMBUS_08` keeps the comment above a `$app->docs(...);` statement when it
  rewrites it to `OpenApiDocs::register($app, ...)`. The rule built a new statement, so a `//`
  comment or a `/** @var ... */` annotation above it was deleted; the `protectTenant()` and
  `openApi()` rewrites already kept theirs.
