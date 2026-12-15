- **Security:** the Nimbus skeleton's `Dockerfile` and the Helm chart in `deploy/helm/nimbus`
  default to the current PAM release (2.2.38) instead of 2.2.26, which lacked the security fixes
  of 2.2.27 to 2.2.38. `docker build .` without `--build-arg PAM_VERSION=…` installed 2.2.26, and
  the chart pulled the `nimbus-skeleton:2.2.26` image unless `image.tag` was set. CI now fails
  while either default differs from `PAMC_VERSION`, so the version pull request moves them with
  every release.
- The Nimbus skeleton image sets `PAM_OPCACHE_FILE_CACHE=0`, so its `pam -r` health check works
  with a read-only root filesystem.
