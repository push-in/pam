/*
 * The edge module's hooks (hooks.h): what the Rust server did around PHP in
 * http_dispatch / serve_through_page_cache / RequestTelemetry::finish.
 *
 * Request flow (before_dispatch, in Rust's order):
 *   metrics endpoint -> client address -> rate limit -> CORS preflight ->
 *   invalidation log -> purge endpoint -> page cache (hit / stale / miss)
 * Response flow (after_response + response_head): page cache store, cache
 * status, telemetry and CORS headers, metrics, access log, OTLP span.
 *
 * Per-request state lives in pamc_request_input::hook_words (no allocation):
 *   word 0: flags (low 16 bits) | request number (high 48 bits)
 *   word 1: page cache epoch when the request reached PHP
 * When every feature is off the cost is a few compares and counter updates.
 */
#define _GNU_SOURCE
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

#include "decimal.h"
#include "edge.h"
#include "hooks.h"
#include "jsondom.h"
#include "log_line.h"
#include "loop.h"
#include "traceparent.h"

enum {
    F_LABEL_BYPASS = 1u << 0, /* add X-Pam-Cache: BYPASS */
    F_LABEL_MISS = 1u << 1,   /* add X-Pam-Cache: MISS */
    F_STORE = 1u << 2,        /* the response may be stored */
    F_ANSWERED = 1u << 3,     /* answered here (hit, metrics, 429, preflight, purge) */
    F_NO_CORS = 1u << 4,      /* metrics and 429 carry no CORS headers */
    F_COLLAPSE = 1u << 5,     /* a miss that may wait on another request for its URL */
    F_LEADER = 1u << 6,       /* the miss other misses of its URL wait on */
};

edge_cache *edge_worker_cache;

static edge_key request_key;
static pamc_header_view *out_views;
static size_t out_capacity;
static pamc_response_head out_head;
static char out_request_id[132];
static char out_server_timing[48];
static char out_age[24];
/* after_response -> response_head hand-over for the same request */
static const pamc_request_input *after_input;
static size_t after_body_length;
static edge_entry *pending_entry;

/* ---- small helpers ---- */

static edge_headers request_headers(const pamc_request_input *in)
{
    return (edge_headers) {in->headers, in->header_count};
}

static uint64_t flags_of(const pamc_request_input *in)
{
    return in->hook_words[0] & 0xffffu;
}

typedef struct target_parts {
    const char *authority;
    size_t authority_length;
    const char *path;
    size_t path_length;
    const char *query;
    size_t query_length;
    bool has_query;
} target_parts;

static void split_target(const pamc_request_input *in, target_parts *t)
{
    const char *target = in->target;
    size_t length = in->target_length;
    memset(t, 0, sizeof *t);
    if (length > 0 && target[0] != '/' && target[0] != '*') {
        const char *scheme = memmem(target, length, "://", 3);
        if (scheme != NULL) {
            const char *authority = scheme + 3;
            size_t rest = length - (size_t) (authority - target);
            size_t authority_length = strcspn(authority, "/?");
            if (authority_length > rest) {
                authority_length = rest;
            }
            t->authority = authority;
            t->authority_length = authority_length;
            target = authority + authority_length;
            length = rest - authority_length;
        }
    }
    const char *question = memchr(target, '?', length);
    t->path = target;
    t->path_length = question != NULL ? (size_t) (question - target) : length;
    if (t->path_length == 0) {
        t->path = "/";
        t->path_length = 1;
    }
    if (question != NULL) {
        t->has_query = true;
        t->query = question + 1;
        t->query_length = length - (size_t) (question - target) - 1;
    }
}

static bool path_is(const target_parts *t, const char *path, size_t length)
{
    return path != NULL && t->path_length == length && memcmp(t->path, path, length) == 0;
}

static bool reserve_views(size_t count)
{
    if (count <= out_capacity) {
        return true;
    }
    size_t capacity = count < 32 ? 32 : count * 2;
    pamc_header_view *grown = realloc(out_views, capacity * sizeof *grown);
    if (grown == NULL) {
        return false;
    }
    out_views = grown;
    out_capacity = capacity;
    return true;
}

static bool valid_request_id(const char *value, size_t length)
{
    if (length == 0 || length > 128) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        char c = value[i];
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '-' || c == '_' || c == '.'
              || c == ':')) {
            return false;
        }
    }
    return true;
}

/* Identity of a request answered here (PHP requests get it from request.c). */
static void edge_identity(pamc_request_input *in)
{
    const pamc_header_view *id = edge_header_first(&(edge_headers) {in->headers, in->header_count}, "x-request-id");
    if (id != NULL && valid_request_id(id->value, id->value_length)) {
        memcpy(in->request_id, id->value, id->value_length);
        in->request_id[id->value_length] = '\0';
    } else {
        pamc_request_new_id(in->request_id, sizeof in->request_id);
    }
    const pamc_header_view *incoming = edge_header_first(&(edge_headers) {in->headers, in->header_count}, "traceparent");
    pamc_traceparent_make(in->traceparent, sizeof in->traceparent, incoming != NULL ? incoming->value : NULL,
                          incoming != NULL ? incoming->value_length : 0);
}

/* Answers with a complete response built here. `owned` (malloc) is handed over. */
static void answer(pamc_request_input *in, const pamc_responder *responder, void *transport, int status,
                   const pamc_header_view *headers, size_t header_count, char *owned, const char *body, size_t body_length,
                   unsigned flags)
{
    in->hook_words[0] |= F_ANSWERED | flags;
    edge_identity(in);
    edge_stats.edge_active++;
    pamc_response_head head = {.status = status, .headers = headers, .header_count = header_count};
    struct iovec part = {(void *) body, body_length};
    responder->respond(transport, &head, &part, body_length > 0 ? 1 : 0, body_length, owned);
}

