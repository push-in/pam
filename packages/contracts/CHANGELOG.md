# Changelog

All notable changes to `pushinbr/pam-contracts` are documented here. The
package follows Semantic Versioning. PAM's build reads the first released
`## X.Y.Z` header below as the version its local path repository offers.

## Unreleased

## 1.2.0 - 2026-12-02

- Publish the transport contracts under `Pam\Contracts\Transport` (provider,
  application, descriptor, worker, message, and result types). They lived in
  this directory but were missing from the published 1.1.0 package, which
  `pushinbr/nimbus` (`App::transport()`) already relies on. Released from the
  `push-in/pam-contracts` mirror as tag `v1.2.0`.

## 1.1.0 - 2026-08-21

- Release published with PAM 2: HTTP, package, and runtime compatibility
  contracts. This changelog starts here; earlier changes are in the root PAM
  CHANGELOG.md.
