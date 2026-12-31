/*
 * Edge page cache store (port of src/page_cache.rs).
 *
 * Full responses are served from the C layer without entering PHP. Each
 * worker process owns its store (as in Rust, where every worker process has
 * its own PageCache); purges reach sibling workers through the append-only
 * invalidation log every worker tails.
 *
 * Memory: the store is bounded by bytes and entries. Every entry is one
 * allocation (struct, keys, headers, tags and body) charged with Rust's size
 * formula (which covers the allocation), plus its optional gzip / brotli
 * copies. Eviction is LRU (a doubly linked list touched on every hit).
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

#include "decimal.h"
#include "edge.h"

#define ENTRY_OVERHEAD_BYTES 512
#define INVALIDATION_LOG_MAX_BYTES (1024 * 1024)
#define INVALIDATION_POLL_MS 100
/* How long an uncacheable answer stops misses of that URL from waiting on
 * one another (Varnish's hit-for-miss). */
#define UNCACHEABLE_MEMORY_MS 10000
#define UNCACHEABLE_BUCKETS 1024

typedef struct edge_uncacheable {
    struct edge_uncacheable *next;
    uint64_t hash;
    uint64_t until;
    size_t length;
    char primary[];
} edge_uncacheable;

typedef struct edge_vary {
    const char *name;
    size_t name_length;
    const char *value;
    size_t value_length;
    bool present;
} edge_vary;

struct edge_entry {
    edge_entry *chain_next;
    edge_entry *lru_prev, *lru_next;
    edge_cache *cache;
    uint64_t hash;
    uint64_t last_access;
    const char *primary;
    size_t primary_length;
    const char *host, *path, *query;
    edge_vary *vary;
    size_t vary_count;
    int status;
    pamc_header_view *headers;
    size_t header_count;
    size_t etag_index;
    const char *body;
    size_t body_length;
    const char *etags[3];
    size_t etag_lengths[3];
    char *gzip;
    size_t gzip_length;
    char *brotli;
    size_t brotli_length;
    bool encoded;
    uint64_t stored_at, fresh_until, stale_until;
    char **tags;
    size_t tag_count;
    size_t size;
    int refs;
    bool linked;
    pamc_shared_body shared; /* responses that send the body hold a reference */
};

struct edge_cache {
    const edge_cache_config *config;
    edge_entry **buckets;
    size_t bucket_mask;
    edge_entry *lru_head, *lru_tail; /* head: most recently used */
    size_t entries;
    size_t bytes;
    uint64_t clock;
    uint64_t epoch;
    edge_cache_stats counters;
    /* render scratch */
    pamc_header_view *views;
    size_t view_capacity;
    char age[24];
    /* invalidation log cursor */
    uint64_t log_offset;
    dev_t log_dev;
    ino_t log_ino;
    bool log_known;
    uint64_t next_log_poll;
    /* primaries that answered uncacheable recently (allocated on first use) */
    edge_uncacheable **uncacheable;
    size_t uncacheable_count;
};

bool edge_cache_config_enabled(const edge_cache_config *config)
{
    return (config->requests.header_driven || config->requests.paths.count > 0) && config->max_entries > 0
        && config->max_bytes > 0;
}

edge_cache *edge_cache_new(const edge_cache_config *config)
{
    edge_cache *cache = calloc(1, sizeof *cache);
    if (cache == NULL) {
        return NULL;
    }
    cache->config = config;
    cache->clock = 1;
    if (edge_cache_config_enabled(config)) {
        size_t buckets = 16;
        while (buckets < config->max_entries && buckets < (1u << 20)) {
            buckets *= 2;
        }
        cache->buckets = calloc(buckets, sizeof *cache->buckets);
        if (cache->buckets == NULL) {
            free(cache);
            return NULL;
        }
        cache->bucket_mask = buckets - 1;
    }
    return cache;
}

bool edge_cache_enabled(const edge_cache *cache)
{
    return cache != NULL && cache->buckets != NULL;
}

const edge_cache_config *edge_cache_get_config(const edge_cache *cache)
{
    return cache->config;
}

edge_cache_stats *edge_cache_counters(edge_cache *cache)
{
    return &cache->counters;
}

edge_cache_stats edge_cache_get_stats(const edge_cache *cache)
{
    edge_cache_stats stats = cache->counters;
    stats.entries = cache->entries;
    stats.bytes = cache->bytes;
    return stats;
}

uint64_t edge_cache_epoch(const edge_cache *cache)
{
    return cache->epoch;
}

/* ---- entries ---- */

void edge_entry_retain(edge_entry *entry)
{
    entry->refs++;
}

void edge_entry_release(edge_entry *entry)
{
    if (entry != NULL && --entry->refs == 0) {
        free(entry->gzip);
        free(entry->brotli);
        free(entry);
    }
}

static void release_shared_body(pamc_shared_body *body)
{
    edge_entry_release((edge_entry *) ((char *) body - offsetof(edge_entry, shared)));
}

char *edge_entry_share(edge_entry *entry)
{
    entry->refs++;
    entry->shared.release = release_shared_body;
    return pamc_owned_shared(&entry->shared);
}

static size_t encoded_bytes(const edge_entry *entry)
{
    return entry->encoded ? entry->gzip_length + entry->brotli_length : 0;
}

