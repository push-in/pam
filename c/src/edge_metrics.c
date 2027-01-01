/*
 * Worker metrics in the Prometheus text format of the Rust server
 * (src/server.rs Metrics::render, src/prometheus.rs), route metrics, the
 * event loop lag monitor and the JSON access log line.
 */
#define _GNU_SOURCE
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

#include "edge.h"
#include "hooks.h"
#include "jsondom.h"
#include "loop.h"
#include "request.h"

edge_metrics edge_stats;

static const uint64_t DURATION_BOUNDS_US[10] = {100, 500, 1000, 5000, 10000, 50000, 100000, 500000, 1000000, 5000000};
static const char *const DURATION_LABELS[11] = {"0.0001", "0.0005", "0.001", "0.005", "0.01", "0.05",
                                                "0.1",    "0.5",    "1",     "5",     "+Inf"};

static size_t duration_bucket(uint64_t micros)
{
    for (size_t i = 0; i < 10; i++) {
        if (micros <= DURATION_BOUNDS_US[i]) {
            return i;
        }
    }
    return 10;
}

void edge_metrics_observe(int status, uint64_t duration_us, size_t response_bytes)
{
    edge_stats.duration_us_total += duration_us;
    edge_stats.duration_buckets[duration_bucket(duration_us)]++;
    edge_stats.response_bytes += response_bytes;
    if (status >= 500 && status < 600) {
        edge_stats.errors++;
    }
}

/* ---- route metrics (bounded by routeMetricsMaxEntries) ---- */

typedef struct route_metric {
    struct route_metric *next;     /* hash chain */
    struct route_metric *ordered;  /* insertion order */
    uint64_t requests;
    uint64_t duration_us;
    uint64_t buckets[11];
    int status;
    size_t method_length, route_length;
    char text[]; /* method, then route */
} route_metric;

#define ROUTE_BUCKETS 1024
static route_metric *route_table[ROUTE_BUCKETS];
static route_metric *route_first, *route_last;
static size_t route_count;

bool edge_valid_route_template(const char *route, size_t length)
{
    if (length == 0 || route[0] != '/' || length > 256) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) route[i];
        if (c <= ' ' || c >= 127 || c == '\\' || c == '"') {
            return false;
        }
    }
    return true;
}

void edge_metrics_route(const char *method, size_t method_length, const char *route, size_t route_length, int status,
                        uint64_t duration_us)
{
    if (!edge_cfg.route_metrics || edge_cfg.route_metrics_max_entries == 0) {
        return;
    }
    uint64_t hash = edge_hash(route, route_length) ^ edge_hash(method, method_length) ^ (uint64_t) status * 0x9e3779b97f4a7c15ull;
    route_metric **slot = &route_table[hash & (ROUTE_BUCKETS - 1)];
    route_metric *metric = *slot;
    while (metric != NULL
           && !(metric->status == status && metric->method_length == method_length && metric->route_length == route_length
                && memcmp(metric->text, method, method_length) == 0
                && memcmp(metric->text + method_length, route, route_length) == 0)) {
        metric = metric->next;
    }
    if (metric == NULL) {
        if (route_count >= edge_cfg.route_metrics_max_entries) {
            edge_stats.route_overflow++;
            return;
        }
        metric = calloc(1, sizeof *metric + method_length + route_length);
        if (metric == NULL) {
            edge_stats.route_overflow++;
            return;
        }
        memcpy(metric->text, method, method_length);
        memcpy(metric->text + method_length, route, route_length);
        metric->method_length = method_length;
        metric->route_length = route_length;
        metric->status = status;
        metric->next = *slot;
        *slot = metric;
        if (route_last != NULL) {
            route_last->ordered = metric;
        } else {
            route_first = metric;
        }
        route_last = metric;
        route_count++;
    }
    metric->requests++;
    metric->duration_us += duration_us;
    metric->buckets[duration_bucket(duration_us)]++;
}

/* ---- event loop lag (500 ms probe, like the Rust monitor task) ---- */

#define LAG_PERIOD_MS 500
static pamc_timer lag_timer;
static uint64_t lag_expected_us;
static bool lag_running;

