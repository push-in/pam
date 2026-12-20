# AGENTS.md

A PAM product workspace: one PHP domain shared by a Server, a Native app and a Desktop app. Each app under `apps/` has its own `AGENTS.md`; read `README.md` for the first vertical flow.

## Commands

From this root:

- `pam test`: the tests of the three apps, then the contract test.
- `pam packages/contracts/tests/contract.php`: the contract test alone.

Per app, after `pam composer install` in each of `apps/server`, `apps/native` and `apps/desktop` (and `pam format src` in `apps/native`):

- `cd apps/server && pam dev index.php`
- `cd apps/native && pam dev .`
- `cd apps/desktop && pam desktop dev`

## Layout

- `packages/contracts/`: the shared PHP domain (backed enums, `ProductSnapshot`) and `design-tokens.json`. Every app validates remote payloads through it; change the contract first, then the apps.
- `apps/server/`: the API (Nimbus).
- `apps/native/`: the mobile app (PAM Native UI).
- `apps/desktop/`: the desktop app (PAM Desktop).

After editing `design-tokens.json`, run `pam composer theme` in `apps/native` and in `apps/desktop`.

__RUNTIME__
