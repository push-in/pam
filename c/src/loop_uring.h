/*
 * io_uring backend of the event loop (private to loop.c).
 *
 * Readiness only: every watch becomes an IORING_OP_POLL_ADD request, so the
 * public watch API keeps the epoll semantics:
 *
 * - edge watches: one multishot poll (edge triggered, readiness is checked
 *   when it is armed, like EPOLL_CTL_ADD/MOD with EPOLLET);
 * - oneshot watches: one single-shot poll, disarmed after it fires;
 * - level watches: a single-shot poll re-armed after every event, which
 *   reports again while the fd stays ready.
 *
 * Requests are identified by a slot index + generation, never by the watch
 * pointer: a stopped watch orphans its slot and the cancellation completes
 * later without touching the (possibly released) watch.
 */
#ifndef PAMC_LOOP_URING_H
#define PAMC_LOOP_URING_H

#include <stdint.h>

#include "loop.h"

/* 0 when the ring is ready; -1 when io_uring is unavailable (use epoll). */
int pamc_uring_init(void);
void pamc_uring_destroy(void);
int pamc_uring_watch_set(pamc_watch *watch, uint32_t interest);
void pamc_uring_watch_stop(pamc_watch *watch);
/* Submits pending changes, waits up to timeout_ms (-1: no limit) and runs the
 * callbacks of the completed polls. -1 on a fatal ring error. */
int pamc_uring_wait(int timeout_ms);

#endif
