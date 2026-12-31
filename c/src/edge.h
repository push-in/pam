/*
 * Edge features that run around PHP (port of src/page_cache*, prometheus,
 * client_ip, otlp and the telemetry parts of src/server.rs):
 *
 *   edge_util.c          header views, buffers, JSON / number formatting, SHA-256
 *   edge_cache_policy.c  pure page cache rules (keys, storability, Vary, tags, purges)
 *   edge_cache.c         per-worker page cache store (LRU, byte + entry bounds)
 *   edge_compress.c      gzip / brotli copies of stored pages on a helper thread
 *   edge_net.c           trusted proxies / client address, rate limit, CORS
 *   edge_metrics.c       Prometheus text, route metrics, access log, loop lag
 *   edge_otlp.c          OTLP/HTTP JSON span export on a helper thread
 *   edge_config.c        server configuration keys and validation
 *   edge_hooks.c         the hooks.h glue: before dispatch, response head, ...
 *
 * Everything runs on the worker's loop thread except the two helper threads,
 * which only see immutable data and report back through pamc_loop_post().
 */
#ifndef PAMC_EDGE_H
#define PAMC_EDGE_H

#include <stdarg.h>
#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <sys/uio.h>

#include "request.h"

/* ---- edge_util.c ------------------------------------------------------ */

typedef struct edge_headers {
    const pamc_header_view *items;
    size_t count;
} edge_headers;

/* ASCII case-insensitive equality of a (name, length) with a literal. */
bool edge_name_is(const char *name, size_t length, const char *literal);
bool edge_bytes_ieq(const char *a, size_t a_length, const char *b, size_t b_length);
const pamc_header_view *edge_header_first(const edge_headers *headers, const char *name);
bool edge_header_has(const edge_headers *headers, const char *name);
/* What http::HeaderValue::to_str() accepts: visible ASCII and tab. */
bool edge_value_visible(const char *value, size_t length);
/* RFC 9110 token characters (http::HeaderName). */
bool edge_token(const char *value, size_t length);
bool edge_is_space(char c);
void edge_trim(const char **start, size_t *length);

/* Iterates `name[=value]` directives of a comma separated header (Rust's
 * policy::header_directives). Values that are not visible ASCII are skipped. */
typedef struct edge_directives {
    const edge_headers *headers;
    const char *name;
    size_t index;
    const char *at;
    const char *end;
} edge_directives;
void edge_directives_begin(edge_directives *iterator, const edge_headers *headers, const char *name);
bool edge_directives_next(edge_directives *iterator, const char **name, size_t *name_length, const char **value,
                          size_t *value_length, bool *has_value);

/* Growable byte buffer; `failed` sticks after an allocation failure. */
typedef struct edge_buf {
    char *data;
    size_t length;
    size_t capacity;
    bool failed;
} edge_buf;
bool edge_buf_reserve(edge_buf *buffer, size_t extra);
void edge_buf_put(edge_buf *buffer, const void *data, size_t length);
void edge_buf_str(edge_buf *buffer, const char *text);
void edge_buf_char(edge_buf *buffer, char c);
void edge_buf_printf(edge_buf *buffer, const char *format, ...) __attribute__((format(printf, 2, 3)));
void edge_buf_json_string(edge_buf *buffer, const char *text, size_t length);
/* NUL-terminated copy of the contents, or NULL. */
char *edge_buf_cstr(edge_buf *buffer);
void edge_buf_free(edge_buf *buffer);

/* f64 as serde_json prints it (shortest round trip, ryu layout). */
void edge_format_f64(char *out, size_t size, double value);
/* Prometheus label escaping (src/prometheus.rs). */
void edge_buf_prometheus_label(edge_buf *buffer, const char *text, size_t length);
void edge_sha256(const void *data, size_t length, unsigned char digest[32]);
/* Compares two secrets in constant time through their SHA-256 digests. */
bool edge_secret_equal(const char *expected, size_t expected_length, const char *supplied, size_t supplied_length);
uint64_t edge_monotonic_us(void);
uint64_t edge_realtime_ns(void);
char *edge_strndup(const char *text, size_t length);
uint64_t edge_hash(const void *data, size_t length);

/* ---- edge_cache_policy.c --------------------------------------------- */

#define EDGE_MAX_VARY_HEADERS 16
#define EDGE_MAX_TAGS 64
#define EDGE_MAX_TAG_BYTES 128
#define EDGE_MAX_VARIANTS 16

