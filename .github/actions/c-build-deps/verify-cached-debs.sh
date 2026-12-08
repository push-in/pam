#!/usr/bin/env bash
# Deletes every .deb in a directory whose SHA256 is not the one the signed apt
# indexes list for that package version.
#
# apt takes a file that is already in /var/cache/apt/archives on its size
# alone (pkgAcqArchive::QueueNext), so a restored cache entry has to be
# checked before it is copied there. Run it after `apt-get update`, with every
# source the install uses. The package name and version come from the file
# name (<name>_<version>_<arch>.deb, ':' quoted as %3a), so no untrusted
# archive is parsed. A deleted file is downloaded again by apt.
#   verify-cached-debs.sh DIR
set -euo pipefail

dir=${1:?usage: verify-cached-debs.sh DIR}
kept=0
dropped=0
for deb in "${dir}"/*.deb; do
    [ -e "${deb}" ] || continue
    base=${deb##*/}
    base=${base%.deb}
    name=${base%%_*}
    rest=${base#*_}
    version=${rest%_*}
    version=${version//%3a/:}
    actual=$(sha256sum -- "${deb}" | cut -d' ' -f1)
    # No pipe into grep -q: with pipefail its early exit fails apt-cache.
    index=$(apt-cache show -- "${name}=${version}" 2>/dev/null || true)
    if grep -qx "SHA256: ${actual}" <<<"${index}"; then
        kept=$((kept + 1))
    else
        rm -f -- "${deb}"
        dropped=$((dropped + 1))
    fi
done
printf 'verify-cached-debs: %s match the signed indexes, %s dropped\n' "${kept}" "${dropped}"