static void lru_unlink(edge_cache *cache, edge_entry *entry)
{
    if (entry->lru_prev != NULL) {
        entry->lru_prev->lru_next = entry->lru_next;
    } else {
        cache->lru_head = entry->lru_next;
    }
    if (entry->lru_next != NULL) {
        entry->lru_next->lru_prev = entry->lru_prev;
    } else {
        cache->lru_tail = entry->lru_prev;
    }
    entry->lru_prev = entry->lru_next = NULL;
}

static void lru_push_front(edge_cache *cache, edge_entry *entry)
{
    entry->lru_prev = NULL;
    entry->lru_next = cache->lru_head;
    if (cache->lru_head != NULL) {
        cache->lru_head->lru_prev = entry;
    }
    cache->lru_head = entry;
    if (cache->lru_tail == NULL) {
        cache->lru_tail = entry;
    }
}

static void touch(edge_cache *cache, edge_entry *entry)
{
    entry->last_access = cache->clock++;
    if (cache->lru_head != entry) {
        lru_unlink(cache, entry);
        lru_push_front(cache, entry);
    }
}

static void remove_entry(edge_cache *cache, edge_entry *entry)
{
    if (!entry->linked) {
        return;
    }
    edge_entry **slot = &cache->buckets[entry->hash & cache->bucket_mask];
    while (*slot != NULL && *slot != entry) {
        slot = &(*slot)->chain_next;
    }
    if (*slot == entry) {
        *slot = entry->chain_next;
    }
    entry->chain_next = NULL;
    lru_unlink(cache, entry);
    cache->bytes -= entry->size + encoded_bytes(entry);
    cache->entries--;
    entry->linked = false;
    edge_entry_release(entry);
}

static bool same_primary(const edge_entry *entry, const edge_key *key)
{
    return entry->hash == key->hash && entry->primary_length == key->primary_length
        && memcmp(entry->primary, edge_key_primary(key), key->primary_length) == 0;
}

static bool entry_matches(const edge_entry *entry, const edge_headers *request)
{
    for (size_t i = 0; i < entry->vary_count; i++) {
        const edge_vary *v = &entry->vary[i];
        if (!edge_vary_value_matches(request, v->name, v->name_length, v->present, v->value, v->value_length)) {
            return false;
        }
    }
    return true;
}

edge_bypass edge_cache_request_key(edge_cache *cache, const char *method, size_t method_length, const char *scheme,
                                   const char *authority, size_t authority_length, const char *path, size_t path_length,
                                   const char *query, size_t query_length, bool has_query, const edge_headers *headers,
                                   edge_key *key)
{
    if (!edge_cache_enabled(cache)) {
        return EDGE_BYPASS_DISABLED;
    }
    edge_bypass bypass = edge_request_key(&cache->config->requests, method, method_length, scheme, authority,
                                          authority_length, path, path_length, query, query_length, has_query, headers, key);
    if (bypass != EDGE_KEY_OK) {
        cache->counters.bypasses++;
    }
    return bypass;
}

static void remove_expired(edge_cache *cache, const edge_key *key, uint64_t now)
{
    edge_entry *entry = cache->buckets[key->hash & cache->bucket_mask];
    while (entry != NULL) {
        edge_entry *next = entry->chain_next;
        if (same_primary(entry, key) && entry->stale_until <= now) {
            remove_entry(cache, entry);
        }
        entry = next;
    }
}

edge_hit edge_cache_lookup(edge_cache *cache, const edge_key *key, const edge_headers *request, uint64_t now, edge_entry **found)
{
    *found = NULL;
    if (!edge_cache_enabled(cache)) {
        return EDGE_MISS;
    }
    for (edge_entry *entry = cache->buckets[key->hash & cache->bucket_mask]; entry != NULL; entry = entry->chain_next) {
        if (!same_primary(entry, key) || !entry_matches(entry, request)) {
            continue;
        }
        if (entry->fresh_until > now) {
            touch(cache, entry);
            *found = entry;
            return EDGE_HIT_FRESH;
        }
        if (entry->stale_until > now) {
            touch(cache, entry);
            *found = entry;
            return EDGE_HIT_STALE;
        }
        remove_expired(cache, key, now);
        return EDGE_MISS;
    }
    return EDGE_MISS;
}

bool edge_cache_is_tag_header(const edge_cache *cache, const char *name, size_t length)
{
    const edge_strings *names = &cache->config->tag_headers;
    for (size_t i = 0; i < names->count; i++) {
        if (edge_name_is(name, length, names->items[i])) {
            return true;
        }
    }
    return false;
}

void edge_cache_collect_tags(const edge_cache *cache, const edge_headers *response, char tags[][EDGE_MAX_TAG_BYTES + 1],
                             size_t *count)
{
    const edge_strings *names = &cache->config->tag_headers;
    for (size_t n = 0; n < names->count; n++) {
        for (size_t i = 0; i < response->count; i++) {
            const pamc_header_view *h = &response->items[i];
            if (edge_name_is(h->name, h->name_length, names->items[n])) {
                edge_parse_tags(h->value, h->value_length, tags, count);
            }
        }
    }
}

