/*
 * Pure rules of the edge page cache (port of src/page_cache/policy.rs).
 *
 * The one rule that must never break: a response produced for one user is
 * never served to another. The request side refuses credentials (Cookie,
 * Authorization) unless the operator explicitly allows them, the response
 * side refuses Set-Cookie, private, no-store, no-cache and Vary: *, and every
 * request header a response varies on is matched byte for byte.
 */
#define _GNU_SOURCE
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "decimal.h"
#include "edge.h"

/* Request headers that change what a framework renders without being part of
 * the URL: keying on them prevents unkeyed-header cache poisoning. */
static const char *const UNKEYED_INPUT_HEADERS[] = {
    "forwarded", "x-forwarded-host", "x-forwarded-proto", "x-forwarded-port",
    "x-forwarded-prefix", "x-forwarded-scheme", "x-original-url", "x-rewrite-url", NULL,
};

static inline char lower(char c)
{
    return c >= 'A' && c <= 'Z' ? (char) (c + 32) : c;
}

/* "<length>:" before a key field, without printf (the key is built on every
 * cacheable request; four printf calls were half its cost) */
static void push_length(edge_buf *key, size_t length)
{
    char text[PAMC_DECIMAL_MAX + 1];
    size_t n = pamc_decimal_u64(text, length);
    text[n++] = ':';
    edge_buf_put(key, text, n);
}

static void push_field(edge_buf *key, const char *field, size_t length)
{
    push_length(key, length);
    edge_buf_put(key, field, length);
}

static bool directive_is(const char *name, size_t length, const char *literal)
{
    return edge_name_is(name, length, literal);
}

static bool name_ignored(const char *name, size_t length, const edge_strings *ignored)
{
    for (size_t i = 0; i < ignored->count; i++) {
        const char *pattern = ignored->items[i];
        size_t pattern_length = strlen(pattern);
        if (pattern_length > 0 && pattern[pattern_length - 1] == '*') {
            if (length >= pattern_length - 1 && memcmp(name, pattern, pattern_length - 1) == 0) {
                return true;
            }
        } else if (length == pattern_length && memcmp(name, pattern, length) == 0) {
            return true;
        }
    }
    return false;
}

typedef struct query_pair {
    const char *pair;
    size_t length;
    size_t name_length;
} query_pair;

static int compare_pairs(const void *left, const void *right)
{
    const query_pair *a = left, *b = right;
    size_t shortest = a->name_length < b->name_length ? a->name_length : b->name_length;
    int order = memcmp(a->pair, b->pair, shortest);
    if (order != 0) {
        return order;
    }
    return a->name_length < b->name_length ? -1 : a->name_length > b->name_length ? 1 : 0;
}

