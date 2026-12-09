# Tooling CLI (PHP, c/cli): the binary runs share/pam/cli/bin/pam-cli.php for
# every tooling command. Linked like the runtime prelude, so edits apply
# without a rebuild. bin/php is pam, as in the Rust bundle (runtime.c puts
# bin/ first on PATH).
.DEFAULT_GOAL := all

SOURCES += cli_text.c

layout: cli-layout
all: cli-text

cli-layout: $(BUILD)/bin/pam
	mkdir -p $(BUILD)/share/pam
	ln -sfn $(abspath cli) $(BUILD)/share/pam/cli
	ln -sfn pam $(BUILD)/bin/php

# Outputs of the pure-text commands, printed without PHP (src/cli_text.c).
# Sources newer than the texts make the binary fall back to PHP until the
# next `make`.
CLI_TEXT_SOURCES := cli/src/Catalog.php cli/src/Command/Completion.php cli/src/Doctor/CatalogDocument.php cli/src/Json.php \
                    cli/src/Command/Doctor.php cli/schemas/doctor-report.schema.json

cli-text: $(BUILD)/share/pam/cli-text/catalog-json

# Under ASan (build-asan) the one-shot tooling PHP exits without freeing its
# persistent tables, on purpose: LeakSanitizer must not fail the build for it.
$(BUILD)/share/pam/cli-text/catalog-json: $(BUILD)/bin/pam $(CLI_TEXT_SOURCES) tools/cli-text.sh | layout
	ASAN_OPTIONS=$${ASAN_OPTIONS:+$$ASAN_OPTIONS:}detect_leaks=0 sh tools/cli-text.sh $(BUILD)/bin/pam $(BUILD)/share/pam/cli-text

# php -l on every tooling source, the command table check, the local
# pam-native version, format sources, local packages and bundle share tests
# (any PHP >= 8.2 CLI on PATH)
PHP_LINT ?= php
cli-lint:
	@find cli/bin cli/src -name '*.php' -print0 | xargs -0 -n1 $(PHP_LINT) -l >/dev/null
	@$(PHP_LINT) cli/tests/registry-test.php
	@$(PHP_LINT) cli/tests/native-package-version-test.php
	@$(PHP_LINT) cli/tests/quality-sources-test.php
	@$(PHP_LINT) cli/tests/local-packages-test.php
	@$(PHP_LINT) cli/tests/startup-unit-test.php
	@$(PHP_LINT) cli/tests/deploy-environment-test.php
	@$(PHP_LINT) cli/tests/deploy-init-script-test.php
	@$(PHP_LINT) cli/tests/readiness-error-test.php
	@$(PHP_LINT) cli/tests/bundle-share-test.php
	@$(PHP_LINT) cli/tests/composer-floor-test.php

.PHONY: cli-layout cli-text cli-lint
