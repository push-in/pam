/*
 * Admin plane responses over a cluster snapshot (src/control_plane.rs
 * ClusterSnapshot::{health,diagnostics,metrics}, control_plane_response,
 * health_response) and the bearer token check (AdminToken). No I/O: the
 * services thread (control_plane.c) and the unit tests call these.
 */
#define _GNU_SOURCE
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include <openssl/sha.h>

#include "control.h"

#define MAX_DIAGNOSTIC_WORKERS 4096u

/* ---- token ---- */

void pamc_admin_sha256(const void *data, size_t length, uint8_t out[32])
{
    SHA256(data, length, out);
}

bool pamc_admin_token_matches(const uint8_t digest[32], const char *candidate, size_t length)
{
    if (candidate == NULL) {
        return false;
    }
    uint8_t actual[32];
    pamc_admin_sha256(candidate, length, actual);
    uint8_t difference = 0;
    for (int i = 0; i < 32; i++) {
        difference |= (uint8_t) (digest[i] ^ actual[i]);
    }
    return difference == 0;
}

/* ---- text buffer ---- */

typedef struct cbuf {
    char *data;
    size_t length, capacity;
    bool failed;
} cbuf;

static void cb_reserve(cbuf *b, size_t extra)
{
    if (b->failed || b->length + extra + 1 <= b->capacity) {
        return;
    }
    size_t next = b->capacity == 0 ? 4096 : b->capacity;
    while (next < b->length + extra + 1) {
        next *= 2;
    }
    char *grown = realloc(b->data, next);
    if (grown == NULL) {
        b->failed = true;
        return;
    }
    b->data = grown;
    b->capacity = next;
}

static void cb_add(cbuf *b, const char *text, size_t length)
{
    cb_reserve(b, length);
    if (b->failed) {
        return;
    }
    memcpy(b->data + b->length, text, length);
    b->length += length;
    b->data[b->length] = '\0';
}

static void cb_str(cbuf *b, const char *text)
{
    cb_add(b, text, strlen(text));
}

static void cb_printf(cbuf *b, const char *format, ...) __attribute__((format(printf, 2, 3)));
static void cb_printf(cbuf *b, const char *format, ...)
{
    char small[512];
    va_list arguments;
    va_start(arguments, format);
    int length = vsnprintf(small, sizeof small, format, arguments);
    va_end(arguments);
    if (length < 0) {
        b->failed = true;
        return;
    }
    if ((size_t) length < sizeof small) {
        cb_add(b, small, (size_t) length);
        return;
    }
    cb_reserve(b, (size_t) length);
    if (b->failed) {
        return;
    }
    va_start(arguments, format);
    vsnprintf(b->data + b->length, (size_t) length + 1, format, arguments);
    va_end(arguments);
    b->length += (size_t) length;
}

/* serde_json string escaping. */
static void cb_json_string(cbuf *b, const char *text)
{
    cb_add(b, "\"", 1);
    for (const unsigned char *p = (const unsigned char *) text; *p != '\0'; p++) {
        switch (*p) {
        case '"': cb_add(b, "\\\"", 2); break;
        case '\\': cb_add(b, "\\\\", 2); break;
        case '\n': cb_add(b, "\\n", 2); break;
        case '\r': cb_add(b, "\\r", 2); break;
        case '\t': cb_add(b, "\\t", 2); break;
        case '\b': cb_add(b, "\\b", 2); break;
        case '\f': cb_add(b, "\\f", 2); break;
        default:
            if (*p < 0x20) {
                cb_printf(b, "\\u%04x", *p);
            } else {
                cb_add(b, (const char *) p, 1);
            }
        }
    }
    cb_add(b, "\"", 1);
}

size_t pamc_cp_label(const char *value, char *out, size_t size)
{
    size_t n = 0;
    for (const char *p = value; *p != '\0'; p++) {
        const char *piece = NULL;
        char single[2] = {*p, '\0'};
        switch (*p) {
        case '\\': piece = "\\\\"; break;
        case '"': piece = "\\\""; break;
        case '\n': piece = "\\n"; break;
        default: piece = single;
        }
        for (const char *q = piece; *q != '\0'; q++) {
            if (n + 1 < size) {
                out[n] = *q;
            }
            n++;
        }
    }
    if (size > 0) {
        out[n < size ? n : size - 1] = '\0';
    }
    return n;
}

