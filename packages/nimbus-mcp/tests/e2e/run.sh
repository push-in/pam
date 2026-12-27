#!/usr/bin/env bash
# End-to-end check on the PAM runtime: serves tests/e2e/server.php with the PAM binary and runs
# tests/e2e/client.php (the mcp/sdk client over real HTTP) against it.
#
# Usage (from packages/nimbus-mcp, after composer install):
#   PAM_BINARY=/path/to/pam tests/e2e/run.sh
set -euo pipefail

cd "$(dirname "$0")/../.."
pam=${PAM_BINARY:-pam}
port=${PAM_PORT:-39481}
log=$(mktemp)
PAM_PORT=${port} "${pam}" tests/e2e/server.php >"${log}" 2>&1 &
server=$!
trap 'kill "${server}" 2>/dev/null || true; wait "${server}" 2>/dev/null || true; rm -f "${log}"' EXIT
for _ in $(seq 1 60); do
    curl -fs -o /dev/null "http://127.0.0.1:${port}/builds" && break
    kill -0 "${server}" 2>/dev/null || { cat "${log}"; exit 1; }
    sleep 0.25
done
"${pam}" --version 2>/dev/null | head -1 || true
PAM_PORT=${port} php tests/e2e/client.php
