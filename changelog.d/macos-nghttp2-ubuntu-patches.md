- **Security:** the macOS `pam` builds its static nghttp2 1.43.0 from Ubuntu's
  `1.43.0-1ubuntu0.5` source package with its security patches, as the Linux
  builds already do. A malformed HTTP/2 frame sequence no longer aborts the
  process on an assertion (CVE-2026-27135), and the library's own limits for
  stream resets (CVE-2023-44487) and CONTINUATION frames (CVE-2024-28182)
  apply on macOS too. `THIRD-PARTY-NOTICES` names that revision, as does the
  Linux x86_64 archive's, which links Ubuntu's `libnghttp2-dev`.