void edge_normalize_query(const char *query, size_t length, const edge_strings *ignored, edge_buf *out)
{
    query_pair small[32];
    query_pair *pairs = small;
    size_t capacity = sizeof small / sizeof small[0], count = 0;
    const char *end = query + length;
    const char *at = query;
    while (at <= end && length > 0) {
        const char *amp = memchr(at, '&', (size_t) (end - at));
        const char *stop = amp != NULL ? amp : end;
        size_t pair_length = (size_t) (stop - at);
        if (pair_length > 0) {
            const char *equals = memchr(at, '=', pair_length);
            size_t name_length = equals != NULL ? (size_t) (equals - at) : pair_length;
            if (!name_ignored(at, name_length, ignored)) {
                if (count == capacity) {
                    size_t next = capacity * 2;
                    query_pair *grown = malloc(next * sizeof *grown);
                    if (grown == NULL) {
                        out->failed = true;
                        if (pairs != small) {
                            free(pairs);
                        }
                        return;
                    }
                    memcpy(grown, pairs, count * sizeof *grown);
                    if (pairs != small) {
                        free(pairs);
                    }
                    pairs = grown;
                    capacity = next;
                }
                pairs[count++] = (query_pair) {at, pair_length, name_length};
            }
        }
        if (amp == NULL) {
            break;
        }
        at = amp + 1;
    }
    bool simple = true;
    for (size_t i = 0; i < count && simple; i++) {
        if (pairs[i].name_length == 0) {
            simple = false;
        }
        for (size_t j = 0; j < pairs[i].name_length && simple; j++) {
            char c = pairs[i].pair[j];
            simple = (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '_' || c == '-';
        }
    }
    if (simple && count > 1) {
        query_pair *sorted = malloc(count * sizeof *sorted);
        if (sorted == NULL) {
            out->failed = true;
        } else {
            memcpy(sorted, pairs, count * sizeof *sorted);
            qsort(sorted, count, sizeof *sorted, compare_pairs);
            bool unique = true;
            for (size_t i = 1; i < count && unique; i++) {
                unique = compare_pairs(&sorted[i - 1], &sorted[i]) != 0;
            }
            if (unique) {
                memcpy(pairs, sorted, count * sizeof *pairs);
            }
            free(sorted);
        }
    }
    for (size_t i = 0; i < count; i++) {
        if (i > 0) {
            edge_buf_char(out, '&');
        }
        edge_buf_put(out, pairs[i].pair, pairs[i].length);
    }
    if (pairs != small) {
        free(pairs);
    }
}

static bool has_any(const edge_headers *headers, const char *name)
{
    return edge_header_has(headers, name);
}

edge_bypass edge_request_key(const edge_request_rules *rules, const char *method, size_t method_length, const char *scheme,
                             const char *authority, size_t authority_length, const char *path, size_t path_length,
                             const char *query, size_t query_length, bool has_query, const edge_headers *headers,
                             edge_key *key)
{
    (void) has_query;
    bool head = method_length == 4 && memcmp(method, "HEAD", 4) == 0;
    if (!head && !(method_length == 3 && memcmp(method, "GET", 3) == 0)) {
        return EDGE_BYPASS_METHOD;
    }
    bool forced = false;
    for (size_t i = 0; i < rules->paths.count && !forced; i++) {
        forced = strlen(rules->paths.items[i]) == path_length && memcmp(rules->paths.items[i], path, path_length) == 0;
    }
    if (!rules->header_driven && !forced) {
        return EDGE_BYPASS_DISABLED;
    }
    if (has_any(headers, "authorization") && !rules->allow_authorization) {
        return EDGE_BYPASS_AUTHORIZATION;
    }
    if (has_any(headers, "cookie") && !rules->allow_cookies) {
        return EDGE_BYPASS_COOKIE;
    }
    if (has_any(headers, "range") || has_any(headers, "if-range")) {
        return EDGE_BYPASS_RANGE;
    }
    if (has_any(headers, "upgrade")) {
        return EDGE_BYPASS_UPGRADE;
    }
    bool refresh = false;
    edge_directives it;
    const char *dn, *dv;
    size_t dnl, dvl;
    bool hv;
    edge_directives_begin(&it, headers, "cache-control");
    while (!refresh && edge_directives_next(&it, &dn, &dnl, &dv, &dvl, &hv)) {
        refresh = directive_is(dn, dnl, "no-cache") || directive_is(dn, dnl, "no-store");
    }
    edge_directives_begin(&it, headers, "pragma");
    while (!refresh && edge_directives_next(&it, &dn, &dnl, &dv, &dvl, &hv)) {
        refresh = directive_is(dn, dnl, "no-cache");
    }

    edge_buf *b = &key->storage;
    b->length = 0;
    b->failed = false;
    /* host (lowercase) */
    key->host_offset = 0;
    if (authority == NULL) {
        const pamc_header_view *host = edge_header_first(headers, "host");
        if (host != NULL && edge_value_visible(host->value, host->value_length)) {
            authority = host->value;
            authority_length = host->value_length;
        } else {
            authority = "";
            authority_length = 0;
        }
    }
    if (edge_buf_reserve(b, authority_length)) {
        for (size_t i = 0; i < authority_length; i++) {
            b->data[b->length++] = lower(authority[i]);
        }
        b->data[b->length] = '\0';
    }
    key->host_length = authority_length;
    edge_buf_char(b, '\0');
    key->path_offset = b->length;
    edge_buf_put(b, path, path_length);
    key->path_length = path_length;
    edge_buf_char(b, '\0');
    key->query_offset = b->length;
    edge_normalize_query(query != NULL ? query : "", query != NULL ? query_length : 0, &rules->ignored_query_params, b);
    key->query_length = b->length - key->query_offset;
    edge_buf_char(b, '\0');
    key->primary_offset = b->length;
    if (b->failed) {
        return EDGE_BYPASS_DISABLED;
    }
    /* fields are copied from the buffer itself: keep offsets, not pointers */
    size_t scheme_length = strlen(scheme);
    push_field(b, scheme, scheme_length);
    for (int field = 0; field < 3 && !b->failed; field++) {
        size_t offset = field == 0 ? key->host_offset : field == 1 ? key->path_offset : key->query_offset;
        size_t length = field == 0 ? key->host_length : field == 1 ? key->path_length : key->query_length;
        push_length(b, length);
        if (edge_buf_reserve(b, length)) {
            memcpy(b->data + b->length, b->data + offset, length);
            b->length += length;
            b->data[b->length] = '\0';
        }
    }
    for (size_t pass = 0; pass < 2; pass++) {
        size_t names = pass == 0 ? rules->vary_headers.count : sizeof UNKEYED_INPUT_HEADERS / sizeof UNKEYED_INPUT_HEADERS[0] - 1;
        for (size_t n = 0; n < names; n++) {
            const char *name = pass == 0 ? rules->vary_headers.items[n] : UNKEYED_INPUT_HEADERS[n];
            size_t name_length = strlen(name);
            bool pushed = false;
            for (size_t i = 0; i < headers->count; i++) {
                const pamc_header_view *h = &headers->items[i];
                if (!edge_bytes_ieq(h->name, h->name_length, name, name_length)) {
                    continue;
                }
                if (!pushed) {
                    push_field(b, name, name_length);
                    pushed = true;
                }
                push_field(b, h->value, h->value_length);
            }
        }
    }
    key->primary_length = b->length - key->primary_offset;
    if (b->failed) {
        return EDGE_BYPASS_DISABLED;
    }
    key->hash = edge_hash(edge_key_primary(key), key->primary_length);
    key->head = head;
    key->refresh = refresh;
    key->forced_path = forced;
    return EDGE_KEY_OK;
}

/* ---- responses ---- */

static bool parse_seconds(const char *value, size_t length, uint64_t *seconds)
{
    if (value == NULL || length == 0 || length > 10) {
        return false;
    }
    uint64_t parsed = 0;
    for (size_t i = 0; i < length; i++) {
        if (value[i] < '0' || value[i] > '9') {
            return false;
        }
        parsed = parsed * 10 + (uint64_t) (value[i] - '0');
    }
    *seconds = parsed;
    return true;
}

static bool any_invisible(const edge_headers *headers, const char *name)
{
    size_t length = strlen(name);
    for (size_t i = 0; i < headers->count; i++) {
        const pamc_header_view *h = &headers->items[i];
        if (edge_bytes_ieq(h->name, h->name_length, name, length) && !edge_value_visible(h->value, h->value_length)) {
            return true;
        }
    }
    return false;
}

int edge_vary_names(const edge_headers *headers, bool negotiates, edge_buf *out)
{
    int count = 0;
    size_t start = out->length;
    for (size_t i = 0; i < headers->count; i++) {
        const pamc_header_view *h = &headers->items[i];
        if (!edge_name_is(h->name, h->name_length, "vary")) {
            continue;
        }
        if (!edge_value_visible(h->value, h->value_length)) {
            return -1;
        }
        const char *at = h->value, *end = h->value + h->value_length;
        while (at <= end) {
            const char *comma = memchr(at, ',', (size_t) (end - at));
            const char *item = at;
            size_t item_length = (size_t) ((comma != NULL ? comma : end) - at);
            edge_trim(&item, &item_length);
            if (item_length > 0) {
                if (!edge_token(item, item_length)) {
                    return -1;
                }
                if (!(negotiates && edge_name_is(item, item_length, "accept-encoding"))) {
                    /* deduplicate against the names collected so far */
                    bool seen = false;
                    const char *existing = out->data != NULL ? out->data + start : NULL;
                    for (int k = 0; k < count && !seen; k++) {
                        size_t existing_length = strlen(existing);
                        seen = edge_bytes_ieq(existing, existing_length, item, item_length);
                        existing += existing_length + 1;
                    }
                    if (!seen) {
                        if (edge_buf_reserve(out, item_length + 1)) {
                            for (size_t k = 0; k < item_length; k++) {
                                out->data[out->length++] = lower(item[k]);
                            }
                            out->data[out->length++] = '\0';
                            out->data[out->length] = '\0';
                        }
                        count++;
                    }
                }
            }
            if (comma == NULL) {
                break;
            }
            at = comma + 1;
        }
    }
    if (out->failed || count > EDGE_MAX_VARY_HEADERS) {
        return -1;
    }
    return count;
}

edge_not_stored edge_store_policy(const edge_response_rules *rules, bool forced_path, int status,
                                  const edge_headers *headers, uint64_t *ttl_ms, uint64_t *stale_ms)
{
    if (status == 206 || edge_header_has(headers, "content-range")) {
        return EDGE_NS_PARTIAL;
    }
    bool listed = false;
    for (size_t i = 0; i < rules->status_count && !listed; i++) {
        listed = rules->statuses[i] == status;
    }
    bool allowed = forced_path && !listed ? status == 200 : listed;
    if (!allowed) {
        return EDGE_NS_STATUS;
    }
    if (edge_header_has(headers, "set-cookie")) {
        return EDGE_NS_SET_COOKIE;
    }
    if (any_invisible(headers, "cache-control")) {
        return EDGE_NS_PRIVATE;
    }
    if (any_invisible(headers, "pragma")) {
        return EDGE_NS_NO_CACHE;
    }
    if (any_invisible(headers, "vary")) {
        return EDGE_NS_VARY_STAR;
    }
    edge_buf names = {0};
    int count = edge_vary_names(headers, false, &names);
    bool star = false;
    const char *name = names.data;
    for (int i = 0; i < count && !star; i++) {
        star = strcmp(name, "*") == 0;
        name += strlen(name) + 1;
    }
    edge_buf_free(&names);
    if (count < 0 || star) {
        return EDGE_NS_VARY_STAR;
    }
    bool is_public = false, has_shared = false, has_max_age = false, has_stale = false;
    uint64_t shared = 0, max_age = 0, stale = 0;
    edge_directives it;
    const char *dn, *dv;
    size_t dnl, dvl;
    bool hv;
    edge_directives_begin(&it, headers, "cache-control");
    while (edge_directives_next(&it, &dn, &dnl, &dv, &dvl, &hv)) {
        if (directive_is(dn, dnl, "private")) {
            return EDGE_NS_PRIVATE;
        }
        if (directive_is(dn, dnl, "no-store")) {
            return EDGE_NS_NO_STORE;
        }
        if (directive_is(dn, dnl, "no-cache")) {
            return EDGE_NS_NO_CACHE;
        }
        if (directive_is(dn, dnl, "public")) {
            is_public = true;
        } else if (directive_is(dn, dnl, "s-maxage")) {
            has_shared = parse_seconds(dv, dvl, &shared);
        } else if (directive_is(dn, dnl, "max-age")) {
            has_max_age = parse_seconds(dv, dvl, &max_age);
        } else if (directive_is(dn, dnl, "stale-while-revalidate")) {
            has_stale = parse_seconds(dv, dvl, &stale);
        }
    }
    edge_directives_begin(&it, headers, "pragma");
    while (edge_directives_next(&it, &dn, &dnl, &dv, &dvl, &hv)) {
        if (directive_is(dn, dnl, "no-cache")) {
            return EDGE_NS_NO_CACHE;
        }
    }
    bool has_ttl = false;
    uint64_t ttl = 0;
    if (has_shared) {
        has_ttl = true;
        ttl = shared;
    } else if (is_public && has_max_age) {
        has_ttl = true;
        ttl = max_age;
    }
    if (has_ttl && ttl == 0) {
        has_ttl = false;
    }
    uint64_t ttl_value, default_stale;
    if (forced_path) {
        ttl_value = rules->default_ttl_ms;
        default_stale = rules->default_stale_ms;
    } else if (has_ttl) {
        ttl_value = ttl * 1000u;
        default_stale = 0;
    } else {
        return EDGE_NS_NO_FRESHNESS;
    }
    if (ttl_value == 0) {
        return EDGE_NS_NO_FRESHNESS;
    }
    uint64_t stale_value = has_stale ? stale * 1000u : default_stale;
    *ttl_ms = ttl_value < rules->max_ttl_ms ? ttl_value : rules->max_ttl_ms;
    *stale_ms = stale_value < rules->max_ttl_ms ? stale_value : rules->max_ttl_ms;
    return EDGE_STORABLE;
}

bool edge_vary_value_matches(const edge_headers *request, const char *name, size_t name_length, bool present,
                             const char *stored, size_t stored_length)
{
    bool first = true;
    const char *rest = stored;
    size_t left = stored_length;
    for (size_t i = 0; i < request->count; i++) {
        const pamc_header_view *h = &request->items[i];
        if (!edge_bytes_ieq(h->name, h->name_length, name, name_length)) {
            continue;
        }
        if (!present) {
            return false;
        }
        if (!first) {
            if (left == 0 || rest[0] != '\n') {
                return false;
            }
            rest++;
            left--;
        }
        first = false;
        if (left < h->value_length || memcmp(rest, h->value, h->value_length) != 0) {
            return false;
        }
        rest += h->value_length;
        left -= h->value_length;
    }
    if (!present) {
        return true;
    }
    return !first && left == 0;
}

bool edge_valid_tag(const char *tag, size_t length)
{
    if (length == 0 || length > EDGE_MAX_TAG_BYTES) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        char c = tag[i];
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '-' || c == '_' || c == '.'
              || c == ':' || c == '/')) {
            return false;
        }
    }
    return true;
}

