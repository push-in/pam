/*
 * Event loop backend conformance: the same scenarios must pass with
 * PAM_IO=epoll and PAM_IO=uring (level, edge and oneshot watches, interest
 * changes, stops inside a batch, fd reuse, timers, cross-thread posts and
 * more watches than the io_uring SQ holds).
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/resource.h>
#include <sys/socket.h>
#include <unistd.h>

#include "loop.h"

static int failures;

#define CHECK(cond)                                                                    \
    do {                                                                               \
        if (!(cond)) {                                                                 \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #cond); \
            failures++;                                                                \
        }                                                                              \
    } while (0)

static volatile int stop;
static pamc_timer stop_timer;

static void on_stop_timer(pamc_timer *timer)
{
    stop = 1;
}

/* Runs the loop for about `ms` milliseconds. */
static void run_for(uint64_t ms)
{
    stop = 0;
    pamc_timer_start(&stop_timer, pamc_clock_update() + ms);
    pamc_loop_run(&stop);
    pamc_timer_stop(&stop_timer);
}

static void nonblocking_pair(int fds[2])
{
    if (socketpair(AF_UNIX, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0, fds) != 0) {
        perror("socketpair");
        exit(2);
    }
}

static void put(int fd, const char *text)
{
    ssize_t n = write(fd, text, strlen(text));
    (void) n;
}

static void drain(int fd)
{
    char buffer[4096];
    while (read(fd, buffer, sizeof buffer) > 0) {
    }
}

typedef struct counter {
    int calls;
    uint32_t events;
    bool drain_input;
    pamc_watch *stop_other;
} counter;

static void count_cb(pamc_watch *watch, uint32_t events)
{
    counter *c = watch->data;
    c->calls++;
    c->events |= events;
    if (c->drain_input) {
        drain(watch->fd);
    }
    if (c->stop_other != NULL) {
        pamc_watch_stop(c->stop_other);
    }
}

/* level triggered: reported every iteration while unread */
static void test_level(void)
{
    int fds[2];
    nonblocking_pair(fds);
    counter c = {0};
    pamc_watch w;
    pamc_watch_init(&w, fds[0], count_cb, &c);
    CHECK(pamc_watch_set(&w, PAMC_READ) == 0);
    put(fds[1], "x");
    /* a 0-delay defer keeps the loop spinning without blocking */
    for (int i = 0; i < 5; i++) {
        run_for(1);
    }
    CHECK(c.calls >= 5);
    CHECK(c.events & PAMC_READ);
    drain(fds[0]);
    run_for(1);
    c.calls = 0;
    run_for(20);
    CHECK(c.calls == 0);
    pamc_watch_stop(&w);
    close(fds[0]);
    close(fds[1]);
}

/* edge triggered: one report per new data, not while it stays unread */
static void test_edge(void)
{
    int fds[2];
    nonblocking_pair(fds);
    counter c = {0};
    pamc_watch w;
    pamc_watch_init(&w, fds[0], count_cb, &c);
    w.edge = true;
    CHECK(pamc_watch_set(&w, PAMC_READ) == 0);
    run_for(5);
    CHECK(c.calls == 0);
    put(fds[1], "a");
    run_for(10);
    CHECK(c.calls == 1);
    run_for(10);
    CHECK(c.calls == 1);
    put(fds[1], "b");
    run_for(10);
    CHECK(c.calls == 2);
    /* switching to READ|WRITE re-checks readiness: writable at once */
    c.events = 0;
    CHECK(pamc_watch_set(&w, PAMC_READ | PAMC_WRITE) == 0);
    run_for(10);
    CHECK(c.calls == 3);
    CHECK(c.events & PAMC_WRITE);
    /* same interest: no change, no report */
    CHECK(pamc_watch_set(&w, PAMC_READ | PAMC_WRITE) == 0);
    run_for(10);
    CHECK(c.calls == 3);
    /* peer hangup */
    c.events = 0;
    CHECK(pamc_watch_set(&w, PAMC_READ) == 0);
    run_for(5);
    int before = c.calls;
    close(fds[1]);
    run_for(10);
    CHECK(c.calls > before);
    CHECK(c.events & PAMC_HANGUP);
    pamc_watch_stop(&w);
    close(fds[0]);
}

