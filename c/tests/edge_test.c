/*
 * Unit tests of the edge module: page cache policy and store (ports of
 * src/page_cache/policy.rs tests and src/page_cache/tests.rs, including the
 * randomized model check), trusted proxies (src/client_ip.rs), Prometheus
 * label escaping, number formatting, the OTLP exporter and traceparent ids.
 *
 *   make edge-test
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <brotli/decode.h>
#include <netinet/in.h>
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/wait.h>
#include <unistd.h>
#include <zlib.h>

#include "edge.h"
#include "traceparent.h"

/* ---- stubs of the loop and runtime the module links against ---- */

edge_config edge_cfg;
edge_cache *edge_worker_cache;

bool pamc_loop_post(void (*callback)(void *), void *data)
{
    (void) callback;
    (void) data;
    return true; /* edge_compress_wait() collects the result itself */
}

/* ---- harness ---- */

static int failures, checks;
static const char *current;

#define CHECK(condition)                                                                                                     \
    do {                                                                                                                       \
        checks++;                                                                                                              \
        if (!(condition)) {                                                                                                    \
            failures++;                                                                                                        \
            fprintf(stderr, "FAIL %s:%d [%s] %s\n", __FILE__, __LINE__, current, #condition);                              \
        }                                                                                                                      \
    } while (0)

#define MAX_TEST_HEADERS 16
typedef struct test_headers {
    pamc_header_view items[MAX_TEST_HEADERS];
    edge_headers view;
} test_headers;

/* pairs: "name", "value", ..., NULL */
static edge_headers *headers_of(test_headers *h, ...)
{
    va_list args;
    va_start(args, h);
    size_t count = 0;
    for (;;) {
        const char *name = va_arg(args, const char *);
        if (name == NULL) {
            break;
        }
        const char *value = va_arg(args, const char *);
        h->items[count++] = (pamc_header_view) {name, strlen(name), value, strlen(value)};
    }
    va_end(args);
    h->view.items = h->items;
    h->view.count = count;
    return &h->view;
}

static edge_headers empty_headers = {NULL, 0};

static char *set_strings(edge_strings *s, const char *const *items)
{
    s->count = 0;
    s->items = NULL;
    for (size_t i = 0; items != NULL && items[i] != NULL; i++) {
        s->items = realloc(s->items, (s->count + 1) * sizeof *s->items);
        s->items[s->count++] = strdup(items[i]);
    }
    return NULL;
}

static uint16_t default_statuses[] = {200, 203, 204, 300, 301, 308, 404, 410};

static void base_config(edge_cache_config *config)
{
    memset(config, 0, sizeof *config);
    config->requests.header_driven = true;
    static const char *const ignored[] = {"utm_*", NULL};
    set_strings(&config->requests.ignored_query_params, ignored);
    config->responses.statuses = default_statuses;
    config->responses.status_count = 8;
    config->responses.default_ttl_ms = 30000;
    config->responses.max_ttl_ms = 86400000;
    config->max_entries = 1024;
    config->max_bytes = 4 * 1024 * 1024;
    config->max_object_bytes = 1024 * 1024;
    static const char *const tags[] = {"pam-cache-tags", NULL};
    set_strings(&config->tag_headers, tags);
    config->status_header = true;
}

static void free_config(edge_cache_config *config)
{
    edge_strings_free(&config->requests.paths);
    edge_strings_free(&config->requests.ignored_query_params);
    edge_strings_free(&config->requests.vary_headers);
    edge_strings_free(&config->tag_headers);
    free(config->invalidation_log);
    config->invalidation_log = NULL;
}

void edge_strings_free(edge_strings *strings)
{
    for (size_t i = 0; i < strings->count; i++) {
        free(strings->items[i]);
    }
    free(strings->items);
    strings->items = NULL;
    strings->count = 0;
}

static edge_bypass key_for(edge_cache *cache, const char *method, const char *scheme, const char *host, const char *path,
                           const char *query, const edge_headers *request, edge_key *key)
{
    return edge_request_key(&edge_cache_get_config(cache)->requests, method, strlen(method), scheme, host,
                            host != NULL ? strlen(host) : 0, path, strlen(path), query, query != NULL ? strlen(query) : 0,
                            query != NULL, request, key);
}

static edge_entry *store(edge_cache *cache, const edge_key *key, const edge_headers *request, const edge_headers *response,
                         const char *body, uint64_t now)
{
    char tags[EDGE_MAX_TAGS][EDGE_MAX_TAG_BYTES + 1];
    size_t tag_count = 0;
    edge_cache_collect_tags(cache, response, tags, &tag_count);
    uint64_t ttl, stale;
    if (edge_cache_store_policy(cache, key, 200, response, &ttl, &stale) != EDGE_STORABLE) {
        return NULL;
    }
    struct iovec part = {(void *) body, strlen(body)};
    return edge_cache_store(cache, key, request, 200, response, &part, 1, strlen(body), ttl, stale, tags, tag_count,
                            edge_cache_epoch(cache), now);
}

/* Body of the variant a request would hit, or NULL. */
static const char *hit_body(edge_cache *cache, const edge_key *key, const edge_headers *request, uint64_t now)
{
    edge_entry *entry = NULL;
    if (edge_cache_lookup(cache, key, request, now, &entry) == EDGE_MISS) {
        return NULL;
    }
    size_t length;
    return edge_entry_body(entry, &length);
}

static void invariants(edge_cache *cache)
{
    char why[256] = "";
    bool ok = edge_cache_check_invariants(cache, why, sizeof why);
    if (!ok) {
        fprintf(stderr, "  invariant: %s\n", why);
    }
    CHECK(ok);
}

static const pamc_header_view *rendered_header(const edge_rendered *r, const char *name)
{
    for (size_t i = 0; i < r->header_count; i++) {
        if (edge_name_is(r->headers[i].name, r->headers[i].name_length, name)) {
            return &r->headers[i];
        }
    }
    return NULL;
}

static bool header_equals(const pamc_header_view *h, const char *value)
{
    return h != NULL && h->value_length == strlen(value) && memcmp(h->value, value, h->value_length) == 0;
}

/* ---- policy ---- */

static void test_policy_requests(void)
{
    current = "credentials_bypass_unless_explicitly_allowed";
    edge_cache_config config;
    base_config(&config);
    static const char *const ignored[] = {"utm_*", "fbclid", NULL};
    edge_strings_free(&config.requests.ignored_query_params);
    set_strings(&config.requests.ignored_query_params, ignored);
    edge_cache *cache = edge_cache_new(&config);
    edge_key key = {0};
    test_headers h;
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "cookie", "a=1", NULL), &key)
          == EDGE_BYPASS_COOKIE);
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "authorization", "Bearer x", NULL), &key)
          == EDGE_BYPASS_AUTHORIZATION);
    config.requests.allow_cookies = true;
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "cookie", "a=1", NULL), &key) == EDGE_KEY_OK);
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "authorization", "Bearer x", NULL), &key)
          == EDGE_BYPASS_AUTHORIZATION);
    config.requests.allow_authorization = true;
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "authorization", "Bearer x", NULL), &key)
          == EDGE_KEY_OK);
    config.requests.allow_cookies = config.requests.allow_authorization = false;

    current = "only_get_and_head_without_ranges_or_upgrades";
    static const char *const methods[] = {"POST", "PUT", "PATCH", "DELETE", "OPTIONS", NULL};
    for (int i = 0; methods[i] != NULL; i++) {
        CHECK(key_for(cache, methods[i], "http", "Example.com", "/page", NULL, &empty_headers, &key) == EDGE_BYPASS_METHOD);
    }
    CHECK(key_for(cache, "HEAD", "http", "Example.com", "/page", NULL, &empty_headers, &key) == EDGE_KEY_OK && key.head);
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "range", "bytes=0-1", NULL), &key)
          == EDGE_BYPASS_RANGE);
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "upgrade", "websocket", NULL), &key)
          == EDGE_BYPASS_UPGRADE);
    config.requests.header_driven = false;
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", NULL, &empty_headers, &key) == EDGE_BYPASS_DISABLED);
    config.requests.header_driven = true;

    current = "keys_separate_hosts_schemes_queries_and_forwarded_headers";
    edge_key base = {0}, other = {0};
    CHECK(key_for(cache, "GET", "http", "Example.com", "/page", "a=1&b=2", &empty_headers, &base) == EDGE_KEY_OK);
    CHECK(base.host_length == 11 && memcmp(edge_key_host(&base), "example.com", 11) == 0);
#define SAME_PRIMARY(a, b) ((a).primary_length == (b).primary_length && memcmp(edge_key_primary(&(a)), edge_key_primary(&(b)), (a).primary_length) == 0)
    key_for(cache, "GET", "http", "Example.com", "/page", "b=2&a=1&utm_source=x&fbclid=y", &empty_headers, &other);
    CHECK(SAME_PRIMARY(base, other));
    key_for(cache, "GET", "http", "Example.com", "/page", "a=1&b=3", &empty_headers, &other);
    CHECK(!SAME_PRIMARY(base, other));
    key_for(cache, "GET", "http", "Example.com", "/page", "a=1&b=2", headers_of(&h, "x-forwarded-host", "evil.test", NULL), &other);
    CHECK(!SAME_PRIMARY(base, other));
    key_for(cache, "GET", "http", "Example.com", "/page", "a=1&b=2", headers_of(&h, "x-forwarded-proto", "https", NULL), &other);
    CHECK(!SAME_PRIMARY(base, other));
    key_for(cache, "GET", "https", "example.com", "/page", "a=1&b=2", &empty_headers, &other);
    CHECK(!SAME_PRIMARY(base, other));
    key_for(cache, "GET", "http", "other.com", "/page", "a=1&b=2", &empty_headers, &other);
    CHECK(!SAME_PRIMARY(base, other));
    key_for(cache, "HEAD", "http", "Example.com", "/page", "a=1&b=2", &empty_headers, &other);
    CHECK(SAME_PRIMARY(base, other));
    key_for(cache, "GET", "http", NULL, "/page", "a=1&b=2", headers_of(&h, "host", "EXAMPLE.com", NULL), &other);
    CHECK(SAME_PRIMARY(base, other));

    current = "keyed_vary_headers_are_length_prefixed";
    static const char *const vary[] = {"accept-language", NULL};
    set_strings(&config.requests.vary_headers, vary);
    edge_key a = {0}, b = {0}, c = {0};
    key_for(cache, "GET", "http", "Example.com", "/page", NULL,
            headers_of(&h, "accept-language", "en", "accept-language", "pt", NULL), &a);
    key_for(cache, "GET", "http", "Example.com", "/page", NULL, headers_of(&h, "accept-language", "en, pt", NULL), &b);
    key_for(cache, "GET", "http", "Example.com", "/page", NULL, &empty_headers, &c);
    CHECK(!SAME_PRIMARY(a, b));
    CHECK(!SAME_PRIMARY(a, c));
    edge_buf_free(&a.storage);
    edge_buf_free(&b.storage);
    edge_buf_free(&c.storage);
    edge_buf_free(&base.storage);
    edge_buf_free(&other.storage);
    edge_buf_free(&key.storage);
    edge_cache_free(cache);
    free_config(&config);

    current = "query_order_is_kept_whenever_php_could_observe_it";
    edge_strings none = {0};
    struct { const char *in, *out; } queries[] = {
        {"b=1&a=2", "a=2&b=1"}, {"a=1&a=2", "a=1&a=2"}, {"a=2&a=1", "a=2&a=1"}, {"x[]=2&x[]=1", "x[]=2&x[]=1"},
        {"b=1&a.b=2", "b=1&a.b=2"}, {"b=1&%61=2", "b=1&%61=2"}, {"&&b=1&", "b=1"},
    };
    for (size_t i = 0; i < sizeof queries / sizeof queries[0]; i++) {
        edge_buf out = {0};
        edge_buf_reserve(&out, 0);
        edge_normalize_query(queries[i].in, strlen(queries[i].in), &none, &out);
        CHECK(strcmp(out.data, queries[i].out) == 0);
        edge_buf_free(&out);
    }
    edge_buf x = {0}, y = {0};
    edge_buf_reserve(&x, 0);
    edge_buf_reserve(&y, 0);
    edge_normalize_query("a_b=1&a.b=2", 11, &none, &x);
    edge_normalize_query("a.b=2&a_b=1", 11, &none, &y);
    CHECK(strcmp(x.data, y.data) != 0);
    edge_buf_free(&x);
    edge_buf_free(&y);
}

static edge_not_stored policy_of(const edge_response_rules *rules, bool forced, int status, const edge_headers *headers,
                                 uint64_t *ttl, uint64_t *stale)
{
    uint64_t t = 0, s = 0;
    edge_not_stored result = edge_store_policy(rules, forced, status, headers, ttl != NULL ? ttl : &t, stale != NULL ? stale : &s);
    return result;
}

