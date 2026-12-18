- **Changed:** for contributors, the Octane bridge (`pushinbr/pam-octane`) is no
  longer copied in `packages/octane`; it is developed and released only in
  [push-in/pam-octane](https://github.com/push-in/pam-octane), the repository
  Packagist serves. The PAM Octane workflows, the Required PAM Octane gate, the
  release build and the Octane benchmarks test the release that
  `scripts/pam-octane-checkout.sh` pins (tag and commit) against the runtime of
  each commit, so a runtime change that breaks the published driver fails
  before a PAM release. The readiness suite moved to
  `benchmarks/octane-readiness/`.
