### Security

- `PamSocketBroadcaster` no longer signs or accepts a private or presence subscription with an
  `APP_KEY` shorter than 32 bytes (CWE-326). With `APP_KEY=base64:` it derived its signing key
  from an empty key, so anyone could compute a valid `auth` for any `private-*` or `presence-*`
  channel and join it; an API-only application (no session or encrypted cookies, which already
  refused such a key at boot) started without any warning. The broadcaster checks the length
  itself, so this holds with any `pushinbr/nimbus` 0.8 release.

  **For applications:** with a short `APP_KEY`, `POST /broadcasting/auth` now answers `500` and
  `broadcasting:subscribe` is refused, with an error in the log that says how to generate a key,
  as already happened without `APP_KEY`. Set `APP_KEY=base64:<32 random bytes>`.