static void test_policy_responses(void)
{
    current = "stores_only_explicitly_public_responses";
    edge_response_rules rules = {default_statuses, 8, 30000, 0, 86400000ull * 365};
    test_headers h;
    uint64_t ttl = 0, stale = 0;
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "public, s-maxage=60, stale-while-revalidate=30", NULL),
                    &ttl, &stale) == EDGE_STORABLE
          && ttl == 60000 && stale == 30000);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=5", NULL), &ttl, NULL) == EDGE_STORABLE
          && ttl == 5000);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "public, max-age=7", NULL), &ttl, NULL) == EDGE_STORABLE
          && ttl == 7000);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "max-age=7", NULL), NULL, NULL) == EDGE_NS_NO_FRESHNESS);
    CHECK(policy_of(&rules, false, 200, &empty_headers, NULL, NULL) == EDGE_NS_NO_FRESHNESS);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "public, s-maxage=0", NULL), NULL, NULL)
          == EDGE_NS_NO_FRESHNESS);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "public, s-maxage=60, private", NULL), NULL, NULL)
          == EDGE_NS_PRIVATE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "public, s-maxage=60", "cache-control", "no-store", NULL),
                    NULL, NULL)
          == EDGE_NS_NO_STORE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60, no-cache", NULL), NULL, NULL)
          == EDGE_NS_NO_CACHE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60, no-cache=\"set-cookie\"", NULL), NULL, NULL)
          == EDGE_NS_NO_CACHE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "pragma", "no-cache", NULL), NULL, NULL)
          == EDGE_NS_NO_CACHE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "set-cookie", "a=1", NULL), NULL, NULL)
          == EDGE_NS_SET_COOKIE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "vary", "Accept, *", NULL), NULL, NULL)
          == EDGE_NS_VARY_STAR);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "content-range", "bytes 0-1/2", NULL),
                    NULL, NULL)
          == EDGE_NS_PARTIAL);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=abc", NULL), NULL, NULL) == EDGE_NS_NO_FRESHNESS);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=-1", NULL), NULL, NULL) == EDGE_NS_NO_FRESHNESS);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "cache-control", "priv\xff" "ate", NULL),
                    NULL, NULL)
          == EDGE_NS_PRIVATE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "pragma", "x\xe3, no-cache", NULL), NULL,
                    NULL)
          == EDGE_NS_NO_CACHE);
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "vary", "\xe9" "ccept", NULL), NULL, NULL)
          == EDGE_NS_VARY_STAR);
    static const char *const stars[] = {"*=60", "a b", "Accept, *"};
    for (int i = 0; i < 3; i++) {
        CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "s-maxage=60", "vary", stars[i], NULL), NULL, NULL)
              == EDGE_NS_VARY_STAR);
    }
    CHECK(policy_of(&rules, false, 200, headers_of(&h, "cache-control", "S-MAXAGE=60, PRIVATE", NULL), NULL, NULL)
          == EDGE_NS_PRIVATE);

    current = "status_policy";
    static const int ok[] = {200, 301, 404, 410};
    for (int i = 0; i < 4; i++) {
        CHECK(policy_of(&rules, false, ok[i], headers_of(&h, "cache-control", "public, s-maxage=60", NULL), NULL, NULL)
              == EDGE_STORABLE);
    }
    static const int refused[] = {201, 206, 302, 304, 400, 401, 403, 500, 502, 503};
    for (int i = 0; i < 10; i++) {
        CHECK(policy_of(&rules, false, refused[i], headers_of(&h, "cache-control", "public, s-maxage=60", NULL), NULL, NULL)
              != EDGE_STORABLE);
    }

    current = "legacy_paths_use_the_configured_ttl";
    rules.default_ttl_ms = 100;
    rules.default_stale_ms = 2000;
    CHECK(policy_of(&rules, true, 200, headers_of(&h, "cache-control", "public, max-age=30", NULL), &ttl, &stale) == EDGE_STORABLE
          && ttl == 100 && stale == 2000);
    CHECK(policy_of(&rules, true, 200, &empty_headers, NULL, NULL) == EDGE_STORABLE);
    CHECK(policy_of(&rules, true, 200, headers_of(&h, "cache-control", "private", NULL), NULL, NULL) == EDGE_NS_PRIVATE);
    CHECK(policy_of(&rules, true, 200, headers_of(&h, "set-cookie", "a=b", NULL), NULL, NULL) == EDGE_NS_SET_COOKIE);

    current = "vary_parsing";
    edge_buf names = {0};
    edge_headers *response = headers_of(&h, "vary", "Accept-Language, accept-encoding", "vary", "X-Tenant", NULL);
    CHECK(edge_vary_names(response, true, &names) == 2);
    CHECK(strcmp(names.data, "accept-language") == 0 && strcmp(names.data + 16, "x-tenant") == 0);
    edge_buf_free(&names);
    CHECK(edge_vary_names(response, false, &names) == 3);
    edge_buf_free(&names);
    test_headers r;
    edge_headers *request = headers_of(&r, "x-tenant", "a", "x-tenant", "b", NULL);
    CHECK(edge_vary_value_matches(request, "accept-language", 15, false, NULL, 0));
    CHECK(edge_vary_value_matches(request, "x-tenant", 8, true, "a\nb", 3));
    CHECK(!edge_vary_value_matches(request, "x-tenant", 8, true, "a", 1));
    CHECK(!edge_vary_value_matches(request, "x-tenant", 8, true, "a\nb\n", 4));
    CHECK(!edge_vary_value_matches(request, "x-tenant", 8, true, "ab", 2));
    CHECK(!edge_vary_value_matches(request, "x-tenant", 8, false, NULL, 0));
    test_headers e;
    CHECK(!edge_vary_value_matches(headers_of(&e, "x-tenant", "", NULL), "x-tenant", 8, false, NULL, 0));
    CHECK(edge_vary_value_matches(headers_of(&e, "x-tenant", "", NULL), "x-tenant", 8, true, "", 0));
    CHECK(!edge_vary_value_matches(&empty_headers, "x-tenant", 8, true, "", 0));

    current = "conditional_requests";
    edge_buf br = {0};
    edge_encoded_etag("\"pam-abc\"", 9, "br", &br);
    CHECK(strcmp(br.data, "\"pam-abc-br\"") == 0);
    const char *one[] = {"\"pam-abc\""};
    size_t one_length[] = {9};
    const char *two[] = {"\"pam-abc\"", br.data};
    size_t two_length[] = {9, br.length};
    CHECK(edge_if_none_match_matches(headers_of(&h, "if-none-match", "\"x\", W/\"pam-abc\"", NULL), one, one_length, 1));
    CHECK(edge_if_none_match_matches(headers_of(&h, "if-none-match", "*", NULL), one, one_length, 1));
    CHECK(edge_if_none_match_matches(headers_of(&h, "if-none-match", "\"pam-abc-br\"", NULL), two, two_length, 2));
    CHECK(!edge_if_none_match_matches(headers_of(&h, "if-none-match", "\"pam-abd\"", NULL), two, two_length, 2));
    CHECK(!edge_if_none_match_matches(&empty_headers, one, one_length, 1));
    edge_buf_free(&br);
    test_headers stored;
    headers_of(&stored, "last-modified", "Tue, 10 Nov 2026 10:00:00 GMT", NULL);
    CHECK(edge_not_modified_since(headers_of(&h, "if-modified-since", "Tue, 10 Nov 2026 10:00:00 GMT", NULL), &stored.view));
    CHECK(!edge_not_modified_since(headers_of(&h, "if-modified-since", "Tue, 10 Nov 2026 10:00:01 GMT", NULL), &stored.view));

    current = "encoding_negotiation";
    CHECK(edge_negotiate_encoding(headers_of(&h, "accept-encoding", "gzip, deflate, br", NULL), true, true) == EDGE_BROTLI);
    CHECK(edge_negotiate_encoding(headers_of(&h, "accept-encoding", "gzip, br;q=0", NULL), true, true) == EDGE_GZIP);
    CHECK(edge_negotiate_encoding(headers_of(&h, "accept-encoding", "gzip;q=0, br;q=0", NULL), true, true) == EDGE_IDENTITY);
    CHECK(edge_negotiate_encoding(headers_of(&h, "accept-encoding", "*", NULL), true, false) == EDGE_GZIP);
    CHECK(edge_negotiate_encoding(&empty_headers, true, true) == EDGE_IDENTITY);
    CHECK(edge_negotiate_encoding(headers_of(&h, "accept-encoding", "br", NULL), true, false) == EDGE_IDENTITY);
}

static void test_purges_and_tags(void)
{
    current = "purge_lines_round_trip";
    static const char *const ignored_items[] = {"utm_*", NULL};
    edge_strings ignored = {0};
    set_strings(&ignored, ignored_items);
    static const char *const lines[] = {"*", "products", "product:42", "!url /products/42", "!url /products/*",
                                        "!url /a?b=1&a=2", "!url http://example.com/x", NULL};
    for (int i = 0; lines[i] != NULL; i++) {
        edge_purge purge, again;
        CHECK(edge_purge_parse_line(lines[i], strlen(lines[i]), &ignored, &purge));
        edge_buf line = {0};
        edge_purge_to_line(&purge, &line);
        CHECK(edge_purge_parse_line(line.data, line.length, &ignored, &again));
        CHECK(edge_purge_equal(&purge, &again));
        edge_buf_free(&line);
        edge_purge_clear(&purge);
        edge_purge_clear(&again);
    }
    static const char *const bad[] = {"bad tag", "!url relative", "!url ftp://x/y", "!url /a?b=1 &&", "!url /caf\xc3\xa9", NULL};
    for (int i = 0; bad[i] != NULL; i++) {
        edge_purge purge;
        CHECK(!edge_purge_parse_line(bad[i], strlen(bad[i]), &ignored, &purge));
    }
    edge_purge pattern;
    CHECK(edge_url_pattern_parse("https://Example.com/products/*", 30, &ignored, &pattern));
    CHECK(edge_url_pattern_matches(&pattern, "example.com", "/products/42", "page=2"));
    CHECK(!edge_url_pattern_matches(&pattern, "other.com", "/products/42", ""));
    edge_purge_clear(&pattern);
    CHECK(edge_url_pattern_parse("/p?b=1&a=2&utm_x=1", 18, &ignored, &pattern));
    CHECK(edge_url_pattern_matches(&pattern, "any", "/p", "a=2&b=1"));
    CHECK(!edge_url_pattern_matches(&pattern, "any", "/p", "a=2"));
    edge_purge_clear(&pattern);
    CHECK(edge_url_pattern_parse("/p", 2, &ignored, &pattern));
    CHECK(edge_url_pattern_matches(&pattern, "any", "/p", "a=2"));
    CHECK(!edge_url_pattern_matches(&pattern, "any", "/p/x", ""));
    edge_purge_clear(&pattern);
    edge_strings_free(&ignored);

    current = "tags_are_validated_and_bounded";
    char tags[EDGE_MAX_TAGS][EDGE_MAX_TAG_BYTES + 1];
    size_t count = 0;
    const char *value = "products, product:42 bad!tag products";
    edge_parse_tags(value, strlen(value), tags, &count);
    CHECK(count == 2 && strcmp(tags[0], "products") == 0 && strcmp(tags[1], "product:42") == 0);
    edge_buf many = {0};
    for (int i = 0; i < 200; i++) {
        edge_buf_printf(&many, "%st%d", i > 0 ? "," : "", i);
    }
    count = 0;
    edge_parse_tags(many.data, many.length, tags, &count);
    CHECK(count == EDGE_MAX_TAGS);
    edge_buf_free(&many);
}

/* ---- store ---- */