static void cb_label(cbuf *b, const char *value)
{
    char small[512];
    size_t n = pamc_cp_label(value, small, sizeof small);
    if (n < sizeof small) {
        cb_add(b, small, n);
        return;
    }
    char *large = malloc(n + 1);
    if (large == NULL) {
        b->failed = true;
        return;
    }
    pamc_cp_label(value, large, n + 1);
    cb_add(b, large, n);
    free(large);
}

/* ---- snapshot helpers ---- */

static bool lifecycle_valid(uint8_t state)
{
    return state >= CP_STARTING && state <= CP_DRAINING;
}

static bool worker_ready(const pamc_cp_record *w)
{
    return (w->state == CP_READY || w->state == CP_BUSY) && !w->deadline_exceeded;
}

static bool snapshot_ready(const pamc_cp_snapshot *s)
{
    if (!s->live || !s->startup_complete || s->count != s->desired_workers) {
        return false;
    }
    for (size_t i = 0; i < s->count; i++) {
        if (!worker_ready(&s->workers[i])) {
            return false;
        }
    }
    return true;
}

static size_t ready_count(const pamc_cp_snapshot *s)
{
    size_t ready = 0;
    for (size_t i = 0; i < s->count; i++) {
        ready += worker_ready(&s->workers[i]) ? 1 : 0;
    }
    return ready;
}

static uint64_t m(const pamc_cp_record *w, int field)
{
    return w->metrics.v[field];
}

static uint64_t sat_add(uint64_t a, uint64_t b)
{
    uint64_t sum;
    return __builtin_add_overflow(a, b, &sum) ? UINT64_MAX : sum;
}

static uint64_t sum_field(const pamc_cp_snapshot *s, int field, const char *pool)
{
    uint64_t total = 0;
    for (size_t i = 0; i < s->count; i++) {
        const char *name = s->workers[i].pool != NULL ? s->workers[i].pool : "default";
        if (pool == NULL || strcmp(name, pool) == 0) {
            total = sat_add(total, m(&s->workers[i], field));
        }
    }
    return total;
}

static uint64_t max_field(const pamc_cp_snapshot *s, int field, const char *pool)
{
    uint64_t best = 0;
    for (size_t i = 0; i < s->count; i++) {
        const char *name = s->workers[i].pool != NULL ? s->workers[i].pool : "default";
        if ((pool == NULL || strcmp(name, pool) == 0) && m(&s->workers[i], field) > best) {
            best = m(&s->workers[i], field);
        }
    }
    return best;
}

static double lag_average(uint64_t total, uint64_t samples)
{
    return samples == 0 ? 0.0 : (double) total / (double) samples;
}

/* ---- health ---- */

static bool render_health(const pamc_cp_snapshot *s, bool healthy, cbuf *b)
{
    if (s->desired_workers > MAX_DIAGNOSTIC_WORKERS || s->count > MAX_DIAGNOSTIC_WORKERS) {
        return false;
    }
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        if (!lifecycle_valid(w->state) || w->pid == 0 || (w->pool != NULL && strlen(w->pool) > 128)) {
            return false;
        }
    }
    cb_printf(b,
              "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":%d,\"healthy\":%s,\"generation\":%llu,"
              "\"desiredWorkers\":%zu,\"readyWorkers\":%zu,\"workers\":[",
              healthy ? 1 : 2, healthy ? "true" : "false", (unsigned long long) s->generation, s->desired_workers,
              ready_count(s));
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        cb_printf(b, "%s{\"id\":%u,\"generation\":%llu,\"pid\":%u,\"pool\":", i == 0 ? "" : ",", w->id,
                  (unsigned long long) w->generation, w->pid);
        if (w->pool != NULL) {
            cb_json_string(b, w->pool);
        } else {
            cb_str(b, "null");
        }
        cb_printf(b, ",\"state\":%u}", w->state);
    }
    cb_str(b, "]}");
    return !b->failed;
}