void edge_parse_tags(const char *value, size_t length, char tags[][EDGE_MAX_TAG_BYTES + 1], size_t *count)
{
    if (!edge_value_visible(value, length)) {
        return;
    }
    size_t at = 0;
    while (at <= length) {
        size_t stop = at;
        while (stop < length && value[stop] != ',' && value[stop] != ' ' && value[stop] != '\t') {
            stop++;
        }
        size_t tag_length = stop - at;
        if (edge_valid_tag(value + at, tag_length)) {
            if (*count >= EDGE_MAX_TAGS) {
                return;
            }
            bool seen = false;
            for (size_t i = 0; i < *count && !seen; i++) {
                seen = strlen(tags[i]) == tag_length && memcmp(tags[i], value + at, tag_length) == 0;
            }
            if (!seen) {
                memcpy(tags[*count], value + at, tag_length);
                tags[*count][tag_length] = '\0';
                (*count)++;
            }
        }
        if (stop >= length) {
            break;
        }
        at = stop + 1;
    }
}

void edge_etag_for(const void *body, size_t length, char out[40])
{
    static const char hex[] = "0123456789abcdef";
    unsigned char digest[32];
    edge_sha256(body, length, digest);
    size_t n = 0;
    out[n++] = '"';
    memcpy(out + n, "pam-", 4);
    n += 4;
    for (int i = 0; i < 12; i++) {
        out[n++] = hex[digest[i] >> 4];
        out[n++] = hex[digest[i] & 15];
    }
    out[n++] = '"';
    out[n] = '\0';
}