static void test_store_basics(void)
{
    edge_cache_config config;
    base_config(&config);
    edge_key key = {0};
    test_headers h, r;
    uint64_t now = 1000;

    current = "stores_and_serves_public_responses";
    edge_cache *cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    CHECK(hit_body(cache, &key, &empty_headers, now) == NULL);
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "public, s-maxage=60", NULL), "hello", now) != NULL);
    const char *body = hit_body(cache, &key, &empty_headers, now);
    CHECK(body != NULL && strcmp(body, "hello") == 0);
    invariants(cache);
    edge_cache_free(cache);

    current = "response_vary_partitions_variants";
    cache = edge_cache_new(&config);
    test_headers en, pt, mixed;
    headers_of(&en, "accept-language", "en", NULL);
    headers_of(&pt, "accept-language", "pt", NULL);
    headers_of(&mixed, "accept-language", "en", "accept-language", "pt", NULL);
    edge_headers *response = headers_of(&h, "cache-control", "s-maxage=60", "vary", "Accept-Language", NULL);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &en.view, &key);
    CHECK(store(cache, &key, &en.view, response, "en", now) != NULL);
    CHECK(store(cache, &key, &pt.view, response, "pt", now) != NULL);
    body = hit_body(cache, &key, &en.view, now);
    CHECK(body != NULL && strcmp(body, "en") == 0);
    body = hit_body(cache, &key, &pt.view, now);
    CHECK(body != NULL && strcmp(body, "pt") == 0);
    CHECK(hit_body(cache, &key, &empty_headers, now) == NULL);
    CHECK(hit_body(cache, &key, &mixed.view, now) == NULL);
    invariants(cache);
    edge_cache_free(cache);

    current = "vary_on_cookie_never_shares_between_sessions";
    config.requests.allow_cookies = true;
    cache = edge_cache_new(&config);
    test_headers alice, bob;
    headers_of(&alice, "cookie", "session=alice", NULL);
    headers_of(&bob, "cookie", "session=bob", NULL);
    edge_key bob_key = {0};
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &alice.view, &key);
    CHECK(store(cache, &key, &alice.view, headers_of(&h, "cache-control", "s-maxage=60", "vary", "Cookie", NULL), "alice", now)
          != NULL);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &bob.view, &bob_key);
    CHECK(SAME_PRIMARY(key, bob_key));
    CHECK(hit_body(cache, &key, &bob.view, now) == NULL);
    CHECK(hit_body(cache, &key, &empty_headers, now) == NULL);
    body = hit_body(cache, &key, &alice.view, now);
    CHECK(body != NULL && strcmp(body, "alice") == 0);
    edge_buf_free(&bob_key.storage);
    edge_cache_free(cache);
    config.requests.allow_cookies = false;

    current = "credentials_disable_the_cache_by_default";
    cache = edge_cache_new(&config);
    CHECK(key_for(cache, "GET", "http", "example.com", "/page", NULL, headers_of(&r, "cookie", "session=alice", NULL), &key)
          != EDGE_KEY_OK);
    CHECK(key_for(cache, "GET", "http", "example.com", "/page", NULL, headers_of(&r, "authorization", "Bearer alice", NULL), &key)
          != EDGE_KEY_OK);
    CHECK(key_for(cache, "GET", "http", "example.com", "/page", NULL, headers_of(&r, "Cookie", "", NULL), &key) != EDGE_KEY_OK);

    current = "uncacheable_answers_evict";
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", NULL), "public", now) != NULL);
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "private, max-age=60", NULL), "x", now) == NULL);
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", "set-cookie", "a=b", NULL), "x", now)
          == NULL);
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "no-store", NULL), "x", now) == NULL);
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", "vary", "*", NULL), "x", now) == NULL);
    edge_cache_reject(cache, &key, &empty_headers);
    CHECK(hit_body(cache, &key, &empty_headers, now) == NULL);
    CHECK(edge_cache_get_stats(cache).uncacheable == 1);
    current = "uncacheable_answers_stop_collapsing_for_a_while";
    CHECK(!edge_cache_recently_uncacheable(cache, &key, now));
    edge_cache_remember_uncacheable(cache, &key, now);
    CHECK(edge_cache_recently_uncacheable(cache, &key, now + 9999));
    CHECK(!edge_cache_recently_uncacheable(cache, &key, now + 10000));
    edge_cache_remember_uncacheable(cache, &key, now);
    CHECK(edge_cache_recently_uncacheable(cache, &key, now));
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", NULL), "again", now) != NULL);
    CHECK(!edge_cache_recently_uncacheable(cache, &key, now)); /* a store forgets it */
    invariants(cache);
    edge_cache_free(cache);

    current = "a_purge_during_a_fetch_prevents_storing_its_response";
    cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    uint64_t epoch = edge_cache_epoch(cache);
    edge_purge unrelated = {.kind = EDGE_PURGE_TAG, .tag = "unrelated"};
    edge_cache_purge(cache, &unrelated, 1);
    struct iovec part = {"old", 3};
    response = headers_of(&h, "cache-control", "s-maxage=60", NULL);
    CHECK(edge_cache_store(cache, &key, &empty_headers, 200, response, &part, 1, 3, 60000, 0, NULL, 0, epoch, now) == NULL);
    edge_cache_free(cache);

    current = "oversized_objects_are_not_stored";
    config.max_object_bytes = 1000;
    cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/big", NULL, &empty_headers, &key);
    char big[1002];
    memset(big, 'x', 1001);
    big[1001] = '\0';
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", NULL), big, now) == NULL);
    CHECK(edge_cache_get_stats(cache).entries == 0);
    edge_cache_free(cache);
    config.max_object_bytes = 1024 * 1024;

    current = "variants_per_url_are_bounded";
    cache = edge_cache_new(&config);
    response = headers_of(&h, "cache-control", "s-maxage=60", "vary", "x-variant", NULL);
    for (int i = 0; i < 200; i++) {
        char value[16];
        snprintf(value, sizeof value, "%d", i);
        headers_of(&r, "x-variant", value, NULL);
        key_for(cache, "GET", "http", "example.com", "/page", NULL, &r.view, &key);
        CHECK(store(cache, &key, &r.view, response, value, now) != NULL);
    }
    CHECK(edge_cache_get_stats(cache).entries == EDGE_MAX_VARIANTS);
    invariants(cache);
    edge_cache_free(cache);

    current = "expired_entries_are_misses_and_stale_ones_are_flagged";
    config.responses.max_ttl_ms = 30;
    cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    CHECK(store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60, stale-while-revalidate=60", NULL), "x",
                now)
          != NULL);
    edge_entry *entry;
    CHECK(edge_cache_lookup(cache, &key, &empty_headers, now, &entry) == EDGE_HIT_FRESH);
    CHECK(edge_cache_lookup(cache, &key, &empty_headers, now + 40, &entry) == EDGE_HIT_STALE);
    CHECK(edge_cache_lookup(cache, &key, &empty_headers, now + 70, &entry) == EDGE_MISS);
    CHECK(edge_cache_get_stats(cache).entries == 0);
    invariants(cache);
    edge_cache_free(cache);
    config.responses.max_ttl_ms = 86400000;

    current = "applications_etags_are_kept";
    cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    entry = store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", "etag", "\"v1\"", NULL), "x", now);
    CHECK(entry != NULL);
    edge_rendered rendered;
    CHECK(edge_cache_render(cache, entry, "HIT", headers_of(&r, "if-none-match", "\"v1\"", NULL), now, &rendered)
          && rendered.status == 304);
    edge_cache_free(cache);

    current = "stored_headers_exclude_hop_by_hop_and_tag_fields";
    cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    entry = store(cache, &key, &empty_headers,
                  headers_of(&h, "cache-control", "s-maxage=60", "connection", "close", "date", "Tue, 10 Nov 2026 10:00:00 GMT",
                             "pam-cache-tags", "a", "x-custom", "kept", NULL),
                  "x", now);
    CHECK(entry != NULL && edge_cache_render(cache, entry, "HIT", &empty_headers, now, &rendered));
    CHECK(rendered_header(&rendered, "connection") == NULL);
    CHECK(rendered_header(&rendered, "date") == NULL);
    CHECK(rendered_header(&rendered, "pam-cache-tags") == NULL);
    CHECK(header_equals(rendered_header(&rendered, "x-custom"), "kept"));
    CHECK(header_equals(rendered_header(&rendered, "age"), "0"));
    edge_cache_free(cache);
    edge_buf_free(&key.storage);
    free_config(&config);
}

static void test_shared_bodies(void)
{
    edge_cache_config config;
    base_config(&config);
    edge_key key = {0};
    test_headers h;
    edge_rendered rendered;
    uint64_t now = 1000;

    current = "a_shared_body_outlives_its_entry";
    edge_cache *cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    edge_entry *entry = store(cache, &key, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", NULL),
                              "shared bytes", now);
    CHECK(entry != NULL && edge_cache_render(cache, entry, "HIT", &empty_headers, now, &rendered));
    char *first = edge_entry_share(entry);
    char *second = edge_entry_share(entry);
    CHECK(((uintptr_t) first & 1u) != 0 && first == second);
    /* the transports send the entry's own bytes, not a copy */
    size_t stored_length = 0;
    CHECK(rendered.body == edge_entry_body(entry, &stored_length) && rendered.body_length == 12 && stored_length == 12);
    const char *body = rendered.body;
    /* purged and the cache gone while two responses still send the body */
    edge_purge all = {.kind = EDGE_PURGE_ALL};
    CHECK(edge_cache_purge(cache, &all, 1) == 1);
    CHECK(hit_body(cache, &key, &empty_headers, now) == NULL);
    edge_cache_free(cache);
    CHECK(memcmp(body, "shared bytes", 12) == 0);
    pamc_owned_free(first);
    CHECK(memcmp(body, "shared bytes", 12) == 0);
    pamc_owned_free(second); /* the last reference frees the entry (ASan / LSan check both ways) */
    edge_buf_free(&key.storage);

    current = "owned_free_frees_a_plain_block";
    char *plain = malloc(8);
    CHECK(plain != NULL && ((uintptr_t) plain & 1u) == 0);
    pamc_owned_free(plain); /* LSan: freed */
    pamc_owned_free(NULL);
    free_config(&config);
}

static void test_purges_and_lru(void)
{
    edge_cache_config config;
    base_config(&config);
    edge_key products = {0}, product = {0}, home = {0}, key = {0};
    test_headers h;
    uint64_t now = 1000;

    current = "purges_by_tag_url_and_all";
    edge_cache *cache = edge_cache_new(&config);
    key_for(cache, "GET", "http", "example.com", "/products", NULL, &empty_headers, &products);
    key_for(cache, "GET", "http", "example.com", "/products/42", "a=1", &empty_headers, &product);
    key_for(cache, "GET", "http", "example.com", "/", NULL, &empty_headers, &home);
    CHECK(store(cache, &products, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", "pam-cache-tags", "products", NULL),
                "list", now)
          != NULL);
    CHECK(store(cache, &product, &empty_headers,
                headers_of(&h, "cache-control", "s-maxage=60", "pam-cache-tags", "products, product:42", NULL), "one", now)
          != NULL);
    CHECK(store(cache, &home, &empty_headers, headers_of(&h, "cache-control", "s-maxage=60", "pam-cache-tags", "home", NULL),
                "home", now)
          != NULL);
    edge_purge tag = {.kind = EDGE_PURGE_TAG, .tag = "product:42"};
    CHECK(edge_cache_purge(cache, &tag, 1) == 1);
    CHECK(hit_body(cache, &product, &empty_headers, now) == NULL);
    CHECK(hit_body(cache, &products, &empty_headers, now) != NULL);
    CHECK(store(cache, &product, &empty_headers,
                headers_of(&h, "cache-control", "s-maxage=60", "pam-cache-tags", "product:42", NULL), "one", now)
          != NULL);
    edge_strings none = {0};
    edge_purge pattern;
    edge_url_pattern_parse("/products/42?a=2", 16, &none, &pattern);
    CHECK(edge_cache_purge(cache, &pattern, 1) == 0);
    edge_purge_clear(&pattern);
    edge_url_pattern_parse("/products/*", 11, &none, &pattern);
    CHECK(edge_cache_purge(cache, &pattern, 1) == 1);
    edge_purge_clear(&pattern);
    edge_url_pattern_parse("http://other.test/products", 26, &none, &pattern);
    CHECK(edge_cache_purge(cache, &pattern, 1) == 0);
    edge_purge_clear(&pattern);
    edge_url_pattern_parse("http://example.com/products", 27, &none, &pattern);
    CHECK(edge_cache_purge(cache, &pattern, 1) == 1);
    edge_purge_clear(&pattern);
    edge_purge all = {.kind = EDGE_PURGE_ALL};
    CHECK(edge_cache_purge(cache, &all, 1) == 1);
    CHECK(edge_cache_get_stats(cache).entries == 0 && edge_cache_get_stats(cache).bytes == 0);
    invariants(cache);
    edge_cache_free(cache);

    current = "lru_respects_byte_and_entry_bounds";
    config.max_bytes = 64 * 1024;
    config.max_entries = 40;
    cache = edge_cache_new(&config);
    char body[3001];
    memset(body, 'x', 3000);
    body[3000] = '\0';
    edge_headers *response = headers_of(&h, "cache-control", "s-maxage=60", NULL);
    edge_key hot = {0};
    key_for(cache, "GET", "http", "example.com", "/hot", NULL, &empty_headers, &hot);
    CHECK(store(cache, &hot, &empty_headers, response, body, now) != NULL);
    bool hot_kept = true;
    for (int i = 0; i < 5000; i++) {
        char path[32];
        snprintf(path, sizeof path, "/cold/%d", i);
        key_for(cache, "GET", "http", "example.com", path, NULL, &empty_headers, &key);
        if (store(cache, &key, &empty_headers, response, body, now) == NULL) {
            CHECK(!"store failed");
        }
        hot_kept = hot_kept && hit_body(cache, &hot, &empty_headers, now) != NULL;
        if (i % 97 == 0) {
            invariants(cache);
        }
    }
    CHECK(hot_kept);
    edge_cache_stats stats = edge_cache_get_stats(cache);
    CHECK(stats.bytes <= 64 * 1024);
    CHECK(stats.entries <= 40);
    CHECK(stats.evictions > 4000);
    invariants(cache);
    edge_cache_free(cache);
    edge_buf_free(&hot.storage);
    edge_buf_free(&products.storage);
    edge_buf_free(&product.storage);
    edge_buf_free(&home.storage);
    edge_buf_free(&key.storage);
    free_config(&config);
}

static bool gunzip(const char *data, size_t length, const char *expected)
{
    size_t expected_length = strlen(expected);
    char *out = malloc(expected_length + 16);
    z_stream stream = {0};
    inflateInit2(&stream, 15 + 16);
    stream.next_in = (Bytef *) data;
    stream.avail_in = (uInt) length;
    stream.next_out = (Bytef *) out;
    stream.avail_out = (uInt) expected_length + 16;
    int status = inflate(&stream, Z_FINISH);
    bool ok = status == Z_STREAM_END && stream.total_out == expected_length && memcmp(out, expected, expected_length) == 0;
    inflateEnd(&stream);
    free(out);
    return ok;
}