static void answer_json_error(pamc_request_input *in, const pamc_responder *responder, void *transport, int status,
                              const char *reason, const char *message, const pamc_header_view *extra, unsigned flags)
{
    edge_buf body = {0};
    edge_buf_str(&body, "{\"error\":");
    edge_buf_json_string(&body, reason, strlen(reason));
    edge_buf_str(&body, ",\"message\":");
    edge_buf_json_string(&body, message, strlen(message));
    edge_buf_char(&body, '}');
    if (body.failed) {
        edge_buf_free(&body);
        in->hook_words[0] |= F_ANSWERED | flags;
        edge_identity(in);
        edge_stats.edge_active++;
        responder->fail(transport, 503, "server is out of memory");
        return;
    }
    pamc_header_view headers[2] = {{"content-type", 12, "application/json; charset=utf-8", 31}};
    size_t count = 1;
    if (extra != NULL) {
        headers[count++] = *extra;
    }
    answer(in, responder, transport, status, headers, count, body.data, body.data, body.length, flags);
}

/* ---- metrics endpoint ---- */

static bool loopback(const char *address)
{
    return strncmp(address, "127.", 4) == 0 || strcmp(address, "::1") == 0 || strncmp(address, "::ffff:127.", 11) == 0;
}

static bool metrics_allowed(const pamc_request_input *in)
{
    edge_headers headers = request_headers(in);
    if (edge_cfg.metrics_token != NULL) {
        const pamc_header_view *authorization = edge_header_first(&headers, "authorization");
        return authorization != NULL && authorization->value_length >= 7 && memcmp(authorization->value, "Bearer ", 7) == 0
            && edge_value_visible(authorization->value, authorization->value_length)
            && edge_secret_equal(edge_cfg.metrics_token, strlen(edge_cfg.metrics_token), authorization->value + 7,
                                 authorization->value_length - 7);
    }
    if (edge_cfg.metrics_public) {
        return true;
    }
    if (edge_header_has(&headers, "x-forwarded-for") || edge_header_has(&headers, "forwarded")
        || edge_header_has(&headers, "x-real-ip")) {
        return false;
    }
    return loopback(in->remote_address);
}

static size_t revalidations_in_flight;

static void answer_metrics(pamc_request_input *in, const pamc_responder *responder, void *transport)
{
    long active = (long) pamc_request_live() - (long) revalidations_in_flight + edge_stats.edge_active + 1;
    size_t length = 0;
    char *body = edge_metrics_render(&length, active);
    if (body == NULL) {
        in->hook_words[0] |= F_ANSWERED | F_NO_CORS;
        edge_identity(in);
        edge_stats.edge_active++;
        responder->fail(transport, 503, "server is out of memory");
        return;
    }
    static const pamc_header_view headers[] = {{"content-type", 12, "text/plain; version=0.0.4; charset=utf-8", 40}};
    answer(in, responder, transport, 200, headers, 1, body, body, length, F_NO_CORS);
}

/* ---- purge endpoint ---- */

static bool purge_strings(const jnode *root, const char *name, edge_purge *purges, size_t *count, bool tags, bool *valid)
{
    const jnode *node = jobj_get(root, name);
    if (node == NULL) {
        return true;
    }
    const edge_strings *ignored = &edge_cfg.cache.requests.ignored_query_params;
    const jnode *items = node->type == J_ARRAY ? node->first : node;
    if (node->type != J_ARRAY && node->type != J_STRING) {
        return false;
    }
    for (const jnode *item = items; item != NULL; item = node->type == J_ARRAY ? item->next : NULL) {
        if (item->type != J_STRING) {
            return false;
        }
    }
    for (const jnode *item = items; item != NULL; item = node->type == J_ARRAY ? item->next : NULL) {
        if (*count >= 1025) {
            *count = 1025;
            return true;
        }
        edge_purge *purge = &purges[*count];
        if (tags) {
            if (edge_valid_tag(item->string, item->length)) {
                memset(purge, 0, sizeof *purge);
                purge->kind = EDGE_PURGE_TAG;
                purge->tag = edge_strndup(item->string, item->length);
                if (purge->tag == NULL) {
                    *valid = false;
                } else {
                    (*count)++;
                }
            } else {
                *valid = false;
            }
        } else if (edge_url_pattern_parse(item->string, item->length, ignored, purge)) {
            (*count)++;
        } else {
            *valid = false;
        }
    }
    return true;
}

static void answer_purge(pamc_request_input *in, const pamc_responder *responder, void *transport)
{
    if (!(in->method_length == 4 && memcmp(in->method, "POST", 4) == 0)) {
        answer_json_error(in, responder, transport, 405, "Method Not Allowed", "cache purge requires POST", NULL, 0);
        return;
    }
    edge_headers headers = request_headers(in);
    const pamc_header_view *authorization = edge_header_first(&headers, "authorization");
    if (authorization == NULL || !edge_value_visible(authorization->value, authorization->value_length)
        || authorization->value_length < 7 || memcmp(authorization->value, "Bearer ", 7) != 0
        || !edge_secret_equal(edge_cfg.purge_secret, strlen(edge_cfg.purge_secret), authorization->value + 7,
                              authorization->value_length - 7)) {
        answer_json_error(in, responder, transport, 401, "Unauthorized", "invalid cache purge credentials", NULL, 0);
        return;
    }
    jdoc doc;
    if (!jdoc_parse(&doc, in->body != NULL ? in->body : "", in->body_length) || doc.root == NULL) {
        answer_json_error(in, responder, transport, 400, "Bad Request", "invalid purge JSON payload", NULL, 0);
        return;
    }
    edge_purge *purges = calloc(1026, sizeof *purges);
    size_t count = 0;
    bool valid = purges != NULL && doc.root->type == J_OBJECT;
    if (valid) {
        const jnode *all = jobj_get(doc.root, "all");
        if (all != NULL && all->type == J_TRUE) {
            purges[count++].kind = EDGE_PURGE_ALL;
        }
        if (!purge_strings(doc.root, "tag", purges, &count, true, &valid)
            || !purge_strings(doc.root, "tags", purges, &count, true, &valid)
            || !purge_strings(doc.root, "url", purges, &count, false, &valid)
            || !purge_strings(doc.root, "urls", purges, &count, false, &valid)) {
            valid = false;
        }
    }
    jdoc_free(&doc);
    if (!valid || count == 0 || count > 1024) {
        for (size_t i = 0; purges != NULL && i < count && i < 1026; i++) {
            edge_purge_clear(&purges[i]);
        }
        free(purges);
        answer_json_error(in, responder, transport, 400, "Bad Request",
                          "provide all=true, valid cache tags (tag/tags) or URLs (url/urls)", NULL, 0);
        return;
    }
    long long purged = edge_cache_purge_everywhere(edge_worker_cache, purges, count);
    for (size_t i = 0; i < count; i++) {
        edge_purge_clear(&purges[i]);
    }
    free(purges);
    if (purged < 0) {
        pamc_log_line("error", "runtime_internal_error", NULL, 0, "cannot publish cache invalidation");
        answer_json_error(in, responder, transport, 500, "Internal Server Error",
                          "The request failed. Use the request ID to inspect server logs.", NULL, 0);
        return;
    }
    char *body = malloc(48);
    if (body == NULL) {
        answer_json_error(in, responder, transport, 503, "Service Unavailable", "server is out of memory", NULL, 0);
        return;
    }
    int length = snprintf(body, 48, "{\"purged\":%lld}", purged);
    static const pamc_header_view purge_headers[] = {
        {"content-type", 12, "application/json; charset=utf-8", 31},
        {"cache-control", 13, "no-store", 8},
    };
    answer(in, responder, transport, 200, purge_headers, 2, body, body, (size_t) length, 0);
}