typedef struct edge_strings {
    char **items;
    size_t count;
} edge_strings;

typedef struct edge_request_rules {
    bool header_driven;       /* responseCache: any GET/HEAD may be stored */
    edge_strings paths;       /* legacy responseCachePaths */
    bool allow_cookies;
    bool allow_authorization;
    edge_strings ignored_query_params; /* exact names or prefix* */
    edge_strings vary_headers;         /* lowercase, always keyed */
} edge_request_rules;

typedef enum edge_bypass {
    EDGE_KEY_OK = 0,
    EDGE_BYPASS_DISABLED,
    EDGE_BYPASS_METHOD,
    EDGE_BYPASS_COOKIE,
    EDGE_BYPASS_AUTHORIZATION,
    EDGE_BYPASS_RANGE,
    EDGE_BYPASS_UPGRADE,
} edge_bypass;

/* A request's cache key. The strings live in `storage`. */
typedef struct edge_key {
    edge_buf storage;
    size_t primary_offset, primary_length;
    size_t host_offset, host_length;
    size_t path_offset, path_length;
    size_t query_offset, query_length;
    uint64_t hash;
    bool head;
    bool refresh;
    bool forced_path;
} edge_key;

static inline const char *edge_key_primary(const edge_key *key) { return key->storage.data + key->primary_offset; }
static inline const char *edge_key_host(const edge_key *key) { return key->storage.data + key->host_offset; }
static inline const char *edge_key_path(const edge_key *key) { return key->storage.data + key->path_offset; }
static inline const char *edge_key_query(const edge_key *key) { return key->storage.data + key->query_offset; }

/* Rust's policy::request_key. `authority` may be NULL (Host header). The
 * key's storage buffer is reused across calls (key->storage.length reset). */
edge_bypass edge_request_key(const edge_request_rules *rules, const char *method, size_t method_length, const char *scheme,
                             const char *authority, size_t authority_length, const char *path, size_t path_length,
                             const char *query, size_t query_length, bool has_query, const edge_headers *headers,
                             edge_key *key);
/* Appends the normalized query (Rust's policy::normalize_query) to `out`. */
void edge_normalize_query(const char *query, size_t length, const edge_strings *ignored, edge_buf *out);

typedef struct edge_response_rules {
    uint16_t *statuses;
    size_t status_count;
    uint64_t default_ttl_ms;
    uint64_t default_stale_ms;
    uint64_t max_ttl_ms;
} edge_response_rules;

typedef enum edge_not_stored {
    EDGE_STORABLE = 0,
    EDGE_NS_STATUS,
    EDGE_NS_SET_COOKIE,
    EDGE_NS_PRIVATE,
    EDGE_NS_NO_STORE,
    EDGE_NS_NO_CACHE,
    EDGE_NS_VARY_STAR,
    EDGE_NS_NO_FRESHNESS,
    EDGE_NS_PARTIAL,
} edge_not_stored;

edge_not_stored edge_store_policy(const edge_response_rules *rules, bool forced_path, int status,
                                  const edge_headers *headers, uint64_t *ttl_ms, uint64_t *stale_ms);

/* Vary names (lowercase) appended NUL-separated to `out`; returns the count,
 * or -1 when a name is invalid or there are more than EDGE_MAX_VARY_HEADERS. */
int edge_vary_names(const edge_headers *headers, bool cache_negotiates_encoding, edge_buf *out);
/* Whether the request's value for `name` (field lines joined by \n) equals
 * the stored value (`present` false: the request must not carry the header). */
bool edge_vary_value_matches(const edge_headers *request, const char *name, size_t name_length, bool present,
                             const char *stored, size_t stored_length);

bool edge_valid_tag(const char *tag, size_t length);
/* Adds the valid tags of `value` to tags[] (deduplicated, at most EDGE_MAX_TAGS). */
void edge_parse_tags(const char *value, size_t length, char tags[][EDGE_MAX_TAG_BYTES + 1], size_t *count);

void edge_etag_for(const void *body, size_t length, char out[40]);
/* "\"x\"" + "br" -> "\"x-br\"" */
void edge_encoded_etag(const char *etag, size_t length, const char *encoding, edge_buf *out);
bool edge_if_none_match_matches(const edge_headers *request, const char *const *etags, const size_t *lengths, size_t count);
bool edge_not_modified_since(const edge_headers *request, const edge_headers *stored);