void edge_encoded_etag(const char *etag, size_t length, const char *encoding, edge_buf *out)
{
    if (length > 0 && etag[length - 1] == '"') {
        edge_buf_put(out, etag, length - 1);
        edge_buf_char(out, '-');
        edge_buf_str(out, encoding);
        edge_buf_char(out, '"');
    } else {
        edge_buf_put(out, etag, length);
        edge_buf_char(out, '-');
        edge_buf_str(out, encoding);
    }
}

static void strip_validator(const char **tag, size_t *length)
{
    edge_trim(tag, length);
    while (*length >= 2 && (*tag)[0] == 'W' && (*tag)[1] == '/') {
        *tag += 2;
        *length -= 2;
    }
}

bool edge_if_none_match_matches(const edge_headers *request, const char *const *etags, const size_t *lengths, size_t count)
{
    for (size_t i = 0; i < request->count; i++) {
        const pamc_header_view *h = &request->items[i];
        if (!edge_name_is(h->name, h->name_length, "if-none-match") || !edge_value_visible(h->value, h->value_length)) {
            continue;
        }
        const char *at = h->value, *end = h->value + h->value_length;
        while (at <= end) {
            const char *comma = memchr(at, ',', (size_t) (end - at));
            const char *item = at;
            size_t item_length = (size_t) ((comma != NULL ? comma : end) - at);
            edge_trim(&item, &item_length);
            if (item_length > 0) {
                if (item_length == 1 && item[0] == '*') {
                    return true;
                }
                const char *tag = item;
                size_t tag_length = item_length;
                strip_validator(&tag, &tag_length);
                for (size_t k = 0; k < count; k++) {
                    const char *etag = etags[k];
                    size_t etag_length = lengths[k];
                    strip_validator(&etag, &etag_length);
                    if (etag_length == tag_length && memcmp(etag, tag, tag_length) == 0) {
                        return true;
                    }
                }
            }
            if (comma == NULL) {
                break;
            }
            at = comma + 1;
        }
    }
    return false;
}

