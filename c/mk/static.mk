# Static PHP (Linux x86_64): libphp and every bundled extension linked into
# `pam`, so a one-shot run skips ~60 dlopen and relocation passes.
#
#   tools/build-static-php.sh                      # once: third_party/php-static
#   make STATIC_PHP=$PWD/third_party/php-static    # -> build-static/bin/pam
#   make STATIC_PHP=... STATIC_PIE=0                # -> build-static-nopie, ~1 ms faster
#
# Also pass the build directory (BUILD=build-static or build-static-nopie) on
# the command line: mk files included before this one expand $(BUILD) and
# $(OBJ) when they are read (cli-b.mk's PHP include flags, cli.mk's layout),
# so a BUILD chosen here comes too late for them.
#
# The engine is a position-independent executable (STATIC_PIE=1, the
# default and the only setting for a release): it is the process that serves
# HTTP, and with a fixed image address a memory-corruption bug in PHP or a
# linked library becomes a ROP chain with no address leak needed. The price
# is paid at every start: the ~105k relative relocations of PHP's, ICU's and
# OpenSSL's pointer tables write to 480 pages, about 1.1 ms of kernel time
# per command (docs/benchmarks-rustless.md); a server and its workers pay it
# once. STATIC_PIE=0 links a position-dependent executable for local
# benchmarks only: no ASLR for pam's own code and data (the shared
# libraries, heap, stack and mmap areas stay randomized).
#
# Without STATIC_PHP nothing here applies and the shared build is unchanged
# (static_extensions.c then lists no extension).
SOURCES += static_extensions.c

ifdef STATIC_PHP
include $(STATIC_PHP)/static-php.mk

STATIC_PIE ?= 1
ifeq ($(origin BUILD),file)
BUILD := $(if $(filter 0,$(STATIC_PIE)),build-static-nopie,build-static)
endif
# Explicit either way, not the compiler's default (Ubuntu's gcc is PIE by
# default, others are not); the SDK's archives are -fPIC.
STATIC_PIE_LINK := $(if $(filter 0,$(STATIC_PIE)),-no-pie,-pie)
ifneq ($(STATIC_PIE),0)
override CFLAGS += -fPIE
endif
OBJ := $(BUILD)/obj

PHP_INCLUDE := $(STATIC_PHP)/include/php
PHP_CFLAGS := -I$(PHP_INCLUDE) -I$(PHP_INCLUDE)/main -I$(PHP_INCLUDE)/Zend -I$(PHP_INCLUDE)/TSRM \
              -I$(PHP_INCLUDE)/ext -I$(PHP_INCLUDE)/sapi/embed
# Runtime layout: php.ini, an empty conf.d and the few libraries left shared
# (Kerberos, p11-kit, SASL and libavif), all loaded on first use
# (static_lazy.c): none of them is linked, so the SDK's STATIC_PHP_SHARED of
# older builds is ignored.
PHP_DIST := $(STATIC_PHP)/dist

SOURCES += static_lazy.c

# ICU's data is share/pam/icu/icudt<N>l.dat, not part of the engine
# (src/icu_data.c): libicudata.a's single object, copied out byte for byte.
SOURCES += icu_data.c
STATIC_PHP_ARCHIVES := $(filter-out libicudata.a,$(STATIC_PHP_ARCHIVES))
ICU_DATA_OBJECT := $(shell ar t $(STATIC_PHP)/lib/libicudata.a 2>/dev/null)
ICU_DATA_FILE := $(BUILD)/share/pam/icu/$(ICU_DATA_OBJECT:_dat.o=.dat)
all: $(ICU_DATA_FILE)
$(ICU_DATA_FILE): $(STATIC_PHP)/lib/libicudata.a
	mkdir -p $(dir $@)
	cd $(dir $@) && ar x $(abspath $<) $(ICU_DATA_OBJECT) && \
	  objcopy -O binary -j .rodata $(ICU_DATA_OBJECT) $(notdir $@).tmp && rm -f $(ICU_DATA_OBJECT) && \
	  mv $(notdir $@).tmp $(notdir $@)
$(OBJ)/static_extensions.o: override CFLAGS += -DPAMC_STATIC_PHP=1 $(PHP_CFLAGS)
# TLS code against the SDK's OpenSSL headers (SDKs from before OpenSSL 3.5
# have none: the system's 3.0 headers, same ABI)
ifneq ($(wildcard $(STATIC_PHP)/include/openssl/ssl.h),)
$(OBJ)/tls.o $(OBJ)/tls_offload.o: override CFLAGS += -I$(STATIC_PHP)/include
endif

