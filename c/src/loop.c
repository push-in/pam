#define _GNU_SOURCE
#include <errno.h>
#include <pthread.h>
#include <stdlib.h>
#include <string.h>
#include <sys/epoll.h>
#include <sys/eventfd.h>
#include <time.h>
#include <unistd.h>

#include "loop.h"
#include "loop_uring.h"

#define MAX_EVENTS 512

static int epoll_fd = -1;
static uint64_t now_ms;
static size_t watch_count;
static uint64_t iterations;
static bool use_uring;

/* ---- clock ---- */

static uint64_t clock_read(struct timespec *ts)
{
    clock_gettime(CLOCK_MONOTONIC, ts);
    now_ms = (uint64_t) ts->tv_sec * 1000u + (uint64_t) ts->tv_nsec / 1000000u;
    return now_ms;
}

uint64_t pamc_clock_update(void)
{
    struct timespec ts;
    return clock_read(&ts);
}

uint64_t pamc_clock_after_us(uint64_t micros)
{
    struct timespec ts;
    clock_read(&ts);
    uint64_t now_ns = (uint64_t) ts.tv_sec * 1000000000u + (uint64_t) ts.tv_nsec;
    if (micros == 0) {
        return now_ms; /* no wait: due now (rounding up would add up to 1 ms) */
    }
    if (micros > (UINT64_MAX - now_ns - 999999u) / 1000u) {
        return UINT64_MAX;
    }
    /* round up: a timer fires once now_ms (truncated) reaches it */
    return (now_ns + micros * 1000u + 999999u) / 1000000u;
}

uint64_t pamc_now_ms(void)
{
    return now_ms;
}

/* ---- timers (binary min-heap of pointers) ---- */

static pamc_timer **heap;
static size_t heap_length, heap_capacity;

static void heap_place(size_t i, pamc_timer *timer)
{
    heap[i] = timer;
    timer->index = i;
}

static void heap_up(size_t i)
{
    pamc_timer *timer = heap[i];
    while (i > 0) {
        size_t parent = (i - 1) / 2;
        if (heap[parent]->at <= timer->at) {
            break;
        }
        heap_place(i, heap[parent]);
        i = parent;
    }
    heap_place(i, timer);
}

static void heap_down(size_t i)
{
    pamc_timer *timer = heap[i];
    for (;;) {
        size_t left = 2 * i + 1, right = left + 1, smallest = i;
        uint64_t smallest_at = timer->at;
        if (left < heap_length && heap[left]->at < smallest_at) {
            smallest = left;
            smallest_at = heap[left]->at;
        }
        if (right < heap_length && heap[right]->at < smallest_at) {
            smallest = right;
        }
        if (smallest == i) {
            break;
        }
        heap_place(i, heap[smallest]);
        i = smallest;
    }
    heap_place(i, timer);
}

void pamc_timer_init(pamc_timer *timer, pamc_timer_cb callback, void *data)
{
    timer->at = 0;
    timer->index = SIZE_MAX;
    timer->callback = callback;
    timer->data = data;
}

bool pamc_timer_start(pamc_timer *timer, uint64_t at_ms)
{
    if (timer->index != SIZE_MAX) {
        uint64_t previous = timer->at;
        timer->at = at_ms;
        if (at_ms < previous) {
            heap_up(timer->index);
        } else {
            heap_down(timer->index);
        }
        return true;
    }
    if (heap_length == heap_capacity) {
        size_t next = heap_capacity == 0 ? 256 : heap_capacity * 2;
        pamc_timer **grown = realloc(heap, next * sizeof *heap);
        if (grown == NULL) {
            return false;
        }
        heap = grown;
        heap_capacity = next;
    }
    timer->at = at_ms;
    heap[heap_length] = timer;
    timer->index = heap_length;
    heap_length++;
    heap_up(timer->index);
    return true;
}

void pamc_timer_stop(pamc_timer *timer)
{
    size_t i = timer->index;
    if (i == SIZE_MAX) {
        return;
    }
    timer->index = SIZE_MAX;
    heap_length--;
    if (i != heap_length) {
        pamc_timer *last = heap[heap_length];
        heap_place(i, last);
        heap_down(i);
        heap_up(last->index);
    }
}

static void run_timers(void)
{
    while (heap_length > 0 && heap[0]->at <= now_ms) {
        pamc_timer *timer = heap[0];
        pamc_timer_stop(timer);
        timer->callback(timer);
    }
}

/* ---- deferred calls (ring buffer, loop thread only) ---- */

typedef struct task {
    pamc_task_cb callback;
    void *data;
} task;

static task *deferred;
static size_t deferred_head, deferred_length, deferred_capacity;