bool edge_not_modified_since(const edge_headers *request, const edge_headers *stored)
{
    if (edge_header_has(request, "if-none-match")) {
        return false;
    }
    const pamc_header_view *since = edge_header_first(request, "if-modified-since");
    const pamc_header_view *modified = edge_header_first(stored, "last-modified");
    return since != NULL && modified != NULL && since->value_length == modified->value_length
        && memcmp(since->value, modified->value, since->value_length) == 0;
}

edge_encoding edge_negotiate_encoding(const edge_headers *request, bool gzip, bool brotli)
{
    int accepts_gzip = -1, accepts_brotli = -1, wildcard = -1;
    for (size_t i = 0; i < request->count; i++) {
        const pamc_header_view *h = &request->items[i];
        if (!edge_name_is(h->name, h->name_length, "accept-encoding") || !edge_value_visible(h->value, h->value_length)) {
            continue;
        }
        const char *at = h->value, *end = h->value + h->value_length;
        while (at <= end) {
            const char *comma = memchr(at, ',', (size_t) (end - at));
            const char *item_end = comma != NULL ? comma : end;
            const char *semicolon = memchr(at, ';', (size_t) (item_end - at));
            const char *coding = at;
            size_t coding_length = (size_t) ((semicolon != NULL ? semicolon : item_end) - at);
            edge_trim(&coding, &coding_length);
            double quality = 1.0;
            const char *parameter = semicolon;
            while (parameter != NULL && parameter < item_end) {
                const char *start = parameter + 1;
                const char *next = memchr(start, ';', (size_t) (item_end - start));
                const char *stop = next != NULL ? next : item_end;
                const char *equals = memchr(start, '=', (size_t) (stop - start));
                if (equals != NULL) {
                    const char *pn = start;
                    size_t pnl = (size_t) (equals - start);
                    const char *pv = equals + 1;
                    size_t pvl = (size_t) (stop - pv);
                    edge_trim(&pn, &pnl);
                    edge_trim(&pv, &pvl);
                    if (edge_name_is(pn, pnl, "q") && pvl > 0 && pvl < 32) {
                        char number[32];
                        memcpy(number, pv, pvl);
                        number[pvl] = '\0';
                        char *number_end = NULL;
                        double parsed = strtod(number, &number_end);
                        if (number_end != NULL && *number_end == '\0') {
                            quality = parsed;
                            break;
                        }
                    }
                }
                parameter = next;
            }
            int accepted = quality > 0.0 ? 1 : 0;
            if (edge_name_is(coding, coding_length, "br")) {
                accepts_brotli = accepted;
            } else if (edge_name_is(coding, coding_length, "gzip") || edge_name_is(coding, coding_length, "x-gzip")) {
                accepts_gzip = accepted;
            } else if (coding_length == 1 && coding[0] == '*') {
                wildcard = accepted;
            }
            if (comma == NULL) {
                break;
            }
            at = comma + 1;
        }
    }
    int brotli_ok = accepts_brotli >= 0 ? accepts_brotli : wildcard >= 0 ? wildcard : 0;
    int gzip_ok = accepts_gzip >= 0 ? accepts_gzip : wildcard >= 0 ? wildcard : 0;
    if (brotli && brotli_ok) {
        return EDGE_BROTLI;
    }
    if (gzip && gzip_ok) {
        return EDGE_GZIP;
    }
    return EDGE_IDENTITY;
}

