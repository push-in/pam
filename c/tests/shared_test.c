/* Unit tests for shared tables (c/src/shared.c). Run: make data-test */
#define _GNU_SOURCE
#include <assert.h>
#include <pthread.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/wait.h>
#include <time.h>
#include <unistd.h>

#include "shared.h"
#include "../../native/pam_shared.h"

void pam_php_register_shared_ops(const pam_shared_ops *ops) { (void) ops; }

#define CHECK(condition)                                                                                               \
    do {                                                                                                               \
        if (!(condition)) {                                                                                            \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition);                             \
            exit(1);                                                                                                   \
        }                                                                                                              \
    } while (0)

static pamc_table *table(uint64_t rows, uint32_t value)
{
    char *error = NULL;
    pamc_table *t = pamc_table_open("", 0, rows, 64, value, 7, &error);
    CHECK(t != NULL && error == NULL);
    return t;
}

static int set_int(pamc_table *t, const char *key, int64_t value)
{
    pamc_table_patch patch = {0, 8, (const unsigned char *) &value};
    char *error = NULL;
    int result = pamc_table_set(t, key, strlen(key), &patch, 1, &error);
    free(error);
    return result;
}

static bool read_int(pamc_table *t, const char *key, int64_t *out)
{
    unsigned char row[64];
    if (!pamc_table_get(t, key, strlen(key), row, sizeof row)) {
        return false;
    }
    memcpy(out, row, 8);
    return true;
}

static int64_t incr(pamc_table *t, const char *key, uint32_t offset, int64_t delta)
{
    int64_t result = 0;
    char *error = NULL;
    CHECK(pamc_table_incr(t, key, strlen(key), offset, false, delta, 0, &result, NULL, &error) == 1);
    return result;
}

static void test_layout(void)
{
    char *error = NULL;
    CHECK(pamc_table_open("", 0, 0, 64, 16, 1, &error) == NULL && error != NULL);
    free(error);
    error = NULL;
    CHECK(pamc_table_open("", 0, 10, 0, 16, 1, &error) == NULL);
    free(error);
    error = NULL;
    CHECK(pamc_table_open("", 0, 10, 64, PAMC_TABLE_MAX_VALUE + 1, 1, &error) == NULL);
    free(error);
    error = NULL;
    CHECK(pamc_table_open("bad name!", 9, 10, 64, 8, 1, &error) == NULL);
    free(error);
    pamc_table *t = table(1000, 16);
    uint64_t capacity, memory, recoveries;
    pamc_table_info(t, &capacity, &memory, &recoveries);
    CHECK(capacity == 1024 && memory % 4096 == 0 && recoveries == 0);
    pamc_table_close(t);
}

static void test_basic_rows(void)
{
    pamc_table *t = table(8, 16);
    int64_t value;
    CHECK(set_int(t, "a", 5) == 1 && read_int(t, "a", &value) && value == 5);
    CHECK(set_int(t, "a", 6) == 1 && read_int(t, "a", &value) && value == 6);
    CHECK(pamc_table_count(t) == 1 && pamc_table_exists(t, "a", 1));
    CHECK(pamc_table_del(t, "a", 1) && !pamc_table_del(t, "a", 1) && !pamc_table_exists(t, "a", 1));
    CHECK(pamc_table_count(t) == 0);
    char long_key[65];
    memset(long_key, 'k', sizeof long_key);
    char *error = NULL;
    CHECK(pamc_table_set(t, long_key, 65, NULL, 0, &error) == -1 && error != NULL);
    free(error);
    /* partial writes keep other columns; new rows start zeroed */
    unsigned char ones[8];
    memset(ones, 1, 8);
    pamc_table_patch patch = {8, 8, ones};
    CHECK(pamc_table_set(t, "k", 1, &patch, 1, NULL) == 1);
    unsigned char row[16];
    memset(row, 9, sizeof row);
    CHECK(pamc_table_get(t, "k", 1, row, sizeof row));
    for (int i = 0; i < 16; i++) {
        CHECK(row[i] == (i < 8 ? 0 : 1));
    }
    unsigned char twos[4] = {2, 2, 2, 2};
    pamc_table_patch first = {0, 4, twos};
    CHECK(pamc_table_set(t, "k", 1, &first, 1, NULL) == 1);
    CHECK(pamc_table_get(t, "k", 1, row, sizeof row) && row[0] == 2 && row[4] == 0 && row[8] == 1);
    pamc_table_patch outside = {12, 8, ones};
    error = NULL;
    CHECK(pamc_table_set(t, "k", 1, &outside, 1, &error) == -1);
    free(error);
    pamc_table_close(t);
}