edge_not_stored edge_cache_store_policy(const edge_cache *cache, const edge_key *key, int status,
                                        const edge_headers *response, uint64_t *ttl_ms, uint64_t *stale_ms)
{
    return edge_store_policy(&cache->config->responses, key->forced_path, status, response, ttl_ms, stale_ms);
}

static void remove_matching(edge_cache *cache, const edge_key *key, const edge_headers *request)
{
    edge_entry *entry = cache->buckets[key->hash & cache->bucket_mask];
    while (entry != NULL) {
        edge_entry *next = entry->chain_next;
        if (same_primary(entry, key) && entry_matches(entry, request)) {
            remove_entry(cache, entry);
        }
        entry = next;
    }
}

void edge_cache_reject(edge_cache *cache, const edge_key *key, const edge_headers *request)
{
    if (!edge_cache_enabled(cache)) {
        return;
    }
    cache->counters.uncacheable++;
    remove_matching(cache, key, request);
}

/* ---- hit-for-miss memory ---- */

static edge_uncacheable **uncacheable_slot(edge_cache *cache, const edge_key *key)
{
    edge_uncacheable **slot = &cache->uncacheable[key->hash & (UNCACHEABLE_BUCKETS - 1)];
    while (*slot != NULL
           && !((*slot)->hash == key->hash && (*slot)->length == key->primary_length
                && memcmp((*slot)->primary, edge_key_primary(key), key->primary_length) == 0)) {
        slot = &(*slot)->next;
    }
    return slot;
}

static void uncacheable_unlink(edge_cache *cache, edge_uncacheable **slot)
{
    edge_uncacheable *gone = *slot;
    *slot = gone->next;
    free(gone);
    cache->uncacheable_count--;
}

/* Drops the expired records (every record when `all`). */
static void uncacheable_sweep(edge_cache *cache, uint64_t now, bool all)
{
    for (size_t i = 0; cache->uncacheable != NULL && i < UNCACHEABLE_BUCKETS; i++) {
        edge_uncacheable **slot = &cache->uncacheable[i];
        while (*slot != NULL) {
            if (all || (*slot)->until <= now) {
                uncacheable_unlink(cache, slot);
            } else {
                slot = &(*slot)->next;
            }
        }
    }
}

void edge_cache_remember_uncacheable(edge_cache *cache, const edge_key *key, uint64_t now)
{
    if (!edge_cache_enabled(cache)) {
        return;
    }
    if (cache->uncacheable == NULL) {
        cache->uncacheable = calloc(UNCACHEABLE_BUCKETS, sizeof *cache->uncacheable);
        if (cache->uncacheable == NULL) {
            return;
        }
    }
    edge_uncacheable **slot = uncacheable_slot(cache, key);
    if (*slot != NULL) {
        (*slot)->until = now + UNCACHEABLE_MEMORY_MS;
        return;
    }
    if (cache->uncacheable_count >= cache->config->max_entries) {
        uncacheable_sweep(cache, now, false);
        if (cache->uncacheable_count >= cache->config->max_entries) {
            uncacheable_sweep(cache, now, true);
        }
        slot = uncacheable_slot(cache, key);
    }
    edge_uncacheable *record = malloc(sizeof *record + key->primary_length);
    if (record == NULL) {
        return;
    }
    record->next = NULL;
    record->hash = key->hash;
    record->until = now + UNCACHEABLE_MEMORY_MS;
    record->length = key->primary_length;
    memcpy(record->primary, edge_key_primary(key), key->primary_length);
    *slot = record;
    cache->uncacheable_count++;
}

bool edge_cache_recently_uncacheable(edge_cache *cache, const edge_key *key, uint64_t now)
{
    if (cache->uncacheable == NULL) {
        return false;
    }
    edge_uncacheable **slot = uncacheable_slot(cache, key);
    if (*slot == NULL) {
        return false;
    }
    if ((*slot)->until > now) {
        return true;
    }
    uncacheable_unlink(cache, slot);
    return false;
}

/* Evicts least recently used entries until `bytes` and `entries` more fit. */
static void evict_for(edge_cache *cache, size_t bytes, size_t entries)
{
    while (cache->lru_tail != NULL
           && (cache->bytes + bytes > cache->config->max_bytes || cache->entries + entries > cache->config->max_entries)) {
        remove_entry(cache, cache->lru_tail);
        cache->counters.evictions++;
    }
}

static size_t align8(size_t n)
{
    return (n + 7) & ~(size_t) 7;
}

