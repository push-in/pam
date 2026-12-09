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

/* Decimal digits of value at out (at most 20); returns their count. */
static size_t u64_text(char *out, uint64_t value)
{
    char digits[20];
    size_t n = 0;
    do {
        digits[sizeof digits - 1 - n++] = (char) ('0' + value % 10);
        value /= 10;
    } while (value != 0);
    memcpy(out, digits + sizeof digits - n, n);
    return n;
}

static size_t text_add(char *out, size_t at, const char *text, size_t length)
{
    memcpy(out + at, text, length);
    return at + length;
}

static void cb_u64(cbuf *b, uint64_t value)
{
    char digits[20];
    cb_add(b, digits, u64_text(digits, value));
}

/* A string literal, without strlen. */
#define CB_LIT(b, text) cb_add((b), (text), sizeof(text) - 1)

/* printf("%.6f") for the non-negative values of the metrics, without printf
 * when x * 1e6 is clearly away from a rounding tie (then the integer nearest
 * to it is the correctly rounded result, like Rust's {:.6}). */
static void cb_fixed6(cbuf *b, double x)
{
    double v = x * 1000000.0;
    if (x >= 0.0 && v < 1e12) {
        uint64_t n = (uint64_t) (v + 0.5);
        double d = v - (double) n;
        if (d < 0.499 && d > -0.499) {
            cb_u64(b, n / 1000000);
            char fraction[7];
            uint64_t f = n % 1000000;
            fraction[0] = '.';
            for (int i = 6; i >= 1; i--) {
                fraction[i] = (char) ('0' + f % 10);
                f /= 10;
            }
            cb_add(b, fraction, 7);
            return;
        }
    }
    cb_printf(b, "%.6f", x);
}

/* name value\n */
static void cb_line_u64(cbuf *b, const char *name, uint64_t value)
{
    cb_str(b, name);
    cb_add(b, " ", 1);
    cb_u64(b, value);
    cb_add(b, "\n", 1);
}

static void cb_line_f6(cbuf *b, const char *name, double value)
{
    cb_str(b, name);
    cb_add(b, " ", 1);
    cb_fixed6(b, value);
    cb_add(b, "\n", 1);
}

/* name{pool="label"} */
static void cb_pool_name(cbuf *b, const char *name, const char *label)
{
    cb_str(b, name);
    cb_add(b, "{pool=\"", 7);
    cb_str(b, label);
    cb_add(b, "\"} ", 3);
}

