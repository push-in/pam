# Contributing to PAM

Thank you for helping improve PAM. Bug reports, compatibility findings,
documentation fixes, benchmarks and focused pull requests are welcome.

## Before you start

- Search existing issues and discussions.
- Use an issue for a behavior change or substantial design proposal.
- Never include credentials, `.env` files, private application code or
  vulnerability details in a public report.
- Read `SECURITY.md` before reporting a security issue.

## Local setup

PAM is C (the core in `c/` and `native/`) plus PHP (the tooling in `c/cli`).
Runtime contributors need a C toolchain, the PHP 8.5 Embed SDK (`libphp8.5-embed`
and `php8.5-dev` from packages.sury.org; `.github/scripts/install-c-build-deps.sh`
installs everything CI uses) and Composer 2. Inspect manifests and lockfiles
before changing or installing dependencies. Run the relevant dry-run first.

```bash
scripts/build-c.sh                                   # c/build/bin/pam
scripts/build-c.sh cli-lint edge-test data-test cluster-test ws-test uring-test
PAM_BIN="$PWD/c/build/bin/pam" tests/e2e/run.sh      # conformance suite
c/tests/stress/run-all.sh quick                      # stress smoke
```

PAM Octane (`pushinbr/pam-octane`) is developed in its own repository,
[push-in/pam-octane](https://github.com/push-in/pam-octane). This repository tests
the release that `scripts/pam-octane-checkout.sh` pins against the runtime of
each commit; to run the same checks as the Required PAM Octane gate:

```bash
scripts/pam-octane-checkout.sh                       # .pam-octane at the pinned tag
composer install --working-dir=.pam-octane
PAM_RUNTIME_DIR="$PWD/runtime" composer --working-dir=.pam-octane verify
PAM_BIN="$PWD/c/build/bin/pam" tests/e2e/run.sh --filter '^(cluster|http:)'
```

A new pam-octane release raises `pinned_ref` and `pinned_commit` in that script
in a pull request of its own.

Run `scripts/package-release.sh validate` after changing a Composer package or
publication metadata. `scripts/nimbus-package-test.sh <package>` tests a package
against the siblings of the same commit; `.github/php-packages/nimbus-package-lowest.sh <package>`
(the `lowest` job of the PHP packages workflow) tests it against the lowest published
`pushinbr/*` versions its constraints accept, so raise a constraint when the package
starts using a newer core API. It also fails when a direct `pushinbr/*` floor cannot be
installed next to the other locked dependencies, since that floor would go untested. Performance changes must use the checked-in benchmark
protocol and disclose the source commit, dirty state, hardware, runtime versions,
worker count and complete results.

## Mandatory release gate

No PAM release may be published from repository-local tests alone. Before any
tag is published, the release candidate must run:

```bash
scripts/community-experience-gate.sh all
```

The gate creates fresh projects in temporary directories for every official
template (`raw`, `http`, `laravel`, `mobile`, and `native-ui`) and starts each
one with `pam dev`. PAM itself must provision the supported Composer, PHP,
Gradle, Android SDK/NDK, and license requirements needed by that journey; a
developer must not need to repair the generated project manually. Mobile
projects pass only after the application is installed and alive on an Android
emulator, runtime errors are absent from logcat, and a real screenshot is
captured. The `native` project then also goes through the release path that
`pam dev` never takes: `pam mobile build --benchmark` (release bundle staging,
R8, debug-signed), installed from `dist/`, opened, and tapped once, with the
count rendered back by PHP and no crash or runtime error in logcat. The
release publication job must depend on this gate and must fail closed when any
template cannot complete its first run.

## Pull requests

Keep changes focused, add regression tests, update documentation and describe
operational or compatibility risks. All required CI checks must pass. Maintainers
may ask that broad work be split into smaller reviews.

Describe a user-visible change in a changelog fragment instead of editing
`CHANGELOG.md`: a new file `changelog.d/<issue-or-topic>.md` next to the
CHANGELOG it belongs to (the root one, or `packages/<package>/changelog.d/`),
with the entry as a Markdown list item (`- `), starting with `**Security:**` for
a security fix, under a `### Security`, `### Added`, `### Changed`,
`### Deprecated`, `### Removed` or `### Fixed` heading when that CHANGELOG uses
them. Two pull requests then never conflict on the same lines. The version pull
request runs `scripts/changelog-release.py <version>` (with `--dir` for a
package), which moves the fragments into the release's section. CI refuses a
pull request that adds an entry to `## Unreleased` directly.

By contributing, you agree that your contribution is licensed under Apache-2.0.