/* Called by PHP's pam_cache_purge() (loop thread, during PHP execution). */
static int64_t native_purge(const char *lines, size_t length)
{
    if (lines == NULL) {
        return -2;
    }
    if (edge_worker_cache == NULL) {
        return -1;
    }
    size_t capacity = 16, count = 0;
    edge_purge *purges = calloc(capacity, sizeof *purges);
    if (purges == NULL) {
        return -2;
    }
    const char *at = lines, *end = lines + length;
    int64_t result = 0;
    while (at < end && result == 0) {
        const char *newline = memchr(at, '\n', (size_t) (end - at));
        const char *stop = newline != NULL ? newline : end;
        const char *line = at;
        size_t line_length = (size_t) (stop - at);
        if (line_length > 0 && line[line_length - 1] == '\r') {
            line_length--;
        }
        const char *trimmed = line;
        size_t trimmed_length = line_length;
        edge_trim(&trimmed, &trimmed_length);
        if (trimmed_length > 0) {
            if (count == capacity) {
                edge_purge *grown = realloc(purges, capacity * 2 * sizeof *grown);
                if (grown == NULL) {
                    result = -2;
                    break;
                }
                purges = grown;
                capacity *= 2;
            }
            if (!edge_purge_parse_line(line, line_length, &edge_cfg.cache.requests.ignored_query_params, &purges[count])) {
                result = -2;
                break;
            }
            count++;
        }
        at = stop + 1;
    }
    if (result == 0) {
        long long purged = edge_cache_purge_everywhere(edge_worker_cache, purges, count);
        result = purged < 0 ? -3 : (int64_t) purged;
    }
    for (size_t i = 0; i < count; i++) {
        edge_purge_clear(&purges[i]);
    }
    free(purges);
    return result;
}

/* ---- stale-while-revalidate: background PHP fetch ---- */

#define MAX_REVALIDATIONS 64

typedef struct revalidation {
    struct revalidation *next;
    pamc_request_input input;
    pamc_header_view *headers;
    char *storage;
    edge_key key;
    uint64_t epoch;
} revalidation;

static revalidation *revalidating;

static void revalidation_free(revalidation *rv)
{
    for (revalidation **slot = &revalidating; *slot != NULL; slot = &(*slot)->next) {
        if (*slot == rv) {
            *slot = rv->next;
            revalidations_in_flight--;
            break;
        }
    }
    edge_buf_free(&rv->key.storage);
    free(rv->headers);
    free(rv->storage);
    free(rv);
}

static void revalidation_respond(void *transport, const pamc_response_head *head, const struct iovec *parts, int part_count,
                                 size_t body_length, char *owned)
{
    revalidation *rv = transport;
    edge_cache *cache = edge_worker_cache;
    if (cache != NULL) {
        edge_headers response = {head->headers, head->header_count};
        edge_headers request = {rv->headers, rv->input.header_count};
        char (*tags)[EDGE_MAX_TAG_BYTES + 1] = malloc(EDGE_MAX_TAGS * sizeof *tags);
        size_t tag_count = 0;
        if (tags != NULL) {
            edge_cache_collect_tags(cache, &response, tags, &tag_count);
            uint64_t ttl = 0, stale = 0;
            if (edge_cache_store_policy(cache, &rv->key, head->status, &response, &ttl, &stale) == EDGE_STORABLE) {
                edge_cache_store(cache, &rv->key, &request, head->status, &response, parts, part_count, body_length, ttl,
                                 stale, tags, tag_count, rv->epoch, pamc_now_ms());
            } else if (head->status != 304 && !(head->status >= 500 && head->status < 600)) {
                /* a failed revalidation keeps the stale copy; anything else uncacheable evicts it */
                edge_cache_reject(cache, &rv->key, &request);
                edge_cache_remember_uncacheable(cache, &rv->key, pamc_now_ms());
            }
            free(tags);
        }
    }
    free(owned);
    revalidation_free(rv);
}

static bool revalidation_stream_start(void *transport, const pamc_response_head *head)
{
    (void) transport;
    (void) head;
    return false; /* streamed responses are never cached */
}

static bool revalidation_stream_data(void *transport, char *owned, size_t length)
{
    (void) transport;
    (void) length;
    free(owned);
    return false;
}

static void revalidation_stream_end(void *transport)
{
    revalidation_free(transport);
}

static void revalidation_fail(void *transport, int status, const char *message)
{
    (void) status;
    (void) message;
    revalidation_free(transport);
}

