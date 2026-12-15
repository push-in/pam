### Security

- **Security:** the `Dockerfile` builds on PAM 2.2.38 by default instead of 2.2.26, which
  lacked the security fixes of 2.2.27 to 2.2.38 (among them libssh2, curl and OpenLDAP).
  `docker build .` without `--build-arg PAM_VERSION=…` installed 2.2.26. The default now
  follows every PAM release.
- The image's health check works with a read-only root filesystem (`docker run --read-only`, as
  documented). The image sets `PAM_OPCACHE_FILE_CACHE=0`: one-shot `pam` runs on PAM 2.2.29 to
  2.2.38 stopped with "opcache.file_cache must be a full path of an accessible directory" when
  `$HOME/.cache` could not be created, so `pam -r` in `HEALTHCHECK` failed and the container
  never turned healthy.
