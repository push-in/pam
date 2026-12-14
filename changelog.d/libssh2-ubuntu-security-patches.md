- **Security:** the Linux x86_64 engine builds libssh2 (curl's SCP and SFTP) from Ubuntu's
  `1.11.1-1ubuntu0.26.04.4` source package, with its security patches, instead of the 1.11.1
  release 2.2.37 compiled as published. That release lacks the fixes of 2026, which upstream has
  only on its development branch: a server could overflow the client's heap before
  authentication (CVE-2026-55200, CVE-2026-66035, CVE-2026-66033 in AES-GCM on OpenSSL), and
  CVE-2026-55199, CVE-2026-66032, CVE-2025-15661, CVE-2026-58050, CVE-2026-58051 and
  CVE-2026-7598 cover SFTP, public key and user authentication parsing. PHP code that opens an
  `sftp://` or `scp://` URL with curl, or passes a user's URL to curl without restricting
  `CURLOPT_PROTOCOLS_STR`, was exposed to a hostile server. `curl_version()` still reports
  `libssh2/1.11.1`, and `THIRD-PARTY-NOTICES` names the Ubuntu revision. A release now also fails
  while Ubuntu 26.04 publishes a newer libssh2 revision than the build's.