static const pamc_responder revalidation_responder = {
    .respond = revalidation_respond,
    .stream_start = revalidation_stream_start,
    .stream_data = revalidation_stream_data,
    .stream_end = revalidation_stream_end,
    .fail = revalidation_fail,
};

static void revalidation_start(void *data)
{
    revalidation *rv = data;
    rv->epoch = edge_worker_cache != NULL ? edge_cache_epoch(edge_worker_cache) : 0;
    pamc_request *ignored = NULL;
    pamc_request_dispatch(&rv->input, &revalidation_responder, rv, &ignored);
}

static bool is_conditional(const pamc_header_view *h)
{
    return edge_name_is(h->name, h->name_length, "if-none-match") || edge_name_is(h->name, h->name_length, "if-modified-since")
        || edge_name_is(h->name, h->name_length, "if-match") || edge_name_is(h->name, h->name_length, "if-unmodified-since");
}

static void revalidate(const pamc_request_input *in, const edge_key *key)
{
    for (revalidation *rv = revalidating; rv != NULL; rv = rv->next) {
        if (rv->key.hash == key->hash && rv->key.primary_length == key->primary_length
            && memcmp(edge_key_primary(&rv->key), edge_key_primary(key), key->primary_length) == 0) {
            return; /* one revalidation per URL */
        }
    }
    if (revalidations_in_flight >= MAX_REVALIDATIONS) {
        return;
    }
    size_t bytes = in->target_length + strlen(in->remote_address) + strlen(in->scheme) + strlen(in->protocol_version) + 8;
    size_t kept = 0;
    for (size_t i = 0; i < in->header_count; i++) {
        if (!is_conditional(&in->headers[i])) {
            bytes += in->headers[i].name_length + in->headers[i].value_length + 2;
            kept++;
        }
    }
    revalidation *rv = calloc(1, sizeof *rv);
    if (rv == NULL) {
        return;
    }
    rv->headers = malloc((kept > 0 ? kept : 1) * sizeof *rv->headers);
    rv->storage = malloc(bytes);
    edge_buf_put(&rv->key.storage, key->storage.data, key->storage.length);
    if (rv->headers == NULL || rv->storage == NULL || rv->key.storage.failed) {
        edge_buf_free(&rv->key.storage);
        free(rv->headers);
        free(rv->storage);
        free(rv);
        return;
    }
    edge_buf storage = rv->key.storage;
    rv->key = *key;
    rv->key.storage = storage;
    char *p = rv->storage;
#define COPY(dst, src, len) do { memcpy(p, (src), (len)); p[(len)] = '\0'; (dst) = p; p += (len) + 1; } while (0)
    const char *target, *remote, *scheme, *version;
    COPY(target, in->target, in->target_length);
    COPY(remote, in->remote_address, strlen(in->remote_address));
    COPY(scheme, in->scheme, strlen(in->scheme));
    COPY(version, in->protocol_version, strlen(in->protocol_version));
    size_t count = 0;
    for (size_t i = 0; i < in->header_count; i++) {
        const pamc_header_view *h = &in->headers[i];
        if (is_conditional(h)) {
            continue;
        }
        const char *name, *value;
        COPY(name, h->name, h->name_length);
        COPY(value, h->value, h->value_length);
        rv->headers[count++] = (pamc_header_view) {name, h->name_length, value, h->value_length};
    }
#undef COPY
    rv->input.method = "GET";
    rv->input.method_length = 3;
    rv->input.target = target;
    rv->input.target_length = in->target_length;
    rv->input.headers = rv->headers;
    rv->input.header_count = count;
    rv->input.body = "";
    rv->input.body_length = 0;
    rv->input.protocol_version = version;
    rv->input.scheme = scheme;
    rv->input.remote_address = remote;
    rv->input.remote_port = in->remote_port;
    if (!pamc_defer(revalidation_start, rv)) {
        edge_buf_free(&rv->key.storage);
        free(rv->headers);
        free(rv->storage);
        free(rv);
        return;
    }
    rv->next = revalidating;
    revalidating = rv;
    revalidations_in_flight++;
    edge_cache_counters(edge_worker_cache)->revalidations++;
}

/* ---- page cache ---- */

static bool compute_key(const pamc_request_input *in, edge_key *key)
{
    target_parts t;
    split_target(in, &t);
    edge_headers headers = request_headers(in);
    return edge_request_key(&edge_cfg.cache.requests, in->method, in->method_length, in->scheme, t.authority,
                            t.authority_length, t.path, t.path_length, t.query, t.query_length, t.has_query, &headers, key)
        == EDGE_KEY_OK;
}

static void release_entry(void *entry)
{
    edge_entry_release(entry);
}

static void answer_entry(pamc_request_input *in, const pamc_responder *responder, void *transport, edge_entry *entry,
                         const char *label)
{
    edge_headers headers = request_headers(in);
    edge_rendered rendered;
    if (!edge_cache_render(edge_worker_cache, entry, label, &headers, pamc_now_ms(), &rendered)) {
        in->hook_words[0] |= F_ANSWERED;
        edge_identity(in);
        edge_stats.edge_active++;
        responder->fail(transport, 503, "server is out of memory");
        return;
    }
    char *owned = NULL;
    if (rendered.body_length > 0) {
        /* the transport writes the entry's own bytes: a reference keeps them
         * alive (an eviction meanwhile only unlinks the entry), and the
         * transport's pamc_body_free() drops it once they are written */
        owned = pamc_body_borrow(release_entry, entry);
        if (owned != NULL) {
            edge_entry_retain(entry);
            answer(in, responder, transport, rendered.status, rendered.headers, rendered.header_count, owned,
                   rendered.body, rendered.body_length, 0);
            return;
        }
        owned = malloc(rendered.body_length); /* every token in use: a copy, as before */
        if (owned == NULL) {
            in->hook_words[0] |= F_ANSWERED;
            edge_identity(in);
            edge_stats.edge_active++;
            responder->fail(transport, 503, "server is out of memory");
            return;
        }
        memcpy(owned, rendered.body, rendered.body_length);
    }
    answer(in, responder, transport, rendered.status, rendered.headers, rendered.header_count, owned, owned,
           rendered.body_length, 0);
}

