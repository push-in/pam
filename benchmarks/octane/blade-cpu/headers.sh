#!/bin/bash
# headers.sh: response head and body sizes of /api/blade and /api/ping in both runtimes
set -uo pipefail
. "$(dirname "$(readlink -f "$0")")/env.sh"
WORK=$(mktemp -d); trap 'stop_server; rm -rf "$WORK"' EXIT
for rt in pam franken; do
  port=$(free_port); start_server "$rt" "$port" || exit 1
  for route in /api/blade /api/ping; do
    curl -s -o "$WORK/body" -D "$WORK/head" "http://127.0.0.1:$port$route"
    echo "== $rt $route head=$(wc -c < "$WORK/head") body=$(wc -c < "$WORK/body")"; tr -d '\r' < "$WORK/head" | sed 's/^date:.*/date: <...>/I'
  done
  stop_server
done
