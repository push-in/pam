# TLS (OpenSSL 3) and HTTP/2 (nghttp2): the libraries come from the PAM bundle
# ($(PHP_DIST)/lib ships libssl.so.3, libcrypto.so.3 and libnghttp2.so.14 without
# dev symlinks); OpenSSL headers from the system, nghttp2 headers vendored.
SOURCES += tls.c tls_offload.c h2.c
override CFLAGS += -I$(CURDIR)/third_party/nghttp2
EXTRA_LIBS += -l:libssl.so.3 -l:libcrypto.so.3 -l:libnghttp2.so.14

# `make h2bench`: HTTP/2 load generator for benchmarks (h2load is not packaged).
.DEFAULT_GOAL := all
$(BUILD)/bin/h2bench: tools/h2bench.c
	mkdir -p $(BUILD)/bin
	$(CC) -O2 -g $(WARN) -I$(CURDIR)/third_party/nghttp2 $< -o $@ -Wl,-rpath,'$$ORIGIN/../lib' \
	    -L$(PHP_DIST)/lib -l:libssl.so.3 -l:libcrypto.so.3 -l:libnghttp2.so.14 -lpthread
h2bench: $(BUILD)/bin/h2bench layout
.PHONY: h2bench