/* ---- request coalescing (Rust's begin_flight) ----
 *
 * Concurrent anonymous misses of one URL collapse into a single PHP call: the
 * first (the leader) runs PHP; the others are held by the request layer
 * (hooks.h hold) until the leader ends, then served from the cache, or sent to
 * PHP concurrently when the leader's answer was not stored. A URL that
 * answered uncacheable stops collapsing for a while (hit-for-miss).
 */

typedef struct flight_waiter {
    struct flight_waiter *next;
    struct flight *flight;
    pamc_request *request;
} flight_waiter;

typedef struct flight {
    struct flight *next;
    uint64_t hash;
    size_t primary_length;
    char *primary;
    const pamc_request_input *leader_input;
    pamc_request *leader; /* NULL once landed */
    flight_waiter *waiters;
    flight_waiter **tail;
} flight;

static flight *flights;
/* The miss before_dispatch just let through; request_key still holds its key. */
static const pamc_request_input *collapse_input;

static flight *flight_find(const edge_key *key)
{
    for (flight *f = flights; f != NULL; f = f->next) {
        if (f->hash == key->hash && f->primary_length == key->primary_length
            && memcmp(f->primary, edge_key_primary(key), key->primary_length) == 0) {
            return f;
        }
    }
    return NULL;
}

static void waiter_gone(void *data)
{
    flight_waiter *w = data;
    flight *f = w->flight;
    for (flight_waiter **slot = &f->waiters; *slot != NULL; slot = &(*slot)->next) {
        if (*slot == w) {
            *slot = w->next;
            if (f->tail == &w->next) {
                f->tail = slot;
            }
            break;
        }
    }
    free(w);
}

/* A held miss: served from the cache when the leader filled it, else by PHP. */
static void release_waiter(pamc_request *request)
{
    pamc_request_input *in = (pamc_request_input *) pamc_request_held_input(request);
    edge_cache *cache = edge_worker_cache;
    if (in == NULL) {
        return;
    }
    if (cache != NULL && compute_key(in, &request_key)) {
        edge_headers headers = request_headers(in);
        edge_entry *entry = NULL;
        edge_hit hit = edge_cache_lookup(cache, &request_key, &headers, pamc_now_ms(), &entry);
        const pamc_responder *responder;
        void *transport;
        if (hit != EDGE_MISS && pamc_request_take_held(request, &responder, &transport)) {
            edge_cache_stats *counters = edge_cache_counters(cache);
            if (hit == EDGE_HIT_FRESH) {
                counters->hits++;
            } else {
                counters->stale++;
            }
            in->hook_words[0] &= ~(uint64_t) (F_STORE | F_LABEL_MISS);
            answer_entry(in, responder, transport, entry, hit == EDGE_HIT_FRESH ? "HIT" : "STALE");
            return;
        }
        in->hook_words[1] = edge_cache_epoch(cache);
    }
    pamc_request_run_held(request);
}

static void flight_free(flight *f)
{
    free(f->primary);
    free(f);
}

static void flight_release(void *data)
{
    flight *f = data;
    flight_waiter *w;
    while ((w = f->waiters) != NULL) {
        f->waiters = w->next;
        pamc_request *request = w->request;
        free(w);
        pamc_request_on_end(request, NULL, NULL);
        release_waiter(request);
    }
    flight_free(f);
}

/* The leader ended (or its answer cannot be stored): release the waiters on
 * the next loop iteration, once the leader's response is in the cache. */
static void flight_land(flight *f)
{
    for (flight **slot = &flights; *slot != NULL; slot = &(*slot)->next) {
        if (*slot == f) {
            *slot = f->next;
            break;
        }
    }
    if (f->leader != NULL) {
        pamc_request_on_end(f->leader, NULL, NULL);
        f->leader = NULL;
    }
    if (f->waiters == NULL) {
        flight_free(f);
        return;
    }
    if (!pamc_defer(flight_release, f)) {
        flight_waiter *w;
        while ((w = f->waiters) != NULL) {
            f->waiters = w->next;
            const pamc_responder *responder;
            void *transport;
            pamc_request_on_end(w->request, NULL, NULL);
            if (pamc_request_take_held(w->request, &responder, &transport)) {
                responder->fail(transport, 503, "server is out of memory");
            }
            free(w);
        }
        flight_free(f);
    }
}

static void leader_ended(void *data)
{
    flight *f = data;
    f->leader = NULL; /* its callback already ran */
    flight_land(f);
}

static bool edge_hold(const pamc_request_input *input, pamc_request *request)
{
    pamc_request_input *in = (pamc_request_input *) input;
    if (in != collapse_input || !(flags_of(in) & F_COLLAPSE) || edge_worker_cache == NULL) {
        return false;
    }
    collapse_input = NULL;
    flight *f = flight_find(&request_key);
    if (f != NULL) {
        flight_waiter *w = malloc(sizeof *w);
        if (w == NULL) {
            return false;
        }
        w->next = NULL;
        w->flight = f;
        w->request = request;
        *f->tail = w;
        f->tail = &w->next;
        edge_cache_counters(edge_worker_cache)->collapsed++;
        pamc_request_on_end(request, waiter_gone, w);
        return true;
    }
    f = calloc(1, sizeof *f);
    char *primary = f != NULL ? malloc(request_key.primary_length + 1) : NULL;
    if (primary == NULL) {
        free(f);
        return false;
    }
    memcpy(primary, edge_key_primary(&request_key), request_key.primary_length);
    primary[request_key.primary_length] = '\0';
    f->primary = primary;
    f->primary_length = request_key.primary_length;
    f->hash = request_key.hash;
    f->leader = request;
    f->leader_input = in;
    f->tail = &f->waiters;
    f->next = flights;
    flights = f;
    in->hook_words[0] |= F_LEADER;
    pamc_request_on_end(request, leader_ended, f);
    return false;
}

