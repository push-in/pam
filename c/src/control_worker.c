/*
 * Worker side of the admin plane: the port of worker_state.rs
 * WorkerStateReporter and of server.rs's state reporting, with the record
 * written to the worker's shared slot instead of a state file.
 *
 * - Nothing is published before the worker is ready (Rust writes no state
 *   file), so the master lists the worker only from then on.
 * - Ready 10 ms after the server started, Busy while PHP executions run (HTTP
 *   requests and WebSocket events) with the deadline of the oldest one
 *   (epoch ms + requestTimeoutMs), Ready after the last, Draining when the
 *   worker drains.
 * - Metrics: refresh_worker_metrics (at most once a second, at once when the
 *   worker goes idle), after each request.
 * - A publisher thread writes the pending record: the first ready, Draining
 *   and a recycle request at once, Busy/Ready/metrics changes at most once
 *   per 100 ms, like Rust's publish_pending_records. A thread, so that a PHP
 *   request blocking the event loop still has its Busy state published.
 */
#define _GNU_SOURCE
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>

#include "control.h"
#include "edge.h"
#include "hooks.h"
#include "jsondom.h"
#include "loop.h"
#include "request.h"
#include "ws.h"

pamc_cp_metrics *pamc_control_metrics_slot(uint32_t slot); /* control_plane.c */

#define ROUTINE_PUBLISH_MS 100

static pamc_cp_metrics *own;

/* ---- reporter (shared with the publisher thread under `lock`) ---- */

static pthread_mutex_t lock = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t wake = PTHREAD_COND_INITIALIZER;
static pthread_t publisher;
static bool publisher_running;
static struct {
    int lifecycle; /* 0: none yet */
    uint64_t deadline_ms;
    pamc_cp_metrics metrics;
    bool ready_seen;
    uint64_t revision;
} pending;
static bool signal_dirty, signal_urgent, signal_closed;

static uint64_t epoch_ms(void)
{
    struct timespec now;
    clock_gettime(CLOCK_REALTIME, &now);
    return (uint64_t) now.tv_sec * 1000u + (uint64_t) now.tv_nsec / 1000000u;
}

static uint64_t monotonic_ms(void)
{
    struct timespec now;
    clock_gettime(CLOCK_MONOTONIC, &now);
    return (uint64_t) now.tv_sec * 1000u + (uint64_t) now.tv_nsec / 1000000u;
}

/* PublishSignal::notify; called with `lock` held. */
static void notify(bool urgent)
{
    bool signal = !signal_dirty || (urgent && !signal_urgent);
    signal_dirty = true;
    signal_urgent |= urgent;
    if (signal) {
        pthread_cond_signal(&wake);
    }
}

static void write_record(int lifecycle, uint64_t deadline, const pamc_cp_metrics *metrics)
{
    uint64_t sequence = __atomic_load_n(&own->v[CPM_SEQUENCE], __ATOMIC_RELAXED);
    __atomic_store_n(&own->v[CPM_SEQUENCE], sequence + 1, __ATOMIC_RELAXED);
    __atomic_thread_fence(__ATOMIC_RELEASE);
    for (int k = 0; k < CPM_COUNT; k++) {
        if (k != CPM_SEQUENCE && k != CPM_STATE && k != CPM_DEADLINE_MS) {
            __atomic_store_n(&own->v[k], metrics->v[k], __ATOMIC_RELAXED);
        }
    }
    __atomic_store_n(&own->v[CPM_DEADLINE_MS], deadline, __ATOMIC_RELAXED);
    __atomic_store_n(&own->v[CPM_STATE], (uint64_t) lifecycle, __ATOMIC_RELAXED);
    __atomic_store_n(&own->v[CPM_SEQUENCE], sequence + 2, __ATOMIC_RELEASE);
}

