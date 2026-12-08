#!/usr/bin/env bash
# A project fresh from `pam init` must pass its own gates without edits.
#
#   PAM_BIN=c/build/bin/pam tests/templates/gates.sh [template...]
#
# For each template (default: raw api web laravel desktop product) it runs
# `pam init` with Composer installs in a temporary directory outside the
# checkout, then `pam lint`, `pam test` and `pam release --check` in the new
# project, prints one row of exit codes per template and the log tail of the
# first failing step. Exits 1 when any step fails. Needs network access for
# Composer; `desktop` needs GTK 4 on Linux for `pam desktop init`.
set -uo pipefail

pam_bin=${PAM_BIN:-c/build/bin/pam}
if [[ ! -x "${pam_bin}" ]]; then
  printf 'template gates: PAM_BIN is not executable: %s\n' "${pam_bin}" >&2
  exit 66
fi
pam_bin=$(realpath "${pam_bin}")
templates=("$@")
if [[ ${#templates[@]} -eq 0 ]]; then
  templates=(raw api web laravel desktop product)
fi
root=$(mktemp -d -t pam-template-gates.XXXXXXXX)
trap 'rm -rf "${root}"' EXIT

failed=0
printf '%-9s %5s %5s %5s %8s\n' template init lint test release
for template in "${templates[@]}"; do
  project="${root}/${template}-app"
  logs="${root}/${template}-logs"
  mkdir -p "${logs}"
  codes=()
  failure=
  (cd "${root}" && "${pam_bin}" init "${project##*/}" --template "${template}" --no-interaction) \
    >"${logs}/init.log" 2>&1
  status=$?
  codes+=("${status}")
  [[ ${status} -eq 0 ]] || failure=init
  for step in lint test release; do
    if [[ -n "${failure}" ]]; then
      codes+=(-)
      continue
    fi
    arguments=("${step}")
    [[ "${step}" == release ]] && arguments+=(--check)
    (cd "${project}" && "${pam_bin}" "${arguments[@]}") >"${logs}/${step}.log" 2>&1
    status=$?
    codes+=("${status}")
    [[ ${status} -eq 0 ]] || failure=${step}
  done
  printf '%-9s %5s %5s %5s %8s\n' "${template}" "${codes[@]}"
  if [[ -n "${failure}" ]]; then
    failed=1
    printf -- '--- %s: pam %s (last 40 lines) ---\n' "${template}" "${failure}"
    tail -40 "${logs}/${failure}.log"
    printf -- '---\n'
  fi
done
exit "${failed}"
