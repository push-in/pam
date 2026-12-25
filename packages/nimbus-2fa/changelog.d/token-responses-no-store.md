### Security

- The login routes of `TwoFactorRoutes` (`/two-factor/challenge`, `/two-factor/passkey/options`
  and `/two-factor/passkey`) answer `Cache-Control: no-store` and `Pragma: no-cache`, like the
  management routes that return secrets, as RFC 6749 section 5.1 requires of token responses
  (CWE-525, push-in/pam-team#1133).