/* publish_pending_records */
static void *publish_main(void *unused)
{
    (void) unused;
    uint64_t published_revision = 0;
    uint64_t last_publish = 0;
    bool published_once = false;
    pamc_cp_metrics metrics;
    pthread_mutex_lock(&lock);
    for (;;) {
        for (;;) {
            if (signal_closed) {
                pthread_mutex_unlock(&lock);
                return NULL;
            }
            if (signal_dirty) {
                uint64_t now = monotonic_ms();
                uint64_t due = last_publish + ROUTINE_PUBLISH_MS;
                if (published_once && !signal_urgent && due > now) {
                    struct timespec until;
                    clock_gettime(CLOCK_MONOTONIC, &until);
                    uint64_t wait_ns = (due - now) * 1000000u;
                    until.tv_sec += (time_t) (wait_ns / 1000000000u);
                    until.tv_nsec += (long) (wait_ns % 1000000000u);
                    if (until.tv_nsec >= 1000000000L) {
                        until.tv_sec++;
                        until.tv_nsec -= 1000000000L;
                    }
                    pthread_cond_timedwait(&wake, &lock, &until);
                    continue;
                }
                break;
            }
            pthread_cond_wait(&wake, &lock);
        }
        signal_dirty = false;
        signal_urgent = false;
        uint64_t revision = pending.revision;
        int lifecycle = pending.lifecycle;
        uint64_t deadline = pending.deadline_ms;
        metrics = pending.metrics;
        pthread_mutex_unlock(&lock);
        if (revision != published_revision) {
            if (lifecycle != 0) { /* record(): no lifecycle, no record */
                write_record(lifecycle, deadline, &metrics);
            }
            published_revision = revision;
        }
        last_publish = monotonic_ms();
        published_once = true;
        pthread_mutex_lock(&lock);
    }
}

/* WorkerStateReporter::report */
static void report(int lifecycle, uint64_t deadline_ms)
{
    if (own == NULL) {
        return;
    }
    pthread_mutex_lock(&lock);
    bool first_ready = lifecycle == CP_READY && !pending.ready_seen;
    if (first_ready) {
        pending.ready_seen = true;
    }
    pending.lifecycle = lifecycle;
    pending.deadline_ms = deadline_ms;
    pending.revision++;
    notify(first_ready || (lifecycle != CP_BUSY && lifecycle != CP_READY));
    pthread_mutex_unlock(&lock);
}

static void update_metrics(const pamc_cp_metrics *metrics)
{
    pthread_mutex_lock(&lock);
    pending.metrics = *metrics;
    pending.revision++;
    notify(false);
    pthread_mutex_unlock(&lock);
}

/* ---- PHP executions (begin_php_execution / finish_php_execution) ---- */

typedef struct execution {
    uint64_t token, deadline_ms;
} execution;

static execution *executions;
static size_t execution_count, execution_capacity;
static uint64_t next_token;
static uint64_t request_timeout_ms = 30000;
static bool draining;

static void report_executions(void)
{
    if (execution_count == 0) {
        report(CP_READY, 0);
        return;
    }
    uint64_t oldest = executions[0].deadline_ms;
    for (size_t i = 1; i < execution_count; i++) {
        if (executions[i].deadline_ms < oldest) {
            oldest = executions[i].deadline_ms;
        }
    }
    report(CP_BUSY, oldest);
}

uint64_t pamc_control_execution_begin(void)
{
    if (own == NULL || !publisher_running) {
        return 0;
    }
    if (execution_count == execution_capacity) {
        size_t next = execution_capacity == 0 ? 16 : execution_capacity * 2;
        execution *grown = realloc(executions, next * sizeof *grown);
        if (grown == NULL) {
            return 0;
        }
        executions = grown;
        execution_capacity = next;
    }
    uint64_t token = ++next_token;
    executions[execution_count++] = (execution){token, epoch_ms() + request_timeout_ms};
    report_executions();
    return token;
}

void pamc_control_execution_end(uint64_t token)
{
    if (token == 0) {
        return;
    }
    for (size_t i = 0; i < execution_count; i++) {
        if (executions[i].token == token) {
            executions[i] = executions[--execution_count];
            report_executions();
            return;
        }
    }
}

