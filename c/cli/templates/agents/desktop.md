# AGENTS.md

A PAM Desktop 2 app (`pushinbr/pam-desktop`): native windows and widgets, driven by PHP.

## Commands

- `pam composer install`, then `pam desktop init`: install the package and write the app (screens, styles, tests).
- `pam desktop dev`: run the app with reload on changes.
- `pam desktop --help`: every command of the package, including the build and the diagnostics.
- `pam composer test`: run the tests.

## Layout

After `pam desktop init`:

- `index.php`: the app entry point.
- `src/`: screens (`*.pam.php`), navigation, services and styles.
- `tests/`: the tests.
- `pam.json`: the project manifest.

__RUNTIME__
