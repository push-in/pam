# PAM product workspace

One typed PHP domain across Server, Native, and Desktop.

## First vertical flow

- Server exposes `GET /api/status` with integer `versionCode`, `surfaceCode`, and `stateCode`.
- Native fetches `GET /api/status` through OkHttp/URLSession, caps the response
  at 64 KiB, then validates it through `ProductSnapshot::fromArray()` before
  updating native controls.
- Desktop is a PAM Desktop 2 application (`pushinbr/pam-desktop` ^2.1). Its
  home screen (`src/Screens/Home`) reads the same Server endpoint through
  `App\Services\ProductServer` in PHP, caps the response at 64 KiB, rejects
  redirects and cleartext remote origins, and validates it through
  `ProductSnapshot::fromArray()`. Native is shown as unmonitored until a
  trustworthy telemetry channel is connected.
- Native check-ins use the SDK's bounded `OfflineMutationQueue`, persist before
  transport, deduplicate by idempotency key, retry with capped exponential
  backoff, cap the product outbox at 32 entries to remain below native Storage's
  256 KiB value limit, and prune only after a validated Server receipt.
  This example stores only integer codes and opaque idempotency keys; credentials,
  tokens, personal data, and mutation bodies that contain secrets do not belong
  in this general-purpose app storage.

The meanings live in backed enums under `packages/contracts`; transports never
send string status or surface discriminators. `ProductSnapshot::fromArray()`
rejects unknown versions, codes, and field types before application code uses a
remote payload.

## Run

Each command runs from this workspace root. After `pam init --no-install`,
first run `pam composer install` in `apps/server`, `apps/native` and
`apps/desktop`, then `pam format src` in `apps/native`.

```bash
cd apps/server && pam dev index.php
cd apps/native && pam dev
cd apps/desktop && pam desktop dev
pam packages/contracts/tests/contract.php
```

`pam test` from this root runs the tests of the three applications, then
`packages/contracts/tests/contract.php`.

Native and Desktop take their colors from `packages/contracts/design-tokens.json`
(`src/theme.css` in each application). After editing the tokens, run
`pam composer theme` in `apps/native` and in `apps/desktop`; the contract test
fails while either theme is out of date.

Native defaults to `http://127.0.0.1:3000/api/status`. Override it when the
Server uses another origin (Android Emulator commonly reaches the development
host through `http://10.0.2.2:3000/api/status`):

```bash
PAM_PRODUCT_SERVER_URL=https://api.example.com/api/status pam dev
PAM_PRODUCT_MUTATION_URL=https://api.example.com/api/check-ins pam dev
```

Production Native builds enforce HTTPS at the host boundary.
Desktop also rejects cleartext remote origins, redirects, invalid contracts,
and responses larger than 64 KiB. Loopback HTTP remains available for local
development.

## Release

Build each application in its own directory, then generate the deterministic
cross-surface index from this workspace root:

```bash
cd apps/server && pam package
cd ../native && pam package
cd ../desktop && pam package
cd ../.. && pam package
```

The root command requires distributables for surface codes `1`, `2`, and `3`,
rejects symlinks and changing files, and writes `dist/product-release.json`
plus its SHA-256 sidecar with create-new semantics.

`pam release --check` from the root runs Doctor, lint, and tests inside every
application before executing `packages/contracts/tests/contract.php`.

Generated caches, native builds, Composer vendors, and desktop targets remain
inside their owning application and are removable with `pam clean`.