typedef enum edge_encoding { EDGE_IDENTITY = 0, EDGE_GZIP, EDGE_BROTLI } edge_encoding;
edge_encoding edge_negotiate_encoding(const edge_headers *request, bool gzip, bool brotli);
bool edge_compressible(const edge_headers *headers, size_t body_length);
bool edge_stored_header(const char *name, size_t length);

typedef enum edge_purge_kind { EDGE_PURGE_ALL = 1, EDGE_PURGE_TAG, EDGE_PURGE_URL } edge_purge_kind;

typedef struct edge_purge {
    edge_purge_kind kind;
    char *tag;          /* TAG */
    char *host;         /* URL: NULL matches any host */
    char *path;
    char *query;        /* URL: NULL matches any query */
    bool prefix;        /* URL: trailing * */
} edge_purge;

bool edge_url_pattern_parse(const char *url, size_t length, const edge_strings *ignored, edge_purge *out);
bool edge_url_pattern_matches(const edge_purge *pattern, const char *host, const char *path, const char *query);
/* `*`, a tag, or `!url <url>` (Rust's Purge::parse_line). */
bool edge_purge_parse_line(const char *line, size_t length, const edge_strings *ignored, edge_purge *out);
void edge_purge_to_line(const edge_purge *purge, edge_buf *out);
bool edge_purge_equal(const edge_purge *a, const edge_purge *b);
void edge_purge_clear(edge_purge *purge);

/* ---- edge_cache.c ----------------------------------------------------- */

typedef struct edge_cache_config {
    edge_request_rules requests;
    edge_response_rules responses;
    size_t max_entries;
    size_t max_bytes;
    size_t max_object_bytes;
    bool compress;
    edge_strings tag_headers;  /* lowercase */
    char *invalidation_log;    /* NULL: none */
    bool status_header;        /* X-Pam-Cache */
} edge_cache_config;

typedef struct edge_cache_stats {
    uint64_t hits, misses, stale, collapsed, purges, purged_entries, stores, evictions, not_modified, revalidations,
        bypasses, uncacheable, entries, bytes;
} edge_cache_stats;

typedef struct edge_cache edge_cache;
typedef struct edge_entry edge_entry;

typedef enum edge_hit { EDGE_MISS = 0, EDGE_HIT_FRESH, EDGE_HIT_STALE } edge_hit;

edge_cache *edge_cache_new(const edge_cache_config *config);
void edge_cache_free(edge_cache *cache);
bool edge_cache_config_enabled(const edge_cache_config *config);
bool edge_cache_enabled(const edge_cache *cache);
const edge_cache_config *edge_cache_get_config(const edge_cache *cache);
edge_cache_stats *edge_cache_counters(edge_cache *cache);
edge_cache_stats edge_cache_get_stats(const edge_cache *cache);

/* request_key + the bypass counter. */
edge_bypass edge_cache_request_key(edge_cache *cache, const char *method, size_t method_length, const char *scheme,
                                   const char *authority, size_t authority_length, const char *path, size_t path_length,
                                   const char *query, size_t query_length, bool has_query, const edge_headers *headers,
                                   edge_key *key);
edge_hit edge_cache_lookup(edge_cache *cache, const edge_key *key, const edge_headers *request, uint64_t now_ms,
                           edge_entry **entry);
/* Tags of the response's tag headers (bounded, deduplicated). */
void edge_cache_collect_tags(const edge_cache *cache, const edge_headers *response, char tags[][EDGE_MAX_TAG_BYTES + 1],
                             size_t *count);
bool edge_cache_is_tag_header(const edge_cache *cache, const char *name, size_t length);
edge_not_stored edge_cache_store_policy(const edge_cache *cache, const edge_key *key, int status,
                                        const edge_headers *response, uint64_t *ttl_ms, uint64_t *stale_ms);
/* The response for `key` was not cacheable: drop the matching variants. */
void edge_cache_reject(edge_cache *cache, const edge_key *key, const edge_headers *request);
/* Hit-for-miss: `key` answered uncacheable, so its misses stop waiting on
 * one another (request coalescing) for a while; a store forgets it. */
void edge_cache_remember_uncacheable(edge_cache *cache, const edge_key *key, uint64_t now_ms);
bool edge_cache_recently_uncacheable(edge_cache *cache, const edge_key *key, uint64_t now_ms);
/* Stores a response (tag headers already excluded by the caller or not:
 * they are never stored). Returns the entry, or NULL when it does not fit,
 * varies on too many headers, or a purge ran since `epoch`. */
