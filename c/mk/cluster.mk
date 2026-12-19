# `pam start`: cluster master, prefork zygote and workers, task worker client.
.DEFAULT_GOAL := all
SOURCES += start.c prefork.c tasks.c balance.c
# PHP_VERSION_ID only: OPcache is built into the 8.5 engine (start.c)
$(OBJ)/start.o: override CFLAGS += -I$(PHP_INCLUDE)/main

# C unit test of the task client against an in-process fake task pool.
cluster-test: $(BUILD)/bin/cluster_tasks_test
	$(BUILD)/bin/cluster_tasks_test

$(BUILD)/bin/cluster_tasks_test: tests/cluster_tasks_test.c src/tasks.c ../native/pam_shared.h
	mkdir -p $(BUILD)/bin
	$(CC) $(CFLAGS) $(WARN) -Isrc tests/cluster_tasks_test.c src/tasks.c $(TEST_COMPAT) -o $@ $(LDFLAGS) -lpthread

.PHONY: cluster-test
