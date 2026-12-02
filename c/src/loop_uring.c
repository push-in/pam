/* io_uring readiness backend of the event loop: see loop_uring.h. */
#define _GNU_SOURCE
#include <errno.h>
#include <linux/io_uring.h>
#include <poll.h>
#include <stdbool.h>
#include <stdlib.h>
#include <string.h>
#include <sys/mman.h>
#include <sys/syscall.h>
#include <time.h>
#include <unistd.h>

#include "loop_uring.h"

#ifndef POLLRDHUP
#define POLLRDHUP 0x2000
#endif

#define SQ_ENTRIES 256u
#define CQ_ENTRIES 2048u
#define MAX_BATCH 512u
#define TAG_IGNORE UINT64_MAX /* cancellations: their CQE (failure only) is ignored */

/* ---- raw syscalls ---- */

static int sys_setup(unsigned entries, struct io_uring_params *params)
{
    return (int) syscall(__NR_io_uring_setup, entries, params);
}

static int sys_enter(int fd, unsigned to_submit, unsigned min_complete, unsigned flags, void *arg, size_t arg_size)
{
    return (int) syscall(__NR_io_uring_enter, fd, to_submit, min_complete, flags, arg, arg_size);
}

/* ---- ring ---- */

static int ring_fd = -1;
static void *ring_map; /* SQ and CQ rings (IORING_FEAT_SINGLE_MMAP) */
static size_t ring_map_size;
static struct io_uring_sqe *sqes;
static size_t sqes_size;

static unsigned *sq_khead, *sq_ktail, sq_mask, sq_entries;
static unsigned sq_tail; /* local tail: SQEs written but not yet published */
static unsigned *cq_khead, *cq_ktail, cq_mask;
static struct io_uring_cqe *cqes;

static inline unsigned load_acquire(const unsigned *p)
{
    return __atomic_load_n(p, __ATOMIC_ACQUIRE);
}

static inline void store_release(unsigned *p, unsigned value)
{
    __atomic_store_n(p, value, __ATOMIC_RELEASE);
}

/* Publishes the written SQEs; returns how many the kernel has not consumed yet. */
static unsigned sq_publish(void)
{
    store_release(sq_ktail, sq_tail);
    return sq_tail - load_acquire(sq_khead);
}

static int submit_now(void)
{
    unsigned pending = sq_publish();
    if (pending == 0) {
        return 0;
    }
    int rc;
    do {
        rc = sys_enter(ring_fd, pending, 0, 0, NULL, 0);
    } while (rc < 0 && errno == EINTR);
    return rc;
}

static struct io_uring_sqe *get_sqe(void)
{
    if (sq_tail - load_acquire(sq_khead) >= sq_entries) {
        submit_now();
        if (sq_tail - load_acquire(sq_khead) >= sq_entries) {
            return NULL;
        }
    }
    struct io_uring_sqe *sqe = &sqes[sq_tail & sq_mask];
    memset(sqe, 0, sizeof *sqe);
    sq_tail++;
    return sqe;
}

/* ---- poll slots ---- */

enum {
    SLOT_FREE,
    SLOT_PENDING,    /* arm requested, SQE not written yet */
    SLOT_ARMED,      /* poll in the kernel */
    SLOT_CANCEL,     /* orphaned while armed: cancellation not written yet */
    SLOT_CANCELLING, /* cancellation submitted, waiting for the final CQE */
    SLOT_DONE,       /* final CQE seen while still queued: freed by the flush */
};

typedef struct slot {
    pamc_watch *watch; /* NULL once orphaned */
    uint32_t generation;
    uint32_t next_free;
    uint8_t state;
    bool queued; /* in the pending list */
} slot;

/* index 0 is reserved: watch->slot == 0 means "no request" */
static slot *slots;
static uint32_t slot_capacity, free_head;
/* slots waiting for an SQE (each at most once: capacity == slot_capacity) */
static uint32_t *pending;
static uint32_t pending_length;