static void test_full_and_reuse(void)
{
    pamc_table *t = table(1000, 8);
    char key[32];
    for (int i = 0; i < 1024; i++) {
        snprintf(key, sizeof key, "%d", i);
        CHECK(set_int(t, key, i) == 1);
    }
    CHECK(pamc_table_count(t) == 1024);
    CHECK(set_int(t, "overflow", 1) == 0);
    CHECK(pamc_table_del(t, "7", 1));
    CHECK(set_int(t, "overflow", 1) == 1);
    for (int i = 0; i < 1024; i++) {
        if (i == 7) {
            continue;
        }
        int64_t value;
        snprintf(key, sizeof key, "%d", i);
        CHECK(read_int(t, key, &value) && value == i);
    }
    pamc_table_close(t);
}

static void test_incr(void)
{
    pamc_table *t = table(4, 16);
    CHECK(incr(t, "c", 0, 2) == 2);
    CHECK(incr(t, "c", 0, -5) == -3);
    double f = 0;
    CHECK(pamc_table_incr(t, "c", 1, 8, true, 0, 1.5, NULL, &f, NULL) == 1 && f == 1.5);
    CHECK(pamc_table_incr(t, "c", 1, 8, true, 0, 1.0, NULL, &f, NULL) == 1 && f == 2.5);
    char *error = NULL;
    CHECK(pamc_table_incr(t, "c", 1, 4, false, 1, 0, NULL, NULL, &error) == -1);
    free(error);
    error = NULL;
    CHECK(pamc_table_incr(t, "c", 1, 16, false, 1, 0, NULL, NULL, &error) == -1);
    free(error);
    pamc_table_close(t);
}

static void test_scan(void)
{
    pamc_table *t = table(64, 8);
    char key[32];
    for (int i = 0; i < 50; i++) {
        snprintf(key, sizeof key, "key-%d", i);
        set_int(t, key, i);
    }
    int seen[50] = {0};
    size_t total = 0;
    uint64_t cursor = 0;
    while (cursor < 64) {
        unsigned char *buffer = NULL;
        size_t length = 0;
        size_t rows = pamc_table_scan(t, &cursor, 7, &buffer, &length);
        size_t offset = 0;
        for (size_t r = 0; r < rows; r++) {
            uint32_t key_length;
            memcpy(&key_length, buffer + offset, 4);
            int64_t value;
            memcpy(&value, buffer + offset + 4 + key_length, 8);
            char name[64];
            snprintf(name, sizeof name, "%.*s", (int) key_length, buffer + offset + 4);
            CHECK(value >= 0 && value < 50);
            snprintf(key, sizeof key, "key-%lld", (long long) value);
            CHECK(strcmp(name, key) == 0);
            seen[value]++;
            offset += 4 + key_length + 8;
            total++;
        }
        CHECK(offset == length);
        free(buffer);
    }
    CHECK(total == 50);
    for (int i = 0; i < 50; i++) {
        CHECK(seen[i] == 1);
    }
    pamc_table_close(t);
}

static uint64_t rng_state = 0x2545f4914f6cdd1dull;
static uint64_t next_random(void)
{
    rng_state ^= rng_state << 13;
    rng_state ^= rng_state >> 7;
    rng_state ^= rng_state << 17;
    return rng_state;
}