/* oneshot: one report, then disarmed until set again */
static void test_oneshot(void)
{
    int fds[2];
    nonblocking_pair(fds);
    counter c = {0};
    pamc_watch w;
    pamc_watch_init(&w, fds[0], count_cb, &c);
    w.oneshot = true;
    CHECK(pamc_watch_set(&w, PAMC_READ) == 0);
    put(fds[1], "x");
    run_for(10);
    CHECK(c.calls == 1);
    CHECK(w.interest == 0);
    run_for(10);
    CHECK(c.calls == 1);
    CHECK(pamc_watch_set(&w, PAMC_READ) == 0);
    run_for(10);
    CHECK(c.calls == 2);
    pamc_watch_stop(&w);
    close(fds[0]);
    close(fds[1]);
}

/* a callback stops the other watch of the same batch: it must not run */
static void test_stop_in_batch(void)
{
    int a[2], b[2];
    nonblocking_pair(a);
    nonblocking_pair(b);
    counter ca = {0}, cb = {0};
    pamc_watch wa, wb;
    pamc_watch_init(&wa, a[0], count_cb, &ca);
    pamc_watch_init(&wb, b[0], count_cb, &cb);
    ca.stop_other = &wb;
    cb.stop_other = &wa;
    wa.edge = wb.edge = true;
    CHECK(pamc_watch_set(&wa, PAMC_READ) == 0);
    CHECK(pamc_watch_set(&wb, PAMC_READ) == 0);
    run_for(2);
    put(a[1], "x");
    put(b[1], "y");
    run_for(20);
    CHECK(ca.calls + cb.calls == 1);
    pamc_watch_stop(&wa);
    pamc_watch_stop(&wb);
    close(a[0]);
    close(a[1]);
    close(b[0]);
    close(b[1]);
}

/* stop + close + the fd number reused by a new watch in the same iteration */
static void test_fd_reuse(void)
{
    int a[2];
    nonblocking_pair(a);
    counter old_counter = {0}, new_counter = {0};
    pamc_watch old_watch, new_watch;
    pamc_watch_init(&old_watch, a[0], count_cb, &old_counter);
    old_watch.edge = true;
    CHECK(pamc_watch_set(&old_watch, PAMC_READ) == 0);
    run_for(2);
    int number = a[0];
    pamc_watch_stop(&old_watch);
    close(a[0]);
    close(a[1]);
    int b[2];
    nonblocking_pair(b);
    if (b[0] != number && b[1] == number) {
        int t = b[0];
        b[0] = b[1];
        b[1] = t;
    }
    CHECK(b[0] == number);
    pamc_watch_init(&new_watch, b[0], count_cb, &new_counter);
    new_watch.edge = true;
    new_counter.drain_input = true;
    CHECK(pamc_watch_set(&new_watch, PAMC_READ) == 0);
    put(b[1], "z");
    run_for(20);
    CHECK(old_counter.calls == 0);
    CHECK(new_counter.calls == 1);
    pamc_watch_stop(&new_watch);
    close(b[0]);
    close(b[1]);
}

/* arm and stop before the loop ever submits: nothing fires, nothing leaks */
static void test_set_then_stop(void)
{
    int a[2];
    nonblocking_pair(a);
    put(a[1], "x");
    counter c = {0};
    pamc_watch w;
    pamc_watch_init(&w, a[0], count_cb, &c);
    CHECK(pamc_watch_set(&w, PAMC_READ) == 0);
    CHECK(pamc_watch_set(&w, PAMC_READ | PAMC_WRITE) == 0);
    pamc_watch_stop(&w);
    run_for(10);
    CHECK(c.calls == 0);
    close(a[0]);
    close(a[1]);
}

/* timers bound the wait */
static int timer_fired;
static void on_timer(pamc_timer *timer)
{
    timer_fired++;
}