edge_entry *edge_cache_store(edge_cache *cache, const edge_key *key, const edge_headers *request, int status,
                             const edge_headers *response, const struct iovec *parts, int part_count, size_t body_length,
                             uint64_t ttl_ms, uint64_t stale_ms, char tags[][EDGE_MAX_TAG_BYTES + 1], size_t tag_count,
                             uint64_t epoch, uint64_t now_ms);
uint64_t edge_cache_epoch(const edge_cache *cache);
size_t edge_cache_purge(edge_cache *cache, const edge_purge *purges, size_t count);
/* Purges here and appends to the invalidation log; -1 when the log cannot be written. */
long long edge_cache_purge_everywhere(edge_cache *cache, const edge_purge *purges, size_t count);
/* Applies purges sibling processes appended to the invalidation log. */
void edge_cache_synchronize(edge_cache *cache, bool force, uint64_t now_ms);
int edge_publish_invalidations(const char *path, const edge_purge *purges, size_t count, char *error, size_t error_size);

typedef struct edge_rendered {
    int status;
    const pamc_header_view *headers;
    size_t header_count;
    const char *body;
    size_t body_length; /* 0 for 304; HEAD keeps the length */
} edge_rendered;
/* Builds the response for an entry (If-None-Match, If-Modified-Since,
 * Accept-Encoding). Views stay valid until the next render or cache change. */
bool edge_cache_render(edge_cache *cache, const edge_entry *entry, const char *label, const edge_headers *request,
                       uint64_t now_ms, edge_rendered *out);
const char *edge_entry_body(const edge_entry *entry, size_t *length);
bool edge_entry_has_encodings(const edge_entry *entry);
/* Compression results (edge_compress.c, loop thread). Takes the buffers. */
void edge_cache_attach_encoded(edge_cache *cache, edge_entry *entry, char *gzip, size_t gzip_length, char *brotli,
                               size_t brotli_length);
void edge_entry_retain(edge_entry *entry);
void edge_entry_release(edge_entry *entry);
/* A reference to the entry as the `owned` of a response that sends its body
 * (or one of its encodings) without a copy: the transport releases it with
 * pamc_owned_free() once the bytes were written. */
char *edge_entry_share(edge_entry *entry);
/* This worker's store (edge_hooks.c). */
extern edge_cache *edge_worker_cache;
/* Test support: recomputes the bookkeeping and checks the bounds. */
bool edge_cache_check_invariants(const edge_cache *cache, char *why, size_t why_size);

/* ---- edge_compress.c -------------------------------------------------- */

/* Queues one compression (at most one at a time; returns false when busy). */
bool edge_compress_submit(edge_cache *cache, edge_entry *entry, const void *body, size_t length);
/* Joins the helper thread (worker shutdown); pending results are dropped. */
void edge_compress_shutdown(void);
/* Test support: waits until the running job (if any) finished and collects it. */
void edge_compress_wait(void);
bool edge_gzip(const void *data, size_t length, char **out, size_t *out_length);
bool edge_brotli(const void *data, size_t length, char **out, size_t *out_length);

/* ---- edge_net.c ------------------------------------------------------- */

typedef struct edge_proxy_rule {
    bool any;
    bool v6;
    unsigned char address[16];
    uint8_t prefix;
} edge_proxy_rule;

typedef struct edge_proxies {
    edge_proxy_rule *rules;
    size_t count;
    bool any;
} edge_proxies;

/* Parses addresses, CIDR ranges and "*"; on error writes the message. */
bool edge_proxies_add(edge_proxies *proxies, const char *entry, size_t length, char *error, size_t error_size);
void edge_proxies_free(edge_proxies *proxies);
/* Client address of a request from `peer` (Rust's client_ip::client_address);
 * writes the canonical text into out (INET6_ADDRSTRLEN). */
void edge_client_address(const edge_proxies *proxies, const char *peer, const edge_headers *headers, char *out,
                         size_t out_size);

/* Default and smallest rateLimitIpv6Prefix: a /56 is a typical customer
 * delegation; /32 is a whole provider. */
#define RATE_LIMIT_DEFAULT_IPV6_PREFIX 56u
#define RATE_LIMIT_MIN_IPV6_PREFIX 32u
/* Rate-limit key of a client address: an IPv4 address as is (also written as
 * ::ffff:a.b.c.d or 64:ff9b::a.b.c.d), an IPv6 address as its network
 * ("2001:db8:ab:cd00::/56"; as is at 128), anything else as is. out holds 48. */