/* A leader started streaming: streamed responses are never stored. */
static void leader_streams(const pamc_request_input *in)
{
    for (flight *f = flights; f != NULL; f = f->next) {
        if (f->leader_input == in && f->leader != NULL) {
            if (edge_worker_cache != NULL && compute_key(in, &request_key)) {
                edge_cache_remember_uncacheable(edge_worker_cache, &request_key, pamc_now_ms());
            }
            flight_land(f);
            return;
        }
    }
}

/* ---- hooks ---- */

static bool edge_before_dispatch(const pamc_request_input *input, const pamc_responder *responder, void *transport)
{
    /* the transport's input is mutable: hook_words and client_address are module scratch (hooks.h) */
    pamc_request_input *in = (pamc_request_input *) input;
    collapse_input = NULL;
    uint64_t number = ++edge_stats.requests;
    edge_stats.request_bytes += in->body_length;
    in->hook_words[0] = number << 16;
    target_parts t;
    split_target(in, &t);

    if (path_is(&t, edge_cfg.metrics_path, edge_cfg.metrics_path_length) && metrics_allowed(in)) {
        answer_metrics(in, responder, transport);
        return true;
    }
    edge_headers headers = request_headers(in);
    if (edge_cfg.proxies.count > 0 || strncmp(in->remote_address, "::ffff:", 7) == 0) {
        edge_client_address(&edge_cfg.proxies, in->remote_address, &headers, in->client_address, sizeof in->client_address);
        in->remote_address = in->client_address;
    }
    if (edge_cfg.rate_limit_per_second > 0) {
        char key[48];
        edge_rate_limit_key(in->remote_address, edge_cfg.rate_limit_ipv6_prefix, key, sizeof key);
        if (edge_rate_limited(key, edge_cfg.rate_limit_per_second, edge_monotonic_us())) {
            static const pamc_header_view retry = {"retry-after", 11, "1", 1};
            answer_json_error(in, responder, transport, 429, "Too Many Requests", "rate limit exceeded", &retry, F_NO_CORS);
            return true;
        }
    }
    /* The transport answers a CORS preflight only with the runtime CORS policy
     * (corsOrigins); otherwise the preflight reaches the application, whose own
     * CORS middleware decides the methods, headers, credentials and max age. */
    if (edge_cfg.cors_origins.count > 0 && in->method_length == 7 && memcmp(in->method, "OPTIONS", 7) == 0
        && edge_header_has(&headers, "origin") && edge_header_has(&headers, "access-control-request-method")) {
        answer(in, responder, transport, 204, NULL, 0, NULL, NULL, 0, 0);
        return true;
    }
    edge_cache *cache = edge_worker_cache;
    if (cache == NULL) {
        return false;
    }
    if (edge_cfg.cache.invalidation_log != NULL && edge_cfg.cache_enabled) {
        edge_cache_synchronize(cache, false, pamc_now_ms());
    }
    if (edge_cfg.purge_path != NULL && path_is(&t, edge_cfg.purge_path, edge_cfg.purge_path_length)) {
        answer_purge(in, responder, transport);
        return true;
    }
    if (!edge_cfg.cache_enabled) {
        return false;
    }
    if (edge_cache_request_key(cache, in->method, in->method_length, in->scheme, t.authority, t.authority_length, t.path,
                               t.path_length, t.query, t.query_length, t.has_query, &headers, &request_key)
        != EDGE_KEY_OK) {
        in->hook_words[0] |= F_LABEL_BYPASS;
        return false;
    }
    edge_cache_stats *counters = edge_cache_counters(cache);
    if (!request_key.refresh) {
        edge_entry *entry = NULL;
        switch (edge_cache_lookup(cache, &request_key, &headers, pamc_now_ms(), &entry)) {
        case EDGE_HIT_FRESH:
            counters->hits++;
            answer_entry(in, responder, transport, entry, "HIT");
            return true;
        case EDGE_HIT_STALE:
            counters->stale++;
            revalidate(in, &request_key);
            answer_entry(in, responder, transport, entry, "STALE");
            return true;
        case EDGE_MISS:
            break;
        }
    }
    counters->misses++;
    in->hook_words[0] |= F_LABEL_MISS | (request_key.head ? 0 : F_STORE);
    in->hook_words[1] = edge_cache_epoch(cache);
    /* HEAD misses go to PHP as HEAD and are never stored: they never wait */
    if (!request_key.head && !request_key.refresh && !edge_cache_recently_uncacheable(cache, &request_key, pamc_now_ms())) {
        in->hook_words[0] |= F_COLLAPSE;
        collapse_input = in;
    }
    return false;
}

static void edge_after_response(const pamc_request_input *in, const pamc_response_head *head, const struct iovec *parts,
                              int part_count, size_t body_length, uint64_t duration_us)
{
    (void) duration_us;
    after_input = in;
    after_body_length = body_length;
    if (pending_entry != NULL) {
        edge_entry_release(pending_entry);
        pending_entry = NULL;
    }
    if (!(flags_of(in) & F_STORE) || edge_worker_cache == NULL || !compute_key(in, &request_key)) {
        return;
    }
    edge_cache *cache = edge_worker_cache;
    edge_headers response = {head->headers, head->header_count};
    edge_headers request = request_headers(in);
    uint64_t ttl = 0, stale = 0;
    if (edge_cache_store_policy(cache, &request_key, head->status, &response, &ttl, &stale) != EDGE_STORABLE) {
        if (head->status != 304) {
            edge_cache_reject(cache, &request_key, &request);
            edge_cache_remember_uncacheable(cache, &request_key, pamc_now_ms());
        }
        return;
    }
    char tags[EDGE_MAX_TAGS][EDGE_MAX_TAG_BYTES + 1];
    size_t tag_count = 0;
    edge_cache_collect_tags(cache, &response, tags, &tag_count);
    edge_entry *entry = edge_cache_store(cache, &request_key, &request, head->status, &response, parts, part_count,
                                         body_length, ttl, stale, tags, tag_count, in->hook_words[1], pamc_now_ms());
    if (entry != NULL) {
        /* the response is the stored representation (ETag, Age, 304...) */
        edge_entry_retain(entry);
        pending_entry = entry;
    }
}

