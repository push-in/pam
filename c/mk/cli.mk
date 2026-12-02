# Tooling CLI (PHP, c/cli): the binary runs share/pam/cli/bin/pam-cli.php for
# every tooling command. Linked like the runtime prelude, so edits apply
# without a rebuild.
.DEFAULT_GOAL := all

layout: cli-layout

cli-layout: $(BUILD)/bin/pam
	mkdir -p $(BUILD)/share/pam
	ln -sfn $(abspath cli) $(BUILD)/share/pam/cli

# php -l on every tooling source (any PHP >= 8.2 CLI on PATH)
PHP_LINT ?= php
cli-lint:
	@find cli/bin cli/src -name '*.php' -print0 | xargs -0 -n1 $(PHP_LINT) -l >/dev/null

.PHONY: cli-layout cli-lint
