/* Server configuration keys of the edge features and their validation
 * (src/server.rs run_async / ServerState::new / page_cache_config). */
#define _GNU_SOURCE
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "edge.h"
#include "jsondom.h"

edge_config edge_cfg;

void edge_strings_free(edge_strings *strings)
{
    for (size_t i = 0; i < strings->count; i++) {
        free(strings->items[i]);
    }
    free(strings->items);
    strings->items = NULL;
    strings->count = 0;
}

static bool strings_push(edge_strings *strings, const char *text, size_t length, bool lowercase)
{
    char *copy = edge_strndup(text, length);
    char **grown = realloc(strings->items, (strings->count + 1) * sizeof *grown);
    if (copy == NULL || grown == NULL) {
        free(copy);
        if (grown != NULL) {
            strings->items = grown;
        }
        return false;
    }
    if (lowercase) {
        for (char *p = copy; *p != '\0'; p++) {
            *p = (char) (*p >= 'A' && *p <= 'Z' ? *p + 32 : *p);
        }
    }
    strings->items = grown;
    strings->items[strings->count++] = copy;
    return true;
}

static bool strings_from(const jnode *root, const char *key, edge_strings *out)
{
    const jnode *list = jobj_get(root, key);
    if (list == NULL || list->type != J_ARRAY) {
        return true;
    }
    for (const jnode *item = list->first; item != NULL; item = item->next) {
        if (item->type == J_STRING && !strings_push(out, item->string, item->length, false)) {
            return false;
        }
    }
    return true;
}

static bool boolean(const jnode *root, const char *key, bool fallback)
{
    const jnode *node = jobj_get(root, key);
    if (node == NULL) {
        return fallback;
    }
    return node->type == J_TRUE ? true : node->type == J_FALSE ? false : fallback;
}

static uint64_t number(const jnode *root, const char *key, uint64_t fallback)
{
    const jnode *node = jobj_get(root, key);
    if (node == NULL || node->type != J_NUMBER || node->integer < 0) {
        return fallback;
    }
    return (uint64_t) node->integer;
}

static char *string_or_null(const jnode *root, const char *key)
{
    const jnode *node = jobj_get(root, key);
    if (node == NULL || node->type != J_STRING) {
        return NULL;
    }
    return edge_strndup(node->string, node->length);
}

/* Parameter names whose values the access log filters by default: tokens
 * (OAuth access, refresh and ID tokens, JWTs), the OAuth code, state and
 * client secret, passwords, API keys, and the signatures and credentials of
 * signed links (S3 presigned URLs, Azure SAS). */
static const char *const default_filtered_params[] = {
    "token", "access_token", "refresh_token", "id_token", "jwt", "code", "state", "password", "secret",
    "client_secret", "api_key", "apikey", "key", "signature", "sig", "x-amz-signature", "x-amz-security-token",
    "x-amz-credential", NULL,
};

/* A configured name as the matching compares it (edge_util.c): lowercase,
 * with ' ', '.' and '[' as '_', PHP's spelling of a parameter name. */
static void normalize_filtered_param(char *name)
{
    for (char *p = name; *p != '\0'; p++) {
        if (*p == ' ' || *p == '.' || *p == '[') {
            *p = '_';
        }
    }
}

/* accessLogRedactQuery: true drops the query, false keeps it raw, a list of
 * names filters their values (lowercased here; matching is case-insensitive). */