static bool unbrotli(const char *data, size_t length, const char *expected)
{
    size_t expected_length = strlen(expected);
    size_t out_length = expected_length + 16;
    uint8_t *out = malloc(out_length);
    bool ok = BrotliDecoderDecompress(length, (const uint8_t *) data, &out_length, out) == BROTLI_DECODER_RESULT_SUCCESS
        && out_length == expected_length && memcmp(out, expected, expected_length) == 0;
    free(out);
    return ok;
}

static void test_encoded_responses(void)
{
    current = "conditional_head_and_encoded_responses";
    edge_cache_config config;
    base_config(&config);
    config.compress = true;
    edge_cache *cache = edge_cache_new(&config);
    edge_key key = {0};
    test_headers h, r;
    uint64_t now = 1000;
    key_for(cache, "GET", "http", "example.com", "/page", NULL, &empty_headers, &key);
    edge_buf body = {0};
    for (int i = 0; i < 200; i++) {
        edge_buf_str(&body, "<p>hello world</p>");
    }
    edge_entry *entry = store(cache, &key, &empty_headers,
                              headers_of(&h, "cache-control", "s-maxage=60", "content-type", "text/html; charset=utf-8", NULL),
                              body.data, now);
    CHECK(entry != NULL);
    edge_compress_wait();
    CHECK(edge_entry_has_encodings(entry));
    invariants(cache);

    edge_rendered rendered;
    CHECK(edge_cache_render(cache, entry, "HIT", &empty_headers, now, &rendered) && rendered.status == 200);
    CHECK(rendered.body_length == body.length && memcmp(rendered.body, body.data, body.length) == 0);
    char etag[64];
    snprintf(etag, sizeof etag, "%.*s", (int) rendered_header(&rendered, "etag")->value_length,
             rendered_header(&rendered, "etag")->value);
    CHECK(header_equals(rendered_header(&rendered, "x-pam-cache"), "HIT"));
    const pamc_header_view *vary = rendered_header(&rendered, "vary");
    CHECK(vary != NULL && memmem(vary->value, vary->value_length, "Accept-Encoding", 15) != NULL);

    CHECK(edge_cache_render(cache, entry, "HIT", headers_of(&r, "accept-encoding", "gzip, br", NULL), now, &rendered));
    CHECK(header_equals(rendered_header(&rendered, "content-encoding"), "br"));
    char br_etag[64];
    snprintf(br_etag, sizeof br_etag, "%.*s", (int) rendered_header(&rendered, "etag")->value_length,
             rendered_header(&rendered, "etag")->value);
    CHECK(strcmp(br_etag, etag) != 0);
    CHECK(unbrotli(rendered.body, rendered.body_length, body.data));

    CHECK(edge_cache_render(cache, entry, "HIT", headers_of(&r, "accept-encoding", "gzip", NULL), now, &rendered));
    CHECK(header_equals(rendered_header(&rendered, "content-encoding"), "gzip"));
    CHECK(gunzip(rendered.body, rendered.body_length, body.data));

    char weak[80];
    snprintf(weak, sizeof weak, "W/%s", etag);
    const char *validators[] = {etag, br_etag, weak};
    for (int i = 0; i < 3; i++) {
        CHECK(edge_cache_render(cache, entry, "HIT", headers_of(&r, "if-none-match", validators[i], NULL), now, &rendered));
        CHECK(rendered.status == 304 && rendered.body_length == 0);
        CHECK(rendered_header(&rendered, "etag") != NULL);
        CHECK(rendered_header(&rendered, "content-type") == NULL);
    }
    CHECK(edge_cache_render(cache, entry, "HIT", headers_of(&r, "if-none-match", "\"other\"", NULL), now, &rendered)
          && rendered.status == 200);
    CHECK(edge_cache_get_stats(cache).not_modified == 3);
    edge_buf_free(&body);
    edge_buf_free(&key.storage);
    edge_cache_free(cache);
    edge_compress_shutdown();
    free_config(&config);
}

static size_t entries_of(edge_cache *cache)
{
    return (size_t) edge_cache_get_stats(cache).entries;
}

static void append_file(const char *path, const char *text)
{
    FILE *file = fopen(path, "a");
    fputs(text, file);
    fclose(file);
}

static void test_invalidation_log(void)
{
    current = "invalidation_log_round_trip_rotation_and_truncation";
    char directory[256], path[300];
    snprintf(directory, sizeof directory, "%s/pam-edge-log-%d", getenv("TMPDIR") != NULL ? getenv("TMPDIR") : "/tmp",
             (int) getpid());
    snprintf(path, sizeof path, "%s/nested/log", directory);
    edge_cache_config config;
    base_config(&config);
    config.invalidation_log = strdup(path);
    edge_cache *reader = edge_cache_new(&config);
    test_headers tagged, plain;
    headers_of(&tagged, "cache-control", "s-maxage=60", "pam-cache-tags", "products", NULL);
    headers_of(&plain, "cache-control", "s-maxage=60", NULL);
    edge_key key = {0};
    uint64_t now = 1000;
#define FILL(cache)                                                                                                            \
    do {                                                                                                                       \
        for (int i = 0; i < 3; i++) {                                                                                         \
            char p[16];                                                                                                        \
            snprintf(p, sizeof p, "/p/%d", i);                                                                                 \
            key_for(cache, "GET", "http", "example.com", p, NULL, &empty_headers, &key);                                     \
            store(cache, &key, &empty_headers, &tagged.view, "x", now);                                                       \
        }                                                                                                                      \
        key_for(cache, "GET", "http", "example.com", "/other", NULL, &empty_headers, &key);                                  \
        store(cache, &key, &empty_headers, &plain.view, "x", now);                                                            \
    } while (0)
    FILL(reader);
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 4);

    edge_cache *writer = edge_cache_new(&config);
    edge_purge products = {.kind = EDGE_PURGE_TAG, .tag = "products"};
    CHECK(edge_cache_purge_everywhere(writer, &products, 1) >= 0);
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 1);

    edge_strings none = {0};
    edge_purge other;
    edge_url_pattern_parse("/other", 6, &none, &other);
    char error[256];
    CHECK(edge_publish_invalidations(path, &other, 1, error, sizeof error) == 0);
    edge_purge_clear(&other);
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 0);

    FILL(reader);
    append_file(path, "prod");
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 4);
    append_file(path, "ucts\n");
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 1);

    FILL(reader);
    FILE *truncate = fopen(path, "w");
    fclose(truncate);
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 0);
    FILL(reader);
    char long_tag[101];
    memset(long_tag, 't', 100);
    long_tag[100] = '\0';
    edge_purge *big = calloc(12000, sizeof *big);
    for (int i = 0; i < 12000; i++) {
        big[i] = (edge_purge) {.kind = EDGE_PURGE_TAG, .tag = long_tag};
    }
    CHECK(edge_publish_invalidations(path, big, 12000, error, sizeof error) == 0);
    free(big);
    struct stat st;
    CHECK(stat(path, &st) == 0 && st.st_size < 1024);
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 0);

    FILL(reader);
    append_file(path, "bad tag!\n!url relative\n");
    edge_cache_synchronize(reader, true, now);
    CHECK(entries_of(reader) == 4);
    invariants(reader);
    edge_cache_free(reader);
    edge_cache_free(writer);
    edge_buf_free(&key.storage);
    free_config(&config);
    unlink(path);
    char nested[300];
    snprintf(nested, sizeof nested, "%s/nested", directory);
    rmdir(nested);
    rmdir(directory);
}

/* ---- randomized model check (src/page_cache/tests.rs) ---- */

static uint64_t rng;
static uint64_t next_random(void)
{
    rng ^= rng >> 12;
    rng ^= rng << 25;
    rng ^= rng >> 27;
    return rng * 0x2545f4914f6cdd1dull;
}
static size_t below(size_t bound) { return (size_t) (next_random() % bound); }
static bool chance(size_t percent) { return below(100) < percent; }

static const char *const QUERY_PAIRS[] = {"a=1", "b=2", "a=3", "a.b=4", "a_b=5", "x[]=1", "x[]=2", "%61=9", "utm_source=z", "c=", "page=2"};

/* What PHP's $_GET holds (minus utm_*), canonical text. */
static void php_query(const char *query, edge_buf *out)
{
    char names[16][32], values[16][32];
    int arrays[16];
    int count = 0;
    char copy[256];
    snprintf(copy, sizeof copy, "%s", query);
    for (char *save = NULL, *pair = strtok_r(copy, "&", &save); pair != NULL; pair = strtok_r(NULL, "&", &save)) {
        char *eq = strchr(pair, '=');
        const char *raw_value = eq != NULL ? eq + 1 : "";
        if (eq != NULL) {
            *eq = '\0';
        }
        char name[32];
        size_t n = 0;
        for (const char *p = pair; *p != '\0' && n < 31; p++) {
            if (p[0] == '%' && p[1] != '\0' && p[2] != '\0') {
                char hex[3] = {p[1], p[2], 0};
                name[n++] = (char) strtol(hex, NULL, 16);
                p += 2;
            } else {
                name[n++] = *p == '+' ? ' ' : *p;
            }
        }
        name[n] = '\0';
        if (n >= 4 && memcmp(name, "utm_", 4) == 0) {
            continue;
        }
        int array = 0;
        if (n >= 2 && strcmp(name + n - 2, "[]") == 0) {
            name[n - 2] = '\0';
            array = 1;
        }
        for (char *p = name; *p != '\0'; p++) {
            if (*p == '.' || *p == ' ') {
                *p = '_';
            }
        }
        int found = -1;
        for (int i = 0; i < count; i++) {
            if (strcmp(names[i], name) == 0 && arrays[i] == array) {
                found = i;
            }
        }
        if (found >= 0 && !array) {
            snprintf(values[found], sizeof values[found], "%s", raw_value);
        } else if (found >= 0) {
            size_t used = strlen(values[found]);
            snprintf(values[found] + used, sizeof values[found] - used, ",%s", raw_value);
        } else if (count < 16) {
            snprintf(names[count], sizeof names[count], "%s", name);
            snprintf(values[count], sizeof values[count], "%s", raw_value);
            arrays[count++] = array;
        }
    }
    /* sorted by name */
    for (int i = 0; i < count; i++) {
        for (int j = i + 1; j < count; j++) {
            if (strcmp(names[j], names[i]) < 0 || (strcmp(names[j], names[i]) == 0 && arrays[j] < arrays[i])) {
                char t[32];
                int a;
                memcpy(t, names[i], 32); memcpy(names[i], names[j], 32); memcpy(names[j], t, 32);
                memcpy(t, values[i], 32); memcpy(values[i], values[j], 32); memcpy(values[j], t, 32);
                a = arrays[i]; arrays[i] = arrays[j]; arrays[j] = a;
            }
        }
    }
    for (int i = 0; i < count; i++) {
        edge_buf_printf(out, "%s%s=%s;", names[i], arrays[i] ? "[]" : "", values[i]);
    }
}

enum { R_PUBLIC, R_VARY_TENANT, R_VARY_LANGUAGE_TENANT, R_VARY_COOKIE, R_VARY_AUTHORIZATION, R_SET_COOKIE, R_PRIVATE,
       R_NO_STORE, R_NO_CACHE, R_PLAIN, R_VARY_STAR, R_MAX_AGE_ONLY, R_SHARED_PRIVATE, R_SHARED_UPPER_PRIVATE, R_COUNT };

static bool storable(int response)
{
    return response <= R_VARY_AUTHORIZATION;
}

static edge_headers *app_headers(int response, test_headers *h)
{
    switch (response) {
    case R_PUBLIC: return headers_of(h, "cache-control", "public, s-maxage=60", "pam-cache-tags", "t1", NULL);
    case R_VARY_TENANT: return headers_of(h, "cache-control", "s-maxage=60", "vary", "X-Tenant", NULL);
    case R_VARY_LANGUAGE_TENANT:
        return headers_of(h, "cache-control", "s-maxage=60", "vary", "accept-language", "vary", "x-tenant, accept-encoding", NULL);
    case R_VARY_COOKIE: return headers_of(h, "cache-control", "s-maxage=60", "vary", "Cookie", NULL);
    case R_VARY_AUTHORIZATION: return headers_of(h, "cache-control", "s-maxage=60", "vary", "Authorization", NULL);
    case R_SET_COOKIE: return headers_of(h, "cache-control", "public, s-maxage=60", "set-cookie", "session=new", NULL);
    case R_PRIVATE: return headers_of(h, "cache-control", "private, max-age=60", NULL);
    case R_NO_STORE: return headers_of(h, "cache-control", "public, s-maxage=60, no-store", NULL);
    case R_NO_CACHE: return headers_of(h, "cache-control", "public, s-maxage=60, no-cache", NULL);
    case R_PLAIN: return headers_of(h, NULL);
    case R_VARY_STAR: return headers_of(h, "cache-control", "s-maxage=60", "vary", "*", NULL);
    case R_MAX_AGE_ONLY: return headers_of(h, "cache-control", "max-age=60", NULL);
    case R_SHARED_PRIVATE: return headers_of(h, "cache-control", "public, s-maxage=60", "cache-control", "private", NULL);
    default: return headers_of(h, "cache-control", "S-MAXAGE=60, PRIVATE", NULL);
    }
}

/* Observed fields: scheme|host|path|query|forwarded|cookie|authorization|tenant|language */
enum { OBS_SCHEME, OBS_HOST, OBS_PATH, OBS_QUERY, OBS_FORWARDED, OBS_COOKIE, OBS_AUTHORIZATION, OBS_TENANT, OBS_LANGUAGE, OBS_COUNT };

