### Security

- `composer.json` conflicts with `spomky-labs/pki-framework` `<1.6.5`. PKSA-5fcg-ymjr-sx1z
  (X.509 name constraints not bound) affects `>=1.6.2,<1.6.5`, and every older release has
  open advisories too (name constraints never enforced before 1.6.2, twelve more fixed in
  1.6.4); 1.6.5 and 1.7.0 are fixed. The library reaches an app through
  `web-auth/webauthn-lib`, which `Passkeys` uses. `Passkeys` asks for no attestation and
  registers no attestation statement support, so it does not run the vulnerable code; an app
  that also uses `webauthn-lib` directly with `packed` or `tpm` attestation would. Composer
  now refuses the vulnerable versions, as it already does for `cbor-php`, `otphp` and
  `webauthn-lib`.