/* ---- metrics (refresh_worker_metrics) ---- */

static pamc_timer refresh_timer, ready_timer;
static bool timers_ready;
static bool refresh_scheduled;
static uint64_t next_metrics_at;
static uint64_t last_reported_active;
static uint64_t last_heavy_ms;
static uint64_t heavy_values[4]; /* rss, php memory, peak, fibers */

static uint64_t resident_bytes(void)
{
    FILE *file = fopen("/proc/self/statm", "re");
    if (file == NULL) {
        return 0;
    }
    unsigned long long size = 0, resident = 0;
    int fields = fscanf(file, "%llu %llu", &size, &resident);
    fclose(file);
    return fields == 2 ? (uint64_t) resident * 4096u : 0;
}

static void read_heavy(void)
{
    heavy_values[0] = resident_bytes();
    char *json = NULL;
    size_t length = 0;
    if (pam_php_runtime_metrics(&json, &length) == 0 && json != NULL) {
        jdoc doc;
        if (jdoc_parse(&doc, json, length)) {
            heavy_values[1] = (uint64_t) jnode_int(jobj_get(doc.root, "memoryBytes"), 0);
            heavy_values[2] = (uint64_t) jnode_int(jobj_get(doc.root, "peakMemoryBytes"), 0);
            heavy_values[3] = (uint64_t) jnode_int(jobj_get(doc.root, "fibers"), 0);
            jdoc_free(&doc);
        }
    }
    if (json != NULL) {
        pam_php_string_free(json);
    }
}

static void snapshot(pamc_cp_metrics *m, uint64_t active)
{
    memset(m, 0, sizeof *m);
    m->v[CPM_REQUESTS] = edge_stats.requests;
    m->v[CPM_ERRORS] = edge_stats.errors;
    m->v[CPM_DISCONNECTS] = edge_stats.client_disconnect_cancellations;
    m->v[CPM_ACTIVE] = active;
    m->v[CPM_DURATION_US] = edge_stats.duration_us_total;
    for (int i = 0; i < 11; i++) {
        m->v[CPM_BUCKET0 + i] = edge_stats.duration_buckets[i];
    }
    m->v[CPM_REQUEST_BYTES] = edge_stats.request_bytes;
    m->v[CPM_RESPONSE_BYTES] = edge_stats.response_bytes;
    if (edge_worker_cache != NULL) {
        edge_cache_stats cache = edge_cache_get_stats(edge_worker_cache);
        m->v[CPM_CACHE_HITS] = cache.hits;
        m->v[CPM_CACHE_MISSES] = cache.misses;
        m->v[CPM_CACHE_COLLAPSED] = cache.collapsed;
        m->v[CPM_CACHE_STALE] = cache.stale;
        m->v[CPM_CACHE_PURGES] = cache.purges;
        m->v[CPM_CACHE_ENTRIES] = cache.entries;
        m->v[CPM_CACHE_BYTES] = cache.bytes;
        m->v[CPM_CACHE_STORES] = cache.stores;
        m->v[CPM_CACHE_EVICTIONS] = cache.evictions;
        m->v[CPM_CACHE_NOT_MODIFIED] = cache.not_modified;
        m->v[CPM_CACHE_REVALIDATIONS] = cache.revalidations;
    }
    pamc_ws_stats ws = pamc_ws_get_stats();
    m->v[CPM_WS_CONNECTIONS] = ws.connections;
    m->v[CPM_WS_MESSAGES] = ws.messages;
    m->v[CPM_WS_BACKPRESSURE] = ws.backpressure;
    m->v[CPM_LAG_US] = edge_stats.lag_us;
    m->v[CPM_LAG_MAX_US] = edge_stats.lag_max_us;
    m->v[CPM_LAG_TOTAL_US] = edge_stats.lag_total_us;
    m->v[CPM_LAG_SAMPLES] = edge_stats.lag_samples;
    uint64_t now = pamc_now_ms();
    if (last_heavy_ms == 0 || now - last_heavy_ms >= 1000) {
        read_heavy(); /* Rust refreshes the PHP metrics when due, about once a second */
        last_heavy_ms = now;
    }
    m->v[CPM_RSS] = heavy_values[0];
    m->v[CPM_PHP_MEMORY] = heavy_values[1];
    m->v[CPM_PHP_PEAK] = heavy_values[2];
    m->v[CPM_PHP_FIBERS] = heavy_values[3];
}

