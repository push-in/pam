#!/usr/bin/env bash
# Former name of add-sury-php-repo.sh, kept while the C build dependencies
# action and desktop-visual.yml still call it.
exec "$(dirname "${BASH_SOURCE[0]}")/add-sury-php-repo.sh" "$@"