static void observed_text(char fields[OBS_COUNT][160], int response, bool blank_unvaried, edge_buf *out)
{
    bool varies[OBS_COUNT] = {0};
    if (response == R_VARY_TENANT) {
        varies[OBS_TENANT] = true;
    } else if (response == R_VARY_LANGUAGE_TENANT) {
        varies[OBS_TENANT] = varies[OBS_LANGUAGE] = true;
    } else if (response == R_VARY_COOKIE) {
        varies[OBS_COOKIE] = true;
    } else if (response == R_VARY_AUTHORIZATION) {
        varies[OBS_AUTHORIZATION] = true;
    }
    for (int i = 0; i < OBS_COUNT; i++) {
        bool blank = blank_unvaried && i >= OBS_COOKIE && !varies[i];
        edge_buf_printf(out, "%s\x02", blank ? "_" : fields[i]);
    }
}

typedef struct model_config {
    bool allow_cookies, allow_authorization;
    size_t max_bytes;
} model_config;

static void run_model(uint64_t seed, int operations, const model_config *model, size_t *hits_out, size_t *stores_out)
{
    edge_cache_config config;
    base_config(&config);
    config.requests.allow_cookies = model->allow_cookies;
    config.requests.allow_authorization = model->allow_authorization;
    config.max_bytes = model->max_bytes;
    config.max_entries = 64;
    edge_cache *cache = edge_cache_new(&config);
    edge_key key = {0};
    rng = seed | 1;
    size_t hits = 0, stores = 0;
    uint64_t now = 1000;
    for (int op = 0; op < operations; op++) {
        if (chance(1)) {
            edge_purge purge = {0};
            switch (below(3)) {
            case 0: purge.kind = EDGE_PURGE_ALL; break;
            case 1: purge.kind = EDGE_PURGE_TAG; purge.tag = strdup("t1"); break;
            default: edge_url_pattern_parse("/page", 5, &config.requests.ignored_query_params, &purge);
            }
            edge_cache_purge(cache, &purge, 1);
            edge_purge_clear(&purge);
            continue;
        }
        static const char *const hosts[] = {"example.com", "Example.com", "other.test"};
        static const char *const schemes[] = {"http", "https"};
        static const char *const paths[] = {"/", "/page", "/page/", "/Page", "/a/../page"};
        const char *host = hosts[below(3)];
        const char *scheme = schemes[below(2)];
        const char *path = paths[below(5)];
        char query[128] = "";
        bool has_query = !chance(30);
        if (has_query) {
            size_t count = below(4);
            for (size_t i = 0; i < count; i++) {
                size_t used = strlen(query);
                snprintf(query + used, sizeof query - used, "%s%s", i > 0 ? "&" : "", QUERY_PAIRS[below(11)]);
            }
        }
        test_headers request = {0};
        size_t count = 0;
        char fields[OBS_COUNT][160];
        memset(fields, 0, sizeof fields);
        struct { const char *name; const char *const *values; size_t value_count; size_t percent; int field; } maybe[] = {
            {"cookie", (const char *const[]) {"session=alice", "session=bob", "session=carol; theme=dark", ""}, 4, 40, OBS_COOKIE},
            {"authorization", (const char *const[]) {"Bearer alice", "Bearer bob", "Basic Y2Fyb2w6eA=="}, 3, 25, OBS_AUTHORIZATION},
            {"x-tenant", (const char *const[]) {"acme", "globex", "ACME"}, 3, 40, OBS_TENANT},
            {"accept-language", (const char *const[]) {"en", "pt-BR", "en, pt"}, 3, 40, OBS_LANGUAGE},
            {"x-forwarded-host", (const char *const[]) {"evil.test", "example.com"}, 2, 10, OBS_FORWARDED},
            {"accept-encoding", (const char *const[]) {"gzip", "br", "identity"}, 3, 40, -1},
        };
        for (size_t m = 0; m < sizeof maybe / sizeof maybe[0]; m++) {
            snprintf(fields[maybe[m].field >= 0 ? maybe[m].field : 0], 0, "%s", "");
            if (maybe[m].field >= 0) {
                snprintf(fields[maybe[m].field], sizeof fields[0], "None");
            }
            if (!chance(maybe[m].percent)) {
                continue;
            }
            const char *value = maybe[m].values[below(maybe[m].value_count)];
            request.items[count++] = (pamc_header_view) {maybe[m].name, strlen(maybe[m].name), value, strlen(value)};
            char joined[160];
            snprintf(joined, sizeof joined, "Some(%s", value);
            if (chance(5)) {
                const char *again = maybe[m].values[below(maybe[m].value_count)];
                request.items[count++] = (pamc_header_view) {maybe[m].name, strlen(maybe[m].name), again, strlen(again)};
                size_t used = strlen(joined);
                snprintf(joined + used, sizeof joined - used, "\n%s", again);
            }
            size_t used = strlen(joined);
            snprintf(joined + used, sizeof joined - used, ")");
            if (maybe[m].field >= 0) {
                snprintf(fields[maybe[m].field], sizeof fields[0], "%s", joined);
            }
        }
        request.view.items = request.items;
        request.view.count = count;
        snprintf(fields[OBS_SCHEME], sizeof fields[0], "%s", scheme);
        for (size_t i = 0; i <= strlen(host); i++) {
            char c = host[i];
            fields[OBS_HOST][i] = (char) (c >= 'A' && c <= 'Z' ? c + 32 : c);
        }
        snprintf(fields[OBS_PATH], sizeof fields[0], "%s", path);
        edge_buf php = {0};
        edge_buf_reserve(&php, 0);
        php_query(query, &php);
        snprintf(fields[OBS_QUERY], sizeof fields[0], "%s", php.data);
        edge_buf_free(&php);
        const char *method = chance(10) ? "HEAD" : "GET";
        if (edge_request_key(&config.requests, method, strlen(method), scheme, host, strlen(host), path, strlen(path),
                             has_query ? query : NULL, strlen(query), has_query, &request.view, &key)
            != EDGE_KEY_OK) {
            continue;
        }
        edge_entry *entry = NULL;
        if (edge_cache_lookup(cache, &key, &request.view, now, &entry) != EDGE_MISS) {
            size_t length;
            const char *body = edge_entry_body(entry, &length);
            int response = atoi(body);
            const char *stored = strchr(body, '\x01') + 1;
            CHECK(storable(response));
            edge_buf served = {0}, expected = {0};
            /* stored observed text, then re-blank both with this response's Vary */
            char stored_fields[OBS_COUNT][160];
            const char *at = stored;
            for (int i = 0; i < OBS_COUNT; i++) {
                const char *end = strchr(at, '\x02');
                snprintf(stored_fields[i], sizeof stored_fields[i], "%.*s", (int) (end - at), at);
                at = end + 1;
            }
            observed_text(stored_fields, response, true, &served);
            observed_text(fields, response, true, &expected);
            bool same = served.length == expected.length && memcmp(served.data, expected.data, served.length) == 0;
            CHECK(same);
            if (!same) {
                fprintf(stderr, "  served %s\n  wanted %s\n", served.data, expected.data);
            }
            if (!config.requests.allow_cookies) {
                CHECK(strcmp(fields[OBS_COOKIE], "None") == 0);
                CHECK(strcmp(stored_fields[OBS_COOKIE], "None") == 0);
            }
            if (!config.requests.allow_authorization) {
                CHECK(strcmp(fields[OBS_AUTHORIZATION], "None") == 0);
                CHECK(strcmp(stored_fields[OBS_AUTHORIZATION], "None") == 0);
            }
            edge_rendered rendered;
            CHECK(edge_cache_render(cache, entry, "HIT", &request.view, now, &rendered));
            for (size_t i = 0; i < rendered.header_count; i++) {
                CHECK(!edge_name_is(rendered.headers[i].name, rendered.headers[i].name_length, "set-cookie"));
            }
            edge_buf_free(&served);
            edge_buf_free(&expected);
            hits++;
            continue;
        }
        if (key.head) {
            continue;
        }
        int response = (int) below(R_COUNT);
        test_headers app;
        edge_headers *response_headers = app_headers(response, &app);
        char tags[EDGE_MAX_TAGS][EDGE_MAX_TAG_BYTES + 1];
        size_t tag_count = 0;
        edge_cache_collect_tags(cache, response_headers, tags, &tag_count);
        uint64_t epoch = edge_cache_epoch(cache), ttl, stale;
        if (edge_cache_store_policy(cache, &key, 200, response_headers, &ttl, &stale) == EDGE_STORABLE) {
            CHECK(storable(response));
            edge_buf body = {0};
            edge_buf_printf(&body, "%d\x01", response);
            observed_text(fields, response, false, &body);
            struct iovec part = {body.data, body.length};
            if (edge_cache_store(cache, &key, &request.view, 200, response_headers, &part, 1, body.length, ttl, stale, tags,
                                 tag_count, epoch, now)
                != NULL) {
                stores++;
            }
            edge_buf_free(&body);
        } else {
            CHECK(!storable(response));
            edge_cache_reject(cache, &key, &request.view);
        }
    }
    invariants(cache);
    edge_cache_free(cache);
    edge_buf_free(&key.storage);
    free_config(&config);
    *hits_out = hits;
    *stores_out = stores;
}

static void test_model(void)
{
    current = "model_never_serves_a_response_to_a_request_it_was_not_valid_for";
    size_t total_hits = 0;
    int index = 0;
    for (int cookies = 0; cookies < 2; cookies++) {
        for (int authorization = 0; authorization < 2; authorization++) {
            for (int size = 0; size < 2; size++) {
                model_config model = {cookies == 1, authorization == 1, size == 0 ? 8 * 1024 : 4 * 1024 * 1024};
                for (uint64_t seed = 0; seed < 4; seed++) {
                    size_t hits = 0, stores = 0;
                    run_model(0x9e3779b9ull ^ (seed << 8) ^ (uint64_t) index, 25000, &model, &hits, &stores);
                    CHECK(stores > 0);
                    total_hits += hits;
                }
                index++;
            }
        }
    }
    CHECK(total_hits > 10000);
    fprintf(stderr, "  model: %zu hits\n", total_hits);
}

/* ---- client address (src/client_ip.rs) ---- */

static edge_proxies proxies_of(const char *const *entries, bool *ok)
{
    edge_proxies proxies = {0};
    char error[256];
    *ok = true;
    for (int i = 0; entries[i] != NULL; i++) {
        *ok = *ok && edge_proxies_add(&proxies, entries[i], strlen(entries[i]), error, sizeof error);
    }
    return proxies;
}

static bool client_is(const edge_proxies *proxies, const char *peer, const char *expected, ...)
{
    test_headers h = {0};
    va_list args;
    va_start(args, expected);
    size_t count = 0;
    for (const char *value = va_arg(args, const char *); value != NULL; value = va_arg(args, const char *)) {
        h.items[count++] = (pamc_header_view) {"x-forwarded-for", 15, value, strlen(value)};
    }
    va_end(args);
    h.view.items = h.items;
    h.view.count = count;
    char out[64];
    edge_client_address(proxies, peer, &h.view, out, sizeof out);
    if (strcmp(out, expected) != 0) {
        fprintf(stderr, "  client %s != %s\n", out, expected);
        return false;
    }
    return true;
}

