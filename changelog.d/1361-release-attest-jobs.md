- **Security:** release attestations are requested only by jobs that build
  nothing. The Android runtime job, which runs the NDK, the SDK tools and the
  PHP build, and the publish job no longer get an OIDC token. Every build job
  reports its artifact ID and the SHA-256 of its archive; `attest` (the four
  target archives) and the new `attest-assets` (the Android runtime bundle and
  `install.sh`) check nothing out, download the artifacts by ID, refuse any
  file whose digest or name differs from the reported one, and attest only the
  files they checked. Before, `attest` attested every `dist/*.tar.gz` of the
  `pam-*` artifacts against the `.sha256` shipped inside them. The publish job
  refuses an `install.sh` other than the attested one, and pull requests
  rehearse the archive check in `platform-validation.yml` (board #1361).
