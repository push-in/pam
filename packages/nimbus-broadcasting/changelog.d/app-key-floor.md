### Security

- `PamSocketBroadcaster` no longer signs private and presence joins with an `APP_KEY` shorter
  than 32 bytes (CWE-326). With `APP_KEY=base64:` the signing key was empty, so anyone could
  compute the `auth` of `broadcasting:subscribe` and join any `private-*` or `presence-*`
  channel. The broadcaster checks the length itself, so the fix does not depend on the
  `pushinbr/nimbus` version (whose `Crypt::keyFromEnvironment()` now refuses such a key too).

### Changed

- `new PamSocketBroadcaster()` checks `APP_KEY` when it is set, so a short or malformed key
  fails at boot, not at the first private subscription. Without `APP_KEY` (or with an empty
  one), public channels keep working and signing a private join fails, as before.