edge_entry *edge_cache_store(edge_cache *cache, const edge_key *key, const edge_headers *request, int status,
                             const edge_headers *response, const struct iovec *parts, int part_count, size_t body_length,
                             uint64_t ttl_ms, uint64_t stale_ms, char tags[][EDGE_MAX_TAG_BYTES + 1], size_t tag_count,
                             uint64_t epoch, uint64_t now)
{
    const edge_cache_config *config = cache->config;
    if (!edge_cache_enabled(cache) || body_length > config->max_object_bytes) {
        return NULL;
    }
    bool negotiates = !edge_header_has(response, "content-encoding");
    edge_buf names = {0};
    int vary_count = edge_vary_names(response, negotiates, &names);
    if (vary_count < 0) {
        edge_buf_free(&names);
        return NULL;
    }
    /* stored headers: lowercase names, hop-by-hop and recomputed fields out */
    size_t stored_count = 0, header_text = 0;
    const pamc_header_view *etag = NULL;
    for (size_t i = 0; i < response->count; i++) {
        const pamc_header_view *h = &response->items[i];
        if (!edge_stored_header(h->name, h->name_length) || edge_cache_is_tag_header(cache, h->name, h->name_length)) {
            continue;
        }
        if (etag == NULL && edge_name_is(h->name, h->name_length, "etag") && edge_value_visible(h->value, h->value_length)) {
            etag = h;
        }
        stored_count++;
        header_text += h->name_length + h->value_length + 2;
    }
    char generated[40];
    const char *etag_value;
    size_t etag_length;
    if (etag != NULL) {
        etag_value = etag->value;
        etag_length = etag->value_length;
    } else {
        /* the body is hashed in parts: join it into the entry first */
        etag_value = NULL;
        etag_length = 38;
    }
    /* vary values of this request */
    size_t vary_text = 0;
    const char *name = names.data;
    for (int v = 0; v < vary_count; v++) {
        size_t name_length = strlen(name);
        bool first = true;
        for (size_t i = 0; i < request->count; i++) {
            const pamc_header_view *h = &request->items[i];
            if (edge_bytes_ieq(h->name, h->name_length, name, name_length)) {
                vary_text += h->value_length + (first ? 0 : 1);
                first = false;
            }
        }
        vary_text += name_length + 2;
        name += name_length + 1;
    }
    size_t tag_text = 0;
    for (size_t i = 0; i < tag_count; i++) {
        tag_text += strlen(tags[i]) + 1;
    }
    size_t etag_variants = 3 * (etag_length + 8);
    size_t allocation = align8(sizeof(edge_entry)) + align8((size_t) vary_count * sizeof(edge_vary))
        + align8((stored_count + (etag == NULL ? 1 : 0)) * sizeof(pamc_header_view)) + align8(tag_count * sizeof(char *))
        + key->primary_length + key->host_length + key->path_length + key->query_length + 4 + header_text + 8 + vary_text
        + tag_text + etag_variants + body_length + 1;
    edge_entry *entry = malloc(allocation);
    if (entry == NULL) {
        edge_buf_free(&names);
        return NULL;
    }
    memset(entry, 0, sizeof *entry);
    char *p = (char *) entry + align8(sizeof(edge_entry));
    entry->vary = (edge_vary *) p;
    p += align8((size_t) vary_count * sizeof(edge_vary));
    entry->headers = (pamc_header_view *) p;
    p += align8((stored_count + (etag == NULL ? 1 : 0)) * sizeof(pamc_header_view));
    entry->tags = (char **) p;
    p += align8(tag_count * sizeof(char *));
#define COPY(dst, src, len) do { memcpy(p, (src), (len)); p[(len)] = '\0'; (dst) = p; p += (len) + 1; } while (0)
    COPY(entry->primary, edge_key_primary(key), key->primary_length);
    entry->primary_length = key->primary_length;
    COPY(entry->host, edge_key_host(key), key->host_length);
    COPY(entry->path, edge_key_path(key), key->path_length);
    COPY(entry->query, edge_key_query(key), key->query_length);
    /* body */
    char *body = p;
    size_t used = 0;
    for (int i = 0; i < part_count; i++) {
        memcpy(body + used, parts[i].iov_base, parts[i].iov_len);
        used += parts[i].iov_len;
    }
    body[used] = '\0';
    entry->body = body;
    entry->body_length = used;
    p += used + 1;
    if (etag_value == NULL) {
        edge_etag_for(body, used, generated);
        etag_value = generated;
        etag_length = strlen(generated);
    }
    /* headers */
    size_t header_bytes = 0;
    for (size_t i = 0; i < response->count; i++) {
        const pamc_header_view *h = &response->items[i];
        if (!edge_stored_header(h->name, h->name_length) || edge_cache_is_tag_header(cache, h->name, h->name_length)) {
            continue;
        }
        pamc_header_view *stored = &entry->headers[entry->header_count];
        char *stored_name = p;
        for (size_t k = 0; k < h->name_length; k++) {
            char c = h->name[k];
            p[k] = c >= 'A' && c <= 'Z' ? (char) (c + 32) : c;
        }
        p += h->name_length;
        *p++ = '\0';
        const char *stored_value;
        COPY(stored_value, h->value, h->value_length);
        *stored = (pamc_header_view) {stored_name, h->name_length, stored_value, h->value_length};
        if (h == etag) {
            entry->etag_index = entry->header_count;
        }
        entry->header_count++;
        header_bytes += h->name_length + h->value_length + 32;
    }
    if (etag == NULL) {
        const char *stored_value;
        COPY(stored_value, etag_value, etag_length);
        entry->etag_index = entry->header_count;
        entry->headers[entry->header_count++] = (pamc_header_view) {"etag", 4, stored_value, etag_length};
        header_bytes += 4 + etag_length + 32;
    }
    /* vary */
    size_t vary_bytes = 0;
    name = names.data;
    for (int v = 0; v < vary_count; v++) {
        size_t name_length = strlen(name);
        edge_vary *vary = &entry->vary[v];
        COPY(vary->name, name, name_length);
        vary->name_length = name_length;
        char *value = p;
        size_t value_length = 0;
        bool first = true;
        for (size_t i = 0; i < request->count; i++) {
            const pamc_header_view *h = &request->items[i];
            if (edge_bytes_ieq(h->name, h->name_length, name, name_length)) {
                if (!first) {
                    value[value_length++] = '\n';
                }
                memcpy(value + value_length, h->value, h->value_length);
                value_length += h->value_length;
                first = false;
            }
        }
        value[value_length] = '\0';
        p += value_length + 1;
        vary->value = value;
        vary->value_length = value_length;
        vary->present = !first;
        vary_bytes += (vary->present ? value_length : 0) + 32;
        name += name_length + 1;
    }
    entry->vary_count = (size_t) vary_count;
    edge_buf_free(&names);
    size_t tag_bytes = 0;
    for (size_t i = 0; i < tag_count; i++) {
        size_t length = strlen(tags[i]);
        COPY(entry->tags[i], tags[i], length);
        tag_bytes += length + 24;
    }
    entry->tag_count = tag_count;
    /* validators of the identity, brotli and gzip representations */
    entry->etags[0] = entry->headers[entry->etag_index].value;
    entry->etag_lengths[0] = etag_length;
    static const char *const encodings[] = {NULL, "br", "gzip"};
    for (int i = 1; i < 3; i++) {
        edge_buf variant = {0};
        edge_encoded_etag(etag_value, etag_length, encodings[i], &variant);
        if (variant.failed) {
            edge_buf_free(&variant);
            free(entry);
            return NULL;
        }
        COPY(entry->etags[i], variant.data, variant.length);
        entry->etag_lengths[i] = variant.length;
        edge_buf_free(&variant);
    }
#undef COPY
    entry->size = ENTRY_OVERHEAD_BYTES + used + header_bytes + 2 * key->primary_length + key->host_length + key->path_length
        + key->query_length + tag_bytes + vary_bytes;
    if (entry->size > config->max_bytes) {
        free(entry);
        return NULL;
    }
    entry->cache = cache;
    entry->hash = key->hash;
    entry->status = status;
    entry->stored_at = now;
    entry->fresh_until = now + ttl_ms;
    entry->stale_until = now + ttl_ms + stale_ms;
    entry->refs = 1;
    edge_headers stored_headers = {entry->headers, entry->header_count};
    bool compress = config->compress && negotiates && edge_compressible(&stored_headers, used);
    /* a purge since the fetch started: the response may be outdated */
    if (cache->epoch != epoch) {
        free(entry);
        return NULL;
    }
    remove_matching(cache, key, request);
    size_t variants = 0;
    edge_entry *oldest = NULL;
    for (edge_entry *e = cache->buckets[key->hash & cache->bucket_mask]; e != NULL; e = e->chain_next) {
        if (same_primary(e, key)) {
            variants++;
            if (oldest == NULL || e->last_access < oldest->last_access) {
                oldest = e;
            }
        }
    }
    if (variants >= EDGE_MAX_VARIANTS && oldest != NULL) {
        remove_entry(cache, oldest);
    }
    evict_for(cache, entry->size, 1);
    edge_entry **bucket = &cache->buckets[key->hash & cache->bucket_mask];
    /* keep insertion order inside a primary: append at the chain end */
    while (*bucket != NULL) {
        bucket = &(*bucket)->chain_next;
    }
    *bucket = entry;
    entry->last_access = cache->clock++;
    lru_push_front(cache, entry);
    entry->linked = true;
    cache->entries++;
    cache->bytes += entry->size;
    cache->counters.stores++;
    if (cache->uncacheable != NULL) {
        edge_uncacheable **slot = uncacheable_slot(cache, key);
        if (*slot != NULL) {
            uncacheable_unlink(cache, slot);
        }
    }
    if (compress) {
        entry->refs++;
        if (!edge_compress_submit(cache, entry, entry->body, entry->body_length)) {
            entry->refs--;
        }
    }
    return entry;
}

