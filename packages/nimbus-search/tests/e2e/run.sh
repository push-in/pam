#!/usr/bin/env bash
# End-to-end check on the PAM runtime: serves tests/e2e/server.php (database driver, SQLite) with
# the PAM binary, creates products over HTTP and searches them.
#
# Usage (from packages/nimbus-search, after composer install):
#   PAM_BINARY=/path/to/pam tests/e2e/run.sh
set -euo pipefail

cd "$(dirname "$0")/../.."
pam=${PAM_BINARY:-pam}
port=${PAM_PORT:-39491}
work=$(mktemp -d)
PAM_PORT=${port} SEARCH_E2E_DATABASE="${work}/search.sqlite" "${pam}" tests/e2e/server.php >"${work}/server.log" 2>&1 &
server=$!
trap 'kill "${server}" 2>/dev/null || true; wait "${server}" 2>/dev/null || true; rm -rf "${work}"' EXIT
base="http://127.0.0.1:${port}"
for _ in $(seq 1 60); do
    curl -fs -o /dev/null "${base}/search" && break
    kill -0 "${server}" 2>/dev/null || { cat "${work}/server.log"; exit 1; }
    sleep 0.25
done
"${pam}" --version 2>/dev/null | head -1 || true

failures=0
check() {
    if [ "$2" = "$3" ]; then echo "ok   $1"; else echo "FAIL $1: expected $3, got $2"; failures=$((failures + 1)); fi
}
for product in 'Red shoes|Leather|active' 'Blue shoes|Canvas|archived' 'Red hat|100% wool|active' 'Green shoes|Suede|active'; do
    IFS='|' read -r name description status <<<"${product}"
    curl -fs -H 'content-type: application/json' -d "{\"name\":\"${name}\",\"description\":\"${description}\",\"status\":\"${status}\"}" "${base}/products" >/dev/null
done
check 'search "shoes", page 1 of 2' "$(curl -fs "${base}/search?q=shoes")" '{"names":["Red shoes","Blue shoes"],"meta":{"current_page":1,"per_page":2,"last_page":2,"total":3}}'
check 'search "shoes", page 2' "$(curl -fs "${base}/search?q=shoes&page=2")" '{"names":["Green shoes"],"meta":{"current_page":2,"per_page":2,"last_page":2,"total":3}}'
check 'search "shoes" filtered by status' "$(curl -fs "${base}/search?q=shoes&status=active")" '{"names":["Red shoes","Green shoes"],"meta":{"current_page":1,"per_page":2,"last_page":1,"total":2}}'
check 'search "100%" is literal' "$(curl -fs "${base}/search?q=100%25")" '{"names":["Red hat"],"meta":{"current_page":1,"per_page":2,"last_page":1,"total":1}}'
check 'search "_" is literal' "$(curl -fs "${base}/search?q=_")" '{"names":[],"meta":{"current_page":1,"per_page":2,"last_page":1,"total":0}}'
exit $((failures > 0))
