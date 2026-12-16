# Changelog

All notable changes to `pushinbr/nimbus-view` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## 0.8.2 - 2026-12-16

### Fixed

- The README's "Start here" imports what it uses (`ViewServiceProvider`). Copied as it was, it
  stopped every worker at boot with `Class "…" not found`.

## 0.8.1 - 2026-12-11

### Changed

- Requires `pushinbr/nimbus` 0.8.11 or newer, whose `Nimbus\Testing\TestCase` removes the template
  error handler after each test.

### Fixed

- A warning or notice raised while a template renders (an undefined variable, a missing array
  key, a property read on `null`) now fails the render with a `ViewException` that names the
  `.nim.php` file and line, as an exception in the template already did. Before, PHP printed
  the warning against "eval()'d code" with no template name and the page rendered with a blank
  where the value was, with status 200. `ViewServiceProvider::boot()` installs one error handler
  for this, as Laravel's `HandleExceptions` does; it only converts errors of the Fiber that is
  rendering, and passes every other error, `@`-silenced expressions and deprecations to the
  handler that was installed before it, so other requests that run while a template waits on
  I/O under PAM are not affected. An error tracker installed after boot that reports an error as
  handled without calling the previous handler turns the conversion off. Application tests on
  `Nimbus\Testing\TestCase` need `pushinbr/nimbus` 0.8.11, which removes the handler after each
  test; with an older one PHPUnit reports each test that boots the application as risky.

  **Behaviour change:** a template that relied on such a warning being ignored now answers 500;
  use `{{ $value ?? '' }}` (or `@isset`) for values that may be missing.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\View`, the `view()` helper and `bin/nimbus-views` from `pushinbr/nimbus`.