static void health_response(const pamc_cp_snapshot *s, bool healthy, pamc_cp_response *out)
{
    cbuf b = {0};
    out->content_type = "application/json";
    if (render_health(s, healthy, &b)) {
        out->status = healthy ? 200 : 503;
    } else {
        b.length = 0;
        b.failed = false;
        cb_printf(&b,
                  "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":2,\"healthy\":false,\"generation\":%llu,"
                  "\"desiredWorkers\":%zu,\"readyWorkers\":0,\"workers\":[]}",
                  (unsigned long long) s->generation, s->desired_workers);
        out->status = 503;
    }
    out->body = b.data;
    out->length = b.length;
}

/* ---- diagnostics ---- */

static bool render_diagnostics(const pamc_cp_snapshot *s, cbuf *b)
{
    if (s->count > MAX_DIAGNOSTIC_WORKERS || s->desired_workers > MAX_DIAGNOSTIC_WORKERS) {
        return false;
    }
    size_t ready = ready_count(s);
    if (ready > s->count) {
        return false;
    }
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        const char *pool = w->pool != NULL ? w->pool : "default";
        uint64_t samples = m(w, CPM_LAG_SAMPLES);
        uint64_t average = samples == 0 ? 0 : m(w, CPM_LAG_TOTAL_US) / samples;
        if (!lifecycle_valid(w->state) || w->pid == 0 || pool[0] == '\0' || strlen(pool) > 128
            || (samples == 0 && average != 0)) {
            return false;
        }
        for (size_t j = 0; j < i; j++) {
            const pamc_cp_record *o = &s->workers[j];
            if (o->id == w->id && o->generation == w->generation && o->pid == w->pid) {
                return false;
            }
        }
    }
    cb_printf(b,
              "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":1,\"generation\":%llu,\"desiredWorkers\":%zu,"
              "\"readyWorkers\":%zu,\"workers\":[",
              (unsigned long long) s->generation, s->desired_workers, ready);
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        uint64_t samples = m(w, CPM_LAG_SAMPLES);
        cb_printf(b, "%s{\"workerId\":%u,\"generation\":%llu,\"pid\":%u,\"pool\":", i == 0 ? "" : ",", w->id,
                  (unsigned long long) w->generation, w->pid);
        cb_json_string(b, w->pool != NULL ? w->pool : "default");
        cb_printf(b,
                  ",\"lifecycleCode\":%u,\"resultCode\":%d,\"currentLagMicros\":%llu,\"maxLagMicros\":%llu,"
                  "\"averageLagMicros\":%llu,\"lagSampleCount\":%llu}",
                  w->state, worker_ready(w) ? 1 : 2, (unsigned long long) m(w, CPM_LAG_US),
                  (unsigned long long) m(w, CPM_LAG_MAX_US),
                  (unsigned long long) (samples == 0 ? 0 : m(w, CPM_LAG_TOTAL_US) / samples),
                  (unsigned long long) samples);
    }
    cb_str(b, "]}");
    return !b->failed;
}

/* ---- metrics ---- */