void edge_cache_attach_encoded(edge_cache *cache, edge_entry *entry, char *gzip, size_t gzip_length, char *brotli,
                               size_t brotli_length)
{
    size_t added = (gzip != NULL ? gzip_length : 0) + (brotli != NULL ? brotli_length : 0);
    if (!entry->linked || entry->encoded || entry->size + added > cache->config->max_bytes) {
        free(gzip);
        free(brotli);
        return;
    }
    evict_for(cache, added, 0);
    if (!entry->linked) {
        free(gzip);
        free(brotli);
        return;
    }
    entry->gzip = gzip;
    entry->gzip_length = gzip != NULL ? gzip_length : 0;
    entry->brotli = brotli;
    entry->brotli_length = brotli != NULL ? brotli_length : 0;
    entry->encoded = true;
    cache->bytes += added;
}

const char *edge_entry_body(const edge_entry *entry, size_t *length)
{
    *length = entry->body_length;
    return entry->body;
}

bool edge_entry_has_encodings(const edge_entry *entry)
{
    return entry->encoded;
}

/* ---- rendering ---- */

static bool vary_lists(const pamc_header_view *headers, size_t count, const char *name)
{
    for (size_t i = 0; i < count; i++) {
        const pamc_header_view *h = &headers[i];
        if (!edge_name_is(h->name, h->name_length, "vary") || !edge_value_visible(h->value, h->value_length)) {
            continue;
        }
        const char *at = h->value, *end = h->value + h->value_length;
        while (at <= end) {
            const char *comma = memchr(at, ',', (size_t) (end - at));
            const char *item = at;
            size_t item_length = (size_t) ((comma != NULL ? comma : end) - at);
            edge_trim(&item, &item_length);
            if (edge_name_is(item, item_length, name) || (item_length == 1 && item[0] == '*')) {
                return true;
            }
            if (comma == NULL) {
                break;
            }
            at = comma + 1;
        }
    }
    return false;
}