static bool slots_grow(void)
{
    uint32_t next = slot_capacity == 0 ? 64 : slot_capacity * 2;
    if (next <= slot_capacity || next > (1u << 30)) {
        return false;
    }
    slot *grown = realloc(slots, next * sizeof *grown);
    if (grown == NULL) {
        return false;
    }
    slots = grown;
    uint32_t *grown_pending = realloc(pending, next * sizeof *grown_pending);
    if (grown_pending == NULL) {
        return false; /* slots stay valid; capacity is unchanged */
    }
    pending = grown_pending;
    uint32_t first = slot_capacity == 0 ? 1 : slot_capacity;
    for (uint32_t i = first; i < next; i++) {
        slots[i] = (slot) {.state = SLOT_FREE, .next_free = i + 1 < next ? i + 1 : free_head};
    }
    if (slot_capacity == 0) {
        slots[0] = (slot) {.state = SLOT_DONE};
    }
    free_head = first;
    slot_capacity = next;
    return true;
}

static uint32_t slot_alloc(pamc_watch *watch)
{
    if (free_head == 0 && !slots_grow()) {
        return 0;
    }
    uint32_t index = free_head;
    slot *s = &slots[index];
    free_head = s->next_free;
    s->watch = watch;
    s->state = SLOT_PENDING;
    s->queued = true;
    pending[pending_length++] = index;
    return index;
}

static void slot_free(uint32_t index)
{
    slot *s = &slots[index];
    s->watch = NULL;
    s->state = SLOT_FREE;
    s->queued = false;
    s->generation++;
    s->next_free = free_head;
    free_head = index;
}

static void slot_queue(uint32_t index)
{
    if (!slots[index].queued) {
        slots[index].queued = true;
        pending[pending_length++] = index;
    }
}

static inline uint64_t slot_tag(uint32_t index)
{
    return ((uint64_t) slots[index].generation << 32) | index;
}

static uint32_t poll_mask(uint32_t interest)
{
    return (interest & PAMC_READ ? POLLIN | POLLRDHUP : 0u) | (interest & PAMC_WRITE ? POLLOUT : 0u);
}

/* Writes the SQEs of the pending slots (as many as the SQ takes). */
static void flush_pending(void)
{
    uint32_t done = 0;
    for (; done < pending_length; done++) {
        uint32_t index = pending[done];
        slot *s = &slots[index];
        if (s->state == SLOT_PENDING && s->watch == NULL) {
            slot_free(index); /* stopped before it was ever submitted */
            continue;
        }
        if (s->state == SLOT_DONE) {
            slot_free(index);
            continue;
        }
        if (s->state != SLOT_PENDING && s->state != SLOT_CANCEL) {
            s->queued = false;
            continue;
        }
        struct io_uring_sqe *sqe = get_sqe();
        if (sqe == NULL) {
            break; /* the SQ is full and the kernel refused more: retry next iteration */
        }
        if (s->state == SLOT_PENDING) {
            pamc_watch *w = s->watch;
            sqe->opcode = IORING_OP_POLL_ADD;
            sqe->fd = w->fd;
            sqe->poll32_events = poll_mask(w->interest);
            /* edge watches keep one multishot poll; the others re-arm one shot at a time */
            sqe->len = w->edge && !w->oneshot ? IORING_POLL_ADD_MULTI : 0;
            sqe->user_data = slot_tag(index);
            s->state = SLOT_ARMED;
        } else {
            sqe->opcode = IORING_OP_POLL_REMOVE;
            sqe->fd = -1;
            sqe->addr = slot_tag(index);
            sqe->flags = IOSQE_CQE_SKIP_SUCCESS;
            sqe->user_data = TAG_IGNORE;
            s->state = SLOT_CANCELLING;
        }
        s->queued = false;
    }
    if (done > 0) {
        memmove(pending, pending + done, (pending_length - done) * sizeof *pending);
        pending_length -= done;
    }
}

/* ---- watches ---- */

static void orphan(pamc_watch *watch)
{
    uint32_t index = watch->slot;
    if (index == 0) {
        return;
    }
    watch->slot = 0;
    slot *s = &slots[index];
    s->watch = NULL;
    if (s->state == SLOT_ARMED) {
        s->state = SLOT_CANCEL;
        slot_queue(index);
    }
    /* SLOT_PENDING: the flush frees it without an SQE */
}

