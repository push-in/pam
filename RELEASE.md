# Release checklist

How a PAM release goes out, including the steps that are easy to miss. The
package model is in [docs/packages.md](docs/packages.md); the Octane bridge is
released from its own repository, [push-in/pam-octane](https://github.com/push-in/pam-octane).

## 1. Release PR

- [ ] `PAMC_VERSION` in `c/src/pamc.h`, `Version::CURRENT` in
      `c/cli/src/Version.php` and `PAM_VERSION` in `c/cli/src/Init/Scaffold.php`
      carry the new PAM version, and the root `CHANGELOG.md` has a dated
      `## X.Y.Z - YYYY-MM-DD` heading (`scripts/package-release.sh validate-tag
      vX.Y.Z` checks all of them).
- [ ] Every package that changed has a dated `## X.Y.Z - YYYY-MM-DD` heading in
      `packages/<dir>/CHANGELOG.md`, and the packages that depend on it require
      the new version (for example the skeleton's `pushinbr/nimbus` constraint).
- [ ] The local path repository versions follow those headings by themselves:
      `pam init` (`c/cli/src/Init/Scaffold.php`) reads the first released
      heading of each package changelog and offers `packages/*` to new
      projects at those versions. Do not edit versions by hand.
- [ ] New files in a package are in the split allowlist (`expected_files` in
      `verify_split`, `scripts/package-release.sh`). A file outside it fails
      **Verify <package>** on the tag, after the release is already built.
      Run `scripts/package-release.sh split <name> HEAD` and
      `scripts/package-release.sh verify-split <name> <sha>` locally for every
      package with a new top-level file or directory.
- [ ] `ARG PAM_VERSION` in `packages/skeleton/Dockerfile` and `appVersion` in
      `deploy/helm/nimbus/Chart.yaml` carry the new version too. They are what
      `docker build .` and the chart install when the user passes no override,
      so a stale default ships a runtime without the latest security fixes. CI
      fails while either differs from `PAMC_VERSION`
      (`tests/test_runtime_distribution_workflow.py`).
- [ ] `scripts/package-release.sh validate` and
      `scripts/community-experience-gate.sh all` pass (see CONTRIBUTING.md).
- [ ] **Build linux-x86_64** of the release PR's Platform validation has no
      `Ubuntu source pin` warning. The x86_64 engine builds curl
      (`CURL_UBUNTU`, `c/tools/build-curl-ldap.sh`) and libxslt
      (`XSLT_UBUNTU`, `c/tools/build-static-php.sh`) from Ubuntu source
      packages at a pinned revision, so a security update of jammy reaches the
      engine only when the pin moves. `scripts/check-ubuntu-source-pins.py`
      compares the pins with jammy, jammy-updates and jammy-security: a pull
      request gets a warning, the tag's release build fails. The warning names
      the variables to raise; take the new `.debian.tar.xz` hash from that
      pocket's `Sources` index, verified through its signed `InRelease`.

## 2. Tag

Push the `vX.Y.Z` tag from the merged release commit on `main`.

- **Release** (`release.yml`) builds every target, runs the release gates,
  creates the GitHub release, then calls **Nimbus image and Helm chart**
  (`skeleton-image.yml`) to push `ghcr.io/push-in/nimbus-skeleton:X.Y.Z` and
  `:latest` (amd64 + arm64, SBOM and provenance). A release created with
  `GITHUB_TOKEN` never fires `release: published`, which is why the image is a
  called workflow and not an event listener. To rebuild an image by hand:
  `gh workflow run skeleton-image.yml -R push-in/pam -f pam_version=vX.Y.Z -f push=true`.
  Rebuilding an older tag also moves `:latest`, so only do it for the newest
  release.
- **Composer packages** (`composer-packages.yml`) verifies every split on the
  tag push. It does not publish on its own.

## 3. Mirrors and Packagist

Each mirror has its own version line (for example `pushinbr/nimbus` 0.x while
PAM is 2.2.x). The PAM tag only picks the monorepo commit to split; a mirror is
tagged with its package version, the first dated heading of
`packages/<dir>/CHANGELOG.md`, and never with the PAM tag.

- [ ] Dry run first. Locally: `scripts/package-release.sh plan --remote` lists
      every mirror, the tag it would get and whether that version already
      exists (`skip (exists)`). In CI:
      `gh workflow run composer-packages.yml -R push-in/pam -f release_tag=vX.Y.Z -f publish=false`
      writes the same plan to the run summary. No mirror may show the PAM tag
      unless its own changelog says that version.
- [ ] Only packages with a new dated changelog heading show `publish`. Then
      run the same command with `-f publish=true`. Mirrors that already have
      their version are skipped untouched; a mirror whose `main` has commits
      the split does not have fails without pushing (reconcile it first, never
      force it). Packages released on their own use **Independent Composer
      package release** (`composer-package-release.yml`), in dependency order.
- [ ] Check that Packagist shows the new tags (`composer show -a pushinbr/<name>`);
      trigger an update from the Packagist package page if a webhook missed it.
- [ ] Run a public Composer dry run of the skeleton
      (`composer create-project pushinbr/nimbus-skeleton /tmp/s --no-install`
      followed by `composer update --dry-run`) before announcing the release.

## Security settings on the mirrors

Mirrors are pure split outputs (the `main` branch is fast-forwarded to the
split commit; do not merge pull requests on a mirror, or its `main` diverges
from the split and the next publication stops), so workflows and `SECURITY.md` live in `packages/<dir>/` in this
repository. Dependabot alerts, secret scanning with push protection and private
vulnerability reporting are enabled on each mirror; reports are redirected to
`push-in/pam` by each package's `SECURITY.md`.