static void on_lag(pamc_timer *timer)
{
    uint64_t now = edge_monotonic_us();
    uint64_t lag = now > lag_expected_us ? now - lag_expected_us : 0;
    edge_stats.lag_us = lag;
    if (lag > edge_stats.lag_max_us) {
        edge_stats.lag_max_us = lag;
    }
    edge_stats.lag_total_us += lag;
    edge_stats.lag_samples++;
    lag_expected_us = now + LAG_PERIOD_MS * 1000u;
    pamc_timer_start(timer, pamc_now_ms() + LAG_PERIOD_MS);
}

void edge_metrics_start(void)
{
    pamc_timer_init(&lag_timer, on_lag, NULL);
    lag_expected_us = edge_monotonic_us() + LAG_PERIOD_MS * 1000u;
    pamc_timer_start(&lag_timer, pamc_now_ms() + LAG_PERIOD_MS);
    lag_running = true;
}

/* An idle worker's loop has no lag to sample: the probe stops with it, and
 * the gauge reads 0 until the next busy period's first sample. */
void edge_metrics_idle(bool idle)
{
    if (!lag_running) {
        return;
    }
    if (idle) {
        pamc_timer_stop(&lag_timer);
        edge_stats.lag_us = 0;
    } else if (!pamc_timer_armed(&lag_timer)) {
        lag_expected_us = edge_monotonic_us() + LAG_PERIOD_MS * 1000u;
        pamc_timer_start(&lag_timer, pamc_now_ms() + LAG_PERIOD_MS);
    }
}

void edge_metrics_stop(void)
{
    if (lag_running) {
        pamc_timer_stop(&lag_timer);
        lag_running = false;
    }
    route_metric *metric = route_first;
    while (metric != NULL) {
        route_metric *next = metric->ordered;
        free(metric);
        metric = next;
    }
    memset(route_table, 0, sizeof route_table);
    route_first = route_last = NULL;
    route_count = 0;
}

/* ---- rendering ---- */

static uint64_t resident_memory_bytes(void)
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

/* The last values PHP reported, for a scrape answered inside a PHP call (0
 * until a scrape outside one asked PHP). */
static uint64_t last_memory, last_peak, last_fibers;

static void php_runtime_metrics(uint64_t *memory, uint64_t *peak, uint64_t *fibers)
{
    if (pamc_request_php_running()) {
        /* a pipelined scrape the transport parsed while PHP wrote its response
         * (fastcgi_finish_request()): PHP is never entered from its own call */
        *memory = last_memory;
        *peak = last_peak;
        *fibers = last_fibers;
        return;
    }
    *memory = *peak = *fibers = 0;
    char *json = NULL;
    size_t length = 0;
    if (pam_php_runtime_metrics(&json, &length) != 0 || json == NULL) {
        if (json != NULL) {
            pam_php_string_free(json);
        }
        return;
    }
    jdoc doc;
    if (jdoc_parse(&doc, json, length)) {
        *fibers = (uint64_t) jnode_int(jobj_get(doc.root, "fibers"), 0);
        *memory = (uint64_t) jnode_int(jobj_get(doc.root, "memoryBytes"), 0);
        *peak = (uint64_t) jnode_int(jobj_get(doc.root, "peakMemoryBytes"), 0);
        jdoc_free(&doc);
        last_memory = *memory;
        last_peak = *peak;
        last_fibers = *fibers;
    }
    pam_php_string_free(json);
}

static void counter(edge_buf *b, const char *name, const char *type, uint64_t value)
{
    edge_buf_printf(b, "# TYPE %s %s\n%s %llu\n", name, type, name, (unsigned long long) value);
}

static void seconds(edge_buf *b, const char *name, uint64_t micros)
{
    edge_buf_printf(b, "# TYPE %s gauge\n%s %.6f\n", name, name, (double) micros / 1e6);
}

static void histogram_lines(edge_buf *b, const char *name, const char *labels, const uint64_t buckets[11])
{
    uint64_t cumulative = 0;
    for (int i = 0; i < 11; i++) {
        cumulative += buckets[i];
        edge_buf_printf(b, "%s_bucket{%s%sle=\"%s\"} %llu\n", name, labels, labels[0] != '\0' ? "," : "",
                        DURATION_LABELS[i], (unsigned long long) cumulative);
    }
}

