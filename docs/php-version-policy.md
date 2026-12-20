# PHP version policy

PAM embeds **PHP 8.5 by default**. This is a product invariant, not merely the newest entry in a
test matrix.

- Official PAM runtime artifacts embed PHP 8.5.
- `pam init` projects and the official skeleton require PHP `^8.5`.
- Android and Apple builders select the `8.5` catalog channel unless an operator explicitly sets
  `PAM_PHP_VERSION` or passes `--php`.
- Release, container, security, and primary compatibility workflows build against PHP 8.5.

PHP 8.4 may remain in explicit compatibility matrices while maintained. Supporting an older PHP
series does not make it the default and must not change generated manifests, bundled artifacts, or
implicit runtime selection.

The default may move again only as an intentional, documented runtime release with regenerated
artifacts and clean-host certification. Patch releases within the 8.5 channel may advance without
changing this policy.

## Patch floor of the release runtimes

A release announces one PHP patch: `PHP_VERSION` in `c/tools/build-static-php.sh`, which the
static linux-x86_64 engine is built from. The linux-aarch64 runtime ships the shared build instead,
with the `libphp` of [packages.sury.org](https://packages.sury.org/php/) at the version apt has on
the day of the build, and sury can publish a PHP security release later than php.net.

`scripts/check-php-floor.sh` compares a PHP version with that pin.
`scripts/build-release-linux.sh` runs it twice: on `php-config --version` before building the
shared variant, and on the `PHP_VERSION` of the built engine on every variant. On a release
(`release.yml`, `PAM_PHP_FLOOR=enforce`), a PHP behind the pin or on another series fails the
build of that target, so the release does not publish. On a pull request (`PAM_PHP_FLOOR=warn`), it
is a warning annotation.

When the floor fails a release because sury does not have the pinned patch yet, the release
manager chooses one of these, and never removes the check:

- **Wait** until sury publishes the patch, then run the release again. This is the default:
  every target carries the fixes the release notes list.
- **Release without linux-aarch64** when the patch fixes something urgent on the other targets.
  The release notes say that linux-aarch64 stays on the previous release and why, and the next
  release brings it back once sury has the patch.
