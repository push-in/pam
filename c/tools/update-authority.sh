#!/bin/sh
# Writes the pinned self-update identities (c/mk/cli-c.mk). Fails the build on
# malformed identities, like the release workflow; rewrites the file only when
# its content changes.
set -eu
output=$1
current=$2
next=$3
valid() {
    printf '%s' "$1" | grep -Eq '^[0-9a-f]{64}$'
}
if test -n "${current}"; then
    valid "${current}" || { echo "PAM_UPDATE_SIGNING_IDENTITY_SHA256 must be 64 lowercase hex characters" >&2; exit 1; }
    identities="\"${current}\""
    if test -n "${next}"; then
        valid "${next}" || { echo "PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256 must be 64 lowercase hex characters" >&2; exit 1; }
        test "${next}" != "${current}" || { echo "the next update-signing identity must differ from the current one" >&2; exit 1; }
        identities="${identities}, \"${next}\""
    fi
else
    test -z "${next}" || { echo "PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256 requires PAM_UPDATE_SIGNING_IDENTITY_SHA256" >&2; exit 1; }
    identities=
fi
content="{\"schemaVersion\": 1, \"identities\": [${identities}]}"
if test -f "${output}" && test "$(cat "${output}")" = "${content}"; then
    exit 0
fi
printf '%s\n' "${content}" > "${output}.tmp"
mv -f "${output}.tmp" "${output}"
