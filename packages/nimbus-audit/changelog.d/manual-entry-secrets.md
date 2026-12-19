### Security

- Manual entries mask secrets like entity changes do (CWE-532). `withProperties()` and
  `withProperty()` recorded their values in clear, so the common
  `activity('auth')->withProperties(['input' => $request->json()])->log('Password changed')`
  kept the new password, or a reset or API token, in `activity_log` for good, against the
  README's "secrets are never recorded". The value of every secret-named key
  (`AuditLog::SECRET_NAME_PARTS`), at any depth, is now recorded as `***`: in arrays, in
  objects as `json_encode()` writes them (a `JsonSerializable` holding a `token`) and inside
  JSON text under any key (a request body). `null`, numbers, booleans and dates stay, as for
  entities; properties with no secret are written byte for byte as before. `audit:scrub` now
  applies the same rule to the manual entries already in the log: run it after updating.
