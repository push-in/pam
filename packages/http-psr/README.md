# PAM HTTP PSR

[Documentation](https://pamphp.com/packages/psr/)

PSR-7, PSR-15 and PSR-17 interoperability for Pam using the official PHP-FIG
interfaces.

## Start here

PAM PSR is a Composer package for the PAM Runtime; it is not a standalone
runtime. Install PAM first, open your application directory, and add the
package through PAM's Composer toolchain:

```bash
curl --proto '=https' --proto-redir '=https' --tlsv1.2 \
    --connect-timeout 15 --max-time 60 --max-filesize 1048576 -fsSL \
    https://pamphp.com/install | sh

pam doctor
cd my-app
pam composer require pushinbr/pam-http-psr
```

Pass a PSR-15 handler and middleware to `Nimbus\App::handler()` and
`Nimbus\App::middleware()`; Pam converts native requests and responses at the runtime
boundary.

## Evaluated packages

Checked on Packagist on 2026-12-09 (downloads: total / last month). Nothing is added to `require`.

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `php-http/psr7-integration-tests` | 151k / 10.4k | MIT | 1.5.2 (2026-10-21) | Used (dev): the PSR-7 conformance suite that `nyholm/psr7`, `slim/psr7` and `laminas-diactoros` run, from the PHP-HTTP group. Its tests run in `composer test`, except the 4 that open a URL on raw.githubusercontent.com (a network hiccup on CI failed them); `tests/Psr7/StreamTest.php` checks the same read-only, non-seekable stream offline. |
| `phpunit/phpunit` | 1.08B / 37.9M | BSD-3-Clause | 13.5.2 (2026-12-08) | Used (dev) to run that suite, as in the other packages of this repository. |
| `nyholm/psr7` | 326M / 19.9M | MIT | 1.8.3 (2026-11-26) | Not used: an adapter over it would change the concrete classes the PAM runtime builds and applications may type against, which is a change for a minor release, not for a security fix. Revisit if conformance keeps needing work. |

## License

Free and open-source under the [Apache License 2.0](LICENSE). You may use,
modify, and distribute this package for any purpose, including commercially.