static void test_client_address(void)
{
    bool ok;
    current = "untrusted_peers_cannot_set_the_client_address";
    edge_proxies one = proxies_of((const char *const[]) {"10.0.0.1", NULL}, &ok);
    CHECK(client_is(&one, "203.0.113.7", "203.0.113.7", "1.2.3.4", NULL));
    edge_proxies none = {0};
    CHECK(client_is(&none, "10.0.0.1", "10.0.0.1", "1.2.3.4", NULL));
    edge_proxies_free(&one);

    current = "the_client_is_the_rightmost_untrusted_hop";
    edge_proxies range = proxies_of((const char *const[]) {"10.0.0.0/8", NULL}, &ok);
    CHECK(client_is(&range, "10.0.0.1", "203.0.113.9", "6.6.6.6, 203.0.113.9", NULL));
    CHECK(client_is(&range, "10.0.0.1", "198.51.100.4", "6.6.6.6, 198.51.100.4, 10.1.2.3", NULL));
    CHECK(client_is(&range, "10.0.0.1", "198.51.100.4", "6.6.6.6", "198.51.100.4", NULL));
    CHECK(client_is(&range, "10.0.0.1", "10.9.9.9", "10.9.9.9, 10.1.1.1", NULL));
    edge_proxies_free(&range);

    current = "invalid_entries_stop_at_the_last_trusted_hop";
    edge_proxies local = proxies_of((const char *const[]) {"127.0.0.1", NULL}, &ok);
    CHECK(client_is(&local, "127.0.0.1", "127.0.0.1", "<script>", NULL));
    CHECK(client_is(&local, "127.0.0.1", "127.0.0.1", "1.2.3.4, unknown", NULL));
    CHECK(client_is(&local, "127.0.0.1", "192.0.2.1", "192.0.2.1:4711", NULL));
    CHECK(client_is(&local, "127.0.0.1", "2001:db8::1", "[2001:db8::1]:443", NULL));
    edge_proxies_free(&local);

    current = "parses_cidr_ranges_and_mapped_addresses";
    edge_proxies mixed = proxies_of((const char *const[]) {"192.168.0.0/16", "fd00::/8", " ", NULL}, &ok);
    CHECK(ok && !mixed.any);
    CHECK(client_is(&mixed, "192.168.4.5", "1.2.3.4", "1.2.3.4", NULL));       /* trusted */
    CHECK(client_is(&mixed, "192.169.0.1", "192.169.0.1", "1.2.3.4", NULL));   /* not trusted */
    CHECK(client_is(&mixed, "fd12::1", "1.2.3.4", "1.2.3.4", NULL));
    CHECK(client_is(&mixed, "::ffff:192.168.1.1", "1.2.3.4", "1.2.3.4", NULL));
    edge_proxies_free(&mixed);
    edge_proxies star = proxies_of((const char *const[]) {"*", NULL}, &ok);
    CHECK(ok && star.any);
    edge_proxies_free(&star);
    edge_proxies bad = proxies_of((const char *const[]) {"10.0.0.0/33", NULL}, &ok);
    CHECK(!ok);
    edge_proxies_free(&bad);
    bad = proxies_of((const char *const[]) {"proxy.internal", NULL}, &ok);
    CHECK(!ok);
    edge_proxies_free(&bad);
    edge_proxies all = proxies_of((const char *const[]) {"0.0.0.0/0", NULL}, &ok);
    CHECK(client_is(&all, "8.8.8.8", "1.2.3.4", "1.2.3.4", NULL));
    edge_proxies_free(&all);

    current = "bounds_the_number_of_examined_hops";
    star = proxies_of((const char *const[]) {"*", NULL}, &ok);
    edge_buf chain = {0};
    edge_buf_str(&chain, "1.2.3.4");
    for (int i = 0; i < 100; i++) {
        edge_buf_str(&chain, ", 10.0.0.1");
    }
    CHECK(client_is(&star, "10.0.0.2", "10.0.0.1", chain.data, NULL));
    edge_buf_free(&chain);
    edge_proxies_free(&star);

    current = "rate_limit_token_bucket";
    uint64_t t = 1000000;
    CHECK(!edge_rate_limited("1.1.1.1", 2, t));
    CHECK(!edge_rate_limited("1.1.1.1", 2, t));
    CHECK(edge_rate_limited("1.1.1.1", 2, t));
    CHECK(!edge_rate_limited("2.2.2.2", 2, t));
    CHECK(!edge_rate_limited("1.1.1.1", 2, t + 600000)); /* refilled 1.2 tokens */
    CHECK(!edge_rate_limited("1.1.1.1", 2, t + 3000000)); /* idle: full bucket */
    edge_rate_limit_free();

    current = "rate_limit_key_ipv4_forms_and_ipv6_networks";
    char key[48];
    edge_rate_limit_key("192.0.2.7", 56, key, sizeof key);
    CHECK(strcmp(key, "192.0.2.7") == 0);
    edge_rate_limit_key("::ffff:192.0.2.7", 56, key, sizeof key);
    CHECK(strcmp(key, "192.0.2.7") == 0);
    edge_rate_limit_key("64:ff9b::192.0.2.7", 56, key, sizeof key);
    CHECK(strcmp(key, "192.0.2.7") == 0);
    edge_rate_limit_key("64:ff9b::c000:207", 128, key, sizeof key);
    CHECK(strcmp(key, "192.0.2.7") == 0);
    edge_rate_limit_key("2001:db8:ab:cd12:3456:789a:bcde:f012", 56, key, sizeof key);
    CHECK(strcmp(key, "2001:db8:ab:cd00::/56") == 0);
    edge_rate_limit_key("2001:db8:ab:cd12::1", 64, key, sizeof key);
    CHECK(strcmp(key, "2001:db8:ab:cd12::/64") == 0);
    edge_rate_limit_key("2001:db8:ab:cd12::1", 60, key, sizeof key);
    CHECK(strcmp(key, "2001:db8:ab:cd10::/60") == 0);
    edge_rate_limit_key("2001:db8:ab:cd12::1", 128, key, sizeof key);
    CHECK(strcmp(key, "2001:db8:ab:cd12::1") == 0);
    edge_rate_limit_key("2001:db8:ab:cd12::1", 8, key, sizeof key); /* below the floor: /32 */
    CHECK(strcmp(key, "2001:db8::/32") == 0);
    edge_rate_limit_key("unknown", 56, key, sizeof key);
    CHECK(strcmp(key, "unknown") == 0);

    current = "rate_limit_one_bucket_for_a_whole_ipv6_network";
    {
        /* 1,000 addresses from one /64 inside one /56, limit 200 per second:
         * 200 pass, then the network is limited, whatever address it uses. */
        uint64_t now = 5000000;
        unsigned passed = 0;
        for (unsigned i = 0; i < 1000; i++) {
            char address[INET6_ADDRSTRLEN];
            snprintf(address, sizeof address, "2001:db8:ab:cd12::%x:%x", i / 256 + 1, i % 256 + 1);
            edge_rate_limit_key(address, RATE_LIMIT_DEFAULT_IPV6_PREFIX, key, sizeof key);
            passed += edge_rate_limited(key, 200, now) ? 0 : 1;
        }
        CHECK(passed == 200);
        CHECK(edge_rate_limit_clients() == 1);
        edge_rate_limit_key("2001:db8:ab:cdff::1", RATE_LIMIT_DEFAULT_IPV6_PREFIX, key, sizeof key);
        CHECK(edge_rate_limited(key, 200, now)); /* another /64 of the same /56 */
        edge_rate_limit_key("2001:db8:ab:ce00::1", RATE_LIMIT_DEFAULT_IPV6_PREFIX, key, sizeof key);
        CHECK(!edge_rate_limited(key, 200, now)); /* the next /56 */
        edge_rate_limit_key("::ffff:192.0.2.7", RATE_LIMIT_DEFAULT_IPV6_PREFIX, key, sizeof key);
        CHECK(!edge_rate_limited(key, 1, now));
        edge_rate_limit_key("64:ff9b::192.0.2.7", RATE_LIMIT_DEFAULT_IPV6_PREFIX, key, sizeof key);
        CHECK(edge_rate_limited(key, 1, now)); /* same IPv4 client: same bucket */
        CHECK(edge_rate_limited("192.0.2.7", 1, now));
        edge_rate_limit_free();
    }

    current = "rate_limit_full_table_evicts_the_least_recently_used_client";
    {
        uint64_t now = 9000000;
        char client[48];
        for (unsigned i = 0; i < 65536; i++) {
            snprintf(client, sizeof client, "10.%u.%u.%u", i >> 16, (i >> 8) & 0xff, i & 0xff);
            CHECK(!edge_rate_limited(client, 1, now));
        }
        CHECK(edge_rate_limit_clients() == 65536);
        CHECK(edge_rate_limited("10.0.0.0", 1, now)); /* the oldest, now the most recent */
        /* A legitimate new client still gets through, and the table stays bounded. */
        CHECK(!edge_rate_limited("203.0.113.9", 1, now));
        CHECK(edge_rate_limit_clients() == 65536);
        /* The evicted one was 10.0.0.1 (least recently used): it starts over with a full bucket. */
        CHECK(!edge_rate_limited("10.0.0.1", 1, now));
        CHECK(edge_rate_limited("10.0.0.0", 1, now));
        CHECK(edge_rate_limited("203.0.113.9", 1, now));
        /* Idle buckets go first at the next sweep, and only those. */
        CHECK(!edge_rate_limited("198.51.100.1", 1, now + 2500000));
        CHECK(edge_rate_limit_clients() == 1);
        edge_rate_limit_free();
    }
}

static void test_formatting(void)
{
    current = "escapes_prometheus_label_control_characters_in_order";
    edge_buf b = {0};
    const char *label = "web\\blue\"}\npam_injected 1";
    edge_buf_prometheus_label(&b, label, strlen(label));
    CHECK(strcmp(b.data, "web\\\\blue\\\"}\\npam_injected 1") == 0);
    edge_buf_free(&b);

    current = "serde_json_f64";
    struct { double value; const char *text; } numbers[] = {
        {0.0, "0.0"}, {1.0, "1.0"}, {0.418365, "0.418365"}, {0.1 + 0.2, "0.30000000000000004"}, {1234.5, "1234.5"},
        {0.00001, "0.00001"}, {0.000001, "1e-6"}, {0.0001, "0.0001"}, {1e16, "1e16"}, {123456789.0, "123456789.0"},
    };
    for (size_t i = 0; i < sizeof numbers / sizeof numbers[0]; i++) {
        char out[48];
        edge_format_f64(out, sizeof out, numbers[i].value);
        if (strcmp(out, numbers[i].text) != 0) {
            fprintf(stderr, "  f64 %s != %s\n", out, numbers[i].text);
        }
        CHECK(strcmp(out, numbers[i].text) == 0);
    }
    current = "etag_matches_rust";
    char etag[40];
    edge_etag_for("page 1", 6, etag);
    CHECK(strcmp(etag, "\"pam-0621a1c111cfd4554a172d9e\"") == 0);
}

/* ---- OTLP exporter against a local collector ---- */

static int collector_fd;
static char collected[65536];

static void *collector(void *unused)
{
    (void) unused;
    int client = accept(collector_fd, NULL, NULL);
    size_t used = 0;
    for (;;) {
        ssize_t n = recv(client, collected + used, sizeof collected - 1 - used, 0);
        if (n <= 0) {
            break;
        }
        used += (size_t) n;
        collected[used] = '\0';
        char *end = strstr(collected, "\r\n\r\n");
        char *length = strcasestr(collected, "content-length: ");
        if (end != NULL && length != NULL && used >= (size_t) (end + 4 - collected) + (size_t) atoi(length + 16)) {
            break;
        }
    }
    const char *reply = "HTTP/1.1 200 OK\r\ncontent-length: 2\r\nconnection: close\r\n\r\n{}";
    ssize_t ignored = send(client, reply, strlen(reply), 0);
    (void) ignored;
    close(client);
    return NULL;
}

static void test_otlp(void)
{
    current = "endpoint_requires_secure_remote_transport";
    bool enabled;
    char error[256];
    setenv("OTEL_EXPORTER_OTLP_TRACES_PROTOCOL", "http/json", 1);
    setenv("OTEL_EXPORTER_OTLP_TRACES_ENDPOINT", "http://collector.example/v1/traces", 1);
    CHECK(!edge_otlp_configure(&enabled, error, sizeof error));
    unsetenv("OTEL_EXPORTER_OTLP_TRACES_ENDPOINT");
    setenv("OTEL_EXPORTER_OTLP_ENDPOINT", "https://collector.example", 1);
    CHECK(edge_otlp_configure(&enabled, error, sizeof error) && enabled);
    unsetenv("OTEL_EXPORTER_OTLP_ENDPOINT");
    setenv("OTEL_EXPORTER_OTLP_TRACES_PROTOCOL", "http/protobuf", 1);
    setenv("OTEL_EXPORTER_OTLP_TRACES_ENDPOINT", "http://127.0.0.1:4318", 1);
    CHECK(!edge_otlp_configure(&enabled, error, sizeof error) && strstr(error, "http/json") != NULL);

    current = "payload_omits_request_targets";
    edge_span span = {0};
    memset(span.trace_id, '1', 32);
    memset(span.span_id, '2', 16);
    span.flags = 1;
    strcpy(span.method, "GET");
    strcpy(span.route, "/users/{id}");
    span.status = 200;
    span.start_unix_nano = 1;
    span.end_unix_nano = 2;
    edge_buf payload = {0};
    edge_otlp_payload("pam", &span, 1, &payload);
    CHECK(strstr(payload.data, "\"stringValue\":\"/users/{id}\"") != NULL);
    CHECK(strstr(payload.data, "requestId") == NULL && strstr(payload.data, "url.full") == NULL);
    CHECK(strstr(payload.data, "\"name\":\"HTTP GET\",\"kind\":2,\"startTimeUnixNano\":\"1\"") != NULL);
    edge_buf_free(&payload);

    current = "exporter_posts_otlp_json_with_configured_headers";
    collector_fd = socket(AF_INET, SOCK_STREAM, 0);
    struct sockaddr_in address = {.sin_family = AF_INET, .sin_addr.s_addr = htonl(INADDR_LOOPBACK)};
    bind(collector_fd, (struct sockaddr *) &address, sizeof address);
    socklen_t length = sizeof address;
    getsockname(collector_fd, (struct sockaddr *) &address, &length);
    listen(collector_fd, 1);
    char endpoint[64];
    snprintf(endpoint, sizeof endpoint, "http://127.0.0.1:%d/v1/traces", ntohs(address.sin_port));
    setenv("OTEL_EXPORTER_OTLP_TRACES_PROTOCOL", "http/json", 1);
    setenv("OTEL_EXPORTER_OTLP_TRACES_ENDPOINT", endpoint, 1);
    setenv("OTEL_EXPORTER_OTLP_HEADERS", "authorization=Bearer%20collector-token", 1);
    setenv("OTEL_SERVICE_NAME", "pam-test", 1);
    setenv("OTEL_BSP_SCHEDULE_DELAY", "1", 1);
    CHECK(edge_otlp_configure(&enabled, error, sizeof error) && enabled);
    pthread_t thread;
    pthread_create(&thread, NULL, collector, NULL);
    edge_otlp_start();
    memset(&span, 0, sizeof span);
    memset(span.trace_id, '1', 32);
    memset(span.span_id, '2', 16);
    memcpy(span.parent_span_id, "0303030303030303", 16);
    span.flags = 1;
    strcpy(span.method, "POST");
    span.status = 201;
    edge_otlp_export(&span);
    pthread_join(thread, NULL);
    for (int i = 0; i < 200; i++) {
        uint64_t exported, dropped, errors, rejected;
        edge_otlp_counters(&exported, &dropped, &errors, &rejected);
        if (exported + errors > 0) {
            break;
        }
        usleep(10000);
    }
    edge_otlp_stop();
    close(collector_fd);
    CHECK(strncmp(collected, "POST /v1/traces HTTP/1.1\r\n", 26) == 0);
    CHECK(strcasestr(collected, "authorization: bearer collector-token\r\n") != NULL);
    CHECK(strstr(collected, "\"parentSpanId\":\"0303030303030303\"") != NULL);
    CHECK(strstr(collected, "\"stringValue\":\"pam-test\"") != NULL);
    uint64_t exported, dropped, errors, rejected;
    edge_otlp_counters(&exported, &dropped, &errors, &rejected);
    CHECK(exported == 1 && errors == 0);
}