bool edge_cache_render(edge_cache *cache, const edge_entry *entry, const char *label, const edge_headers *request,
                       uint64_t now, edge_rendered *out)
{
    size_t needed = entry->header_count + 4;
    if (needed > cache->view_capacity) {
        size_t capacity = needed < 32 ? 32 : needed * 2;
        pamc_header_view *grown = realloc(cache->views, capacity * sizeof *grown);
        if (grown == NULL) {
            return false;
        }
        cache->views = grown;
        cache->view_capacity = capacity;
    }
    edge_encoding encoding = edge_negotiate_encoding(request, entry->encoded && entry->gzip != NULL,
                                                     entry->encoded && entry->brotli != NULL);
    const char *body = entry->body;
    size_t body_length = entry->body_length;
    int etag = 0;
    if (encoding == EDGE_BROTLI) {
        body = entry->brotli;
        body_length = entry->brotli_length;
        etag = 1;
    } else if (encoding == EDGE_GZIP) {
        body = entry->gzip;
        body_length = entry->gzip_length;
        etag = 2;
    }
    pamc_header_view *views = cache->views;
    size_t count = 0;
    for (size_t i = 0; i < entry->header_count; i++) {
        views[count] = entry->headers[i];
        if (i == entry->etag_index) {
            views[count].value = entry->etags[etag];
            views[count].value_length = entry->etag_lengths[etag];
        }
        count++;
    }
    if (encoding != EDGE_IDENTITY) {
        const char *token = encoding == EDGE_BROTLI ? "br" : "gzip";
        views[count++] = (pamc_header_view) {"content-encoding", 16, token, strlen(token)};
    }
    if (entry->encoded && !vary_lists(views, count, "accept-encoding")) {
        views[count++] = (pamc_header_view) {"vary", 4, "Accept-Encoding", 15};
    }
    uint64_t age = now > entry->stored_at ? (now - entry->stored_at) / 1000u : 0;
    views[count++] = (pamc_header_view) {"age", 3, cache->age, pamc_decimal_u64(cache->age, age)};
    if (cache->config->status_header) {
        views[count++] = (pamc_header_view) {"x-pam-cache", 11, label, strlen(label)};
    }
    bool success = entry->status >= 200 && entry->status < 300;
    edge_headers stored = {entry->headers, entry->header_count};
    if (success
        && (edge_if_none_match_matches(request, entry->etags, entry->etag_lengths, 3)
            || edge_not_modified_since(request, &stored))) {
        cache->counters.not_modified++;
        static const char *const order[] = {"cache-control", "content-location", "etag", "expires", "last-modified", "vary", "age", "x-pam-cache", NULL};
        /* filter in place, in Rust's name order */
        pamc_header_view filtered[64];
        size_t kept_count = 0;
        for (int n = 0; order[n] != NULL; n++) {
            for (size_t i = 0; i < count && kept_count < 64; i++) {
                if (edge_name_is(views[i].name, views[i].name_length, order[n])) {
                    filtered[kept_count++] = views[i];
                }
            }
        }
        memcpy(views, filtered, kept_count * sizeof *views);
        out->status = 304;
        out->headers = views;
        out->header_count = kept_count;
        out->body = NULL;
        out->body_length = 0;
        return true;
    }
    out->status = entry->status;
    out->headers = views;
    out->header_count = count;
    out->body = body;
    out->body_length = body_length;
    return true;
}

/* ---- purges ---- */

static bool entry_purged(const edge_entry *entry, const edge_purge *purges, size_t count)
{
    for (size_t i = 0; i < count; i++) {
        const edge_purge *purge = &purges[i];
        switch (purge->kind) {
        case EDGE_PURGE_ALL:
            return true;
        case EDGE_PURGE_TAG:
            for (size_t t = 0; t < entry->tag_count; t++) {
                if (strcmp(entry->tags[t], purge->tag) == 0) {
                    return true;
                }
            }
            break;
        case EDGE_PURGE_URL:
            if (edge_url_pattern_matches(purge, entry->host, entry->path, entry->query)) {
                return true;
            }
            break;
        }
    }
    return false;
}

size_t edge_cache_purge(edge_cache *cache, const edge_purge *purges, size_t count)
{
    if (count == 0) {
        return 0;
    }
    cache->epoch++;
    size_t before = cache->entries;
    if (cache->buckets != NULL) {
        edge_entry *entry = cache->lru_head;
        while (entry != NULL) {
            edge_entry *next = entry->lru_next;
            if (entry_purged(entry, purges, count)) {
                remove_entry(cache, entry);
            }
            entry = next;
        }
    }
    size_t purged = before - cache->entries;
    cache->counters.purges += count;
    cache->counters.purged_entries += purged;
    return purged;
}

