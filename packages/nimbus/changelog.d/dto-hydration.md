### Fixed

- `FormRequest::dto()` no longer drops validated fields without an error. A parameter
  `$expiresInDays` also reads the validated key `expires_in_days` when `expiresInDays` is absent
  (the exact key still wins), and `#[Field('key')]` on a promoted parameter names the key. A class
  without constructor parameters gets its public, non-static properties filled, with the same
  rules; a readonly property there is refused with `InvalidArgumentException`. The error for a
  missing required value names the keys it looked for.