static bool access_log_redaction(const jnode *root, edge_config *c)
{
    const jnode *node = jobj_get(root, "accessLogRedactQuery");
    if (node != NULL && node->type == J_TRUE) {
        c->access_log_query = EDGE_QUERY_DROP;
        return true;
    }
    if (node != NULL && node->type == J_FALSE) {
        c->access_log_query = EDGE_QUERY_RAW;
        return true;
    }
    c->access_log_query = EDGE_QUERY_FILTER;
    if (node != NULL && node->type == J_ARRAY) {
        for (const jnode *item = node->first; item != NULL; item = item->next) {
            if (item->type != J_STRING) {
                continue;
            }
            if (!strings_push(&c->access_log_filtered_params, item->string, item->length, true)) {
                return false;
            }
            normalize_filtered_param(c->access_log_filtered_params.items[c->access_log_filtered_params.count - 1]);
        }
        return true;
    }
    for (size_t i = 0; default_filtered_params[i] != NULL; i++) {
        const char *name = default_filtered_params[i];
        if (!strings_push(&c->access_log_filtered_params, name, strlen(name), false)) {
            return false;
        }
    }
    return true;
}

void edge_config_free(edge_config *c)
{
    edge_strings_free(&c->access_log_filtered_params);
    free(c->metrics_path);
    free(c->metrics_token);
    edge_strings_free(&c->cors_origins);
    edge_proxies_free(&c->proxies);
    edge_strings_free(&c->cache.requests.paths);
    edge_strings_free(&c->cache.requests.ignored_query_params);
    edge_strings_free(&c->cache.requests.vary_headers);
    free(c->cache.responses.statuses);
    edge_strings_free(&c->cache.tag_headers);
    free(c->cache.invalidation_log);
    free(c->purge_path);
    free(c->purge_secret);
    memset(c, 0, sizeof *c);
}

