# PAM C core: builds `pam` without Rust.
#
#   make            build c/build/bin/pam inside a runnable install layout
#   make clean
#
# PHP_DIST    an installed PAM bundle that provides lib/libphp.so, etc/ and
#             lib/php/extensions (default: the current user install)
# PHP_INCLUDE PHP 8.5 headers (php-config --include-dir of the same ABI)

PHP_DIST ?= $(lastword $(sort $(wildcard $(HOME)/.local/share/pam/v*-linux-x86_64)))
PHP_INCLUDE ?= $(HOME)/.cache/php85-sdk/root/usr/include/php/20250925

CC ?= cc
CFLAGS ?= -O2 -g -pipe
WARN := -Wall -Wextra -Wno-unused-parameter -Wno-missing-field-initializers -Wno-format-truncation
PHP_CFLAGS := -I$(PHP_INCLUDE) -I$(PHP_INCLUDE)/main -I$(PHP_INCLUDE)/Zend -I$(PHP_INCLUDE)/TSRM \
              -I$(PHP_INCLUDE)/ext -I$(PHP_INCLUDE)/sapi/embed
LDFLAGS += -Wl,-O1 -Wl,--as-needed -Wl,-rpath,'$$ORIGIN/../lib'
# The binary with PHP serves HTTP: full RELRO (GOT read-only after start,
# every symbol bound at load) in every Linux build, shared or static, and
# kept out of LDFLAGS so a command-line LDFLAGS (the ASan build's) keeps it.
# scripts/check-elf-hardening.sh refuses a package without it. mk/darwin.inc
# clears it (no GNU ld options there).
ENGINE_HARDENING := -Wl,-z,relro,-z,now

BUILD := build
OBJ := $(BUILD)/obj
SOURCES := main.c runtime.c server.c json.c jsondom.c log_line.c loop.c request.c http1.c ops.c cluster.c hooks.c install_root.c traceparent.c
# Link inputs of the C unit tests (mk/*.mk): OpenSSL, libcrypto and zlib from
# PHP_DIST; mk/darwin.inc swaps them for the SDK's static OpenSSL, the system
# zlib and the Darwin layer (TEST_COMPAT).
TEST_SSL = -Wl,-rpath,$(PHP_DIST)/lib -L$(PHP_DIST)/lib -l:libssl.so.3 -l:libcrypto.so.3
TEST_CRYPTO = -Wl,-rpath,$(PHP_DIST)/lib -L$(PHP_DIST)/lib -l:libcrypto.so.3
TEST_ZLIB = -l:libz.so.1
TEST_COMPAT =
# feature modules add themselves here (one file per module, no edits to this Makefile)
-include mk/*.mk
# 0 drops native/fiber_stack_pool.c (macOS, mk/darwin.inc)
FIBER_STACK_POOL ?= 1
# test builds only, in a BUILD of their own: PAMC_TEST_UNKNOWN_STREAM_FACTORY=1 runs the
# worker as on a PHP without the "stream factory" resource type (native/pam_php.c, #1300;
# tests/e2e/http/worker-stream-wrappers-unheld)
ifeq ($(shell uname -s),Darwin)
include mk/darwin.inc
endif
OBJECTS := $(SOURCES:%.c=$(OBJ)/%.o) $(OBJ)/help.o $(OBJ)/pam_php.o \
           $(if $(filter 1,$(FIBER_STACK_POOL)),$(OBJ)/fiber_stack_pool.o)
# The binary with PHP: bin/pam, or libexec/pam-engine behind a small bin/pam
# (the static bundle, c/mk/static.mk)
PAM_ENGINE ?= $(BUILD)/bin/pam

all: $(BUILD)/bin/pam layout

$(OBJ):
	mkdir -p $@

$(OBJ)/%.o: src/%.c $(wildcard src/*.h) ../native/pam.h | $(OBJ)
	$(CC) $(CFLAGS) $(WARN) -c $< -o $@

# focused `pam help <command>` texts (c/help/*.txt) and catalog summaries
$(OBJ)/help.c: $(wildcard help/*.txt) cli/src/Catalog.php tools/embed-help.sh | $(OBJ)
	sh tools/embed-help.sh help cli/src/Catalog.php > $@.tmp && mv $@.tmp $@

$(OBJ)/help.o: $(OBJ)/help.c
	$(CC) $(CFLAGS) -c $< -o $@

$(OBJ)/pam_php.o: ../native/pam_php.c ../native/pam.h | $(OBJ)
	$(CC) $(CFLAGS) $(PHP_CFLAGS) $(if $(filter 1,$(FIBER_STACK_POOL)),-DPAM_FIBER_STACK_POOL=1) \
		$(if $(filter 1,$(PAMC_TEST_UNKNOWN_STREAM_FACTORY)),-DPAM_TEST_UNKNOWN_STREAM_FACTORY=1) -w -c $< -o $@

$(OBJ)/fiber_stack_pool.o: ../native/fiber_stack_pool.c | $(OBJ)
	$(CC) $(CFLAGS) -w -c $< -o $@

$(PAM_ENGINE): $(OBJECTS)
	mkdir -p $(dir $@)
	$(CC) $(CFLAGS) $(OBJECTS) -o $@ $(LDFLAGS) -L$(PHP_DIST)/lib -lphp $(EXTRA_LIBS) $(ENGINE_HARDENING) -lpthread -ldl -lm

# Install layout next to the binary: lib/ and etc/ from PHP_DIST, the PAM
# runtime prelude from this checkout (edits apply without a rebuild), and the
# THIRD-PARTY-NOTICES the PHP build wrote (c/tools/build-static-php.sh,
# scripts/build-php-bundle.sh), when it wrote one: the release packaging
# refuses a layout without it.
THIRD_PARTY_NOTICES = $(abspath $(if $(STATIC_PHP),$(STATIC_PHP),$(PHP_DIST))/THIRD-PARTY-NOTICES)
layout: $(BUILD)/bin/pam
	@test -n "$(PHP_DIST)" || { echo "PHP_DIST is not set"; exit 1; }
	ln -sfn $(PHP_DIST)/lib $(BUILD)/lib
	ln -sfn $(PHP_DIST)/etc $(BUILD)/etc
	mkdir -p $(BUILD)/share/pam
	ln -sfn $(abspath ../runtime) $(BUILD)/share/pam/runtime
	if test -f $(THIRD_PARTY_NOTICES); then ln -sfn $(THIRD_PARTY_NOTICES) $(BUILD)/share/pam/THIRD-PARTY-NOTICES; \
	else rm -f $(BUILD)/share/pam/THIRD-PARTY-NOTICES; fi
	ln -sfn bin/pam $(BUILD)/pam-run

clean:
	rm -rf $(BUILD)

.PHONY: all layout clean
