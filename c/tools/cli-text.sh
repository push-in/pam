#!/bin/sh
# Writes the outputs of the pure-text tooling commands (c/mk/cli.mk) into
# OUTDIR, so `pam` prints them without starting PHP (cli_text.c):
#
#   completion-{bash,zsh,fish,powershell}   pam completion <shell>
#   catalog-json                            pam catalog --json
#
# BIN is the freshly linked pam; OUTDIR is replaced only when every command
# succeeded. While it is missing BIN runs the PHP commands themselves.
set -eu
bin=$1
out=$2
rm -rf "$out" "$out.tmp"
mkdir -p "$out.tmp"
for shell in bash zsh fish powershell; do
    "$bin" completion "$shell" > "$out.tmp/completion-$shell"
done
"$bin" catalog --json > "$out.tmp/catalog-json"
mv "$out.tmp" "$out"