bool edge_config_parse(const char *json, size_t length, edge_config *c, char *error, size_t error_size)
{
    memset(c, 0, sizeof *c);
    jdoc doc;
    if (!jdoc_parse(&doc, json, length) || doc.root == NULL || doc.root->type != J_OBJECT) {
        snprintf(error, error_size, "the server configuration is not a JSON object");
        return false;
    }
    const jnode *root = doc.root;
    bool ok = false;

    const char *worker = getenv("PAM_WORKER_ID");
    snprintf(c->worker_label, sizeof c->worker_label, "%s", worker != NULL ? worker : "standalone");
    const char *generation = getenv("PAM_WORKER_GENERATION");
    snprintf(c->generation_label, sizeof c->generation_label, "%s", generation != NULL ? generation : "1");

    c->metrics_path = string_or_null(root, "metricsPath");
    if (c->metrics_path == NULL) {
        c->metrics_path = edge_strndup("/metrics", 8);
    }
    c->metrics_path_length = c->metrics_path != NULL ? strlen(c->metrics_path) : 0;
    const char *token = getenv("PAM_METRICS_TOKEN");
    if (token != NULL && token[0] != '\0') {
        c->metrics_token = edge_strndup(token, strlen(token));
    } else {
        c->metrics_token = string_or_null(root, "metricsToken");
        if (c->metrics_token != NULL && c->metrics_token[0] == '\0') {
            free(c->metrics_token);
            c->metrics_token = NULL;
        }
    }
    c->metrics_public = boolean(root, "metricsPublic", false);
    const char *public = getenv("PAM_METRICS_PUBLIC");
    if (public != NULL && (strcmp(public, "1") == 0 || strcmp(public, "true") == 0)) {
        c->metrics_public = true;
    } else if (public != NULL && (strcmp(public, "0") == 0 || strcmp(public, "false") == 0)) {
        c->metrics_public = false;
    }
    c->route_metrics = boolean(root, "routeMetrics", false);
    c->route_metrics_max_entries = (size_t) number(root, "routeMetricsMaxEntries", 256);
    c->access_log = boolean(root, "accessLog", false);
    c->access_log_sample_rate = number(root, "accessLogSampleRate", 1);
    if (!access_log_redaction(root, c)) {
        snprintf(error, error_size, "out of memory");
        goto done;
    }
    c->telemetry_headers = boolean(root, "telemetryHeaders", false);
    uint64_t rate = number(root, "rateLimitPerSecond", 0);
    c->rate_limit_per_second = rate > UINT32_MAX ? UINT32_MAX : (uint32_t) rate;
    uint64_t prefix = number(root, "rateLimitIpv6Prefix", RATE_LIMIT_DEFAULT_IPV6_PREFIX);
    if (prefix < RATE_LIMIT_MIN_IPV6_PREFIX || prefix > 128) {
        snprintf(error, error_size, "rateLimitIpv6Prefix must be from %u to 128", RATE_LIMIT_MIN_IPV6_PREFIX);
        goto done;
    }
    c->rate_limit_ipv6_prefix = (unsigned) prefix;
    if (!strings_from(root, "corsOrigins", &c->cors_origins)) {
        snprintf(error, error_size, "out of memory");
        goto done;
    }

    /* page cache */
    edge_cache_config *cache = &c->cache;
    cache->requests.header_driven = boolean(root, "responseCache", false);
    cache->requests.allow_cookies = boolean(root, "responseCacheAllowCookies", false);
    cache->requests.allow_authorization = boolean(root, "responseCacheAllowAuthorization", false);
    edge_strings vary = {0};
    if (!strings_from(root, "responseCachePaths", &cache->requests.paths)
        || !strings_from(root, "responseCacheIgnoredQueryParams", &cache->requests.ignored_query_params)
        || !strings_from(root, "responseCacheVaryHeaders", &vary)) {
        edge_strings_free(&vary);
        snprintf(error, error_size, "out of memory");
        goto done;
    }
    for (size_t i = 0; i < vary.count; i++) {
        const char *name = vary.items[i];
        if (!edge_token(name, strlen(name))) {
            snprintf(error, error_size, "responseCacheVaryHeaders contains invalid header \"%s\"", name);
            edge_strings_free(&vary);
            goto done;
        }
        if (edge_name_is(name, strlen(name), "authorization") || edge_name_is(name, strlen(name), "cookie")
            || edge_name_is(name, strlen(name), "set-cookie")) {
            snprintf(error, error_size, "responseCacheVaryHeaders cannot contain sensitive header \"%s\"", name);
            edge_strings_free(&vary);
            goto done;
        }
        if (!strings_push(&cache->requests.vary_headers, name, strlen(name), true)) {
            edge_strings_free(&vary);
            snprintf(error, error_size, "out of memory");
            goto done;
        }
    }
    edge_strings_free(&vary);
    c->purge_path = string_or_null(root, "responseCachePurgePath");
    c->purge_secret = string_or_null(root, "responseCachePurgeSecret");
    if (c->purge_path != NULL && c->purge_secret != NULL) {
        if (c->purge_path[0] != '/' || strchr(c->purge_path, '?') != NULL) {
            snprintf(error, error_size, "responseCachePurgePath must be an absolute path without a query string");
            goto done;
        }
        if (strcmp(c->purge_path, c->metrics_path) == 0) {
            snprintf(error, error_size, "responseCachePurgePath cannot equal metricsPath");
            goto done;
        }
        if (strlen(c->purge_secret) < 32) {
            snprintf(error, error_size, "responseCachePurgeSecret must contain at least 32 bytes");
            goto done;
        }
        c->purge_path_length = strlen(c->purge_path);
    } else if (c->purge_path != NULL || c->purge_secret != NULL) {
        snprintf(error, error_size, "responseCachePurgePath and responseCachePurgeSecret must be configured together");
        goto done;
    }
    char *tag_header = string_or_null(root, "responseCacheTagHeader");
    if (tag_header == NULL) {
        tag_header = edge_strndup("x-pam-cache-tags", 16);
    }
    if (tag_header == NULL || !edge_token(tag_header, strlen(tag_header))) {
        free(tag_header);
        snprintf(error, error_size, "responseCacheTagHeader must be a valid HTTP header name");
        goto done;
    }
    const char *tag_names[3] = {tag_header, "pam-cache-tags", "x-pam-cache-tags"};
    for (int i = 0; i < 3; i++) {
        bool seen = false;
        for (size_t k = 0; k < cache->tag_headers.count && !seen; k++) {
            seen = edge_name_is(tag_names[i], strlen(tag_names[i]), cache->tag_headers.items[k]);
        }
        if (!seen && !strings_push(&cache->tag_headers, tag_names[i], strlen(tag_names[i]), true)) {
            free(tag_header);
            snprintf(error, error_size, "out of memory");
            goto done;
        }
    }
    free(tag_header);
    const jnode *statuses = jobj_get(root, "responseCacheStatuses");
    if (statuses != NULL && statuses->type == J_ARRAY) {
        cache->responses.statuses = calloc(statuses->length + 1, sizeof *cache->responses.statuses);
        for (const jnode *item = statuses->first; item != NULL && cache->responses.statuses != NULL; item = item->next) {
            if (item->type == J_NUMBER && item->integer >= 100 && item->integer <= 999) {
                cache->responses.statuses[cache->responses.status_count++] = (uint16_t) item->integer;
            }
        }
    } else {
        static const uint16_t defaults[] = {200, 203, 204, 300, 301, 308, 404, 410};
        cache->responses.statuses = malloc(sizeof defaults);
        if (cache->responses.statuses != NULL) {
            memcpy(cache->responses.statuses, defaults, sizeof defaults);
            cache->responses.status_count = sizeof defaults / sizeof defaults[0];
        }
    }
    cache->responses.default_ttl_ms = number(root, "responseCacheTtlMs", 30000);
    cache->responses.default_stale_ms = number(root, "responseCacheStaleWhileRevalidateMs", 0);
    uint64_t max_ttl = number(root, "responseCacheMaxTtlMs", 7ull * 24 * 3600 * 1000);
    cache->responses.max_ttl_ms = max_ttl > 0 ? max_ttl : 1;
    cache->max_entries = (size_t) number(root, "responseCacheMaxEntries", 1024);
    cache->max_bytes = (size_t) number(root, "responseCacheMaxBytes", 64u * 1024 * 1024);
    size_t max_object = (size_t) number(root, "responseCacheMaxObjectBytes", 8u * 1024 * 1024);
    size_t max_response = (size_t) number(root, "maxResponseBytes", 256u * 1024 * 1024);
    if (max_object > cache->max_bytes) {
        max_object = cache->max_bytes;
    }
    if (max_object > max_response) {
        max_object = max_response;
    }
    cache->max_object_bytes = max_object;
    cache->compress = boolean(root, "responseCacheCompress", true);
    cache->status_header = boolean(root, "responseCacheStatusHeader", true);
    cache->invalidation_log = string_or_null(root, "responseCacheInvalidationLog");
    if (cache->invalidation_log == NULL) {
        const char *log = getenv("PAM_CACHE_INVALIDATION_LOG");
        if (log != NULL) {
            cache->invalidation_log = edge_strndup(log, strlen(log));
        }
    }
    c->cache_enabled = edge_cache_config_enabled(cache);

    bool otlp = false;
    if (!edge_otlp_configure(&otlp, error, error_size)) {
        goto done;
    }
    c->otlp = otlp;
    /* trusted proxies: the option plus PAM_TRUSTED_PROXIES */
    const jnode *proxies = jobj_get(root, "trustedProxies");
    for (const jnode *item = proxies != NULL && proxies->type == J_ARRAY ? proxies->first : NULL; item != NULL; item = item->next) {
        if (item->type == J_STRING && !edge_proxies_add(&c->proxies, item->string, item->length, error, error_size)) {
            goto done;
        }
    }
    const char *extra = getenv("PAM_TRUSTED_PROXIES");
    while (extra != NULL && *extra != '\0') {
        const char *comma = strchr(extra, ',');
        size_t part = comma != NULL ? (size_t) (comma - extra) : strlen(extra);
        if (!edge_proxies_add(&c->proxies, extra, part, error, error_size)) {
            goto done;
        }
        extra = comma != NULL ? comma + 1 : NULL;
    }

    ok = true;
done:
    jdoc_free(&doc);
    return ok;
}