static void test_random_model(void)
{
    pamc_table *t = table(128, 16);
    struct {
        bool present;
        int64_t first, second;
    } model[200] = {{0}};
    size_t live = 0;
    for (int step = 0; step < 200000; step++) {
        unsigned index = (unsigned) (next_random() % 200);
        char key[16];
        snprintf(key, sizeof key, "k%u", index);
        switch (next_random() % 5) {
        case 0:
        case 1: {
            int64_t value = (int64_t) next_random();
            int result = set_int(t, key, value);
            if (model[index].present || live < 128) {
                CHECK(result == 1);
                if (!model[index].present) {
                    model[index].present = true;
                    model[index].second = 0;
                    live++;
                }
                model[index].first = value;
            } else {
                CHECK(result == 0);
            }
            break;
        }
        case 2:
            CHECK(pamc_table_del(t, key, strlen(key)) == model[index].present);
            if (model[index].present) {
                model[index].present = false;
                live--;
            }
            break;
        case 3: {
            int64_t delta = (int64_t) (next_random() % 100) - 50, result = 0;
            int status = pamc_table_incr(t, key, strlen(key), 8, false, delta, 0, &result, NULL, NULL);
            if (model[index].present || live < 128) {
                if (!model[index].present) {
                    model[index] = (typeof(model[0])) {true, 0, 0};
                    live++;
                }
                model[index].second += delta;
                CHECK(status == 1 && result == model[index].second);
            } else {
                CHECK(status == 0);
            }
            break;
        }
        default: {
            unsigned char row[16];
            bool found = pamc_table_get(t, key, strlen(key), row, sizeof row);
            CHECK(found == model[index].present);
            if (found) {
                int64_t a, b;
                memcpy(&a, row, 8);
                memcpy(&b, row + 8, 8);
                CHECK(a == model[index].first && b == model[index].second);
            }
        }
        }
        CHECK(pamc_table_count(t) == live);
    }
    pamc_table_close(t);
}

static pamc_table *shared_for_threads;

static void *thread_body(void *data)
{
    long thread = (long) data;
    for (int i = 0; i < 20000; i++) {
        char key[32];
        snprintf(key, sizeof key, "c%d", i % 16);
        incr(shared_for_threads, key, 0, 1);
        snprintf(key, sizeof key, "t%ld-%d", thread, i % 4);
        CHECK(set_int(shared_for_threads, key, i) == 1);
        int64_t value;
        CHECK(read_int(shared_for_threads, key, &value));
    }
    return NULL;
}

static void test_threads(void)
{
    shared_for_threads = table(64, 8);
    pthread_t threads[8];
    for (long i = 0; i < 8; i++) {
        pthread_create(&threads[i], NULL, thread_body, (void *) i);
    }
    for (int i = 0; i < 8; i++) {
        pthread_join(threads[i], NULL);
    }
    int64_t total = 0;
    for (int i = 0; i < 16; i++) {
        char key[8];
        int64_t value;
        snprintf(key, sizeof key, "c%d", i);
        CHECK(read_int(shared_for_threads, key, &value));
        total += value;
    }
    CHECK(total == 8 * 20000);
    pamc_table_close(shared_for_threads);
}

static void wait_children(pid_t *pids, int count)
{
    for (int i = 0; i < count; i++) {
        int status = 0;
        waitpid(pids[i], &status, 0);
        CHECK(WIFEXITED(status) && WEXITSTATUS(status) == 0);
    }
}

static void test_processes(void)
{
    pamc_table *t = table(256, 8);
    pid_t pids[6];
    for (int child = 0; child < 6; child++) {
        pids[child] = fork();
        CHECK(pids[child] >= 0);
        if (pids[child] == 0) {
            for (int i = 0; i < 10000; i++) {
                incr(t, "total", 0, 1);
                char key[4] = {'p', (char) ('a' + child), (char) ('a' + i % 20), 0};
                set_int(t, key, i);
            }
            _exit(0);
        }
    }
    wait_children(pids, 6);
    int64_t total;
    CHECK(read_int(t, "total", &total) && total == 60000);
    CHECK(pamc_table_count(t) == 1 + 6 * 20);
    pamc_table_close(t);
}

