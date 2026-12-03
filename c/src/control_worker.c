/*
 * Worker side of the admin plane (worker_state.rs WorkerStateReporter): a
 * cluster worker started with `--admin-address` copies its metrics into its
 * shared slot. Like Rust, changes are coalesced: a finished request marks the
 * slot dirty and it is published within 100 ms; otherwise once a second
 * (event loop lag). PHP memory and RSS are read only when something changed,
 * or every 5 s.
 */
#define _GNU_SOURCE
#include <stdio.h>
#include <string.h>

#include "control.h"
#include "edge.h"
#include "hooks.h"
#include "jsondom.h"
#include "loop.h"
#include "request.h"
#include "ws.h"

pamc_cp_metrics *pamc_control_metrics_slot(uint32_t slot); /* control_plane.c */

static pamc_cp_metrics *own;
static pamc_timer publish_timer;
static bool timer_ready;
static bool dirty;
static bool draining;
static uint64_t last_heavy_ms;
static uint64_t heavy_values[4]; /* rss, php memory, peak, fibers */

void pamc_control_worker_metrics_slot(uint32_t slot)
{
    own = pamc_control_metrics_slot(slot);
}

static void put(int field, uint64_t value)
{
    __atomic_store_n(&own->v[field], value, __ATOMIC_RELAXED);
}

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

static void publish(bool heavy)
{
    if (own == NULL) {
        return;
    }
    size_t live = pamc_request_live();
    put(CPM_REQUESTS, edge_stats.requests);
    put(CPM_ERRORS, edge_stats.errors);
    put(CPM_DISCONNECTS, edge_stats.client_disconnect_cancellations);
    put(CPM_ACTIVE, (uint64_t) live);
    put(CPM_DURATION_US, edge_stats.duration_us_total);
    for (int i = 0; i < 11; i++) {
        put(CPM_BUCKET0 + i, edge_stats.duration_buckets[i]);
    }
    put(CPM_REQUEST_BYTES, edge_stats.request_bytes);
    put(CPM_RESPONSE_BYTES, edge_stats.response_bytes);
    if (edge_worker_cache != NULL) {
        edge_cache_stats cache = edge_cache_get_stats(edge_worker_cache);
        put(CPM_CACHE_HITS, cache.hits);
        put(CPM_CACHE_MISSES, cache.misses);
        put(CPM_CACHE_COLLAPSED, cache.collapsed);
        put(CPM_CACHE_STALE, cache.stale);
        put(CPM_CACHE_PURGES, cache.purges);
        put(CPM_CACHE_ENTRIES, cache.entries);
        put(CPM_CACHE_BYTES, cache.bytes);
        put(CPM_CACHE_STORES, cache.stores);
        put(CPM_CACHE_EVICTIONS, cache.evictions);
        put(CPM_CACHE_NOT_MODIFIED, cache.not_modified);
        put(CPM_CACHE_REVALIDATIONS, cache.revalidations);
    }
    pamc_ws_stats ws = pamc_ws_get_stats();
    put(CPM_WS_CONNECTIONS, ws.connections);
    put(CPM_WS_MESSAGES, ws.messages);
    put(CPM_WS_BACKPRESSURE, ws.backpressure);
    put(CPM_LAG_US, edge_stats.lag_us);
    put(CPM_LAG_MAX_US, edge_stats.lag_max_us);
    put(CPM_LAG_TOTAL_US, edge_stats.lag_total_us);
    put(CPM_LAG_SAMPLES, edge_stats.lag_samples);
    uint64_t now = pamc_now_ms();
    if (heavy || now - last_heavy_ms >= 5000) {
        read_heavy();
        last_heavy_ms = now;
    }
    put(CPM_RSS, heavy_values[0]);
    put(CPM_PHP_MEMORY, heavy_values[1]);
    put(CPM_PHP_PEAK, heavy_values[2]);
    put(CPM_PHP_FIBERS, heavy_values[3]);
    put(CPM_STATE, draining ? CP_DRAINING : live > 0 ? CP_BUSY : CP_READY);
}

static void on_publish(pamc_timer *timer)
{
    publish(dirty);
    dirty = false;
    pamc_timer_start(timer, pamc_now_ms() + 1000);
}

static void worker_started(unsigned worker_index)
{
    (void) worker_index;
    if (own == NULL) {
        return;
    }
    draining = false;
    dirty = false;
    pamc_timer_init(&publish_timer, on_publish, NULL);
    timer_ready = true;
    publish(true);
    last_heavy_ms = pamc_now_ms();
    pamc_timer_start(&publish_timer, pamc_now_ms() + 1000);
}

static void request_finished(void)
{
    if (!timer_ready || dirty) {
        return;
    }
    dirty = true;
    uint64_t due = pamc_now_ms() + 100;
    if (publish_timer.at > due) {
        pamc_timer_start(&publish_timer, due);
    }
}

static void drain(void)
{
    if (own == NULL) {
        return;
    }
    draining = true;
    put(CPM_STATE, CP_DRAINING);
}

static void worker_stopping(void)
{
    if (timer_ready) {
        pamc_timer_stop(&publish_timer);
        timer_ready = false;
    }
    if (own != NULL) {
        put(CPM_STATE, CP_DRAINING);
    }
}

/* Observer band: after the edge module has counted the request. */
static const pamc_module control_worker_module = {
    .name = "control-plane-worker",
    .order = 250,
    .worker_started = worker_started,
    .worker_stopping = worker_stopping,
    .request_finished = request_finished,
    .drain = drain,
};
PAMC_MODULE(control_worker_module)
