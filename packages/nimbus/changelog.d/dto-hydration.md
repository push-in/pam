### Fixed

- `FormRequest::dto()` no longer drops validated fields without an error. A parameter
  `$expiresInDays` also reads the validated key `expires_in_days` when `expiresInDays` is absent
  (the exact key still wins), and `#[Field('key')]` on a promoted parameter names the key. A class
  without constructor parameters gets its public, non-static properties filled, with the same
  rules. A readonly property there is refused with `InvalidArgumentException`, unless an empty
  constructor initialises it and the data has no key for it; a virtual property with only a `get`
  hook is left alone. The error for a missing required value names the keys it looked for.
