# macOS (Darwin) build of the C core. Included by the Makefile on Darwin only,
# after every mk/*.mk (named .inc so the mk/*.mk glob skips it).
#
#   runtime-builder/ios/build.sh --php 8.5 macos     # PHP embed SDK (once)
#   c/tools/build-darwin-deps.sh                     # nghttp2 + brotli (once)
#   make PHP_DIST=$SDK PHP_INCLUDE=$SDK/include/php  # SDK = runtime/macos/<id>
#
# The SDK's libphp.dylib carries every bundled extension and a static
# OpenSSL (headers in $SDK/openssl/include, archives in $SDK/openssl/lib).
# The Linux interfaces the core uses come from src/darwin (compat.h is
# force-included, src/darwin is first on the include path) and
# src/compat_darwin.c. Not ported: io_uring (Linux only), the fiber stack
# pool (it interposes mmap, which two-level namespaces do not allow) and the
# static PHP build (c/mk/static.mk).

DARWIN_DEPS ?= $(CURDIR)/third_party/darwin-deps
OPENSSL_PREFIX ?= $(PHP_DIST)/openssl
FIBER_STACK_POOL := 0

SOURCES := $(filter-out loop_uring.c static_lazy.c,$(SOURCES)) compat_darwin.c

override CFLAGS += -include $(CURDIR)/src/darwin/compat.h -I$(CURDIR)/src/darwin \
                   -I$(DARWIN_DEPS)/include -I$(OPENSSL_PREFIX)/include
WARN += -Wno-unknown-warning-option -Wno-deprecated-declarations

# GNU ld options and -l:soname do not exist here: OpenSSL resolves from the
# SDK's libphp.dylib (its static copy, so the process holds one), else from
# the SDK's archives; nghttp2 and brotli are static.
LDFLAGS := -Wl,-rpath,@loader_path/../lib -Wl,-headerpad_max_install_names
# `make asan` (mk/stress.mk) compiles with the sanitizers: link their runtimes
ifeq ($(PAMC_SANITIZE),1)
LDFLAGS += $(STRESS_SAN)
endif
ENGINE_HARDENING :=
EXTRA_LIBS := $(filter-out -l:% %.a,$(EXTRA_LIBS)) \
              $(wildcard $(OPENSSL_PREFIX)/lib/libssl.a $(OPENSSL_PREFIX)/lib/libcrypto.a) \
              $(DARWIN_DEPS)/lib/libnghttp2.a $(DARWIN_DEPS)/lib/libbrotlienc.a $(DARWIN_DEPS)/lib/libbrotlicommon.a

# The C unit tests link the SDK's static OpenSSL, the system zlib, the static
# brotli decoder (c/tools/build-darwin-deps.sh) and the Darwin layer.
BROTLI_LIBDIR := $(DARWIN_DEPS)/lib
BROTLI_STATIC := $(DARWIN_DEPS)/lib/libbrotlienc.a $(DARWIN_DEPS)/lib/libbrotlicommon.a
TEST_SSL = $(OPENSSL_PREFIX)/lib/libssl.a $(OPENSSL_PREFIX)/lib/libcrypto.a
TEST_CRYPTO = $(OPENSSL_PREFIX)/lib/libcrypto.a
TEST_ZLIB = -lz
TEST_COMPAT = $(OBJ)/compat_darwin.o
$(BUILD)/edge_test $(BUILD)/log_line_test $(BUILD)/decimal_test $(BUILD)/tests/shared_test $(BUILD)/tests/pg_test $(BUILD)/tests/upload_test \
$(BUILD)/bin/cluster_tasks_test $(BUILD)/bin/control-test $(BUILD)/bin/ws_test: $(OBJ)/compat_darwin.o

darwin-compat-test: $(BUILD)/tests/darwin_compat_test
	$(BUILD)/tests/darwin_compat_test

$(BUILD)/tests/darwin_compat_test: tests/darwin_compat_test.c $(OBJ)/compat_darwin.o
	mkdir -p $(BUILD)/tests
	$(CC) $(CFLAGS) $(WARN) -Isrc tests/darwin_compat_test.c $(OBJ)/compat_darwin.o -o $@ -lpthread

# The macOS CI step runs the C core's tests by name (cluster-test among them):
# the Darwin layer's own tests run with them.
cluster-test: darwin-compat-test

.PHONY: darwin-compat-test