bool edge_compressible(const edge_headers *headers, size_t body_length)
{
    if (body_length < 1024 || edge_header_has(headers, "content-encoding")) {
        return false;
    }
    const pamc_header_view *type = edge_header_first(headers, "content-type");
    if (type == NULL || !edge_value_visible(type->value, type->value_length)) {
        return false;
    }
    char lowered[256];
    size_t n = type->value_length < sizeof lowered - 1 ? type->value_length : sizeof lowered - 1;
    for (size_t i = 0; i < n; i++) {
        lowered[i] = lower(type->value[i]);
    }
    lowered[n] = '\0';
    if (strncmp(lowered, "text/", 5) == 0) {
        return true;
    }
    static const char *const kinds[] = {"json", "javascript", "xml", "svg", "wasm", "ecmascript", "csv", NULL};
    for (int i = 0; kinds[i] != NULL; i++) {
        if (strstr(lowered, kinds[i]) != NULL) {
            return true;
        }
    }
    return false;
}

bool edge_stored_header(const char *name, size_t length)
{
    static const char *const dropped[] = {
        "connection", "keep-alive", "proxy-connection", "transfer-encoding", "te", "trailer", "upgrade",
        "content-length", "date", "age", "set-cookie", "x-pam-cache", NULL,
    };
    for (int i = 0; dropped[i] != NULL; i++) {
        if (edge_name_is(name, length, dropped[i])) {
            return false;
        }
    }
    return true;
}