/* serde_json string escaping. */
static void cb_json_string(cbuf *b, const char *text)
{
    /* fast path: nothing to escape (pool names usually) */
    size_t plain = 0;
    while (text[plain] != '\0' && (unsigned char) text[plain] >= 0x20 && text[plain] != '"' && text[plain] != '\\') {
        plain++;
    }
    if (text[plain] == '\0') {
        cb_reserve(b, plain + 2);
        if (b->failed) {
            return;
        }
        b->data[b->length] = '"';
        memcpy(b->data + b->length + 1, text, plain);
        b->data[b->length + 1 + plain] = '"';
        b->length += plain + 2;
        b->data[b->length] = '\0';
        return;
    }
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
    /* hand-assembled (no printf): the probes hit this path on every request */
    cb_reserve(b, 160 + s->count * 96);
    if (healthy) {
        CB_LIT(b, "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":1,\"healthy\":true,\"generation\":");
    } else {
        CB_LIT(b, "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":2,\"healthy\":false,\"generation\":");
    }
    cb_u64(b, s->generation);
    CB_LIT(b, ",\"desiredWorkers\":");
    cb_u64(b, s->desired_workers);
    CB_LIT(b, ",\"readyWorkers\":");
    cb_u64(b, ready_count(s));
    CB_LIT(b, ",\"workers\":[");
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        if (i == 0) {
            CB_LIT(b, "{\"id\":");
        } else {
            CB_LIT(b, ",{\"id\":");
        }
        cb_u64(b, w->id);
        CB_LIT(b, ",\"generation\":");
        cb_u64(b, w->generation);
        CB_LIT(b, ",\"pid\":");
        cb_u64(b, w->pid);
        CB_LIT(b, ",\"pool\":");
        if (w->pool != NULL) {
            cb_json_string(b, w->pool);
        } else {
            CB_LIT(b, "null");
        }
        CB_LIT(b, ",\"state\":");
        cb_u64(b, w->state);
        CB_LIT(b, "}");
    }
    CB_LIT(b, "]}");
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
    /* hand-assembled (no printf), like the health bodies */
    cb_reserve(b, 160 + s->count * 256);
    CB_LIT(b, "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":1,\"generation\":");
    cb_u64(b, s->generation);
    CB_LIT(b, ",\"desiredWorkers\":");
    cb_u64(b, s->desired_workers);
    CB_LIT(b, ",\"readyWorkers\":");
    cb_u64(b, ready);
    CB_LIT(b, ",\"workers\":[");
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        uint64_t samples = m(w, CPM_LAG_SAMPLES);
        if (i == 0) {
            CB_LIT(b, "{\"workerId\":");
        } else {
            CB_LIT(b, ",{\"workerId\":");
        }
        cb_u64(b, w->id);
        CB_LIT(b, ",\"generation\":");
        cb_u64(b, w->generation);
        CB_LIT(b, ",\"pid\":");
        cb_u64(b, w->pid);
        CB_LIT(b, ",\"pool\":");
        cb_json_string(b, w->pool != NULL ? w->pool : "default");
        CB_LIT(b, ",\"lifecycleCode\":");
        cb_u64(b, w->state);
        if (worker_ready(w)) {
            CB_LIT(b, ",\"resultCode\":1,\"currentLagMicros\":");
        } else {
            CB_LIT(b, ",\"resultCode\":2,\"currentLagMicros\":");
        }
        cb_u64(b, m(w, CPM_LAG_US));
        CB_LIT(b, ",\"maxLagMicros\":");
        cb_u64(b, m(w, CPM_LAG_MAX_US));
        CB_LIT(b, ",\"averageLagMicros\":");
        cb_u64(b, samples == 0 ? 0 : m(w, CPM_LAG_TOTAL_US) / samples);
        CB_LIT(b, ",\"lagSampleCount\":");
        cb_u64(b, samples);
        CB_LIT(b, "}");
    }
    CB_LIT(b, "]}");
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

bool pamc_cp_deadline_exceeded(uint8_t state, uint64_t deadline_ms, uint64_t now_ms)
{
    return state == CP_BUSY && deadline_ms != 0 && now_ms >= deadline_ms;
}