char *edge_metrics_render(size_t *length, long active_requests)
{
    uint64_t memory, peak, fibers;
    php_runtime_metrics(&memory, &peak, &fibers);
    edge_cache_stats cache = {0};
    if (edge_worker_cache != NULL) {
        cache = edge_cache_get_stats(edge_worker_cache);
    }
    uint64_t exported = 0, dropped = 0, errors = 0, rejected = 0;
    edge_otlp_counters(&exported, &dropped, &errors, &rejected);

    edge_buf b = {0};
    counter(&b, "pam_http_requests_total", "counter", edge_stats.requests);
    counter(&b, "pam_http_errors_total", "counter", edge_stats.errors);
    counter(&b, "pam_http_client_disconnect_cancellations_total", "counter", pamc_request_disconnect_cancellations());
    counter(&b, "pam_http_active_requests", "gauge", active_requests > 0 ? (uint64_t) active_requests : 0);
    counter(&b, "pam_http_request_bytes_total", "counter", edge_stats.request_bytes);
    counter(&b, "pam_http_response_bytes_total", "counter", edge_stats.response_bytes);
    counter(&b, "pam_http_response_cache_hits_total", "counter", cache.hits);
    counter(&b, "pam_http_response_cache_misses_total", "counter", cache.misses);
    counter(&b, "pam_http_response_cache_collapsed_total", "counter", cache.collapsed);
    counter(&b, "pam_http_response_cache_stale_total", "counter", cache.stale);
    counter(&b, "pam_http_response_cache_purges_total", "counter", cache.purges);
    counter(&b, "pam_websocket_connections", "gauge", 0);
    counter(&b, "pam_websocket_messages_total", "counter", 0);
    counter(&b, "pam_websocket_backpressure_total", "counter", 0);
    seconds(&b, "pam_event_loop_lag_seconds", edge_stats.lag_us);
    seconds(&b, "pam_event_loop_lag_max_seconds", edge_stats.lag_max_us);
    edge_buf_printf(&b, "# TYPE pam_event_loop_lag_average_seconds gauge\npam_event_loop_lag_average_seconds %.6f\n",
                    edge_stats.lag_samples == 0 ? 0.0 : (double) edge_stats.lag_total_us / (double) edge_stats.lag_samples / 1e6);
    counter(&b, "pam_process_resident_memory_bytes", "gauge", resident_memory_bytes());
    counter(&b, "pam_php_memory_bytes", "gauge", memory);
    counter(&b, "pam_php_peak_memory_bytes", "gauge", peak);
    counter(&b, "pam_php_fibers", "gauge", fibers);
    edge_buf_str(&b, "# TYPE pam_process_info gauge\npam_process_info{worker=\"");
    edge_buf_prometheus_label(&b, edge_cfg.worker_label, strlen(edge_cfg.worker_label));
    edge_buf_str(&b, "\",generation=\"");
    edge_buf_prometheus_label(&b, edge_cfg.generation_label, strlen(edge_cfg.generation_label));
    edge_buf_printf(&b, "\",pid=\"%d\"} 1\n", (int) getpid());
    counter(&b, "pam_otlp_spans_exported_total", "counter", exported);
    counter(&b, "pam_otlp_spans_dropped_total", "counter", dropped);
    counter(&b, "pam_otlp_export_errors_total", "counter", errors);
    counter(&b, "pam_otlp_spans_rejected_total", "counter", rejected);
    counter(&b, "pam_http_response_cache_entries", "gauge", cache.entries);
    counter(&b, "pam_http_response_cache_bytes", "gauge", cache.bytes);
    counter(&b, "pam_http_response_cache_stores_total", "counter", cache.stores);
    counter(&b, "pam_http_response_cache_evictions_total", "counter", cache.evictions);
    counter(&b, "pam_http_response_cache_not_modified_total", "counter", cache.not_modified);
    counter(&b, "pam_http_response_cache_revalidations_total", "counter", cache.revalidations);
    counter(&b, "pam_http_response_cache_bypass_total", "counter", cache.bypasses);
    counter(&b, "pam_http_response_cache_uncacheable_total", "counter", cache.uncacheable);
    counter(&b, "pam_http_response_cache_purged_entries_total", "counter", cache.purged_entries);
    edge_buf_str(&b, "# TYPE pam_http_request_duration_seconds histogram\n");
    histogram_lines(&b, "pam_http_request_duration_seconds", "", edge_stats.duration_buckets);
    edge_buf_printf(&b, "pam_http_request_duration_seconds_sum %.6f\npam_http_request_duration_seconds_count %llu\n",
                    (double) edge_stats.duration_us_total / 1e6, (unsigned long long) edge_stats.requests);
    counter(&b, "pam_http_route_metrics_overflow_total", "counter", edge_stats.route_overflow);
    if (edge_cfg.route_metrics) {
        edge_buf_str(&b, "# TYPE pam_http_route_requests_total counter\n");
        edge_buf_str(&b, "# TYPE pam_http_route_request_duration_seconds histogram\n");
        for (route_metric *m = route_first; m != NULL; m = m->ordered) {
            edge_buf labels = {0};
            edge_buf_str(&labels, "method=\"");
            edge_buf_prometheus_label(&labels, m->text, m->method_length);
            edge_buf_str(&labels, "\",route=\"");
            edge_buf_prometheus_label(&labels, m->text + m->method_length, m->route_length);
            edge_buf_printf(&labels, "\",status=\"%d\"", m->status);
            const char *text = labels.data != NULL ? labels.data : "";
            edge_buf_printf(&b, "pam_http_route_requests_total{%s} %llu\n", text, (unsigned long long) m->requests);
            histogram_lines(&b, "pam_http_route_request_duration_seconds", text, m->buckets);
            edge_buf_printf(&b,
                            "pam_http_route_request_duration_seconds_sum{%s} %.6f\n"
                            "pam_http_route_request_duration_seconds_count{%s} %llu\n",
                            text, (double) m->duration_us / 1e6, text, (unsigned long long) m->requests);
            edge_buf_free(&labels);
        }
    }
    if (b.failed) {
        edge_buf_free(&b);
        return NULL;
    }
    *length = b.length;
    return b.data;
}