/* Creates the directories above `path`; on failure `copy` holds the parent. */
static int mkdir_parents(const char *path, char *copy, size_t size)
{
    size_t length = strlen(path);
    if (length >= size) {
        errno = ENAMETOOLONG;
        snprintf(copy, size, "%s", path);
        return -1;
    }
    memcpy(copy, path, length + 1);
    char *slash = strrchr(copy, '/');
    if (slash == NULL || slash == copy) {
        return 0;
    }
    *slash = '\0';
    for (char *p = copy + 1; *p != '\0'; p++) {
        if (*p == '/') {
            *p = '\0';
            if (mkdir(copy, 0777) != 0 && errno != EEXIST) {
                int failure = errno;
                *p = '/'; /* report the whole parent, as Rust's create_dir_all */
                errno = failure;
                return -1;
            }
            *p = '/';
        }
    }
    if (mkdir(copy, 0777) != 0) {
        struct stat info;
        int failure = errno;
        if (failure == EEXIST && stat(copy, &info) == 0 && S_ISDIR(info.st_mode)) {
            return 0;
        }
        errno = failure; /* EEXIST: a file where the directory goes, like create_dir_all */
        return -1;
    }
    return 0;
}

int edge_publish_invalidations(const char *path, const edge_purge *purges, size_t count, char *error, size_t error_size)
{
    if (count == 0) {
        return 0;
    }
    char parent[4096];
    if (mkdir_parents(path, parent, sizeof parent) != 0) {
        snprintf(error, error_size, "cannot create %s: %s (os error %d)", parent, strerror(errno), errno);
        return -1;
    }
    int fd = open(path, O_WRONLY | O_CREAT | O_APPEND | O_CLOEXEC, 0600);
    if (fd < 0) {
        snprintf(error, error_size, "cannot open cache invalidation log %s: %s (os error %d)", path, strerror(errno), errno);
        return -1;
    }
    edge_buf record = {0};
    for (size_t i = 0; i < count; i++) {
        edge_purge_to_line(&purges[i], &record);
        edge_buf_char(&record, '\n');
    }
    if (record.failed) {
        close(fd);
        edge_buf_free(&record);
        snprintf(error, error_size, "cannot publish cache invalidation: out of memory");
        return -1;
    }
    size_t written = 0;
    while (written < record.length) {
        ssize_t n = write(fd, record.data + written, record.length - written);
        if (n < 0 && errno == EINTR) {
            continue;
        }
        if (n <= 0) {
            snprintf(error, error_size, "cannot publish cache invalidation: %s (os error %d)", strerror(errno), errno);
            close(fd);
            edge_buf_free(&record);
            return -1;
        }
        written += (size_t) n;
    }
    edge_buf_free(&record);
    struct stat st;
    if (fstat(fd, &st) == 0 && st.st_size > INVALIDATION_LOG_MAX_BYTES) {
        char rotated[4200];
        snprintf(rotated, sizeof rotated, "%s.rotate-%d", path, (int) getpid());
        const char *dot = NULL;
        /* Rust's with_extension: replace the extension of the file name */
        const char *base = strrchr(path, '/');
        base = base != NULL ? base + 1 : path;
        dot = strrchr(base, '.');
        if (dot != NULL && dot != base) {
            snprintf(rotated, sizeof rotated, "%.*s.rotate-%d", (int) (dot - path), path, (int) getpid());
        }
        int rfd = open(rotated, O_WRONLY | O_CREAT | O_TRUNC | O_CLOEXEC, 0600);
        if (rfd < 0 || rename(rotated, path) != 0) {
            snprintf(error, error_size, "cannot rotate cache invalidation log: %s (os error %d)", strerror(errno), errno);
            if (rfd >= 0) {
                close(rfd);
            }
            close(fd);
            return -1;
        }
        close(rfd);
    }
    close(fd);
    return 0;
}

long long edge_cache_purge_everywhere(edge_cache *cache, const edge_purge *purges, size_t count)
{
    size_t purged = edge_cache_purge(cache, purges, count);
    if (cache->config->invalidation_log != NULL) {
        char error[512];
        if (edge_publish_invalidations(cache->config->invalidation_log, purges, count, error, sizeof error) != 0) {
            fprintf(stderr, "pam: %s\n", error);
            return -1;
        }
    }
    return (long long) purged;
}

/* Purges appended since the cursor. A rotated (different file) or truncated
 * log purges everything: lines may have been missed. */
