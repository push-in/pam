### Security

- **Security:** the `Dockerfile` builds on PAM 2.2.38 by default instead of 2.2.26, which
  lacked the security fixes of 2.2.27 to 2.2.38 (among them libssh2, curl and OpenLDAP).
  `docker build .` without `--build-arg PAM_VERSION=…` installed 2.2.26. The default now
  follows every PAM release.
