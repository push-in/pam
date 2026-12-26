### Security

- The debug panel masks every field that the admin panel and the audit log treat as a secret
  (`EntityFields::isSecretName()` of nimbus), in request bodies, form fields and the query,
  nested keys included. `privateKey`, `seedPhrase`, `mnemonic`, `pin`, `otpCode`,
  `verificationCode`, `backupCodes` and `cvc` were recorded in clear in the worker's memory and
  shown in `/_debug` (push-in/pam-team#1229). With a nimbus core older than 0.8.9 the panel
  masks the exact secret names, as before. Needs nimbus 0.8.22 for the full list: raise the
  `pushinbr/nimbus` constraint in the release.