/* ---- access log ---- */

void edge_access_log(const char *method, size_t method_length, const char *target, size_t target_length, int status,
                     uint64_t duration_us, const char *request_id, const char *traceparent)
{
    char duration[48];
    edge_format_f64(duration, sizeof duration, (double) duration_us / 1000.0);
    edge_buf b = {0};
    edge_buf_printf(&b, "{\"durationMs\":%s,\"event\":\"http.request\",\"level\":\"%s\",\"method\":", duration,
                    status >= 500 && status < 600 ? "error" : "info");
    edge_buf_json_string(&b, method, method_length);
    edge_buf_str(&b, ",\"requestId\":");
    edge_buf_json_string(&b, request_id, strlen(request_id));
    edge_buf_printf(&b, ",\"status\":%d,\"target\":", status);
    edge_buf logged = {0};
    edge_redact_target(target, target_length, edge_cfg.access_log_query, &edge_cfg.access_log_filtered_params, &logged);
    if (logged.failed) {
        b.failed = true;
    } else {
        edge_buf_json_string(&b, logged.data != NULL ? logged.data : "", logged.length);
    }
    edge_buf_free(&logged);
    edge_buf_printf(&b, ",\"timestamp\":%llu,\"traceparent\":", (unsigned long long) (edge_realtime_ns() / 1000000u));
    edge_buf_json_string(&b, traceparent, strlen(traceparent));
    edge_buf_str(&b, ",\"worker\":");
    edge_buf_json_string(&b, edge_cfg.worker_label, strlen(edge_cfg.worker_label));
    edge_buf_str(&b, "}\n");
    if (!b.failed) {
        size_t written = 0;
        while (written < b.length) {
            ssize_t n = write(STDERR_FILENO, b.data + written, b.length - written);
            if (n <= 0) {
                break;
            }
            written += (size_t) n;
        }
    }
    edge_buf_free(&b);
}
