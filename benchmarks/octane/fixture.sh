# shellcheck shell=bash
# The benchmark fixture: the Laravel app of the pinned pushinbr/pam-octane
# release (tests/Fixtures/laravel), checked out by
# scripts/pam-octane-checkout.sh into <repository>/.pam-octane, so the docker
# runs that mount the repository at /workspace see it at /workspace/.pam-octane.
# Sourced by run.sh, soak.sh and overload.sh after ROOT and PAM_BINARY are set.
OCTANE_PACKAGE="$ROOT/.pam-octane"
OCTANE_FIXTURE="$OCTANE_PACKAGE/tests/Fixtures/laravel"

prepare_octane_fixture() {
    # SCRATCH (evidence run only, never merged): the fixture of pam-octane#14,
    # whose /api/runtime reports the workers' ini settings.
    export PAM_OCTANE_REF=pam-team/1285-runtime-identity-ini
    export PAM_OCTANE_COMMIT=37cd9093c8ca007a94ccb17cdf4f4e410cd40937
    "$ROOT/scripts/pam-octane-checkout.sh" "$OCTANE_PACKAGE" >/dev/null
    # The fixture boots from the package's vendor/ (COMPOSER_VENDOR_DIR).
    if [[ ! -f "$OCTANE_PACKAGE/vendor/autoload.php" ]]; then
        "$PAM_BINARY" composer install --working-dir="$OCTANE_PACKAGE" \
            --no-interaction --prefer-dist --no-progress
    fi
    "$PAM_BINARY" "$ROOT/benchmarks/octane/prepare-fixture.php"
}