static const char METRIC_TYPES[] = "# TYPE pam_cluster_ready gauge\n"
                                   "# TYPE pam_cluster_workers gauge\n"
                                   "# TYPE pam_cluster_worker_info gauge\n"
                                   "# TYPE pam_http_requests_total counter\n"
                                   "# TYPE pam_http_errors_total counter\n"
                                   "# TYPE pam_http_client_disconnect_cancellations_total counter\n"
                                   "# TYPE pam_http_active_requests gauge\n"
                                   "# TYPE pam_http_request_duration_seconds histogram\n"
                                   "# TYPE pam_http_request_bytes_total counter\n"
                                   "# TYPE pam_http_response_bytes_total counter\n"
                                   "# TYPE pam_http_response_cache_hits_total counter\n"
                                   "# TYPE pam_http_response_cache_misses_total counter\n"
                                   "# TYPE pam_http_response_cache_collapsed_total counter\n"
                                   "# TYPE pam_http_response_cache_stale_total counter\n"
                                   "# TYPE pam_http_response_cache_purges_total counter\n"
                                   "# TYPE pam_http_response_cache_entries gauge\n"
                                   "# TYPE pam_http_response_cache_bytes gauge\n"
                                   "# TYPE pam_http_response_cache_stores_total counter\n"
                                   "# TYPE pam_http_response_cache_evictions_total counter\n"
                                   "# TYPE pam_http_response_cache_not_modified_total counter\n"
                                   "# TYPE pam_http_response_cache_revalidations_total counter\n"
                                   "# TYPE pam_websocket_connections gauge\n"
                                   "# TYPE pam_websocket_messages_total counter\n"
                                   "# TYPE pam_websocket_backpressure_total counter\n"
                                   "# TYPE pam_event_loop_lag_seconds gauge\n"
                                   "# TYPE pam_event_loop_lag_max_seconds gauge\n"
                                   "# TYPE pam_event_loop_lag_average_seconds gauge\n"
                                   "# TYPE pam_worker_event_loop_lag_seconds gauge\n"
                                   "# TYPE pam_worker_event_loop_lag_max_seconds gauge\n"
                                   "# TYPE pam_worker_event_loop_lag_average_seconds gauge\n"
                                   "# TYPE pam_process_resident_memory_bytes gauge\n"
                                   "# TYPE pam_php_memory_bytes gauge\n"
                                   "# TYPE pam_php_peak_memory_bytes gauge\n"
                                   "# TYPE pam_php_fibers gauge\n"
                                   "# TYPE pam_pool_workers gauge\n"
                                   "# TYPE pam_pool_http_requests_total counter\n"
                                   "# TYPE pam_pool_http_errors_total counter\n"
                                   "# TYPE pam_pool_http_active_requests gauge\n"
                                   "# TYPE pam_pool_event_loop_lag_seconds gauge\n"
                                   "# TYPE pam_pool_event_loop_lag_max_seconds gauge\n"
                                   "# TYPE pam_pool_event_loop_lag_average_seconds gauge\n"
                                   "# TYPE pam_pool_process_resident_memory_bytes gauge\n"
                                   "# TYPE pam_pool_php_memory_bytes gauge\n";

static const char *const DURATION_LABELS[11] = {"0.0001", "0.0005", "0.001", "0.005", "0.01", "0.05",
                                                "0.1",    "0.5",    "1",     "5",     "+Inf"};

static int compare_names(const void *a, const void *b)
{
    return strcmp(*(const char *const *) a, *(const char *const *) b);
}

#define U(x) ((unsigned long long) (x))