/* ---- purges ---- */

void edge_purge_clear(edge_purge *purge)
{
    free(purge->tag);
    free(purge->host);
    free(purge->path);
    free(purge->query);
    memset(purge, 0, sizeof *purge);
}

bool edge_url_pattern_parse(const char *url, size_t length, const edge_strings *ignored, edge_purge *out)
{
    memset(out, 0, sizeof *out);
    edge_trim(&url, &length);
    if (length == 0 || length > 8192) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        if (url[i] <= ' ' || url[i] >= 127) {
            return false;
        }
    }
    const char *rest = url;
    size_t rest_length = length;
    const char *host = NULL;
    size_t host_length = 0;
    const char *scheme_end = memmem(url, length, "://", 3);
    if (scheme_end != NULL) {
        size_t scheme_length = (size_t) (scheme_end - url);
        if (!((scheme_length == 4 && memcmp(url, "http", 4) == 0) || (scheme_length == 5 && memcmp(url, "https", 5) == 0))) {
            return false;
        }
        const char *after = scheme_end + 3;
        size_t after_length = length - scheme_length - 3;
        const char *slash = memchr(after, '/', after_length);
        host = after;
        host_length = slash != NULL ? (size_t) (slash - after) : after_length;
        if (host_length == 0) {
            return false;
        }
        if (slash != NULL) {
            rest = slash;
            rest_length = after_length - host_length;
        } else {
            rest = "/";
            rest_length = 1;
        }
    }
    if (rest_length == 0 || rest[0] != '/') {
        return false;
    }
    const char *question = memchr(rest, '?', rest_length);
    size_t path_length = question != NULL ? (size_t) (question - rest) : rest_length;
    bool prefix = false;
    if (path_length > 0 && rest[path_length - 1] == '*') {
        if (question != NULL) {
            return false;
        }
        prefix = true;
        path_length--;
    }
    out->kind = EDGE_PURGE_URL;
    out->prefix = prefix;
    out->path = edge_strndup(rest, path_length);
    if (host != NULL) {
        out->host = edge_strndup(host, host_length);
        for (size_t i = 0; out->host != NULL && i < host_length; i++) {
            out->host[i] = lower(out->host[i]);
        }
    }
    if (question != NULL) {
        edge_buf query = {0};
        edge_buf_reserve(&query, 0);
        edge_normalize_query(question + 1, rest_length - path_length - 1, ignored, &query);
        out->query = edge_buf_cstr(&query);
        edge_buf_free(&query);
        if (out->query == NULL) {
            edge_purge_clear(out);
            return false;
        }
    }
    if (out->path == NULL || (host != NULL && out->host == NULL)) {
        edge_purge_clear(out);
        return false;
    }
    return true;
}