static pid_t dead_pid(void)
{
    pid_t pid = fork();
    if (pid == 0) {
        _exit(0);
    }
    waitpid(pid, NULL, 0);
    return pid;
}

static void test_dead_owner_recovery(void)
{
    pamc_table *t = table(16, 16);
    CHECK(set_int(t, "keep", 1) == 1);
    CHECK(set_int(t, "victim", 2) == 1);
    pamc_table_test_wedge(t, "victim", 6, (uint32_t) dead_pid());
    struct timespec start, end;
    clock_gettime(CLOCK_MONOTONIC, &start);
    int64_t value;
    CHECK(read_int(t, "victim", &value) && value == 2); /* the waiter takes the lock over */
    clock_gettime(CLOCK_MONOTONIC, &end);
    CHECK(end.tv_sec - start.tv_sec < 2);
    uint64_t capacity, memory, recoveries;
    pamc_table_info(t, &capacity, &memory, &recoveries);
    CHECK(recoveries == 1);
    CHECK(read_int(t, "keep", &value) && value == 1);
    CHECK(pamc_table_count(t) == 2);
    pamc_table_close(t);
}

static uint64_t now_ns(void)
{
    struct timespec now;
    clock_gettime(CLOCK_MONOTONIC, &now);
    return (uint64_t) now.tv_sec * 1000000000u + (uint64_t) now.tv_nsec;
}

typedef struct holder {
    pamc_table *table;
    int ready;    /* one byte once the stripe of "held" is taken */
    int released; /* then the CLOCK_MONOTONIC time just before letting it go */
} holder;

/* Keeps the stripe of "held" for 200 ms: far past the ~1 ms after which a
 * waiter starts checking whether the owner is alive. */
static void *hold_stripe(void *argument)
{
    const holder *h = argument;
    pamc_table_test_lock(h->table, "held", 4);
    CHECK(write(h->ready, "x", 1) == 1);
    struct timespec hold = {0, 200 * 1000 * 1000};
    nanosleep(&hold, NULL);
    uint64_t release = now_ns();
    pamc_table_test_unlock(h->table, "held", 4);
    CHECK(write(h->released, &release, sizeof release) == (ssize_t) sizeof release);
    return NULL;
}

/* Starts a holder (a forked process, or a thread of this one), waits until it
 * has the stripe, then increments "held": the increment may only complete
 * after the holder let the stripe go. */
static void increment_behind_holder(pamc_table *t, bool in_child, int64_t expected)
{
    int ready[2], released[2];
    CHECK(pipe(ready) == 0 && pipe(released) == 0);
    holder h = {t, ready[1], released[1]};
    pid_t child = -1;
    pthread_t thread;
    if (in_child) {
        child = fork();
        CHECK(child >= 0);
        if (child == 0) {
            hold_stripe(&h);
            _exit(0);
        }
        close(ready[1]); /* a holder that dies early ends the reads below */
        close(released[1]);
    } else {
        CHECK(pthread_create(&thread, NULL, hold_stripe, &h) == 0);
    }
    char byte;
    CHECK(read(ready[0], &byte, 1) == 1);
    CHECK(incr(t, "held", 0, 1) == expected);
    uint64_t done = now_ns();
    uint64_t release;
    CHECK(read(released[0], &release, sizeof release) == (ssize_t) sizeof release);
    CHECK(done > release);
    if (in_child) {
        wait_children(&child, 1);
    } else {
        CHECK(pthread_join(thread, NULL) == 0);
        close(ready[1]);
        close(released[1]);
    }
    close(ready[0]);
    close(released[0]);
}

/* A live owner keeps its stripe for as long as it holds it: a waiter in
 * another process or another thread waits for the release and never takes
 * the lock over as a dead owner's. On Darwin the owner id used to be a thread
 * id kill() rejects, so every holder looked dead after ~1 ms. */
static void test_live_owner_keeps_stripe(void)
{
    pamc_table *t = table(16, 16);
    CHECK(set_int(t, "held", 1) == 1);
    increment_behind_holder(t, true, 2);
    increment_behind_holder(t, false, 3);
    uint64_t capacity, memory, recoveries;
    pamc_table_info(t, &capacity, &memory, &recoveries);
    CHECK(recoveries == 0);
    pamc_table_close(t);
}