/* ---- response header lines (request.h, used by the h1/h2/h3 writers) ---- */

static bool line_safe(const char *name, size_t name_length, const char *value, size_t value_length)
{
    pamc_header_view h = {.name = name, .name_length = name_length, .value = value, .value_length = value_length};
    return pamc_header_line_safe(&h);
}

#define LINE_SAFE(name, value) line_safe(name, sizeof(name) - 1, value, sizeof(value) - 1)

static void test_header_line_safe(void)
{
    current = "header line safe";
    CHECK(LINE_SAFE("location", "/ok"));
    CHECK(LINE_SAFE("x-custom_1.!#$%&'*+^`|~", "a b\tc"));
    CHECK(LINE_SAFE("X-Upper", ""));
    /* names that split or bend the line */
    CHECK(!LINE_SAFE("", "v"));
    CHECK(!LINE_SAFE("x-a\r\nset-cookie: injected=1; x", "v"));
    CHECK(!LINE_SAFE("x-a\n", "v"));
    CHECK(!LINE_SAFE("x-a\0b", "v"));
    CHECK(!LINE_SAFE("x-a:", "v"));
    CHECK(!LINE_SAFE("x a", "v"));
    CHECK(!LINE_SAFE(":status", "200"));
    CHECK(!LINE_SAFE("x-\x80", "v"));
    /* values */
    CHECK(!LINE_SAFE("location", "/ok\r\nset-cookie: injected=1"));
    CHECK(!LINE_SAFE("location", "/ok\n"));
    CHECK(!LINE_SAFE("location", "/ok\r"));
    CHECK(!LINE_SAFE("location", "/ok\0x"));
}

/* ---- traceparent (src/traceparent.c, #623) ---- */

static int compare_strings(const void *a, const void *b)
{
    return strcmp((const char *) a, (const char *) b);
}

static bool traceparent_shape(const char *tp)
{
    if (strlen(tp) != PAMC_TRACEPARENT_LENGTH || memcmp(tp, "00-", 3) != 0 || tp[35] != '-' || tp[52] != '-') {
        return false;
    }
    for (size_t i = 3; i < PAMC_TRACEPARENT_LENGTH; i++) {
        char c = tp[i];
        if (i != 35 && i != 52 && !((c >= '0' && c <= '9') || (c >= 'a' && c <= 'f'))) {
            return false;
        }
    }
    return true;
}

/* `count` new traceparents (no incoming header) into ids[count][56] */
static void new_traceparents(char (*ids)[56], size_t count)
{
    for (size_t i = 0; i < count; i++) {
        if (!pamc_traceparent_make(ids[i], sizeof ids[i], NULL, 0)) {
            ids[i][0] = '\0';
        }
    }
}

static void test_traceparent(void)
{
    current = "traceparent ids";
    enum { COUNT = 100000 };
    char (*ids)[56] = calloc(COUNT, sizeof *ids);
    char (*traces)[33] = calloc(COUNT, sizeof *traces);
    char (*spans)[17] = calloc(COUNT, sizeof *spans);
    CHECK(ids != NULL && traces != NULL && spans != NULL);
    if (ids == NULL || traces == NULL || spans == NULL) {
        return;
    }
    new_traceparents(ids, COUNT);
    size_t shaped = 0, sampled_random = 0, high = 0, zero_spans = 0;
    for (size_t i = 0; i < COUNT; i++) {
        shaped += traceparent_shape(ids[i]);
        sampled_random += strcmp(ids[i] + 52, "-03") == 0;
        memcpy(traces[i], ids[i] + 3, 32);
        memcpy(spans[i], ids[i] + 36, 16);
        zero_spans += strcmp(spans[i], "0000000000000000") == 0;
        /* the 56 low bits are the last 14 hex digits: >= 2^55 when the first of them is >= 8 */
        high += ids[i][3 + 18] >= '8';
    }
    CHECK(shaped == COUNT);
    CHECK(sampled_random == COUNT);
    CHECK(zero_spans == 0);
    double fraction = (double) high / COUNT;
    CHECK(fraction > 0.49 && fraction < 0.51);
    qsort(traces, COUNT, sizeof *traces, compare_strings);
    qsort(spans, COUNT, sizeof *spans, compare_strings);
    size_t trace_repeats = 0, span_repeats = 0;
    for (size_t i = 1; i < COUNT; i++) {
        trace_repeats += strcmp(traces[i - 1], traces[i]) == 0;
        span_repeats += strcmp(spans[i - 1], spans[i]) == 0;
    }
    CHECK(trace_repeats == 0);
    CHECK(span_repeats == 0);
    /* nothing of the clock, pid or a counter: two ids in a row share no prefix of 8 hex digits */
    size_t shared_prefix = 0;
    for (size_t i = 1; i < 1000; i++) {
        shared_prefix += memcmp(ids[i - 1] + 3, ids[i] + 3, 8) == 0;
    }
    CHECK(shared_prefix == 0);
    free(traces);
    free(spans);

    current = "traceparent continued";
    const char *inbound = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-03";
    char out[64], again[64];
    CHECK(pamc_traceparent_make(out, sizeof out, inbound, strlen(inbound)));
    CHECK(traceparent_shape(out));
    CHECK(memcmp(out, inbound, 36) == 0);       /* version and trace-id */
    CHECK(strcmp(out + 52, "-03") == 0);        /* the client's flags */
    CHECK(memcmp(out + 36, inbound + 36, 16) != 0); /* the server's own span */
    CHECK(pamc_traceparent_make(again, sizeof again, inbound, strlen(inbound)));
    CHECK(memcmp(again + 36, out + 36, 16) != 0); /* a new span per request */
    const char *unsampled = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00";
    CHECK(pamc_traceparent_make(out, sizeof out, unsampled, strlen(unsampled)) && strcmp(out + 52, "-00") == 0);

    current = "traceparent refused";
    static const char *const refused[] = {
        "00-00000000000000000000000000000000-00f067aa0ba902b7-01", /* zero trace-id */
        "00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01", /* zero parent-id */
        "ff-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01", /* version ff */
        "00-4BF92F3577B34DA6A3CE929D0E0E4736-00f067aa0ba902b7-01", /* uppercase */
        "00-4bf92f3577b34da6a3ce929d0e0e47-6-00f067aa0ba902b7-01", /* '-' inside the trace-id */
        "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-0g", /* flags */
        "0x-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01", /* version */
        "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-x", /* version 00 with more */
        "01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01", /* a version this server does not know */
        "cc-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01-later", /* same, with more fields */
        "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-0", /* short */
        "00_4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01", /* delimiter */
    };
    for (size_t i = 0; i < sizeof refused / sizeof refused[0]; i++) {
        size_t length = strlen(refused[i]);
        CHECK(!pamc_traceparent_valid(refused[i], length));
        CHECK(pamc_traceparent_make(out, sizeof out, refused[i], length));
        CHECK(traceparent_shape(out) && strcmp(out + 52, "-03") == 0);
        CHECK(memcmp(out + 3, "4bf92f3577b34da6a3ce929d0e0e4736", 32) != 0
              && memcmp(out + 3, "4BF92F3577B34DA6A3CE929D0E0E4736", 32) != 0);
    }
    CHECK(!pamc_traceparent_valid(NULL, 0));

    current = "traceparent without random bytes";
    unsigned char zeros[24] = {0};
    CHECK(pamc_traceparent_build(out, sizeof out, NULL, 0, zeros));
    CHECK(strcmp(out, "00-00000000000000000000000000000001-0000000000000001-03") == 0);
    memset(out, 'x', sizeof out);
    CHECK(!pamc_traceparent_build(out, sizeof out, NULL, 0, NULL));
    CHECK(out[0] == '\0');
    CHECK(!pamc_traceparent_build(out, sizeof out, inbound, strlen(inbound), NULL) && out[0] == '\0');
    CHECK(!pamc_traceparent_build(out, PAMC_TRACEPARENT_LENGTH, NULL, 0, zeros) && out[0] == '\0');

    current = "traceparent after fork";
    /* a forked worker shares no generator state with its parent */
    enum { FORKED = 2000 };
    int pipe_fds[2];
    CHECK(pipe(pipe_fds) == 0);
    pid_t child = fork();
    if (child == 0) {
        char (*mine)[56] = calloc(FORKED, sizeof *mine);
        new_traceparents(mine, FORKED);
        size_t total = FORKED * sizeof *mine, done = 0;
        while (done < total) {
            ssize_t n = write(pipe_fds[1], (char *) mine + done, total - done);
            if (n <= 0) {
                _exit(1);
            }
            done += (size_t) n;
        }
        _exit(0);
    }
    close(pipe_fds[1]);
    new_traceparents(ids, FORKED);
    size_t total = FORKED * sizeof *ids, done = 0;
    char *theirs = (char *) (ids + FORKED);
    while (done < total) {
        ssize_t n = read(pipe_fds[0], theirs + done, total - done);
        if (n <= 0) {
            break;
        }
        done += (size_t) n;
    }
    close(pipe_fds[0]);
    int status = 0;
    CHECK(child > 0 && waitpid(child, &status, 0) == child && WIFEXITED(status) && WEXITSTATUS(status) == 0);
    CHECK(done == total);
    for (size_t i = 0; i < 2 * FORKED; i++) {
        memmove(ids[i], ids[i] + 3, 32); /* the trace-id alone */
        ids[i][32] = '\0';
    }
    qsort(ids, 2 * FORKED, sizeof *ids, compare_strings);
    size_t repeats = 0;
    for (size_t i = 1; i < 2 * FORKED; i++) {
        repeats += strcmp(ids[i - 1], ids[i]) == 0;
    }
    CHECK(repeats == 0);
    free(ids);
}

/* ---- head sampler (OTEL_TRACES_SAMPLER, #666) ---- */

/* The flags of a new trace whose trace-id ends in the 7 bytes `low` (56 bits). */
static const char *new_trace_flags(const unsigned char low[7], char *out)
{
    unsigned char random[24];
    memset(random, 0x5a, sizeof random);
    memcpy(random + 9, low, 7);
    if (!pamc_traceparent_build(out, 64, NULL, 0, random)) {
        return "";
    }
    return out + 53;
}

/* The flags of a request continuing `inbound`. */
static const char *continued_flags(const char *inbound, char *out)
{
    unsigned char random[24];
    memset(random, 0x5a, sizeof random);
    if (!pamc_traceparent_build(out, 64, inbound, strlen(inbound), random)) {
        return "";
    }
    return out + 53;
}

/* Sampled new traces among `count` made with random ids. */
static size_t sampled_of(size_t count)
{
    size_t sampled = 0;
    char out[64];
    for (size_t i = 0; i < count; i++) {
        sampled += pamc_traceparent_make(out, sizeof out, NULL, 0) && (out[54] == '1' || out[54] == '3');
    }
    return sampled;
}