bool edge_url_pattern_matches(const edge_purge *p, const char *host, const char *path, const char *query)
{
    if (p->host != NULL && strcmp(p->host, host) != 0) {
        return false;
    }
    if (p->prefix ? strncmp(path, p->path, strlen(p->path)) != 0 : strcmp(path, p->path) != 0) {
        return false;
    }
    return p->query == NULL || strcmp(p->query, query) == 0;
}

bool edge_purge_parse_line(const char *line, size_t length, const edge_strings *ignored, edge_purge *out)
{
    memset(out, 0, sizeof *out);
    edge_trim(&line, &length);
    if (length == 1 && line[0] == '*') {
        out->kind = EDGE_PURGE_ALL;
        return true;
    }
    if (length >= 5 && memcmp(line, "!url ", 5) == 0) {
        return edge_url_pattern_parse(line + 5, length - 5, ignored, out);
    }
    if (edge_valid_tag(line, length)) {
        out->kind = EDGE_PURGE_TAG;
        out->tag = edge_strndup(line, length);
        return out->tag != NULL;
    }
    return false;
}

void edge_purge_to_line(const edge_purge *purge, edge_buf *out)
{
    switch (purge->kind) {
    case EDGE_PURGE_ALL:
        edge_buf_char(out, '*');
        break;
    case EDGE_PURGE_TAG:
        edge_buf_str(out, purge->tag);
        break;
    case EDGE_PURGE_URL:
        edge_buf_str(out, "!url ");
        if (purge->host != NULL) {
            edge_buf_str(out, "http://");
            edge_buf_str(out, purge->host);
        }
        edge_buf_str(out, purge->path);
        if (purge->prefix) {
            edge_buf_char(out, '*');
        }
        if (purge->query != NULL) {
            edge_buf_char(out, '?');
            edge_buf_str(out, purge->query);
        }
        break;
    }
}

static bool same_string(const char *a, const char *b)
{
    return (a == NULL && b == NULL) || (a != NULL && b != NULL && strcmp(a, b) == 0);
}

bool edge_purge_equal(const edge_purge *a, const edge_purge *b)
{
    return a->kind == b->kind && same_string(a->tag, b->tag) && same_string(a->host, b->host) && same_string(a->path, b->path)
        && same_string(a->query, b->query) && a->prefix == b->prefix;
}
