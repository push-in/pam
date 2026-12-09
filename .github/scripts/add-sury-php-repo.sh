#!/usr/bin/env bash
# Adds the PHP repository of packages.sury.org (Ondřej Surý's PHP builds for
# Debian and Ubuntu) without its README.txt installer.
#
# The Launchpad PPA that used to carry these builds for Ubuntu is frozen since
# 2026-11-20 and points here; new PHP releases only reach this repository.
# The signing key is vendored (from the debsuryorg-archive-keyring package)
# and pinned by fingerprint, so nothing fetched decides what apt trusts.
set -euo pipefail

fingerprint=15058500A0235D97F5D10063B188E2B695BD4743
root=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
keyring=/usr/share/keyrings/deb.sury.org-php.gpg
list=/etc/apt/sources.list.d/sury-php.list
# shellcheck disable=SC1091
codename=$(. /etc/os-release && printf '%s' "${VERSION_CODENAME}")

if [ "$(id -u)" -ne 0 ]; then
    exec sudo -- "$0" "$@"
fi

work=$(mktemp -d)
trap 'rm -rf -- "${work}"' EXIT
gpg --batch --quiet --homedir "${work}" --dearmor \
    --output "${work}/sury-php.gpg" "${root}/.github/keys/deb.sury.org-php.asc"
actual=$(gpg --batch --homedir "${work}" --with-colons --show-keys "${work}/sury-php.gpg" |
    awk -F: '$1 == "fpr" { print $10; exit }')
if [ "${actual}" != "${fingerprint}" ]; then
    printf 'packages.sury.org key fingerprint %s does not match %s\n' "${actual}" "${fingerprint}" >&2
    exit 1
fi
install -D -m 0644 "${work}/sury-php.gpg" "${keyring}"

# Drop the sources added earlier (setup-php, the runner image): another copy
# of this repository with a different Signed-By makes apt refuse both, and the
# frozen PPA would only add a second, older copy of the same packages (and a
# Launchpad outage to every apt-get update).
for source in /etc/apt/sources.list.d/*; do
    if [ -f "${source}" ] && [ "${source}" != "${list}" ] &&
        grep -qE 'packages\.sury\.org/php|ppa\.launchpad(content)?\.net/ondrej/php' "${source}"; then
        rm -f -- "${source}"
    fi
done
printf 'deb [signed-by=%s] https://packages.sury.org/php/ %s main\n' "${keyring}" "${codename}" >"${list}"

# Transient mirror errors retry instead of failing the job.
printf 'Acquire::Retries "5";\nAcquire::http::Timeout "30";\nAcquire::https::Timeout "30";\n' \
    >/etc/apt/apt.conf.d/80-pam-ci-retries
