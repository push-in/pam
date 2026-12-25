# shellcheck shell=bash
# Pinned upstream sources for the C core's build scripts (sourced by
# c/tools/build-static-php.sh and c/tools/build-gd.sh, ADR 0014). Bash only.
# The caller sets SRC (download cache) and WORK; every fetched source is
# recorded in SOURCES_LOG (default WORK/sources.txt) as "file sha256 url".

# sha256_of FILE: the file's SHA-256 in hex, with GNU coreutils' sha256sum or,
# on macOS (runtime-builder/ios/build.sh builds PCRE2), shasum.
sha256_of() {
    if command -v sha256sum >/dev/null; then
        sha256sum -- "$1" | cut -d' ' -f1
    else
        shasum -a 256 -- "$1" | cut -d' ' -f1
    fi
}

# fetch URL SHA256 [FALLBACK_URL...]: the file in SRC, downloaded unless
# cached (from the first URL that serves it), and only if it matches SHA256
# (a cached file too). A mismatch is an error, never a warning: the file
# stays for inspection, to be removed by hand.
# Each URL gets a retry window of minutes, as in runtime-builder/ios/build.sh
# (push-in/pam-team#370): `curl --retry 3` alone does not retry a refused
# connection, and a 75 ms outage of www.openldap.org failed a build of the
# release targets (push-in/pam-team#1063). A URL with a fallback after it
# retries refused connections, DNS failures, timeouts and 408/429/5xx for the
# whole window, but moves on at once on any other error (a 404 when Ubuntu's
# pool drops a superseded revision); the last URL retries every error.
# PAM_FETCH_RETRIES and PAM_FETCH_RETRY_DELAY shorten the window in tests.
fetch() {
    local url=$1 sha256=${2:-} file=$SRC/${1##*/} source me=${0##*/}
    if [[ ! $sha256 =~ ^[0-9a-f]{64}$ ]]; then
        echo "$me: no pinned SHA-256 for ${file##*/}" >&2
        exit 1
    fi
    if [ ! -f "$file" ]; then
        local sources=("$url" "${@:3}") i retry_on
        for i in "${!sources[@]}"; do
            source=${sources[i]}
            retry_on=--retry-connrefused
            [ "$i" -lt $((${#sources[@]} - 1)) ] || retry_on=--retry-all-errors
            if curl -fsSL --retry "${PAM_FETCH_RETRIES:-8}" --retry-delay "${PAM_FETCH_RETRY_DELAY:-15}" \
                --retry-max-time 300 "$retry_on" -o "$file.part" "$source"; then
                url=$source
                break
            fi
            rm -f "$file.part"
        done
        [ -f "$file.part" ] || { echo "$me: cannot download ${file##*/}" >&2; exit 1; }
        mv "$file.part" "$file"
    fi
    if [ "$(sha256_of "$file")" != "$sha256" ]; then
        echo "$me: $file does not match its pinned SHA-256 $sha256 ($url); remove it to download it again" >&2
        exit 1
    fi
    printf '%s %s %s\n' "${file##*/}" "$sha256" "$url" >> "${SOURCES_LOG:-$WORK/sources.txt}"
}

# apply_series DIR: the patches DIR/series lists, in order, from the source
# tree (quilt's format: one patch per line, `#` comments it out). A patch that
# does not apply stops the build. Debian's series also edits configure.ac and
# Makefile.am files, which its build regenerates with autoreconf. Here the
# shipped configure and Makefile.in stay: touched after the patches, they are
# newer than their inputs, so make never reruns autotools.
apply_series() {
    local dir=$1 line
    while IFS= read -r line || [ -n "$line" ]; do
        line=${line%%#*}
        line=${line%% *}
        [ -n "$line" ] || continue
        # explicit: the caller's `&&` list turns `set -e` off in here
        patch -p1 --forward --silent < "$dir/$line" ||
            { echo "${0##*/}: $dir/$line does not apply" >&2; return 1; }
    done < "$dir/series"
    touch aclocal.m4 && touch configure config.h.in && find . -name Makefile.in -exec touch {} +
}