char *pamc_cp_metrics_text(const pamc_cp_snapshot *s, size_t *length)
{
    cbuf b = {0};
    cb_reserve(&b, 6144 + s->count * 1024);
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
    cb_line_u64(&b, "pam_cluster_ready", snapshot_ready(s) ? 1 : 0);
    cb_line_u64(&b, "pam_cluster_workers", s->count);
    for (size_t i = 0; i < sizeof sums / sizeof sums[0]; i++) {
        cb_line_u64(&b, sums[i].name, sum_field(s, sums[i].field, NULL));
    }
    cb_line_f6(&b, "pam_event_loop_lag_seconds", (double) max_field(s, CPM_LAG_US, NULL) / 1000000.0);
    cb_line_f6(&b, "pam_event_loop_lag_max_seconds", (double) max_field(s, CPM_LAG_MAX_US, NULL) / 1000000.0);
    cb_line_f6(&b, "pam_event_loop_lag_average_seconds",
               lag_average(sum_field(s, CPM_LAG_TOTAL_US, NULL), sum_field(s, CPM_LAG_SAMPLES, NULL)) / 1000000.0);
    cb_line_u64(&b, "pam_process_resident_memory_bytes", sum_field(s, CPM_RSS, NULL));
    cb_line_u64(&b, "pam_php_memory_bytes", sum_field(s, CPM_PHP_MEMORY, NULL));
    cb_line_u64(&b, "pam_php_peak_memory_bytes", sum_field(s, CPM_PHP_PEAK, NULL));
    cb_line_u64(&b, "pam_php_fibers", sum_field(s, CPM_PHP_FIBERS, NULL));
    uint64_t cumulative = 0;
    for (int i = 0; i < 11; i++) {
        uint64_t bucket = 0;
        for (size_t w = 0; w < s->count; w++) {
            bucket += m(&s->workers[w], CPM_BUCKET0 + i); /* plain sum, like Rust's .sum() */
        }
        cumulative = sat_add(cumulative, bucket);
        cb_str(&b, "pam_http_request_duration_seconds_bucket{le=\"");
        cb_str(&b, DURATION_LABELS[i]);
        cb_add(&b, "\"} ", 3);
        cb_u64(&b, cumulative);
        cb_add(&b, "\n", 1);
    }
    cb_line_f6(&b, "pam_http_request_duration_seconds_sum", (double) sum_field(s, CPM_DURATION_US, NULL) / 1000000.0);
    cb_line_u64(&b, "pam_http_request_duration_seconds_count", sum_field(s, CPM_REQUESTS, NULL));
    for (size_t i = 0; i < s->count; i++) {
        const pamc_cp_record *w = &s->workers[i];
        const char *pool = w->pool != NULL ? w->pool : "default";
        /* {worker="1",generation="1",pid="1" */
        char ids[96];
        size_t ids_length = 0;
        ids_length = text_add(ids, ids_length, "{worker=\"", 9);
        ids_length += u64_text(ids + ids_length, w->id);
        ids_length = text_add(ids, ids_length, "\",generation=\"", 14);
        ids_length += u64_text(ids + ids_length, w->generation);
        ids_length = text_add(ids, ids_length, "\",pid=\"", 7);
        ids_length += u64_text(ids + ids_length, w->pid);
        ids_length = text_add(ids, ids_length, "\"", 1);
        cb_str(&b, "pam_cluster_worker_info");
        cb_add(&b, ids, ids_length);
        cb_add(&b, ",state=\"", 8);
        cb_u64(&b, w->state);
        cb_add(&b, "\",pool=\"", 8);
        cb_label(&b, pool);
        cb_str(&b, "\"} 1\n");
        char head[112];
        size_t head_length = text_add(head, text_add(head, 0, ids, ids_length), ",pool=\"", 7);
        head[head_length] = '\0';
        static const char *const lag_names[3] = {"pam_worker_event_loop_lag_seconds", "pam_worker_event_loop_lag_max_seconds",
                                                 "pam_worker_event_loop_lag_average_seconds"};
        double values[3] = {(double) m(w, CPM_LAG_US) / 1000000.0, (double) m(w, CPM_LAG_MAX_US) / 1000000.0,
                            lag_average(m(w, CPM_LAG_TOTAL_US), m(w, CPM_LAG_SAMPLES)) / 1000000.0};
        for (int k = 0; k < 3; k++) {
            cb_str(&b, lag_names[k]);
            cb_str(&b, head);
            cb_label(&b, pool);
            cb_add(&b, "\"} ", 3);
            cb_fixed6(&b, values[k]);
            cb_add(&b, "\n", 1);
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
        static const char *const counted[4] = {"pam_pool_workers", "pam_pool_http_requests_total", "pam_pool_http_errors_total",
                                               "pam_pool_http_active_requests"};
        const uint64_t counts[4] = {members, sum_field(s, CPM_REQUESTS, pool), sum_field(s, CPM_ERRORS, pool),
                                    sum_field(s, CPM_ACTIVE, pool)};
        for (int k = 0; k < 4; k++) {
            cb_pool_name(&b, counted[k], text);
            cb_u64(&b, counts[k]);
            cb_add(&b, "\n", 1);
        }
        static const char *const lags[3] = {"pam_pool_event_loop_lag_seconds", "pam_pool_event_loop_lag_max_seconds",
                                            "pam_pool_event_loop_lag_average_seconds"};
        const double lag_values[3] = {
            (double) max_field(s, CPM_LAG_US, pool) / 1000000.0, (double) max_field(s, CPM_LAG_MAX_US, pool) / 1000000.0,
            lag_average(sum_field(s, CPM_LAG_TOTAL_US, pool), sum_field(s, CPM_LAG_SAMPLES, pool)) / 1000000.0};
        for (int k = 0; k < 3; k++) {
            cb_pool_name(&b, lags[k], text);
            cb_fixed6(&b, lag_values[k]);
            cb_add(&b, "\n", 1);
        }
        cb_pool_name(&b, "pam_pool_process_resident_memory_bytes", text);
        cb_u64(&b, sum_field(s, CPM_RSS, pool));
        cb_str(&b, "\npam_pool_php_memory_bytes{pool=\"");
        cb_str(&b, text);
        cb_add(&b, "\"} ", 3);
        cb_u64(&b, sum_field(s, CPM_PHP_MEMORY, pool));
        cb_add(&b, "\n", 1);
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
