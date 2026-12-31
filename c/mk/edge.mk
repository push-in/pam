.DEFAULT_GOAL := all

# Edge features around PHP: page cache, metrics, access log, CORS, rate
# limit, trusted proxies, telemetry headers, OTLP export (see src/edge.h).
EDGE_SOURCES := edge_util.c edge_cache_policy.c edge_cache.c edge_compress.c edge_net.c edge_metrics.c edge_otlp.c \
                edge_config.c edge_hooks.c edge_cli.c
SOURCES += $(EDGE_SOURCES)
# libssl, libcrypto and libz are already loaded by libphp (same files from
# PHP_DIST); brotli's encoder is linked statically (PHP_DIST ships no encoder).
BROTLI_LIBDIR ?= /usr/lib/$(shell $(CC) -dumpmachine)
BROTLI_STATIC ?= $(wildcard $(BROTLI_LIBDIR)/libbrotlienc.a) $(wildcard $(BROTLI_LIBDIR)/libbrotlicommon.a)
EXTRA_LIBS += -l:libssl.so.3 -l:libcrypto.so.3 -l:libz.so.1 $(BROTLI_STATIC)

# C unit tests of the page cache, policy, client address, OTLP payload and traceparent.
EDGE_TEST_SOURCES := tests/edge_test.c src/edge_util.c src/edge_cache_policy.c src/edge_cache.c src/edge_compress.c \
                     src/edge_net.c src/edge_otlp.c src/jsondom.c src/traceparent.c
# Every local header they include, so an incremental build recompiles the test.
EDGE_TEST_HEADERS := src/decimal.h src/edge.h src/request.h src/loop.h src/jsondom.h src/pamc.h ../native/pam.h src/traceparent.h
edge-test: $(BUILD)/edge_test $(BUILD)/log_line_test $(BUILD)/decimal_test
	$(BUILD)/edge_test
	$(BUILD)/log_line_test
	$(BUILD)/decimal_test

$(BUILD)/edge_test: $(EDGE_TEST_SOURCES) $(EDGE_TEST_HEADERS)
	mkdir -p $(BUILD)
	$(CC) $(CFLAGS) $(WARN) -Isrc $(EDGE_TEST_SOURCES) $(TEST_COMPAT) -o $@ $(LDFLAGS) \
		$(TEST_SSL) $(TEST_ZLIB) $(wildcard $(BROTLI_LIBDIR)/libbrotlidec.a) $(BROTLI_STATIC) \
		-lpthread -lm

# The C runtime's own JSON log records (src/log_line.c), one write(2) each.
$(BUILD)/log_line_test: tests/log_line_test.c src/log_line.c src/log_line.h src/jsondom.c src/jsondom.h
	mkdir -p $(BUILD)
	$(CC) $(CFLAGS) $(WARN) -Isrc tests/log_line_test.c src/log_line.c src/jsondom.c $(TEST_COMPAT) -o $@ $(LDFLAGS) -lm

# The snprintf-free decimals of the response head and request ids (src/decimal.h).
$(BUILD)/decimal_test: tests/decimal_test.c src/decimal.h
	mkdir -p $(BUILD)
	$(CC) $(CFLAGS) $(WARN) -Isrc tests/decimal_test.c $(TEST_COMPAT) -o $@ $(LDFLAGS)

.PHONY: edge-test