static void test_trace_sampler(void)
{
    static const unsigned char half[7] = {0x80, 0, 0, 0, 0, 0, 0};          /* 2^55 */
    static const unsigned char below_half[7] = {0x7f, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff};
    static const unsigned char lowest[7] = {0};
    static const unsigned char highest[7] = {0xff, 0xff, 0xff, 0xff, 0xff, 0xff, 0xff};
    const char *sampled_in = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01";
    const char *unsampled_in = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-00";
    const char *random_in = "00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-03";
    const char *low_trace_in = "00-4bf92f3577b34da6a300000000000000-00f067aa0ba902b7-01"; /* 56 low bits = 0 */
    char out[64];

    CHECK(pamc_traceparent_valid(low_trace_in, strlen(low_trace_in)));

    current = "sampler unset: parentbased_always_on";
    CHECK(pamc_trace_sampler_configure(NULL, NULL) == NULL);
    CHECK(strcmp(new_trace_flags(lowest, out), "03") == 0);
    CHECK(strcmp(continued_flags(sampled_in, out), "01") == 0);
    CHECK(strcmp(continued_flags(unsampled_in, out), "00") == 0);
    CHECK(strcmp(continued_flags(random_in, out), "03") == 0);
    /* reserved bits are not propagated */
    CHECK(strcmp(continued_flags("00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-ff", out), "03") == 0);
    CHECK(strcmp(continued_flags("00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-fc", out), "00") == 0);
    CHECK(pamc_trace_sampler_configure("", "0.5") == NULL);
    CHECK(strcmp(new_trace_flags(lowest, out), "03") == 0);
    CHECK(sampled_of(1000) == 1000);

    current = "sampler always_off";
    CHECK(pamc_trace_sampler_configure("always_off", NULL) == NULL);
    CHECK(strcmp(new_trace_flags(highest, out), "02") == 0);
    CHECK(strcmp(continued_flags(sampled_in, out), "00") == 0);
    CHECK(strcmp(continued_flags(random_in, out), "02") == 0);
    CHECK(sampled_of(1000) == 0);
    CHECK(memcmp(out, "00-", 3) == 0 && out[52] == '-'); /* the trace still carries its ids */

    current = "sampler always_on";
    CHECK(pamc_trace_sampler_configure("always_on", "0.1") == NULL); /* the argument is not read */
    CHECK(strcmp(continued_flags(unsampled_in, out), "01") == 0);
    CHECK(strcmp(new_trace_flags(lowest, out), "03") == 0);

    current = "sampler parentbased_always_off";
    CHECK(pamc_trace_sampler_configure("parentbased_always_off", NULL) == NULL);
    CHECK(strcmp(new_trace_flags(highest, out), "02") == 0);
    CHECK(strcmp(continued_flags(sampled_in, out), "01") == 0);
    CHECK(strcmp(continued_flags(unsampled_in, out), "00") == 0);

    current = "sampler traceidratio threshold";
    CHECK(pamc_trace_sampler_configure("traceidratio", "0.5") == NULL);
    CHECK(strcmp(new_trace_flags(half, out), "03") == 0);       /* 2^55 >= (1 - 0.5) * 2^56 */
    CHECK(strcmp(new_trace_flags(below_half, out), "02") == 0);
    CHECK(strcmp(new_trace_flags(highest, out), "03") == 0);
    CHECK(strcmp(new_trace_flags(lowest, out), "02") == 0);
    /* not parent-based: the trace-id decides, whatever the parent's flag */
    CHECK(strcmp(continued_flags(low_trace_in, out), "00") == 0);
    CHECK(strcmp(continued_flags("00-4bf92f3577b34da6a3ff000000000000-00f067aa0ba902b7-00", out), "01") == 0);
    CHECK(pamc_trace_sampler_configure("traceidratio", "0") == NULL);
    CHECK(strcmp(new_trace_flags(highest, out), "02") == 0);
    CHECK(sampled_of(2000) == 0);
    CHECK(pamc_trace_sampler_configure("traceidratio", "1") == NULL);
    CHECK(strcmp(new_trace_flags(lowest, out), "03") == 0);
    CHECK(sampled_of(2000) == 2000);

    current = "sampler traceidratio 0.1 over 100000 traces";
    CHECK(pamc_trace_sampler_configure("traceidratio", "0.1") == NULL);
    size_t sampled = sampled_of(100000);
    CHECK(sampled > 9100 && sampled < 10900); /* 10000 +- 3 sigma (sigma = 95) */

    current = "sampler parentbased_traceidratio";
    CHECK(pamc_trace_sampler_configure("ParentBased_TraceIdRatio", "0.25") == NULL); /* case does not matter */
    CHECK(strcmp(continued_flags(low_trace_in, out), "01") == 0);   /* the parent decides */
    CHECK(strcmp(continued_flags("00-4bf92f3577b34da6a3ff000000000000-00f067aa0ba902b7-00", out), "00") == 0);
    CHECK(strcmp(new_trace_flags(highest, out), "03") == 0);
    CHECK(strcmp(new_trace_flags(half, out), "02") == 0);           /* 2^55 < 0.75 * 2^56 */
    sampled = sampled_of(100000);
    CHECK(sampled > 24350 && sampled < 25650); /* 25000 +- 3 sigma (sigma = 137) */

    current = "sampler invalid values";
    const char *warning = pamc_trace_sampler_configure("jaeger_remote", "0.1");
    CHECK(warning != NULL && strstr(warning, "OTEL_TRACES_SAMPLER") != NULL && strstr(warning, "parentbased_always_on") != NULL);
    CHECK(strcmp(new_trace_flags(lowest, out), "03") == 0);
    CHECK(strcmp(continued_flags(unsampled_in, out), "00") == 0);
    CHECK(pamc_trace_sampler_configure("traceidratio ", NULL) != NULL);
    static const char *const bad_ratios[] = {"abc", "1.5", "-0.1", "0,5", "1e-1", ".", "0.5x", " 0.5", "2"};
    for (size_t i = 0; i < sizeof bad_ratios / sizeof bad_ratios[0]; i++) {
        warning = pamc_trace_sampler_configure("parentbased_traceidratio", bad_ratios[i]);
        CHECK(warning != NULL && strstr(warning, "OTEL_TRACES_SAMPLER_ARG") != NULL);
        CHECK(strcmp(new_trace_flags(lowest, out), "03") == 0); /* ratio 1.0 */
    }
    static const char *const good_ratios[] = {"1.0", "0.0", ".5", "1.", "0.000001", "01"};
    for (size_t i = 0; i < sizeof good_ratios / sizeof good_ratios[0]; i++) {
        CHECK(pamc_trace_sampler_configure("traceidratio", good_ratios[i]) == NULL);
    }
    CHECK(pamc_trace_sampler_configure("traceidratio", "") == NULL);   /* unset: 1.0 */
    CHECK(strcmp(new_trace_flags(lowest, out), "03") == 0);

    CHECK(pamc_trace_sampler_configure(NULL, NULL) == NULL);
}

static void test_access_log_targets(void)
{
    char *defaults[] = {"token", "access_token", "refresh_token", "id_token", "jwt", "code", "state", "password",
                        "secret", "client_secret", "api_key", "apikey", "key", "signature", "sig",
                        "x-amz-signature", "x-amz-security-token", "x-amz-credential"};
    edge_strings names = {defaults, sizeof defaults / sizeof defaults[0]};
    struct { const char *in, *out; } filtered[] = {
        {"/reset?token=abc&page=2", "/reset?token=[FILTERED]&page=2"},
        {"/cb?code=c1&state=s1", "/cb?code=[FILTERED]&state=[FILTERED]"},
        {"/x?token=a&token=b", "/x?token=[FILTERED]&token=[FILTERED]"},
        {"/x?token", "/x?token"},
        {"/x?token=", "/x?token=[FILTERED]"},
        {"/x?to%6Ben=abc", "/x?to%6Ben=[FILTERED]"},
        {"/x?TOKEN=abc&Password=p", "/x?TOKEN=[FILTERED]&Password=[FILTERED]"},
        {"/x?a=1;token=abc;b=2", "/x?a=1;token=[FILTERED];b=2"},
        /* PHP splits on '&' only: the value of token is "abc;SECRETTAIL" */
        {"/x?token=abc;SECRETTAIL&page=2", "/x?token=[FILTERED]&page=2"},
        {"/x?a=1;b=2;token=c;d", "/x?a=1;b=2;token=[FILTERED];d"},
        {"/x?a=1;", "/x?a=1;"},
        {"/x?refresh_token=r&client_secret=s&id_token=i&jwt=j", "/x?refresh_token=[FILTERED]&client_secret=[FILTERED]&id_token=[FILTERED]&jwt=[FILTERED]"},
        {"/f?X-Amz-Signature=s&X-Amz-Security-Token=t&X-Amz-Credential=c&X-Amz-Date=d",
         "/f?X-Amz-Signature=[FILTERED]&X-Amz-Security-Token=[FILTERED]&X-Amz-Credential=[FILTERED]&X-Amz-Date=d"},
        {"/b?sv=2024&sig=abc&api_key=k&apikey=k2&key=k3&keys=k4", "/b?sv=2024&sig=[FILTERED]&api_key=[FILTERED]&apikey=[FILTERED]&key=[FILTERED]&keys=k4"},
        /* a '[' with no ']' is part of the name: api[key is $_GET['api_key'] */
        {"/x?api[key=k&api[key]=v&api.key=w", "/x?api[key=[FILTERED]&api[key]=[FILTERED]&api.key=[FILTERED]"},
        {"/x?access.token=t&access+token=u", "/x?access.token=[FILTERED]&access+token=[FILTERED]"},
        {"/x?user[password]=p&user[name]=n", "/x?user[password]=[FILTERED]&user[name]=n"},
        {"/x?user%5Bpassword%5D=p", "/x?user%5Bpassword%5D=[FILTERED]"},
        {"/x?password[]=p", "/x?password[]=[FILTERED]"},
        {"/x?user[access token]=t&a[b][Access.Token]=u", "/x?user[access token]=[FILTERED]&a[b][Access.Token]=[FILTERED]"},
        {"/x?user[token=t", "/x?user[token=[FILTERED]"},
        {"/x?tokens=a&mytoken=b&token_x=c", "/x?tokens=a&mytoken=b&token_x=c"},
        {"/x?q=token%3Dabc", "/x?q=token%3Dabc"},
        {"/x?&&token=a&", "/x?&&token=[FILTERED]&"},
        {"/x?%=1&%zz=2&token=%", "/x?%=1&%zz=2&token=[FILTERED]"},
        {"/x?+token=a&%20%20token=b&+access.token=c", "/x?+token=[FILTERED]&%20%20token=[FILTERED]&+access.token=[FILTERED]"},
        {"/x?token%00x=a&%20user%00[q]=n&%20user[password]=p", "/x?token%00x=[FILTERED]&%20user%00[q]=n&%20user[password]=[FILTERED]"},
        {"/x?user[%20password]=p&%00token=q", "/x?user[%20password]=p&%00token=q"},
        {"/x?", "/x?"},
        {"/plain", "/plain"},
    };
    for (size_t i = 0; i < sizeof filtered / sizeof filtered[0]; i++) {
        edge_buf out = {0};
        edge_redact_target(filtered[i].in, strlen(filtered[i].in), EDGE_QUERY_FILTER, &names, &out);
        edge_buf_char(&out, '\0');
        CHECK(!out.failed && strcmp(out.data, filtered[i].out) == 0);
        if (out.data != NULL && strcmp(out.data, filtered[i].out) != 0) {
            fprintf(stderr, "  %s -> %s\n", filtered[i].in, out.data);
        }
        edge_buf_free(&out);
    }
    /* a name longer than the decode buffer is filtered */
    char longer[1200] = "/x?";
    memset(longer + 3, 'a', 1000);
    strcpy(longer + 1003, "=v&b=2");
    edge_buf out = {0};
    edge_redact_target(longer, strlen(longer), EDGE_QUERY_FILTER, &names, &out);
    edge_buf_char(&out, '\0');
    CHECK(strstr(out.data, "=[FILTERED]&b=2") != NULL);
    edge_buf_free(&out);

    const char *target = "/reset?token=abc&page=2";
    edge_buf drop = {0}, raw = {0};
    edge_redact_target(target, strlen(target), EDGE_QUERY_DROP, &names, &drop);
    edge_redact_target(target, strlen(target), EDGE_QUERY_RAW, &names, &raw);
    CHECK(drop.length == 6 && memcmp(drop.data, "/reset", 6) == 0);
    CHECK(raw.length == strlen(target) && memcmp(raw.data, target, raw.length) == 0);
    edge_buf_free(&drop);
    edge_buf_free(&raw);

    /* a configured list (normalized as edge_config.c does: lowercase, ' ', '.'
     * and '[' as '_') */
    char *custom[] = {"api_key", "session_id"};
    edge_strings configured = {custom, 2};
    struct { const char *in, *out; } listed[] = {
        {"/x?session[id=S&session_id=T&Session.Id=U&session=V", "/x?session[id=[FILTERED]&session_id=[FILTERED]&Session.Id=[FILTERED]&session=V"},
        {"/x?api[key=k&token=t", "/x?api[key=[FILTERED]&token=t"},
    };
    for (size_t i = 0; i < sizeof listed / sizeof listed[0]; i++) {
        edge_buf out = {0};
        edge_redact_target(listed[i].in, strlen(listed[i].in), EDGE_QUERY_FILTER, &configured, &out);
        edge_buf_char(&out, '\0');
        CHECK(!out.failed && strcmp(out.data, listed[i].out) == 0);
        if (out.data != NULL && strcmp(out.data, listed[i].out) != 0) {
            fprintf(stderr, "  %s -> %s\n", listed[i].in, out.data);
        }
        edge_buf_free(&out);
    }

    edge_strings none = {0};
    edge_buf empty = {0};
    edge_redact_target(target, strlen(target), EDGE_QUERY_FILTER, &none, &empty);
    CHECK(empty.length == strlen(target) && memcmp(empty.data, target, empty.length) == 0);
    edge_buf_free(&empty);
}

int main(void)
{
    test_policy_requests();
    test_policy_responses();
    test_purges_and_tags();
    test_store_basics();
    test_purges_and_lru();
    test_shared_bodies();
    test_encoded_responses();
    test_invalidation_log();
    test_model();
    test_client_address();
    test_formatting();
    test_otlp();
    test_header_line_safe();
    test_traceparent();
    test_trace_sampler();
    test_access_log_targets();
    fprintf(stderr, "edge_test: %d checks, %d failures\n", checks, failures);
    return failures == 0 ? 0 : 1;
}
