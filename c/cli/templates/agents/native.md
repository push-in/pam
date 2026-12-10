# AGENTS.md

A PAM Native app (core primitives): the UI is written in PHP and rendered with native Android and iOS views.

## Commands

- `pam composer install`, then `pam format src`.
- `pam dev .`: run the app with reload on changes.
- `pam test`: run the PHPUnit suite inside PAM.
- `pam format src` and `pam lint`: format the code and run the static checks.
- `pam mobile doctor`: check the Android and iOS toolchains; `pam mobile --help` lists the build, run and device commands.
- `pam make:screen Name`, `pam make:component Name`: generators.
- `pam build . --release`: the release build.

## Layout

- `index.php`: registers the components of `src/` and runs the root component (`App\Hello`).
- `src/`: components and screens (`App\` namespace).
- `pam-native.json`: the app manifest: name, application id, platforms, permissions and plugins.
- `tests/`: PHPUnit tests.
- `pam.json`: the project manifest.

Native features (camera, location, notifications…) come from `pushinbr/pam-native-*` plugins added with Composer; declare the permissions they need in `pam-native.json`.

__RUNTIME__