void edge_rate_limit_key(const char *client, unsigned ipv6_prefix, char *out, size_t size);
bool edge_rate_limited(const char *client, uint32_t limit, uint64_t now_us);
/* Clients the limiter tracks (tests and diagnostics). */
size_t edge_rate_limit_clients(void);
void edge_rate_limit_free(void);

/* ---- edge_metrics.c --------------------------------------------------- */

typedef struct edge_metrics {
    uint64_t requests, errors, request_bytes, response_bytes;
    uint64_t duration_us_total;
    uint64_t duration_buckets[11];
    uint64_t lag_us, lag_max_us, lag_total_us, lag_samples;
    uint64_t route_overflow;
    long edge_active; /* requests answered here, still being written */
} edge_metrics;
extern edge_metrics edge_stats;

void edge_metrics_observe(int status, uint64_t duration_us, size_t response_bytes);
void edge_metrics_route(const char *method, size_t method_length, const char *route, size_t route_length, int status,
                        uint64_t duration_us);
/* The Prometheus document of this worker. */
char *edge_metrics_render(size_t *length, long active_requests);
void edge_metrics_start(void);
void edge_metrics_stop(void);
void edge_access_log(const char *method, size_t method_length, const char *target, size_t target_length, int status,
                     uint64_t duration_us, const char *request_id, const char *traceparent);
/* What the access log keeps of a target's query string (accessLogRedactQuery). */
typedef enum edge_query_redaction {
    EDGE_QUERY_FILTER = 0, /* values of the configured parameter names become [FILTERED] */
    EDGE_QUERY_RAW,        /* false: the query as received */
    EDGE_QUERY_DROP,       /* true: the path only */
} edge_query_redaction;
/* The target as the access log writes it. `names` are lowercase. */
void edge_redact_target(const char *target, size_t length, edge_query_redaction mode, const edge_strings *names,
                        edge_buf *out);
bool edge_valid_route_template(const char *route, size_t length);

/* ---- edge_otlp.c ------------------------------------------------------ */

typedef struct edge_span {
    char trace_id[33];
    char span_id[17];
    char parent_span_id[17]; /* empty: none */
    uint8_t flags;
    char method[24];
    char route[257];         /* empty: none */
    uint16_t status;
    uint64_t start_unix_nano;
    uint64_t end_unix_nano;
} edge_span;

/* Reads OTEL_* variables; false with a message when they are invalid.
 * *enabled is false when no endpoint is configured. */
bool edge_otlp_configure(bool *enabled, char *error, size_t error_size);
bool edge_otlp_enabled(void);
void edge_otlp_start(void);
void edge_otlp_stop(void);
/* Never blocks: a full queue drops the span (counted). */
void edge_otlp_export(const edge_span *span);
void edge_otlp_counters(uint64_t *exported, uint64_t *dropped, uint64_t *errors, uint64_t *rejected);
/* The JSON payload of a batch (exposed for tests). */
void edge_otlp_payload(const char *service, const edge_span *spans, size_t count, edge_buf *out);

/* ---- edge_config.c ---------------------------------------------------- */

typedef struct edge_config {
    char *metrics_path;
    size_t metrics_path_length;
    char *metrics_token; /* NULL: none */
    bool metrics_public;
    bool route_metrics;
    size_t route_metrics_max_entries;
    bool access_log;
    uint64_t access_log_sample_rate;
    edge_query_redaction access_log_query;
    edge_strings access_log_filtered_params; /* lowercase */
    bool telemetry_headers;
    edge_strings cors_origins;
    uint32_t rate_limit_per_second;
    unsigned rate_limit_ipv6_prefix; /* 32..128 */
    edge_proxies proxies;
    edge_cache_config cache;
    bool cache_enabled;
    char *purge_path;    /* NULL: none */
    size_t purge_path_length;
    char *purge_secret;
    bool otlp;
    char worker_label[128];
    char generation_label[64];
} edge_config;
extern edge_config edge_cfg;

/* Parses the server configuration document; false with a message. */
bool edge_config_parse(const char *json, size_t length, edge_config *config, char *error, size_t error_size);
void edge_config_free(edge_config *config);
void edge_strings_free(edge_strings *strings);

#endif
