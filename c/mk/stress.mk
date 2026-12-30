# Stress, fuzz and leak tooling (c/tests/stress). Nothing here changes the
# default build: every knob is opt-in.
#
#   make asan            ASan+UBSan server in build-asan/ (with the stats probe)
#   make probe           release-flags server in build-probe/ with the stats probe
#   (with STATIC_PHP=...: build-static-asan/ and build-static-probe/, see below)
#   make fuzz            build and run the unit fuzzers (FUZZ_ITERATIONS, FUZZ_SEED)
#   make valgrind-run    memcheck scenarios on the release build (VALGRIND_REQUESTS)
#   make stress          every stress scenario (see tests/stress/README in run-all.sh)
#   make stress-clean    remove the asan and probe build directories
#
# PAMC_SANITIZE=1 and PAMC_PROBE=1 are the switches the recursive builds use.
#
# Sanitizer variant: CI (ci.yml stress smoke, security.yml) and
# tests/stress/run-all.sh use the shared build, `make asan` -> build-asan/
# (libphp.so from PHP_DIST). The static bundle also builds and runs under
# ASan (`make asan STATIC_PHP=...` -> build-static-asan/; regress, abuse,
# tls-abuse and netfuzz pass with it): the front bin/pam links dynamically
# there (the ASan runtime is a shared library, c/mk/static.mk) and the
# engine is a PIE as in a release (a STATIC_PIE=0 one, image at 0x400000,
# also runs: it sits below the shadow at 0x7fff8000). It is not the gate because it checks no more: the
# instrumented code is pam's own C in both, PHP and its libraries are
# uninstrumented either way, and the shared one needs no static SDK (a
# ~1.5 GB, long build) on the CI runners. Use the plain static SDK for it: a
# PGO/LTO SDK (STATIC_PHP_LTO) is not a sanitizer input (c/mk/static.mk).
# Each variant has its own directory, so objects
# compiled against libphp.so and against the static SDK never mix.

# this file is included before `all:`: keep `make` building the server
ifeq ($(.DEFAULT_GOAL),)
.DEFAULT_GOAL := all
endif

STRESS_DIR := tests/stress
STRESS_SAN := -fsanitize=address,undefined,float-cast-overflow -fno-omit-frame-pointer
FUZZ_ITERATIONS ?= 2000000
FUZZ_SEED ?= 1
VALGRIND_REQUESTS ?= 2000

ifeq ($(PAMC_SANITIZE),1)
# override: mk/tls.mk and mk/h3.mk append to CFLAGS with `override`, and GNU
# make then ignores every plain assignment to it, so without it only the link
# saw -fsanitize (scripts/check-sanitizer-objects.sh refuses that build)
override CFLAGS += -O1 $(STRESS_SAN)
LDFLAGS += $(STRESS_SAN)
endif

ifeq ($(PAMC_PROBE),1)
EXTRA_LIBS += $(OBJ)/stress_probe.o
$(BUILD)/bin/pam: $(OBJ)/stress_probe.o
$(OBJ)/stress_probe.o: $(STRESS_DIR)/probe.c $(wildcard src/*.h) | $(OBJ)
	$(CC) $(CFLAGS) $(WARN) -c $< -o $@
endif

STRESS_PREFIX := $(if $(STATIC_PHP),build-static-,build-)

asan:
	$(MAKE) BUILD=$(STRESS_PREFIX)asan PAMC_SANITIZE=1 PAMC_PROBE=1 all

probe:
	$(MAKE) BUILD=$(STRESS_PREFIX)probe PAMC_PROBE=1 all

FUZZ_BIN := build-asan/fuzz/fuzz_core

$(FUZZ_BIN): $(STRESS_DIR)/fuzz_core.c src/jsondom.c src/json.c src/edge_util.c src/jsondom.h src/pamc.h src/edge.h src/http1_scan.h
	mkdir -p $(dir $@)
	$(CC) $(CFLAGS) -O1 -g $(STRESS_SAN) $(WARN) $(STRESS_DIR)/fuzz_core.c src/jsondom.c src/json.c src/edge_util.c \
		-o $@ $(TEST_SSL)

fuzz-build: $(FUZZ_BIN)

fuzz: $(FUZZ_BIN)
	@set -e; for target in jsondom base64 json redact http1scan; do \
	  UBSAN_OPTIONS=halt_on_error=1:print_stacktrace=1 ASAN_OPTIONS=detect_leaks=1 \
	    nice -n 10 ./$(FUZZ_BIN) $$target $(FUZZ_ITERATIONS) $(FUZZ_SEED); \
	done

valgrind-run:
	VALGRIND_REQUESTS=$(VALGRIND_REQUESTS) $(STRESS_DIR)/valgrind.sh

stress:
	$(STRESS_DIR)/run-all.sh

stress-clean:
	rm -rf build-asan build-probe build-static-asan build-static-probe

.PHONY: asan probe fuzz fuzz-build valgrind-run stress stress-clean