static void refresh_worker_metrics(void);

static void schedule_refresh(uint64_t delay_ms)
{
    if (refresh_scheduled || !timers_ready) {
        return;
    }
    refresh_scheduled = true;
    pamc_timer_start(&refresh_timer, pamc_now_ms() + (delay_ms > 0 ? delay_ms : 1));
}

static void on_refresh(pamc_timer *timer)
{
    (void) timer;
    refresh_scheduled = false;
    refresh_worker_metrics();
}

static void refresh_worker_metrics(void)
{
    if (own == NULL || !publisher_running) {
        return;
    }
    uint64_t active = (uint64_t) pamc_request_live();
    bool force_idle_update = active == 0 && last_reported_active > 0;
    uint64_t now = epoch_ms();
    if (!force_idle_update) {
        if (now < next_metrics_at) {
            schedule_refresh(next_metrics_at - now);
            return;
        }
    }
    next_metrics_at = now + 1000;
    pamc_cp_metrics m;
    snapshot(&m, active);
    update_metrics(&m);
    last_reported_active = active;
}

/* schedule_worker_ready: 10 ms after the server runs, metrics then Ready. */
static void on_ready(pamc_timer *timer)
{
    (void) timer;
    refresh_worker_metrics();
    if (!draining) {
        report(CP_READY, 0);
    }
}

/* ---- module ---- */

void pamc_control_worker_metrics_slot(uint32_t slot)
{
    own = pamc_control_metrics_slot(slot);
}

static void configure(const char *json, size_t length, const pamc_server_config *config)
{
    (void) json;
    (void) length;
    request_timeout_ms = config->request_timeout_ms;
}

static void worker_started(unsigned worker_index)
{
    (void) worker_index;
    if (own == NULL) {
        return;
    }
    if (pthread_create(&publisher, NULL, publish_main, NULL) != 0) {
        fputs("pam: cannot start worker state publisher\n", stderr);
        own = NULL;
        return;
    }
    publisher_running = true;
    pamc_timer_init(&refresh_timer, on_refresh, NULL);
    pamc_timer_init(&ready_timer, on_ready, NULL);
    timers_ready = true;
    pamc_timer_start(&ready_timer, pamc_now_ms() + 10);
}

static void request_finished(void)
{
    refresh_worker_metrics();
}

static void drain(void)
{
    if (draining) {
        return;
    }
    draining = true;
    report(CP_DRAINING, 0);
}

static void worker_stopping(void)
{
    if (timers_ready) {
        pamc_timer_stop(&refresh_timer);
        pamc_timer_stop(&ready_timer);
        timers_ready = false;
    }
    if (!draining) {
        draining = true;
        report(CP_DRAINING, 0);
    }
    if (publisher_running) {
        /* like Drop for ReporterInner: the urgent record goes out, then the thread ends */
        pthread_mutex_lock(&lock);
        while (signal_dirty) {
            pthread_mutex_unlock(&lock);
            struct timespec pause = {0, 1000000};
            nanosleep(&pause, NULL);
            pthread_mutex_lock(&lock);
        }
        signal_closed = true;
        pthread_cond_signal(&wake);
        pthread_mutex_unlock(&lock);
        pthread_join(publisher, NULL);
        publisher_running = false;
    }
}

/* Observer band: after the edge module has counted the request. */
static const pamc_module control_worker_module = {
    .name = "control-plane-worker",
    .order = 250,
    .configure = configure,
    .worker_started = worker_started,
    .worker_stopping = worker_stopping,
    .request_finished = request_finished,
    .drain = drain,
};
PAMC_MODULE(control_worker_module)