int pamc_uring_watch_set(pamc_watch *watch, uint32_t interest)
{
    if (watch->registered && watch->slot != 0) {
        slot *s = &slots[watch->slot];
        if (s->state == SLOT_PENDING) {
            watch->interest = interest; /* not submitted yet: the flush reads the new interest */
            return 0;
        }
        if (watch->interest == interest) {
            return 0; /* armed with the same mask (a oneshot one has not fired yet) */
        }
        orphan(watch);
    }
    uint32_t index = slot_alloc(watch);
    if (index == 0) {
        errno = ENOMEM;
        return -1;
    }
    watch->slot = index;
    watch->interest = interest;
    watch->registered = true;
    return 0;
}

void pamc_uring_watch_stop(pamc_watch *watch)
{
    orphan(watch);
    watch->registered = false;
    watch->interest = 0;
}

/* ---- completions ---- */

static uint32_t map_events(int32_t res)
{
    if (res < 0) {
        return PAMC_ERROR;
    }
    uint32_t e = (uint32_t) res;
    return (e & POLLIN ? PAMC_READ : 0u) | (e & POLLOUT ? PAMC_WRITE : 0u) | (e & (POLLERR | POLLNVAL) ? PAMC_ERROR : 0u)
        | (e & (POLLHUP | POLLRDHUP) ? PAMC_HANGUP : 0u);
}

static void complete(uint64_t tag, int32_t res, uint32_t flags)
{
    if (tag == TAG_IGNORE) {
        return; /* a cancellation that found nothing (the poll already ended) */
    }
    uint32_t index = (uint32_t) tag;
    if (index == 0 || index >= slot_capacity || slots[index].generation != (uint32_t) (tag >> 32)) {
        return;
    }
    slot *s = &slots[index];
    pamc_watch *w = s->watch;
    bool final = (flags & IORING_CQE_F_MORE) == 0;
    if (final) {
        if (s->queued) {
            s->state = SLOT_DONE; /* still listed (a cancellation not written yet): the flush frees it */
            s->watch = NULL;
        } else {
            slot_free(index);
        }
    }
    if (w == NULL) {
        return; /* orphaned: the watch was stopped or changed */
    }
    if (final) {
        w->slot = 0;
        if (w->oneshot) {
            w->interest = 0; /* disarmed, like EPOLLONESHOT */
        } else {
            /* level watch (re-armed per event) or a multishot poll that ended: arm again
             * now; the callback may still stop the watch or change its interest */
            w->slot = slot_alloc(w);
            if (w->slot == 0) {
                /* out of memory: report an error, the owner stops the watch */
                w->callback(w, PAMC_ERROR);
                return;
            }
            if (res == -ECANCELED) {
                return; /* cancelled by the kernel, not by us: just re-armed */
            }
        }
    }
    w->callback(w, map_events(res));
}

int pamc_uring_wait(int timeout_ms)
{
    flush_pending();
    unsigned to_submit = sq_publish();
    struct __kernel_timespec ts;
    struct io_uring_getevents_arg arg = {0};
    unsigned min_complete = 1;
    if (timeout_ms == 0) {
        min_complete = 0;
    } else if (timeout_ms > 0) {
        ts.tv_sec = timeout_ms / 1000;
        ts.tv_nsec = (long long) (timeout_ms % 1000) * 1000000;
        arg.ts = (uint64_t) (uintptr_t) &ts;
    }
    if (load_acquire(cq_ktail) != *cq_khead) {
        min_complete = 0; /* completions already waiting (posted while submitting) */
    }
    int rc = sys_enter(ring_fd, to_submit, min_complete, IORING_ENTER_GETEVENTS | IORING_ENTER_EXT_ARG, &arg, sizeof arg);
    if (rc < 0 && errno != EINTR && errno != ETIME && errno != EBUSY && errno != EAGAIN) {
        return -1;
    }
    for (;;) {
        unsigned head = *cq_khead;
        unsigned tail = load_acquire(cq_ktail);
        if (head == tail) {
            return 0;
        }
        struct {
            uint64_t tag;
            int32_t res;
            uint32_t flags;
        } batch[MAX_BATCH];
        unsigned count = 0;
        while (head != tail && count < MAX_BATCH) {
            const struct io_uring_cqe *cqe = &cqes[head & cq_mask];
            batch[count].tag = cqe->user_data;
            batch[count].res = cqe->res;
            batch[count].flags = cqe->flags;
            count++;
            head++;
        }
        store_release(cq_khead, head); /* copied out: the kernel may reuse the entries */
        for (unsigned i = 0; i < count; i++) {
            complete(batch[i].tag, batch[i].res, batch[i].flags);
        }
        if (count < MAX_BATCH) {
            return 0;
        }
    }
}

