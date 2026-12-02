# WebSocket module: RFC 6455 transport, permessage-deflate (zlib), resume
# tokens (HMAC-SHA256) and the handshake digest (SHA-1) from libcrypto.
.DEFAULT_GOAL := all
SOURCES += ws.c ws_util.c ws_hooks.c
EXTRA_LIBS += $(PHP_DIST)/lib/libcrypto.so.3 -lz

# C unit tests of the pure helpers (UTF-8, JSON re-serialization, tokens...).
ws-test: $(BUILD)/bin/ws_test
	$(BUILD)/bin/ws_test

$(BUILD)/bin/ws_test: tests/ws_test.c $(OBJ)/ws_util.o $(OBJ)/jsondom.o
	mkdir -p $(BUILD)/bin
	$(CC) $(CFLAGS) $(WARN) -Isrc tests/ws_test.c $(OBJ)/ws_util.o $(OBJ)/jsondom.o -o $@ \
	    $(LDFLAGS) $(PHP_DIST)/lib/libcrypto.so.3

.PHONY: ws-test