static bool stripped_header(const pamc_header_view *h)
{
    if (h->name_length == 20 && edge_name_is(h->name, h->name_length, "x-pam-route-template")) {
        return true;
    }
    return edge_worker_cache != NULL ? edge_cache_is_tag_header(edge_worker_cache, h->name, h->name_length)
                                     : edge_name_is(h->name, h->name_length, "x-pam-cache-tags")
                                           || edge_name_is(h->name, h->name_length, "pam-cache-tags");
}

static const char *cors_origin(const pamc_request_input *in, size_t *length)
{
    if (edge_cfg.cors_origins.count == 0) {
        return NULL;
    }
    edge_headers headers = request_headers(in);
    const pamc_header_view *origin = edge_header_first(&headers, "origin");
    if (origin == NULL || !edge_value_visible(origin->value, origin->value_length)) {
        return NULL;
    }
    for (size_t i = 0; i < edge_cfg.cors_origins.count; i++) {
        const char *allowed = edge_cfg.cors_origins.items[i];
        if (strcmp(allowed, "*") == 0) {
            *length = 1;
            return "*";
        }
        if (strlen(allowed) == origin->value_length && memcmp(allowed, origin->value, origin->value_length) == 0) {
            *length = origin->value_length;
            return origin->value;
        }
    }
    return NULL;
}

static void observe(const pamc_request_input *in, int status, uint64_t duration_us, size_t response_bytes, const char *route,
                    size_t route_length)
{
    edge_metrics_observe(status, duration_us, response_bytes);
    if (route != NULL) {
        edge_metrics_route(in->method, in->method_length, route, route_length, status, duration_us);
    }
    uint64_t number = in->hook_words[0] >> 16;
    uint64_t rate = edge_cfg.access_log_sample_rate > 0 ? edge_cfg.access_log_sample_rate : 1;
    if ((edge_cfg.access_log && number % rate == 0) || (status >= 500 && status < 600)) {
        edge_access_log(in->method, in->method_length, in->target, in->target_length, status, duration_us, in->request_id,
                        in->traceparent);
    }
    if (edge_cfg.otlp) {
        const char *tp = in->traceparent;
        if (strlen(tp) == 55 && tp[2] == '-' && tp[35] == '-' && tp[52] == '-') {
            unsigned flags = (unsigned) strtoul(tp + 53, NULL, 16);
            if (flags & 1u) {
                edge_span span;
                memset(&span, 0, sizeof span);
                memcpy(span.trace_id, tp + 3, 32);
                memcpy(span.span_id, tp + 36, 16);
                span.flags = (uint8_t) flags;
                edge_headers headers = request_headers(in);
                const pamc_header_view *incoming = edge_header_first(&headers, "traceparent");
                if (incoming != NULL && pamc_traceparent_valid(incoming->value, incoming->value_length)) {
                    memcpy(span.parent_span_id, incoming->value + 36, 16); /* the trace this span continues */
                }
                snprintf(span.method, sizeof span.method, "%.*s", (int) in->method_length, in->method);
                if (route != NULL) {
                    snprintf(span.route, sizeof span.route, "%.*s", (int) route_length, route);
                }
                span.status = (uint16_t) status;
                span.end_unix_nano = edge_realtime_ns();
                span.start_unix_nano = span.end_unix_nano - duration_us * 1000u;
                edge_otlp_export(&span);
            }
        }
    }
}

