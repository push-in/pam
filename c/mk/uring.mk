# io_uring readiness backend of the event loop (PAM_IO=uring)
SOURCES += loop_uring.c

# `make uring-test`: loop backend conformance, run with both backends
.DEFAULT_GOAL := all
URING_TEST := $(BUILD)/tests/uring_test

$(URING_TEST): tests/uring_test.c src/loop.c src/loop_uring.c src/loop.h src/loop_uring.h
	mkdir -p $(BUILD)/tests
	$(CC) $(CFLAGS) $(WARN) -Isrc tests/uring_test.c src/loop.c src/loop_uring.c -o $@ $(LDFLAGS) -lpthread

uring-test: $(URING_TEST)
	PAM_IO=epoll $(URING_TEST)
	PAM_IO=uring $(URING_TEST)

.PHONY: uring-test