char *pamc_cp_metrics_text(const pamc_cp_snapshot *s, size_t *length)
{
    cbuf b = {0};
    cb_add(&b, METRIC_TYPES, sizeof METRIC_TYPES - 1);
    static const struct {
        const char *name;
        int field;
    } sums[] = {
        {"pam_http_requests_total", CPM_REQUESTS},
        {"pam_http_errors_total", CPM_ERRORS},
        {"pam_http_client_disconnect_cancellations_total", CPM_DISCONNECTS},
        {"pam_http_active_requests", CPM_ACTIVE},
        {"pam_http_request_bytes_total", CPM_REQUEST_BYTES},
        {"pam_http_response_bytes_total", CPM_RESPONSE_BYTES},
        {"pam_http_response_cache_hits_total", CPM_CACHE_HITS},
        {"pam_http_response_cache_misses_total", CPM_CACHE_MISSES},
        {"pam_http_response_cache_collapsed_total", CPM_CACHE_COLLAPSED},
        {"pam_http_response_cache_stale_total", CPM_CACHE_STALE},
        {"pam_http_response_cache_purges_total", CPM_CACHE_PURGES},
        {"pam_http_response_cache_entries", CPM_CACHE_ENTRIES},
        {"pam_http_response_cache_bytes", CPM_CACHE_BYTES},
        {"pam_http_response_cache_stores_total", CPM_CACHE_STORES},
        {"pam_http_response_cache_evictions_total", CPM_CACHE_EVICTIONS},
        {"pam_http_response_cache_not_modified_total", CPM_CACHE_NOT_MODIFIED},
        {"pam_http_response_cache_revalidations_total", CPM_CACHE_REVALIDATIONS},
        {"pam_websocket_connections", CPM_WS_CONNECTIONS},
        {"pam_websocket_messages_total", CPM_WS_MESSAGES},
        {"pam_websocket_backpressure_total", CPM_WS_BACKPRESSURE},
    };
    cb_printf(&b, "pam_cluster_ready %d\npam_cluster_workers %zu\n", snapshot_ready(s) ? 1 : 0, s->count);
    for (size_t i = 0; i < sizeof sums / sizeof sums[0]; i++) {
        cb_printf(&b, "%s %llu\n", sums[i].name, U(sum_field(s, sums[i].field, NULL)));
    }
    cb_printf(&b,
              "pam_event_loop_lag_seconds %.6f\npam_event_loop_lag_max_seconds %.6f\npam_event_loop_lag_average_seconds %.6f\n",
              (double) max_field(s, CPM_LAG_US, NULL) / 1000000.0, (double) max_field(s, CPM_LAG_MAX_US, NULL) / 1000000.0,
              lag_average(sum_field(s, CPM_LAG_TOTAL_US, NULL), sum_field(s, CPM_LAG_SAMPLES, NULL)) / 1000000.0);
    cb_printf(&b,
              "pam_process_resident_memory_bytes %llu\npam_php_memory_bytes %llu\npam_php_peak_memory_bytes %llu\n"
              "pam_php_fibers %llu\n",
              U(sum_field(s, CPM_RSS, NULL)), U(sum_field(s, CPM_PHP_MEMORY, NULL)), U(sum_field(s, CPM_PHP_PEAK, NULL)),
              U(sum_field(s, CPM_PHP_FIBERS, NULL)));
    uint64_t cumulative = 0;
    for (int i = 0; i < 11; i++) {
        uint64_t bucket = 0;
        for (size_t w = 0; w < s->count; w++) {
            bucket += m(&s->workers[w], CPM_BUCKET0 + i); /* plain sum, like Rust's .sum() */
        }
        cumulative = sat_add(cumulative, bucket);
        cb_printf(&b, "pam_http_request_duration_seconds_bucket{le=\"%s\"} %llu\n", DURATION_LABELS[i], U(cumulative));
    }
    cb_printf(&b, "pam_http_request_duration_seconds_sum %.6f\npam_http_request_duration_seconds_count %llu\n",
              (double) sum_field(s, CPM_DURATION_US, NULL) / 1000000.0, U(sum_field(s, CPM_REQUESTS, NULL)));
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        const char *pool = w->pool != NULL ? w->pool : "default";
        char head[160];
        cb_printf(&b, "pam_cluster_worker_info{worker=\"%u\",generation=\"%llu\",pid=\"%u\",state=\"%u\",pool=\"", w->id,
                  U(w->generation), w->pid, w->state);
        cb_label(&b, pool);
        cb_str(&b, "\"} 1\n");
        snprintf(head, sizeof head, "{worker=\"%u\",generation=\"%llu\",pid=\"%u\",pool=\"", w->id, U(w->generation), w->pid);
        static const char *const lag_names[3] = {"pam_worker_event_loop_lag_seconds", "pam_worker_event_loop_lag_max_seconds",
                                                 "pam_worker_event_loop_lag_average_seconds"};
        double values[3] = {(double) m(w, CPM_LAG_US) / 1000000.0, (double) m(w, CPM_LAG_MAX_US) / 1000000.0,
                            lag_average(m(w, CPM_LAG_TOTAL_US), m(w, CPM_LAG_SAMPLES)) / 1000000.0};
        for (int k = 0; k < 3; k++) {
            cb_str(&b, lag_names[k]);
            cb_str(&b, head);
            cb_label(&b, pool);
            cb_printf(&b, "\"} %.6f\n", values[k]);
        }
    }
    /* pools: sorted, deduplicated names */
    const char **names = s->count > 0 ? malloc(s->count * sizeof *names) : NULL;
    size_t unique = 0;
    if (s->count > 0 && names == NULL) {
        b.failed = true;
    }
    if (names != NULL) {
        for (size_t i = 0; i < s->count; i++) {
            names[i] = s->workers[i].pool != NULL ? s->workers[i].pool : "default";
        }
        qsort(names, s->count, sizeof *names, compare_names);
        for (size_t i = 0; i < s->count; i++) {
            if (unique == 0 || strcmp(names[unique - 1], names[i]) != 0) {
                names[unique++] = names[i];
            }
        }
    }
    for (size_t p = 0; p < unique; p++) {
        const char *pool = names[p];
        size_t members = 0;
        for (size_t i = 0; i < s->count; i++) {
            members += strcmp(s->workers[i].pool != NULL ? s->workers[i].pool : "default", pool) == 0;
        }
        char label[1024];
        size_t needed = pamc_cp_label(pool, label, sizeof label);
        char *text = needed < sizeof label ? label : malloc(needed + 1);
        if (text == NULL) {
            b.failed = true;
            break;
        }
        if (text != label) {
            pamc_cp_label(pool, text, needed + 1);
        }
        cb_printf(&b,
                  "pam_pool_workers{pool=\"%s\"} %zu\npam_pool_http_requests_total{pool=\"%s\"} %llu\n"
                  "pam_pool_http_errors_total{pool=\"%s\"} %llu\npam_pool_http_active_requests{pool=\"%s\"} %llu\n"
                  "pam_pool_event_loop_lag_seconds{pool=\"%s\"} %.6f\npam_pool_event_loop_lag_max_seconds{pool=\"%s\"} %.6f\n"
                  "pam_pool_event_loop_lag_average_seconds{pool=\"%s\"} %.6f\n"
                  "pam_pool_process_resident_memory_bytes{pool=\"%s\"} %llu\npam_pool_php_memory_bytes{pool=\"%s\"} %llu\n",
                  text, members, text, U(sum_field(s, CPM_REQUESTS, pool)), text, U(sum_field(s, CPM_ERRORS, pool)), text,
                  U(sum_field(s, CPM_ACTIVE, pool)), text, (double) max_field(s, CPM_LAG_US, pool) / 1000000.0, text,
                  (double) max_field(s, CPM_LAG_MAX_US, pool) / 1000000.0, text,
                  lag_average(sum_field(s, CPM_LAG_TOTAL_US, pool), sum_field(s, CPM_LAG_SAMPLES, pool)) / 1000000.0, text,
                  U(sum_field(s, CPM_RSS, pool)), text, U(sum_field(s, CPM_PHP_MEMORY, pool)));
        if (text != label) {
            free(text);
        }
    }
    free(names);
    if (b.failed) {
        free(b.data);
        return NULL;
    }
    *length = b.length;
    return b.data;
}