static const pamc_response_head *edge_response_head(const pamc_request_input *in, const pamc_response_head *head,
                                                  bool streamed, uint64_t duration_us)
{
    uint64_t flags = flags_of(in);
    if (in->answer_flags & PAMC_ANSWER_PLAIN) {
        /* a WebSocket handshake rejection: src/server.rs adds nothing to it */
        after_input = NULL;
        if (pending_entry != NULL) {
            edge_entry_release(pending_entry);
            pending_entry = NULL;
        }
        return head;
    }
    if (streamed && (flags & F_LEADER)) {
        leader_streams(in);
    }
    bool complete = !streamed && after_input == in;
    size_t body_length = complete ? after_body_length : 0;
    after_input = NULL;
    edge_entry *entry = complete ? pending_entry : NULL;
    if (pending_entry != NULL) {
        pending_entry = NULL;
    }
    const pamc_header_view *base = head->headers;
    size_t base_count = head->header_count;
    int status = head->status;
    edge_rendered rendered;
    const char *label = NULL;
    if (entry != NULL && edge_worker_cache != NULL) {
        edge_headers request = request_headers(in);
        if (edge_cache_render(edge_worker_cache, entry, "MISS", &request, pamc_now_ms(), &rendered)) {
            base = rendered.headers;
            base_count = rendered.header_count;
            status = rendered.status;
            if (status == 304) {
                body_length = 0;
            }
        }
    } else if (!(flags & F_ANSWERED) && edge_cfg.cache.status_header) {
        label = flags & F_LABEL_MISS ? "MISS" : flags & F_LABEL_BYPASS ? "BYPASS" : NULL;
    }
    if (entry != NULL) {
        edge_entry_release(entry);
    }
    size_t origin_length = 0;
    const char *origin = (flags & F_NO_CORS) || (in->answer_flags & PAMC_ANSWER_NO_CORS) ? NULL : cors_origin(in, &origin_length);
    bool telemetry = edge_cfg.telemetry_headers;

    /* the route template is read, then removed like the cache tag headers */
    const char *route = NULL;
    size_t route_length = 0;
    bool strip = false;
    for (size_t i = 0; i < base_count; i++) {
        if (stripped_header(&base[i])) {
            strip = true;
            if (base[i].name_length == 20 && edge_name_is(base[i].name, 20, "x-pam-route-template")
                && edge_valid_route_template(base[i].value, base[i].value_length)) {
                route = base[i].value;
                route_length = base[i].value_length;
            }
        }
    }
    const pamc_response_head *result = head;
    if (strip || label != NULL || origin != NULL || telemetry || base != head->headers || status != head->status) {
        if (!reserve_views(base_count + 8)) {
            goto measured;
        }
        size_t count = 0;
        for (size_t i = 0; i < base_count; i++) {
            const pamc_header_view *h = &base[i];
            if (stripped_header(h)) {
                continue;
            }
            if (label != NULL && edge_name_is(h->name, h->name_length, "x-pam-cache")) {
                continue;
            }
            if (telemetry
                && (edge_name_is(h->name, h->name_length, "x-request-id") || edge_name_is(h->name, h->name_length, "traceparent")
                    || edge_name_is(h->name, h->name_length, "server-timing"))) {
                continue;
            }
            if (origin != NULL
                && (edge_name_is(h->name, h->name_length, "access-control-allow-origin")
                    || edge_name_is(h->name, h->name_length, "access-control-allow-methods")
                    || edge_name_is(h->name, h->name_length, "access-control-allow-headers")
                    || edge_name_is(h->name, h->name_length, "vary"))) {
                continue;
            }
            out_views[count++] = *h;
        }
        if (label != NULL) {
            out_views[count++] = (pamc_header_view) {"x-pam-cache", 11, label, strlen(label)};
        }
        if (telemetry) {
            /* no printf on the per-request path (it was a tenth of an edge cache hit) */
            size_t id_length = strnlen(in->request_id, sizeof out_request_id - 1);
            memcpy(out_request_id, in->request_id, id_length);
            out_request_id[id_length] = '\0';
            out_views[count++] = (pamc_header_view) {"x-request-id", 12, out_request_id, id_length};
            if (in->traceparent[0] != '\0') {
                out_views[count++] = (pamc_header_view) {"traceparent", 11, in->traceparent, strlen(in->traceparent)};
            }
            /* "pam;dur=%.3f" of the milliseconds */
            memcpy(out_server_timing, "pam;dur=", 8);
            size_t timing_length = 8 + pamc_decimal_milli(out_server_timing + 8, duration_us);
            out_views[count++] = (pamc_header_view) {"server-timing", 13, out_server_timing, timing_length};
        }
        if (origin != NULL) {
            out_views[count++] = (pamc_header_view) {"access-control-allow-origin", 27, origin, origin_length};
            out_views[count++] = (pamc_header_view) {"access-control-allow-methods", 28, "GET, POST, PUT, PATCH, DELETE, OPTIONS", 38};
            out_views[count++] = (pamc_header_view) {"access-control-allow-headers", 28,
                                                     "authorization, content-type, x-request-id, traceparent", 54};
            out_views[count++] = (pamc_header_view) {"vary", 4, "Origin", 6};
        }
        out_head.status = status;
        out_head.headers = out_views;
        out_head.header_count = count;
        out_head.has_content_length = head->has_content_length;
        result = &out_head;
    }
measured:
    (void) out_age;
    if (flags & F_ANSWERED) {
        edge_stats.edge_active--;
    }
    bool head_request = in->method_length == 4 && memcmp(in->method, "HEAD", 4) == 0;
    bool no_body = status == 204 || status == 304 || (status >= 100 && status < 200);
    observe(in, status, duration_us, head_request || no_body ? 0 : body_length, route, route_length);
    return result;
}

static void edge_response_failed(const pamc_request_input *in, int status, uint64_t duration_us)
{
    after_input = NULL;
    if (flags_of(in) & F_ANSWERED) {
        edge_stats.edge_active--;
    }
    observe(in, status, duration_us, 0, NULL, 0);
}

static void print_wildcard_warning(void)
{
    pamc_log_line("warning", "trusted_proxies_wildcard", NULL, 0,
                  "trustedProxies contains \"*\": any client can choose its address with X-Forwarded-For; "
                  "list the proxy addresses or CIDR ranges instead");
}

static void edge_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    (void) config;
    char error[512];
    if (!edge_config_parse(config_json, length, &edge_cfg, error, sizeof error)) {
        int code = pamc_fail(PAMC_E_SERVER, "invalid server configuration: %s", error);
        edge_config_free(&edge_cfg);
        pamc_runtime_stop();
        exit(code);
    }
    if (edge_cfg.proxies.any) {
        print_wildcard_warning();
    }
    const char *sampler_warning = pamc_trace_sampler_configure(getenv("OTEL_TRACES_SAMPLER"), getenv("OTEL_TRACES_SAMPLER_ARG"));
    if (sampler_warning != NULL) {
        fprintf(stderr, "{\"event\":\"otel_traces_sampler_invalid\",\"level\":\"warning\",\"message\":\"%s\"}\n",
                sampler_warning);
    }
    pam_php_set_cache_purge_handler(native_purge);
}

static void edge_worker_started(unsigned worker_index)
{
    (void) worker_index;
    edge_worker_cache = edge_cache_new(&edge_cfg.cache);
    edge_metrics_start();
    if (edge_cfg.otlp) {
        edge_otlp_start();
    }
}

static void edge_worker_stopping(void)
{
    edge_compress_shutdown();
    edge_otlp_stop();
    edge_metrics_stop();
    while (revalidating != NULL) {
        revalidation_free(revalidating);
    }
    if (pending_entry != NULL) {
        edge_entry_release(pending_entry);
        pending_entry = NULL;
    }
    edge_cache_free(edge_worker_cache);
    edge_worker_cache = NULL;
    edge_buf_free(&request_key.storage);
    edge_rate_limit_free();
    free(out_views);
    out_views = NULL;
    out_capacity = 0;
}

/* Edge band (hooks.h): after the transports (tls, websocket), before observers. */
static const pamc_module edge_module = {
    .name = "edge",
    .order = 100,
    .worker_started = edge_worker_started,
    .worker_stopping = edge_worker_stopping,
    .configure = edge_configure,
    .before_dispatch = edge_before_dispatch,
    .hold = edge_hold,
    .after_response = edge_after_response,
    .response_head = edge_response_head,
    .response_failed = edge_response_failed,
};
PAMC_MODULE(edge_module)
