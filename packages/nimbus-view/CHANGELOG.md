# Changelog

All notable changes to `pushinbr/nimbus-view` are documented here. The package follows the
minor version of `pushinbr/nimbus` it is built for (see
[VERSIONING.md](https://github.com/push-in/pam/blob/main/packages/nimbus/docs/VERSIONING.md)).

## Unreleased

### Fixed

- A warning or notice raised while a template renders (an undefined variable, a missing array
  key, a property read on `null`) now fails the render with a `ViewException` that names the
  `.nim.php` file and line, as an exception in the template already did. Before, PHP printed
  the warning against "eval()'d code" with no template name and the page rendered with a blank
  where the value was, with status 200. `@`-silenced expressions and deprecations still go to
  the previous error handler, which is restored after each render. The handler only converts
  errors of the Fiber that is rendering, so other requests that run while a template waits on
  I/O under PAM are not affected.

  **Behaviour change:** a template that relied on such a warning being ignored now answers 500;
  use `{{ $value ?? '' }}` (or `@isset`) for values that may be missing.

## 0.8.0 - 2026-12-02

First release as a separate package. The code shipped inside `pushinbr/nimbus`
up to 0.7.0; namespaces and class names are unchanged.

### Moved

- `Nimbus\View`, the `view()` helper and `bin/nimbus-views` from `pushinbr/nimbus`.