void edge_cache_synchronize(edge_cache *cache, bool force, uint64_t now)
{
    const char *path = cache->config->invalidation_log;
    if (path == NULL) {
        return;
    }
    if (!force) {
        if (now < cache->next_log_poll) {
            return;
        }
        cache->next_log_poll = now + INVALIDATION_POLL_MS;
    }
    int fd = open(path, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        return;
    }
    struct stat st;
    if (fstat(fd, &st) != 0) {
        close(fd);
        return;
    }
    bool all = false;
    if (cache->log_known && (cache->log_dev != st.st_dev || cache->log_ino != st.st_ino)) {
        all = true;
        cache->log_offset = 0;
    } else if ((uint64_t) st.st_size < cache->log_offset) {
        all = true;
        cache->log_offset = 0;
    }
    cache->log_known = true;
    cache->log_dev = st.st_dev;
    cache->log_ino = st.st_ino;
    edge_purge purges[64];
    size_t count = 0;
    if (all) {
        purges[count++] = (edge_purge) {.kind = EDGE_PURGE_ALL};
    }
    if ((uint64_t) st.st_size > cache->log_offset && lseek(fd, (off_t) cache->log_offset, SEEK_SET) >= 0) {
        char buffer[8192];
        size_t carried = 0;
        for (;;) {
            ssize_t n = read(fd, buffer + carried, sizeof buffer - carried);
            if (n <= 0) {
                break;
            }
            size_t available = carried + (size_t) n;
            size_t start = 0;
            for (;;) {
                char *newline = memchr(buffer + start, '\n', available - start);
                if (newline == NULL) {
                    break;
                }
                size_t line_length = (size_t) (newline - (buffer + start));
                cache->log_offset += line_length + 1;
                edge_purge purge;
                if (edge_purge_parse_line(buffer + start, line_length, &cache->config->requests.ignored_query_params, &purge)) {
                    bool has_all = false;
                    for (size_t i = 0; i < count; i++) {
                        has_all = has_all || purges[i].kind == EDGE_PURGE_ALL;
                    }
                    if (purge.kind == EDGE_PURGE_ALL) {
                        for (size_t i = 0; i < count; i++) {
                            edge_purge_clear(&purges[i]);
                        }
                        count = 0;
                        purges[count++] = purge;
                    } else if (!has_all) {
                        if (count == sizeof purges / sizeof purges[0]) {
                            /* apply in batches: the cursor already moved past them */
                            edge_cache_purge(cache, purges, count);
                            for (size_t i = 0; i < count; i++) {
                                edge_purge_clear(&purges[i]);
                            }
                            count = 0;
                        }
                        purges[count++] = purge;
                    } else {
                        edge_purge_clear(&purge);
                    }
                }
                start += line_length + 1;
            }
            if (start == 0 && available == sizeof buffer) {
                /* a line longer than the buffer: skip it */
                cache->log_offset += available;
                carried = 0;
                continue;
            }
            memmove(buffer, buffer + start, available - start);
            carried = available - start;
        }
    }
    close(fd);
    edge_cache_purge(cache, purges, count);
    for (size_t i = 0; i < count; i++) {
        edge_purge_clear(&purges[i]);
    }
}

void edge_cache_free(edge_cache *cache)
{
    if (cache == NULL) {
        return;
    }
    edge_entry *entry = cache->lru_head;
    while (entry != NULL) {
        edge_entry *next = entry->lru_next;
        entry->linked = false;
        edge_entry_release(entry);
        entry = next;
    }
    uncacheable_sweep(cache, 0, true);
    free(cache->uncacheable);
    free(cache->buckets);
    free(cache->views);
    free(cache);
}

bool edge_cache_check_invariants(const edge_cache *cache, char *why, size_t why_size)
{
#define FAIL(...) do { snprintf(why, why_size, __VA_ARGS__); return false; } while (0)
    if (cache->buckets == NULL) {
        return cache->entries == 0 && cache->bytes == 0;
    }
    size_t bytes = 0, entries = 0;
    for (const edge_entry *e = cache->lru_head; e != NULL; e = e->lru_next) {
        if (!e->linked) {
            FAIL("unlinked entry in the LRU list");
        }
        if (e->lru_next != NULL && e->lru_next->lru_prev != e) {
            FAIL("LRU links broken");
        }
        bytes += e->size + encoded_bytes(e);
        entries++;
        bool found = false;
        size_t variants = 0;
        for (const edge_entry *c = cache->buckets[e->hash & cache->bucket_mask]; c != NULL; c = c->chain_next) {
            found = found || c == e;
            if (c->hash == e->hash && c->primary_length == e->primary_length && memcmp(c->primary, e->primary, e->primary_length) == 0) {
                variants++;
            }
        }
        if (!found) {
            FAIL("entry missing from its bucket");
        }
        if (variants > EDGE_MAX_VARIANTS) {
            FAIL("more than %d variants", EDGE_MAX_VARIANTS);
        }
    }
    size_t chained = 0;
    for (size_t b = 0; b <= cache->bucket_mask; b++) {
        for (const edge_entry *c = cache->buckets[b]; c != NULL; c = c->chain_next) {
            chained++;
        }
    }
    if (chained != entries || entries != cache->entries) {
        FAIL("entry count drifted (%zu chained, %zu listed, %zu counted)", chained, entries, cache->entries);
    }
    if (bytes != cache->bytes) {
        FAIL("byte accounting drifted (%zu != %zu)", bytes, cache->bytes);
    }
    if (cache->bytes > cache->config->max_bytes) {
        FAIL("byte bound exceeded");
    }
    if (cache->entries > cache->config->max_entries) {
        FAIL("entry bound exceeded");
    }
    if (cache->uncacheable_count > cache->config->max_entries) {
        FAIL("uncacheable memory bound exceeded");
    }
    return true;
#undef FAIL
}
