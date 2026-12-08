#!/usr/bin/env bash
# None of the PHP files of the case ran.
set -euo pipefail
markers=$(find . -name 'EXECUTED-*' -print)
if [[ -n "${markers}" ]]; then
  printf 'a requested PHP file was executed: %s\n' "${markers}" >&2
  exit 1
fi