bool pamc_defer(pamc_task_cb callback, void *data)
{
    if (deferred_length == deferred_capacity) {
        size_t next = deferred_capacity == 0 ? 256 : deferred_capacity * 2;
        task *grown = malloc(next * sizeof *grown);
        if (grown == NULL) {
            return false;
        }
        for (size_t i = 0; i < deferred_length; i++) {
            grown[i] = deferred[(deferred_head + i) % deferred_capacity];
        }
        free(deferred);
        deferred = grown;
        deferred_head = 0;
        deferred_capacity = next;
    }
    deferred[(deferred_head + deferred_length) % deferred_capacity] = (task) {callback, data};
    deferred_length++;
    return true;
}

static void run_deferred(void)
{
    /* only the calls queued before this pass: a call that defers again runs next iteration */
    size_t count = deferred_length;
    while (count-- > 0 && deferred_length > 0) {
        task t = deferred[deferred_head];
        deferred_head = (deferred_head + 1) % deferred_capacity;
        deferred_length--;
        t.callback(t.data);
    }
}

/* ---- releases after the event batch ---- */

static task *releases;
static size_t release_length, release_capacity;

bool pamc_release_later(pamc_task_cb release, void *data)
{
    if (release_length == release_capacity) {
        size_t next = release_capacity == 0 ? 64 : release_capacity * 2;
        task *grown = realloc(releases, next * sizeof *grown);
        if (grown == NULL) {
            return false;
        }
        releases = grown;
        release_capacity = next;
    }
    releases[release_length++] = (task) {release, data};
    return true;
}

static void run_releases(void)
{
    /* a release may queue another one: loop until empty */
    while (release_length > 0) {
        task t = releases[--release_length];
        t.callback(t.data);
    }
}

/* ---- cross-thread posts (mutex + eventfd) ---- */

static pthread_mutex_t post_lock = PTHREAD_MUTEX_INITIALIZER;
static task *posted;
static size_t posted_length, posted_capacity;
static int wake_fd = -1;
static pamc_watch wake_watch;

bool pamc_loop_post(pamc_task_cb callback, void *data)
{
    pthread_mutex_lock(&post_lock);
    if (posted_length == posted_capacity) {
        size_t next = posted_capacity == 0 ? 64 : posted_capacity * 2;
        task *grown = realloc(posted, next * sizeof *grown);
        if (grown == NULL) {
            pthread_mutex_unlock(&post_lock);
            return false;
        }
        posted = grown;
        posted_capacity = next;
    }
    posted[posted_length++] = (task) {callback, data};
    pthread_mutex_unlock(&post_lock);
    uint64_t one = 1;
    ssize_t ignored = write(wake_fd, &one, sizeof one);
    (void) ignored;
    return true;
}

static void on_wake(pamc_watch *watch, uint32_t events)
{
    uint64_t value;
    while (read(wake_fd, &value, sizeof value) > 0) {
    }
    for (;;) {
        pthread_mutex_lock(&post_lock);
        if (posted_length == 0) {
            pthread_mutex_unlock(&post_lock);
            return;
        }
        task batch[64];
        size_t count = posted_length < 64 ? posted_length : 64;
        memcpy(batch, posted, count * sizeof *batch);
        memmove(posted, posted + count, (posted_length - count) * sizeof *posted);
        posted_length -= count;
        pthread_mutex_unlock(&post_lock);
        for (size_t i = 0; i < count; i++) {
            batch[i].callback(batch[i].data);
        }
    }
}

/* ---- watches ---- */

void pamc_watch_init(pamc_watch *watch, int fd, pamc_io_cb callback, void *data)
{
    memset(watch, 0, sizeof *watch);
    watch->fd = fd;
    watch->callback = callback;
    watch->data = data;
}

int pamc_watch_set(pamc_watch *watch, uint32_t interest)
{
    if (use_uring) {
        bool was_registered = watch->registered;
        int rc = pamc_uring_watch_set(watch, interest);
        if (!was_registered && watch->registered) {
            watch_count++;
        }
        return rc;
    }
    struct epoll_event event = {.data.ptr = watch};
    event.events = (interest & PAMC_READ ? EPOLLIN | EPOLLRDHUP : 0u) | (interest & PAMC_WRITE ? EPOLLOUT : 0u)
        | (watch->edge ? EPOLLET : 0u) | (watch->oneshot ? EPOLLONESHOT : 0u);
    int rc;
    if (watch->registered) {
        if (watch->interest == interest && !watch->oneshot) {
            return 0;
        }
        rc = epoll_ctl(epoll_fd, EPOLL_CTL_MOD, watch->fd, &event);
    } else {
        rc = epoll_ctl(epoll_fd, EPOLL_CTL_ADD, watch->fd, &event);
        if (rc != 0 && errno == EEXIST) {
            rc = epoll_ctl(epoll_fd, EPOLL_CTL_MOD, watch->fd, &event);
        }
        if (rc == 0) {
            watch->registered = true;
            watch_count++;
        }
    }
    if (rc == 0) {
        watch->interest = interest;
    }
    return rc;
}

