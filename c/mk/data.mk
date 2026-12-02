# Data-plane natives: shared tables, the pam-pg Postgres client, streamed uploads.
.DEFAULT_GOAL := all
SOURCES += shared.c pg.c upload.c data_hooks.c
# libssl/libcrypto of the PAM bundle (PHP_DIST/lib is already on the -L path)
EXTRA_LIBS += -l:libssl.so.3 -l:libcrypto.so.3

DATA_TEST_CFLAGS = $(CFLAGS) $(WARN) -Isrc
DATA_TEST_LIBS = -Wl,-rpath,$(PHP_DIST)/lib -L$(PHP_DIST)/lib -l:libssl.so.3 -l:libcrypto.so.3 -lpthread

$(BUILD)/tests:
	mkdir -p $@

$(BUILD)/tests/shared_test: tests/shared_test.c src/shared.c src/shared.h | $(BUILD)/tests
	$(CC) $(DATA_TEST_CFLAGS) tests/shared_test.c src/shared.c -o $@ $(LDFLAGS) -lpthread

$(BUILD)/tests/pg_test: tests/pg_test.c src/pg.c src/pg.h | $(BUILD)/tests
	$(CC) $(DATA_TEST_CFLAGS) tests/pg_test.c src/pg.c -o $@ $(LDFLAGS) $(DATA_TEST_LIBS)

$(BUILD)/tests/upload_test: tests/upload_test.c src/upload.c src/upload.h src/jsondom.c | $(BUILD)/tests
	$(CC) $(DATA_TEST_CFLAGS) tests/upload_test.c src/upload.c src/jsondom.c -o $@ $(LDFLAGS) -lm

data-test: $(BUILD)/tests/shared_test $(BUILD)/tests/pg_test $(BUILD)/tests/upload_test
	$(BUILD)/tests/shared_test
	$(BUILD)/tests/upload_test
	PG_FAKE=$(abspath ../tests/e2e/http/data-pg/fake_pg.py) $(BUILD)/tests/pg_test

.PHONY: data-test