/* ---- routing (control_plane_response) ---- */

static void fixed(pamc_cp_response *out, int status, const char *content_type, const char *body)
{
    out->status = status;
    out->content_type = content_type;
    out->body = strdup(body);
    out->length = out->body != NULL ? strlen(body) : 0;
}

void pamc_cp_route(const char *method, const char *path, const pamc_cp_snapshot *snapshot, const uint8_t *digest,
                   const char *bearer, size_t bearer_length, pamc_cp_response *out)
{
    memset(out, 0, sizeof *out);
    if (digest != NULL && !pamc_admin_token_matches(digest, bearer, bearer_length)) {
        fixed(out, 401, "application/json", "{\"error\":\"Unauthorized\"}");
    } else if (strcmp(method, "GET") != 0) {
        fixed(out, 405, "application/json", "{\"error\":\"Method Not Allowed\"}");
    } else if (strcmp(path, "/live") == 0) {
        health_response(snapshot, snapshot->live, out);
    } else if (strcmp(path, "/startup") == 0) {
        health_response(snapshot, snapshot->live && snapshot->startup_complete, out);
    } else if (strcmp(path, "/ready") == 0) {
        health_response(snapshot, snapshot_ready(snapshot), out);
    } else if (strcmp(path, "/metrics") == 0) {
        out->status = 200;
        out->content_type = "text/plain; version=0.0.4";
        out->body = pamc_cp_metrics_text(snapshot, &out->length);
        if (out->body == NULL) {
            fixed(out, 503, "application/json", "{\"error\":\"Service Unavailable\"}");
        }
    } else if (strcmp(path, "/diagnostics") == 0) {
        cbuf b = {0};
        if (render_diagnostics(snapshot, &b)) {
            out->status = 200;
            out->content_type = "application/json";
            out->body = b.data;
            out->length = b.length;
        } else {
            free(b.data);
            fixed(out, 503, "application/json", "{\"resultCode\":2,\"schemaVersion\":1,\"surfaceCode\":1}");
        }
    } else {
        fixed(out, 404, "application/json", "{\"error\":\"Not Found\"}");
    }
}
