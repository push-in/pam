### Security

- `AuthRoutes` answers `POST {path}/token/refresh` with `Cache-Control: no-store` and
  `Pragma: no-cache`, as RFC 6749 section 5.1 requires of token responses (CWE-525): a browser,
  proxy or CDN no longer keeps the new token pair (push-in/pam-team#1133).
