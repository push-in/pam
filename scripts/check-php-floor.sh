#!/usr/bin/env bash
# Refuse a PHP older than the release's pinned PHP.
#
#   scripts/check-php-floor.sh [--warn-only] [--source LABEL] [--pin-script FILE] <version>
#
# The pin is PHP_VERSION in c/tools/build-static-php.sh, the version the
# static x86_64 engine is built from and the release notes announce. The
# shared linux-aarch64 runtime ships packages.sury.org's libphp instead, at
# whatever version apt has on the day (card #872): when sury lags a PHP
# security release, that runtime would ship the previous PHP under notes that
# say otherwise. scripts/build-release-linux.sh runs this on php-config's
# version before building and on the built engine's PHP_VERSION after.
#
#   <version>        X.Y.Z, optionally with an epoch and a Debian revision
#                    (8.5.14, 8.5.14-1+ubuntu22.04.1+deb.sury.org+1, 1:8.5.14-1);
#                    a pre-release (8.5.14RC1, 8.5.14-dev) is behind 8.5.14
#   --warn-only      report a PHP behind the pin and exit 0 (pull requests)
#   --source LABEL   what <version> is, for the message
#   --pin-script F   read PHP_VERSION from F (tests)
#
# Exit status: 0 at or above the pin (or --warn-only), 1 behind it or on
# another PHP series, 2 when either version cannot be read; --warn-only never
# hides a 2.
set -euo pipefail

repository_root=$(CDPATH= cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
pin_script=${repository_root}/c/tools/build-static-php.sh
warn_only=false
source_label=PHP

usage() {
    sed -n '4p' "$0" | sed 's/^# \{0,1\}//' >&2
    exit 2
}

while test "$#" -gt 0; do
    case $1 in
        --warn-only) warn_only=true; shift ;;
        --source) test "$#" -ge 2 || usage; source_label=$2; shift 2 ;;
        --pin-script) test "$#" -ge 2 || usage; pin_script=$2; shift 2 ;;
        --) shift; break ;;
        -*) usage ;;
        *) break ;;
    esac
done
test "$#" -eq 1 || usage
actual_input=$1

# X.Y.Z out of a PHP or Debian version string, or nothing.
release_of() {
    printf '%s\n' "$1" | sed -nE 's/^([0-9]+:)?([0-9]+\.[0-9]+\.[0-9]+)([^0-9.].*)?$/\2/p'
}

annotate() {
    if test "${GITHUB_ACTIONS:-}" = true; then
        printf '::%s title=PHP floor::%s\n' "$1" "$2"
    fi
}

test -f "${pin_script}" || {
    echo "check-php-floor: ${pin_script} not found" >&2
    exit 2
}
pin=$(sed -n 's/^PHP_VERSION=//p' "${pin_script}")
pin_release=$(release_of "${pin}")
test -n "${pin_release}" && test "${pin_release}" = "${pin}" || {
    echo "check-php-floor: no PHP_VERSION=X.Y.Z in ${pin_script} (read '${pin}')" >&2
    exit 2
}
actual=$(release_of "${actual_input}")
test -n "${actual}" || {
    echo "check-php-floor: ${source_label}: not a PHP version: '${actual_input}'" >&2
    exit 2
}
# 8.5.14RC1 and 8.5.14-dev come before 8.5.14 (php-config prints them so); a
# Debian revision (8.5.14-1+...) does not.
prerelease=false
if printf '%s\n' "${actual_input}" | grep -qiE '^([0-9]+:)?[0-9]+\.[0-9]+\.[0-9]+(-?(alpha|beta|rc|dev))'; then
    prerelease=true
fi

IFS=. read -r pin_major pin_minor pin_patch <<<"${pin}"
IFS=. read -r major minor patch <<<"${actual}"
# Base 10: a leading zero is no octal.
if test "$((10#${major}))" -ne "$((10#${pin_major}))" || test "$((10#${minor}))" -ne "$((10#${pin_minor}))"; then
    message="${source_label} is PHP ${actual}, another series than the release's pinned PHP ${pin} (${pin_script#"${repository_root}"/})"
elif test "$((10#${patch}))" -lt "$((10#${pin_patch}))" ||
    { test "$((10#${patch}))" -eq "$((10#${pin_patch}))" && test "${prerelease}" = true; }; then
    message="${source_label} is PHP ${actual_input}, behind the release's pinned PHP ${pin} (${pin_script#"${repository_root}"/}): the runtime would ship without that release's fixes; wait until the package has ${pin}, or release without this target (docs/php-version-policy.md)"
else
    echo "${source_label}: PHP ${actual} (pinned ${pin}): OK"
    exit 0
fi

if test "${warn_only}" = true; then
    echo "warning: ${message}" >&2
    annotate warning "${message}"
    exit 0
fi
echo "error: ${message}" >&2
annotate error "${message}"
exit 1
