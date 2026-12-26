/*
 * Event loop of a PAM worker: one per process, single threaded.
 *
 * - fd watches: callback on readiness; epoll or io_uring readiness polls,
 *   chosen at init (PAM_IO=epoll|uring, see pamc_loop_init);
 * - timers: binary min-heap, millisecond resolution, O(log n) set/cancel;
 * - deferred calls: run once at the start of the next iteration (used to
 *   break recursion, e.g. resume PHP after a chunk was written);
 * - wakeups from helper threads: pamc_loop_post() is the only thread-safe
 *   entry point (eventfd).
 *
 * The clock is read once per iteration: pamc_now_ms() is cheap.
 */
#ifndef PAMC_LOOP_H
#define PAMC_LOOP_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#define PAMC_READ 0x1u
#define PAMC_WRITE 0x4u
#define PAMC_ERROR 0x8u   /* EPOLLERR */
#define PAMC_HANGUP 0x10u /* EPOLLHUP | EPOLLRDHUP */

typedef struct pamc_watch pamc_watch;
typedef void (*pamc_io_cb)(pamc_watch *watch, uint32_t events);

struct pamc_watch {
    int fd;
    uint32_t interest;
    bool registered;
    bool edge;      /* edge triggered (sockets we own) */
    bool oneshot;
    pamc_io_cb callback;
    void *data;
    uint32_t slot; /* backend private (io_uring request slot) */
};

typedef struct pamc_timer pamc_timer;
typedef void (*pamc_timer_cb)(pamc_timer *timer);

struct pamc_timer {
    uint64_t at;
    size_t index; /* heap slot; SIZE_MAX when not armed */
    pamc_timer_cb callback;
    void *data;
};

typedef void (*pamc_task_cb)(void *data);

/*
 * PAM_IO selects the readiness backend: "epoll" or "uring". io_uring falls
 * back to epoll when the ring cannot be created (old kernel, seccomp,
 * io_uring_disabled).
 */
int pamc_loop_init(void);
/* "epoll" or "io_uring": the backend in use after pamc_loop_init. */
const char *pamc_loop_backend(void);
void pamc_loop_destroy(void);
/* Runs until *stop becomes non-zero. */
void pamc_loop_run(volatile int *stop);
uint64_t pamc_now_ms(void);
/* Refreshes the cached clock (after long synchronous work). */
uint64_t pamc_clock_update(void);
/*
 * Refreshes the cached clock and returns the first millisecond at which a
 * timer armed now has waited at least `micros` (UINT64_MAX on overflow;
 * the current millisecond for 0, which is already due).
 * For delays measured from a point outside the loop (PHP that ran since the
 * last iteration): pamc_now_ms() + delay would fire early by the time spent.
 */
uint64_t pamc_clock_after_us(uint64_t micros);

void pamc_watch_init(pamc_watch *watch, int fd, pamc_io_cb callback, void *data);
/* Registers or updates interest (PAMC_READ | PAMC_WRITE). 0 on success. */
int pamc_watch_set(pamc_watch *watch, uint32_t interest);
void pamc_watch_stop(pamc_watch *watch);

void pamc_timer_init(pamc_timer *timer, pamc_timer_cb callback, void *data);
bool pamc_timer_start(pamc_timer *timer, uint64_t at_ms);
void pamc_timer_stop(pamc_timer *timer);
static inline bool pamc_timer_armed(const pamc_timer *timer) { return timer->index != (size_t) -1; }

/* Runs callback(data) at the start of the next iteration (loop thread only). */
bool pamc_defer(pamc_task_cb callback, void *data);
/* Thread-safe: queues callback(data) for the loop thread and wakes it. */
bool pamc_loop_post(pamc_task_cb callback, void *data);

/*
 * Releases `data` with `release` after the current event batch. Objects that
 * own a watch must be released this way: a later event of the same batch can
 * still point at them (the loop skips watches stopped in the meantime).
 */
bool pamc_release_later(pamc_task_cb release, void *data);

/* Counters for diagnostics and leak tests. */
typedef struct pamc_loop_stats {
    size_t watches;
    size_t timers;
    size_t deferred;
    size_t pending_releases;
    uint64_t iterations;
} pamc_loop_stats;
pamc_loop_stats pamc_loop_get_stats(void);

#endif