void pamc_watch_stop(pamc_watch *watch)
{
    if (!watch->registered) {
        return;
    }
    if (use_uring) {
        pamc_uring_watch_stop(watch);
        watch_count--;
        return;
    }
    epoll_ctl(epoll_fd, EPOLL_CTL_DEL, watch->fd, NULL);
    watch->registered = false;
    watch->interest = 0;
    watch_count--;
}

/* ---- loop ---- */

static bool want_uring(void)
{
    const char *io = getenv("PAM_IO");
    if (io == NULL || io[0] == '\0') {
        /* default: epoll. The io_uring readiness backend measured within noise
         * of epoll (same syscalls per request), so it stays opt-in. */
        return false;
    }
    return strcmp(io, "uring") == 0 || strcmp(io, "io_uring") == 0;
}

const char *pamc_loop_backend(void)
{
    return use_uring ? "io_uring" : "epoll";
}

int pamc_loop_init(void)
{
    use_uring = want_uring() && pamc_uring_init() == 0;
    if (!use_uring) {
        epoll_fd = epoll_create1(EPOLL_CLOEXEC);
        if (epoll_fd < 0) {
            return -1;
        }
    }
    wake_fd = eventfd(0, EFD_NONBLOCK | EFD_CLOEXEC);
    if (wake_fd < 0) {
        return -1;
    }
    pamc_watch_init(&wake_watch, wake_fd, on_wake, NULL);
    pamc_watch_set(&wake_watch, PAMC_READ);
    pamc_clock_update();
    return 0;
}

void pamc_loop_destroy(void)
{
    if (wake_fd >= 0) {
        pamc_watch_stop(&wake_watch);
        close(wake_fd);
        wake_fd = -1;
    }
    if (epoll_fd >= 0) {
        close(epoll_fd);
        epoll_fd = -1;
    }
    if (use_uring) {
        pamc_uring_destroy();
        use_uring = false;
    }
    free(heap);
    heap = NULL;
    heap_length = heap_capacity = 0;
    run_releases();
    free(releases);
    releases = NULL;
    release_length = release_capacity = 0;
    free(deferred);
    deferred = NULL;
    deferred_head = deferred_length = deferred_capacity = 0;
    pthread_mutex_lock(&post_lock);
    free(posted);
    posted = NULL;
    posted_length = posted_capacity = 0;
    pthread_mutex_unlock(&post_lock);
}

void pamc_loop_run(volatile int *stop)
{
    struct epoll_event events[MAX_EVENTS];
    while (!*stop) {
        pamc_clock_update();
        run_deferred();
        run_releases();
        int timeout = -1;
        if (deferred_length > 0) {
            timeout = 0;
        } else if (heap_length > 0) {
            timeout = heap[0]->at <= now_ms ? 0 : (int) (heap[0]->at - now_ms > 60000 ? 60000 : heap[0]->at - now_ms);
        }
        if (use_uring) {
            /* submits pending poll changes, waits and runs the callbacks */
            int rc = pamc_uring_wait(timeout);
            iterations++;
            pamc_clock_update();
            if (rc < 0) {
                break;
            }
            run_releases();
            run_timers();
            run_releases();
            continue;
        }
        int count = epoll_wait(epoll_fd, events, MAX_EVENTS, timeout);
        iterations++;
        pamc_clock_update();
        if (count < 0) {
            if (errno == EINTR) {
                continue;
            }
            break;
        }
        for (int i = 0; i < count; i++) {
            pamc_watch *watch = events[i].data.ptr;
            uint32_t e = events[i].events;
            uint32_t mapped = (e & EPOLLIN ? PAMC_READ : 0u) | (e & EPOLLOUT ? PAMC_WRITE : 0u)
                | (e & EPOLLERR ? PAMC_ERROR : 0u) | (e & (EPOLLHUP | EPOLLRDHUP) ? PAMC_HANGUP : 0u);
            if (!watch->registered) {
                continue; /* stopped by an earlier event of this batch */
            }
            if (watch->oneshot) {
                /* a oneshot registration is disarmed by the kernel */
                watch->interest = 0;
            }
            watch->callback(watch, mapped);
        }
        run_releases();
        run_timers();
        run_releases();
    }
}

pamc_loop_stats pamc_loop_get_stats(void)
{
    return (pamc_loop_stats) {.watches = watch_count, .timers = heap_length, .deferred = deferred_length, .pending_releases = release_length, .iterations = iterations};
}
