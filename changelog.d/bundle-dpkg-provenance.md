- **Security:** the Linux PHP bundle takes only unchanged files of installed Debian packages.
  The 2.2.29 linux-aarch64 runtime shipped `libpcre2-8.so.0` (PCRE2 10.47) from the PHP build
  that the release container's PHP setup unpacked into `/usr/lib` outside dpkg, with no pinned
  hash. `scripts/build-php-bundle.sh` now checks libphp, every extension and each of their
  dependencies with `scripts/check-dpkg-provenance.sh`: dpkg must name the package that
  installed the path (the file a symlink resolves to included), and the file's MD5 must equal
  the package's. `scripts/build-release-linux.sh`, which builds the published runtime, refuses
  any other file (`PAM_BUNDLE_PROVENANCE=strict`): it names every such file, then stops without
  a bundle. Other builds name it on stderr and go on (`warn`, the default). The source-built
  libgd and libavif (`GD_PREFIX`), PCRE2 (`PCRE2_PREFIX`) and the pinned PECL timezonedb are
  not system files and are not checked.