/* Workers SIGKILLed at random instructions never wedge or corrupt the table. */
static void test_sigkill_storm(void)
{
    pamc_table *t = table(64, 16);
    for (int round = 0; round < 20; round++) {
        pid_t pids[4];
        for (int child = 0; child < 4; child++) {
            pids[child] = fork();
            if (pids[child] == 0) {
                for (unsigned long i = 0;; i++) {
                    char key[16];
                    snprintf(key, sizeof key, "k%lu", i % 40);
                    if (i % 3 == 0) {
                        pamc_table_del(t, key, strlen(key));
                    } else {
                        pamc_table_incr(t, key, strlen(key), 0, false, 1, 0, NULL, NULL, NULL);
                    }
                }
            }
        }
        struct timespec pause = {0, 2 * 1000 * 1000};
        nanosleep(&pause, NULL);
        for (int child = 0; child < 4; child++) {
            kill(pids[child], SIGKILL);
            waitpid(pids[child], NULL, 0);
        }
    }
    /* every key still works and the table can still be filled to capacity */
    for (int i = 0; i < 40; i++) {
        char key[16];
        snprintf(key, sizeof key, "k%d", i);
        pamc_table_del(t, key, strlen(key));
    }
    CHECK(pamc_table_count(t) == 0);
    for (int i = 0; i < 64; i++) {
        char key[16];
        snprintf(key, sizeof key, "fill%d", i);
        CHECK(set_int(t, key, i) == 1);
    }
    CHECK(pamc_table_count(t) == 64);
    uint64_t capacity, memory, recoveries;
    pamc_table_info(t, &capacity, &memory, &recoveries);
    printf("  sigkill storm: %llu stripe recoveries\n", (unsigned long long) recoveries);
    pamc_table_close(t);
}

/* Named tables: the master serves memfd segments to forked workers. */
static void test_named_cluster(void)
{
    pamc_shared_cluster_prepare(2);
    char *error = NULL;
    pamc_table *t = pamc_table_open("counters", 8, 32, 32, 8, 3, &error);
    CHECK(t != NULL);
    incr(t, "total", 0, 1);
    pid_t pids[4];
    for (int child = 0; child < 4; child++) {
        pids[child] = fork();
        if (pids[child] == 0) {
            /* a lazily opened table in a worker reaches the master's segment */
            pamc_table *late = pamc_table_open("late", 4, 32, 32, 8, 3, &error);
            CHECK(late != NULL);
            pamc_table *again = pamc_table_open("counters", 8, 32, 32, 8, 3, &error);
            CHECK(again != NULL);
            for (int i = 0; i < 1000; i++) {
                incr(late, "total", 0, 1);
                incr(again, "total", 0, 1);
            }
            pamc_table_close(late);
            pamc_table_close(again);
            pamc_table_close(t); /* the handle inherited from the parent */
            _exit(0);
        }
    }
    wait_children(pids, 4);
    pamc_table *late = pamc_table_open("late", 4, 32, 32, 8, 3, &error);
    CHECK(late != NULL);
    int64_t value;
    CHECK(read_int(late, "total", &value) && value == 4000);
    CHECK(read_int(t, "total", &value) && value == 4001);
    /* same name, other layout: refused */
    pamc_table *other = pamc_table_open("late", 4, 32, 32, 16, 3, &error); /* another layout: another segment */
    CHECK(other != NULL && !pamc_table_exists(other, "total", 5));
    pamc_table_close(other);
    pamc_table_close(late);
    pamc_table_close(t);
}

int main(void)
{
    test_layout();
    test_basic_rows();
    test_full_and_reuse();
    test_incr();
    test_scan();
    test_random_model();
    test_live_owner_keeps_stripe();
    test_threads();
    test_processes();
    test_dead_owner_recovery();
    test_sigkill_storm();
    test_named_cluster();
    printf("shared_test: ok\n");
    return 0;
}