# Everything goes into EXTRA_LIBS (not LDFLAGS), so a command-line LDFLAGS
# such as the ASan build's keeps the static link intact. The Makefile's own
# `-lphp` finds an empty libphp.a in dist/lib; the real archive is linked
# whole here (module and SAPI tables are not referenced directly), then its
# dependencies as a group. PHP's symbols stay exported for dl()/FFI; the
# dependencies' symbols do not, so shared libraries loaded later (lazy
# libavif, third-party extensions) never bind to our private copies.
static_php_space := $(subst ,, )
STATIC_PHP_EXCLUDE := $(subst $(static_php_space),:,$(strip $(STATIC_PHP_ARCHIVES) libstdc++.a))
EXTRA_LIBS += $(STATIC_PIE_LINK) -Wl,--export-dynamic -Wl,--exclude-libs,$(STATIC_PHP_EXCLUDE) \
              -Wl,--whole-archive $(STATIC_PHP)/lib/libphp.a -Wl,--no-whole-archive \
              -Wl,--start-group $(addprefix $(STATIC_PHP)/lib/,$(STATIC_PHP_ARCHIVES)) -Wl,--end-group \
              -L$(STATIC_PHP)/dist/lib $(STATIC_PHP_TOOLCHAIN) $(STATIC_PHP_SYSTEM)

# An SDK built with PGO=generate needs libgcov; one built with LTO=1 holds
# LTO objects only, so `pam` must be linked with -flto (LTO_JOBS, c/mk/pgo.mk).
EXTRA_LIBS += $(if $(filter generate,$(STATIC_PHP_PGO)),-fprofile-generate) \
              $(if $(STATIC_PHP_LTO),-flto=$(or $(LTO_JOBS),6))

# The TLS, HTTP/2, WebSocket, edge and data modules link the bundle's shared
# OpenSSL, nghttp2 and zlib by name (-l:libssl.so.3 ...). Here those names
# resolve to empty linker scripts, so their symbols come from the static
# archives above and the process holds a single copy of each library.
STATIC_PHP_STUBS := libssl.so.3 libcrypto.so.3 libnghttp2.so.14 libz.so.1
EXTRA_LIBS += -L$(BUILD)/link-stubs

$(BUILD)/link-stubs:
	mkdir -p $@
	for lib in $(STATIC_PHP_STUBS); do echo '/* linked statically (c/mk/static.mk) */' > $@/$$lib; done

# Bundle layout: PHP and everything linked with it is libexec/pam-engine
# (51 MB stripped, ICU data apart); bin/pam is a small C binary (main.c built with PAMC_FRONT) that
# answers --version, help and the tooling commands done in C, and execs the
# engine for anything else with the same arguments (about 0.08 ms). The
# engine finds the install root as bin/pam does (both sit one directory
# below it) and reports bin/pam as PHP_BINARY.
PAM_ENGINE := $(BUILD)/libexec/pam-engine
FRONT_SOURCES += main.c cli_text.c install_root.c
FRONT_OBJECTS = $(FRONT_SOURCES:%.c=$(OBJ)/front/%.o) $(OBJ)/help.o

$(OBJ)/front:
	mkdir -p $@

$(OBJ)/front/%.o: src/%.c $(wildcard src/*.h) | $(OBJ)/front
	$(CC) $(CFLAGS) $(WARN) -DPAMC_FRONT=1 -c $< -o $@

# static, except under the sanitizers (ASan/UBSan runtimes cannot link -static)
FRONT_STATIC := $(if $(filter 1,$(PAMC_SANITIZE)),,-static)
$(BUILD)/bin/pam: $(FRONT_OBJECTS) $(PAM_ENGINE)
	mkdir -p $(BUILD)/bin
	$(CC) $(CFLAGS) $(FRONT_OBJECTS) -o $@ $(FRONT_STATIC) -Wl,-O1 -Wl,--gc-sections

# Relink when the SDK is rebuilt. Declaring a rule here would make it the
# default goal, so keep `all` first.
.DEFAULT_GOAL := all
$(PAM_ENGINE): $(STATIC_PHP)/lib/libphp.a $(STATIC_PHP)/static-php.mk | $(BUILD)/link-stubs
endif
