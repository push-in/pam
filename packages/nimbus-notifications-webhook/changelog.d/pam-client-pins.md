### Changed

- Inside PAM 2.2.42 and later, with `pushinbr/nimbus` 0.8.20, the default transport is the PAM
  client, which now connects to the checked addresses without blocking the worker; curl was the
  default whenever ext-curl was loaded (push-in/pam-team#447). Elsewhere, or on an older PAM, curl
  stays the default.