/* ---- setup ---- */

static void unmap_all(void)
{
    if (sqes != NULL && sqes != MAP_FAILED) {
        munmap(sqes, sqes_size);
    }
    if (ring_map != NULL && ring_map != MAP_FAILED) {
        munmap(ring_map, ring_map_size);
    }
    sqes = NULL;
    ring_map = NULL;
}

int pamc_uring_init(void)
{
    static const unsigned attempts[] = {
        IORING_SETUP_SINGLE_ISSUER | IORING_SETUP_DEFER_TASKRUN | IORING_SETUP_SUBMIT_ALL,
        IORING_SETUP_COOP_TASKRUN | IORING_SETUP_SUBMIT_ALL,
        0,
    };
    struct io_uring_params params;
    int fd = -1;
    for (size_t i = 0; i < sizeof attempts / sizeof *attempts && fd < 0; i++) {
        memset(&params, 0, sizeof params);
        params.flags = attempts[i] | IORING_SETUP_CQSIZE;
        params.cq_entries = CQ_ENTRIES;
        fd = sys_setup(SQ_ENTRIES, &params);
        if (fd < 0 && errno != EINVAL) {
            return -1; /* ENOSYS, EPERM (seccomp, io_uring_disabled), ENOMEM: use epoll */
        }
    }
    if (fd < 0) {
        return -1;
    }
    unsigned needed = IORING_FEAT_SINGLE_MMAP | IORING_FEAT_NODROP | IORING_FEAT_EXT_ARG | IORING_FEAT_CQE_SKIP;
    if ((params.features & needed) != needed) {
        close(fd); /* older than 5.17: multishot poll and skip-on-success are not guaranteed */
        return -1;
    }
    size_t sq_size = params.sq_off.array + params.sq_entries * sizeof(unsigned);
    size_t cq_size = params.cq_off.cqes + params.cq_entries * sizeof(struct io_uring_cqe);
    ring_map_size = sq_size > cq_size ? sq_size : cq_size;
    ring_map = mmap(NULL, ring_map_size, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_POPULATE, fd, IORING_OFF_SQ_RING);
    sqes_size = params.sq_entries * sizeof(struct io_uring_sqe);
    sqes = mmap(NULL, sqes_size, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_POPULATE, fd, IORING_OFF_SQES);
    if (ring_map == MAP_FAILED || sqes == MAP_FAILED) {
        unmap_all();
        close(fd);
        return -1;
    }
    char *base = ring_map;
    sq_khead = (unsigned *) (base + params.sq_off.head);
    sq_ktail = (unsigned *) (base + params.sq_off.tail);
    sq_mask = *(unsigned *) (base + params.sq_off.ring_mask);
    sq_entries = *(unsigned *) (base + params.sq_off.ring_entries);
    unsigned *sq_array = (unsigned *) (base + params.sq_off.array);
    for (unsigned i = 0; i < sq_entries; i++) {
        sq_array[i] = i; /* identity map: SQE i sits in array slot i */
    }
    sq_tail = *sq_ktail;
    cq_khead = (unsigned *) (base + params.cq_off.head);
    cq_ktail = (unsigned *) (base + params.cq_off.tail);
    cq_mask = *(unsigned *) (base + params.cq_off.ring_mask);
    cqes = (struct io_uring_cqe *) (base + params.cq_off.cqes);
    if (!slots_grow()) {
        unmap_all();
        close(fd);
        return -1;
    }
    ring_fd = fd;
    return 0;
}

void pamc_uring_destroy(void)
{
    if (ring_fd >= 0) {
        unmap_all();
        close(ring_fd); /* cancels every request still armed */
        ring_fd = -1;
    }
    free(slots);
    slots = NULL;
    free(pending);
    pending = NULL;
    slot_capacity = free_head = pending_length = 0;
    sq_tail = 0;
}
