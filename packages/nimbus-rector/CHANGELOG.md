# Changelog

All notable changes to `pushinbr/nimbus-rector` are documented here.

## 0.2.2 - 2026-12-23

### Fixed

- `NimbusSetList::NIMBUS_08` keeps the comment above a `$app->docs(...);` statement when it
  rewrites it to `OpenApiDocs::register($app, ...)`. The rule built a new statement, so a `//`
  comment or a `/** @var ... */` annotation above it was deleted; the `protectTenant()` and
  `openApi()` rewrites already kept theirs.

## 0.2.1 - 2026-12-12

### Changed

- Requires PHP 8.4 or later (was 8.2). The test suite already needed PHPUnit 13.5,
  which runs on PHP 8.4.1 and later, so 8.2 and 8.3 were declared but never tested;
  Nimbus itself requires 8.4. Applications on PHP 8.2 or 8.3 keep resolving 0.2.0.

## 0.2.0 - 2026-12-02

Upgrade tooling for Nimbus 0.8, whose core moved the optional integrations to
their own packages (same namespaces and class names).

### Added

- `vendor/bin/nimbus-packages`: scans the application (`app`, `bootstrap`, `config`,
  `database`, `routes`, `routes.php`, `src`, `tests`, `index.php` or the paths given)
  for the classes, `view()` calls and methods that moved, lists the packages they need
  and the ones `composer.json` lacks (exit code 1), and with `--write` adds them to
  `require` with `^0.8`. `pushinbr/nimbus-full` counts as every package.
- `NimbusSetList::NIMBUS_08` with `Nimbus08MovedApiRector`: `$app->openApi()` to
  `OpenApiGenerator::forApp($app)`, `$app->docs()` to `OpenApiDocs::register($app)`,
  `$arcano->protectTenant()` to `ArcanoTenancy::protect($arcano)` and
  `$this->fakeBroadcasts()` to `Broadcast::fake()`.

### Fixed

- Class constants no longer declare native types, which PHP 8.2 (the minimum in
  `composer.json`) does not parse.

## 0.1.0 - 2026-11-23

First Packagist release, split to `push-in/nimbus-rector`.

### Added

- `NimbusSetList::LARAVEL_TO_NIMBUS`: class renames (Request/Response, FormRequest, JSON
  resources, HTTP client, `Cache` and `Hash` facades) and four rules:
  `LaravelRequestCallToNimbusRector`, `ResponseHelperToResponseParameterRector`,
  `RouteFacadeToRouterRector` and `AbortToHttpExceptionRector`, with fixture tests.
