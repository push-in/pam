# Stress, fuzz and leak tooling (c/tests/stress). Nothing here changes the
# default build: every knob is opt-in.
#
#   make asan            ASan+UBSan server in build-asan/ (with the stats probe)
#   make probe           release-flags server in build-probe/ with the stats probe
#   make fuzz            build and run the unit fuzzers (FUZZ_ITERATIONS, FUZZ_SEED)
#   make valgrind-run    memcheck scenarios on the release build (VALGRIND_REQUESTS)
#   make stress          every stress scenario (see tests/stress/README in run-all.sh)
#   make stress-clean    remove build-asan/ build-probe/
#
# PAMC_SANITIZE=1 and PAMC_PROBE=1 are the switches the recursive builds use.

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
CFLAGS += -O1 $(STRESS_SAN)
LDFLAGS += $(STRESS_SAN)
endif

ifeq ($(PAMC_PROBE),1)
EXTRA_LIBS += $(OBJ)/stress_probe.o
$(BUILD)/bin/pam: $(OBJ)/stress_probe.o
$(OBJ)/stress_probe.o: $(STRESS_DIR)/probe.c $(wildcard src/*.h) | $(OBJ)
	$(CC) $(CFLAGS) $(WARN) -c $< -o $@
endif

asan:
	$(MAKE) BUILD=build-asan PAMC_SANITIZE=1 PAMC_PROBE=1 all

probe:
	$(MAKE) BUILD=build-probe PAMC_PROBE=1 all

FUZZ_BIN := build-asan/fuzz/fuzz_core

$(FUZZ_BIN): $(STRESS_DIR)/fuzz_core.c src/jsondom.c src/json.c src/jsondom.h src/pamc.h
	mkdir -p $(dir $@)
	$(CC) -O1 -g $(STRESS_SAN) $(WARN) $(STRESS_DIR)/fuzz_core.c src/jsondom.c src/json.c -o $@

fuzz-build: $(FUZZ_BIN)

fuzz: $(FUZZ_BIN)
	@set -e; for target in jsondom base64 json; do \
	  UBSAN_OPTIONS=halt_on_error=1:print_stacktrace=1 ASAN_OPTIONS=detect_leaks=1 \
	    nice -n 10 ./$(FUZZ_BIN) $$target $(FUZZ_ITERATIONS) $(FUZZ_SEED); \
	done

valgrind-run:
	VALGRIND_REQUESTS=$(VALGRIND_REQUESTS) $(STRESS_DIR)/valgrind.sh

stress:
	$(STRESS_DIR)/run-all.sh

stress-clean:
	rm -rf build-asan build-probe

.PHONY: asan probe fuzz fuzz-build valgrind-run stress stress-clean