static void test_timer(void)
{
    pamc_timer t;
    pamc_timer_init(&t, on_timer, NULL);
    uint64_t start = pamc_clock_update();
    pamc_timer_start(&t, start + 30);
    run_for(60);
    CHECK(timer_fired == 1);
    CHECK(pamc_now_ms() - start >= 55);
}

/* cross-thread post wakes a blocked loop */
static int posted_runs;
static void on_posted(void *data)
{
    posted_runs++;
    stop = 1;
}

static void *poster(void *arg)
{
    usleep(20000);
    pamc_loop_post(on_posted, NULL);
    return NULL;
}

static void test_post(void)
{
    pthread_t thread;
    stop = 0;
    uint64_t start = pamc_clock_update();
    pthread_create(&thread, NULL, poster, NULL);
    pamc_timer_start(&stop_timer, start + 2000);
    pamc_loop_run(&stop);
    pamc_timer_stop(&stop_timer);
    pthread_join(thread, NULL);
    CHECK(posted_runs == 1);
    CHECK(pamc_clock_update() - start < 1000);
}

/* more watches than the SQ holds, all ready at once */
#define MANY 3000 /* above the CQ size too: forces CQ overflow and multishot re-arms */
static void test_many(void)
{
    static int pairs[MANY][2];
    static pamc_watch watches[MANY];
    static counter counters[MANY];
    for (int i = 0; i < MANY; i++) {
        nonblocking_pair(pairs[i]);
        counters[i] = (counter) {.drain_input = true};
        pamc_watch_init(&watches[i], pairs[i][0], count_cb, &counters[i]);
        watches[i].edge = (i % 2) == 0;
        CHECK(pamc_watch_set(&watches[i], PAMC_READ) == 0);
    }
    run_for(5);
    for (int i = 0; i < MANY; i++) {
        put(pairs[i][1], "m");
    }
    run_for(50);
    int ok = 0;
    for (int i = 0; i < MANY; i++) {
        ok += counters[i].calls == 1;
    }
    CHECK(ok == MANY);
    /* churn: stop all, then re-arm half with a new interest */
    for (int i = 0; i < MANY; i++) {
        pamc_watch_stop(&watches[i]);
    }
    for (int i = 0; i < MANY; i += 2) {
        CHECK(pamc_watch_set(&watches[i], PAMC_WRITE) == 0);
    }
    run_for(20);
    for (int i = 0; i < MANY; i += 2) {
        CHECK(counters[i].calls == 2);
        pamc_watch_stop(&watches[i]);
    }
    run_for(5);
    for (int i = 0; i < MANY; i++) {
        close(pairs[i][0]);
        close(pairs[i][1]);
    }
}

int main(void)
{
    struct rlimit limit;
    if (getrlimit(RLIMIT_NOFILE, &limit) == 0 && limit.rlim_cur < 16384) {
        limit.rlim_cur = limit.rlim_max < 16384 ? limit.rlim_max : 16384;
        setrlimit(RLIMIT_NOFILE, &limit);
    }
    if (pamc_loop_init() != 0) {
        perror("pamc_loop_init");
        return 2;
    }
    const char *want = getenv("PAM_IO");
    printf("backend: %s\n", pamc_loop_backend());
    if (want != NULL && strcmp(want, "uring") == 0 && strcmp(pamc_loop_backend(), "io_uring") != 0) {
        fprintf(stderr, "note: io_uring unavailable, testing the epoll fallback\n");
    }
    pamc_timer_init(&stop_timer, on_stop_timer, NULL);
    test_level();
    test_edge();
    test_oneshot();
    test_stop_in_batch();
    test_fd_reuse();
    test_set_then_stop();
    test_timer();
    test_post();
    test_many();
    pamc_loop_stats stats = pamc_loop_get_stats();
    CHECK(stats.watches == 1); /* only the internal wakeup watch */
    CHECK(stats.timers == 0);
    const char *backend = pamc_loop_backend();
    pamc_loop_destroy();
    printf("%s: %s\n", backend, failures == 0 ? "ok" : "FAILED");
    return failures == 0 ? 0 : 1;
}
