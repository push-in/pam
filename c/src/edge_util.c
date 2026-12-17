/* Small helpers shared by the edge modules (see edge.h). */
#define _GNU_SOURCE
#include <openssl/sha.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>

#include "edge.h"

static inline char lower(char c)
{
    return c >= 'A' && c <= 'Z' ? (char) (c + 32) : c;
}

bool edge_bytes_ieq(const char *a, size_t a_length, const char *b, size_t b_length)
{
    if (a_length != b_length) {
        return false;
    }
    for (size_t i = 0; i < a_length; i++) {
        if (lower(a[i]) != lower(b[i])) {
            return false;
        }
    }
    return true;
}

bool edge_name_is(const char *name, size_t length, const char *literal)
{
    return edge_bytes_ieq(name, length, literal, strlen(literal));
}

const pamc_header_view *edge_header_first(const edge_headers *headers, const char *name)
{
    size_t length = strlen(name);
    for (size_t i = 0; i < headers->count; i++) {
        if (edge_bytes_ieq(headers->items[i].name, headers->items[i].name_length, name, length)) {
            return &headers->items[i];
        }
    }
    return NULL;
}

bool edge_header_has(const edge_headers *headers, const char *name)
{
    return edge_header_first(headers, name) != NULL;
}

bool edge_value_visible(const char *value, size_t length)
{
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) value[i];
        if (!((c >= 32 && c < 127) || c == '\t')) {
            return false;
        }
    }
    return true;
}

bool edge_token(const char *value, size_t length)
{
    if (length == 0) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) value[i];
        bool ok = (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || strchr("!#$%&'*+-.^_`|~", c) != NULL;
        if (!ok || c == '\0') {
            return false;
        }
    }
    return true;
}

bool edge_is_space(char c)
{
    return c == ' ' || c == '\t' || c == '\n' || c == '\r' || c == '\v' || c == '\f';
}

void edge_trim(const char **start, size_t *length)
{
    const char *s = *start;
    size_t n = *length;
    while (n > 0 && edge_is_space(s[0])) {
        s++;
        n--;
    }
    while (n > 0 && edge_is_space(s[n - 1])) {
        n--;
    }
    *start = s;
    *length = n;
}

void edge_directives_begin(edge_directives *it, const edge_headers *headers, const char *name)
{
    it->headers = headers;
    it->name = name;
    it->index = 0;
    it->at = NULL;
    it->end = NULL;
}

bool edge_directives_next(edge_directives *it, const char **name, size_t *name_length, const char **value,
                          size_t *value_length, bool *has_value)
{
    size_t wanted = strlen(it->name);
    for (;;) {
        if (it->at == NULL) {
            /* next header line with this name and a visible value */
            while (it->index < it->headers->count) {
                const pamc_header_view *h = &it->headers->items[it->index++];
                if (edge_bytes_ieq(h->name, h->name_length, it->name, wanted) && edge_value_visible(h->value, h->value_length)) {
                    it->at = h->value;
                    it->end = h->value + h->value_length;
                    break;
                }
            }
            if (it->at == NULL) {
                return false;
            }
        }
        const char *comma = memchr(it->at, ',', (size_t) (it->end - it->at));
        const char *item = it->at;
        size_t item_length = (size_t) ((comma != NULL ? comma : it->end) - item);
        if (comma != NULL) {
            it->at = comma + 1;
        } else {
            it->at = NULL;
        }
        edge_trim(&item, &item_length);
        if (item_length == 0) {
            continue;
        }
        const char *equals = memchr(item, '=', item_length);
        if (equals == NULL) {
            *name = item;
            *name_length = item_length;
            *value = NULL;
            *value_length = 0;
            *has_value = false;
            return true;
        }
        const char *n = item;
        size_t nl = (size_t) (equals - item);
        const char *v = equals + 1;
        size_t vl = item_length - nl - 1;
        edge_trim(&n, &nl);
        edge_trim(&v, &vl);
        while (vl > 0 && v[0] == '"') {
            v++;
            vl--;
        }
        while (vl > 0 && v[vl - 1] == '"') {
            vl--;
        }
        *name = n;
        *name_length = nl;
        *value = v;
        *value_length = vl;
        *has_value = true;
        return true;
    }
}

/* ---- buffers ---- */

bool edge_buf_reserve(edge_buf *b, size_t extra)
{
    if (b->failed) {
        return false;
    }
    if (b->length + extra + 1 <= b->capacity) {
        return true;
    }
    size_t capacity = b->capacity == 0 ? 256 : b->capacity;
    while (capacity < b->length + extra + 1) {
        capacity *= 2;
    }
    char *grown = realloc(b->data, capacity);
    if (grown == NULL) {
        b->failed = true;
        return false;
    }
    b->data = grown;
    b->capacity = capacity;
    b->data[b->length] = '\0';
    return true;
}

void edge_buf_put(edge_buf *b, const void *data, size_t length)
{
    if (!edge_buf_reserve(b, length)) {
        return;
    }
    if (length > 0) {
        memcpy(b->data + b->length, data, length);
    }
    b->length += length;
    b->data[b->length] = '\0';
}

void edge_buf_str(edge_buf *b, const char *text)
{
    edge_buf_put(b, text, strlen(text));
}

void edge_buf_char(edge_buf *b, char c)
{
    edge_buf_put(b, &c, 1);
}

void edge_buf_printf(edge_buf *b, const char *format, ...)
{
    va_list args;
    va_start(args, format);
    char small[256];
    int n = vsnprintf(small, sizeof small, format, args);
    va_end(args);
    if (n < 0) {
        b->failed = true;
        return;
    }
    if ((size_t) n < sizeof small) {
        edge_buf_put(b, small, (size_t) n);
        return;
    }
    if (!edge_buf_reserve(b, (size_t) n)) {
        return;
    }
    va_start(args, format);
    vsnprintf(b->data + b->length, (size_t) n + 1, format, args);
    va_end(args);
    b->length += (size_t) n;
}

void edge_buf_json_string(edge_buf *b, const char *text, size_t length)
{
    static const char hex[] = "0123456789abcdef";
    edge_buf_char(b, '"');
    size_t run = 0;
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) text[i];
        const char *escape = NULL;
        char unicode[7];
        switch (c) {
        case '"': escape = "\\\""; break;
        case '\\': escape = "\\\\"; break;
        case '\n': escape = "\\n"; break;
        case '\r': escape = "\\r"; break;
        case '\t': escape = "\\t"; break;
        case '\b': escape = "\\b"; break;
        case '\f': escape = "\\f"; break;
        default:
            if (c < 0x20) {
                unicode[0] = '\\';
                unicode[1] = 'u';
                unicode[2] = '0';
                unicode[3] = '0';
                unicode[4] = hex[c >> 4];
                unicode[5] = hex[c & 15];
                unicode[6] = '\0';
                escape = unicode;
            }
        }
        if (escape != NULL) {
            edge_buf_put(b, text + i - run, run);
            run = 0;
            edge_buf_str(b, escape);
        } else {
            run++;
        }
    }
    edge_buf_put(b, text + length - run, run);
    edge_buf_char(b, '"');
}

char *edge_buf_cstr(edge_buf *b)
{
    if (b->failed) {
        return NULL;
    }
    char *copy = malloc(b->length + 1);
    if (copy != NULL) {
        if (b->length > 0) {
            memcpy(copy, b->data, b->length);
        }
        copy[b->length] = '\0';
    }
    return copy;
}

void edge_buf_free(edge_buf *b)
{
    free(b->data);
    b->data = NULL;
    b->length = 0;
    b->capacity = 0;
    b->failed = false;
}

/* ---- numbers ---- */

void edge_format_f64(char *out, size_t size, double value)
{
    if (value == 0) {
        snprintf(out, size, "0.0");
        return;
    }
    char scientific[40];
    int precision;
    for (precision = 0; precision < 17; precision++) {
        snprintf(scientific, sizeof scientific, "%.*e", precision, value);
        if (strtod(scientific, NULL) == value) {
            break;
        }
    }
    /* scientific: [-]d[.ddd]e[+-]xx */
    bool negative = scientific[0] == '-';
    const char *p = scientific + (negative ? 1 : 0);
    char digits[24];
    size_t count = 0;
    while (*p != 'e' && *p != '\0') {
        if (*p >= '0' && *p <= '9' && count < sizeof digits - 1) {
            digits[count++] = *p;
        }
        p++;
    }
    while (count > 1 && digits[count - 1] == '0') {
        count--;
    }
    digits[count] = '\0';
    int exponent = *p == 'e' ? atoi(p + 1) : 0;
    /* value = 0.d1d2.. * 10^(exponent + 1): kk is the position of the point */
    int kk = exponent + 1;
    int length = (int) count;
    char text[64];
    size_t n = 0;
    if (negative) {
        text[n++] = '-';
    }
    if (kk >= length && kk <= 16) {
        memcpy(text + n, digits, count);
        n += count;
        for (int i = length; i < kk; i++) {
            text[n++] = '0';
        }
        text[n++] = '.';
        text[n++] = '0';
    } else if (kk > 0 && kk <= 16) {
        memcpy(text + n, digits, (size_t) kk);
        n += (size_t) kk;
        text[n++] = '.';
        memcpy(text + n, digits + kk, count - (size_t) kk);
        n += count - (size_t) kk;
    } else if (kk > -5 && kk <= 0) {
        text[n++] = '0';
        text[n++] = '.';
        for (int i = kk; i < 0; i++) {
            text[n++] = '0';
        }
        memcpy(text + n, digits, count);
        n += count;
    } else {
        text[n++] = digits[0];
        if (length > 1) {
            text[n++] = '.';
            memcpy(text + n, digits + 1, count - 1);
            n += count - 1;
        }
        n += (size_t) snprintf(text + n, sizeof text - n, "e%d", kk - 1);
    }
    text[n] = '\0';
    snprintf(out, size, "%s", text);
}

void edge_buf_prometheus_label(edge_buf *b, const char *text, size_t length)
{
    for (size_t i = 0; i < length; i++) {
        switch (text[i]) {
        case '\\': edge_buf_str(b, "\\\\"); break;
        case '"': edge_buf_str(b, "\\\""); break;
        case '\n': edge_buf_str(b, "\\n"); break;
        default: edge_buf_char(b, text[i]);
        }
    }
}

void edge_sha256(const void *data, size_t length, unsigned char digest[32])
{
    SHA256((const unsigned char *) data, length, digest);
}

bool edge_secret_equal(const char *expected, size_t expected_length, const char *supplied, size_t supplied_length)
{
    unsigned char a[32], b[32];
    edge_sha256(expected, expected_length, a);
    edge_sha256(supplied, supplied_length, b);
    unsigned char difference = 0;
    for (int i = 0; i < 32; i++) {
        difference |= (unsigned char) (a[i] ^ b[i]);
    }
    return difference == 0;
}

uint64_t edge_monotonic_us(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000000u + (uint64_t) ts.tv_nsec / 1000u;
}

uint64_t edge_realtime_ns(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_REALTIME, &ts);
    return (uint64_t) ts.tv_sec * 1000000000u + (uint64_t) ts.tv_nsec;
}

char *edge_strndup(const char *text, size_t length)
{
    char *copy = malloc(length + 1);
    if (copy != NULL) {
        memcpy(copy, text, length);
        copy[length] = '\0';
    }
    return copy;
}

uint64_t edge_hash(const void *data, size_t length)
{
    /* FNV-1a, then a final mix: keys are short and built by us */
    const unsigned char *p = data;
    uint64_t hash = 1469598103934665603ull;
    for (size_t i = 0; i < length; i++) {
        hash ^= p[i];
        hash *= 1099511628211ull;
    }
    hash ^= hash >> 33;
    hash *= 0xff51afd7ed558ccdull;
    hash ^= hash >> 33;
    return hash;
}

/* ---- access log targets ---- */

static int hex_value(char c)
{
    return c >= '0' && c <= '9' ? c - '0' : c >= 'a' && c <= 'f' ? c - 'a' + 10 : c >= 'A' && c <= 'F' ? c - 'A' + 10 : -1;
}

/* One key of a parameter name against the lowercase `names`: case-insensitive,
 * with '.', ' ' and '[' as '_' (PHP's reading of a top-level name, applied to
 * every key so that no spelling of a name escapes). */
static bool filtered_key(const char *key, size_t length, const edge_strings *names)
{
    for (size_t i = 0; i < names->count; i++) {
        const char *name = names->items[i];
        if (strlen(name) != length) {
            continue;
        }
        size_t j = 0;
        for (; j < length; j++) {
            char c = lower(key[j]);
            if (c == '.' || c == ' ' || c == '[') {
                c = '_';
            }
            if (c != name[j]) {
                break;
            }
        }
        if (j == length) {
            return true;
        }
    }
    return false;
}

/* Whether the value of the parameter called `raw` is filtered: its
 * percent-decoded name, or any [key] of a PHP array name (user[password]),
 * matches. A name too long to decode here is filtered. */
static bool filtered_parameter(const char *raw, size_t length, const edge_strings *names)
{
    if (length == 0) {
        return false;
    }
    char name[512];
    size_t decoded = 0;
    for (size_t i = 0; i < length; i++) {
        if (decoded == sizeof name) {
            return true;
        }
        char c = raw[i];
        int high, low;
        if (c == '%' && i + 2 < length && (high = hex_value(raw[i + 1])) >= 0 && (low = hex_value(raw[i + 2])) >= 0) {
            c = (char) (high * 16 + low);
            i += 2;
        } else if (c == '+') {
            c = ' ';
        }
        name[decoded++] = c;
    }
    /* PHP reads the name up to a NUL byte and without its leading spaces
     * (php_register_variable_ex): "+token", "%20token" and "token%00x" are all
     * $_GET['token']. */
    const char *nul = memchr(name, '\0', decoded);
    if (nul != NULL) {
        decoded = (size_t) (nul - name);
    }
    size_t lead = 0;
    while (lead < decoded && name[lead] == ' ') {
        lead++;
    }
    if (lead > 0) {
        memmove(name, name + lead, decoded - lead);
        decoded -= lead;
    }
    const char *bracket = memchr(name, '[', decoded);
    size_t top = bracket != NULL ? (size_t) (bracket - name) : decoded;
    if (filtered_key(name, top, names)) {
        return true;
    }
    /* A '[' with no ']' after it is not an array: PHP reads the whole name
     * with that '[' as '_' (api[key is $_GET['api_key']). */
    if (bracket != NULL && memchr(bracket, ']', decoded - top) == NULL && filtered_key(name, decoded, names)) {
        return true;
    }
    for (size_t at = top; at < decoded;) {
        size_t start = at + 1;
        const char *close = memchr(name + start, ']', decoded - start);
        size_t end = close != NULL ? (size_t) (close - name) : decoded;
        if (filtered_key(name + start, end - start, names)) {
            return true;
        }
        const char *next = close != NULL ? memchr(close, '[', decoded - end) : NULL;
        if (next == NULL) {
            break;
        }
        at = (size_t) (next - name);
    }
    return false;
}

/* A pair PHP does not filter, written with the value of any ';'-separated
 * name=value inside it filtered too: PHP reads a=1;token=x as a = "1;token=x",
 * but a proxy or a log reader that splits on ';' would see a token. */
static void redact_semicolon_pairs(const char *pair, size_t length, const edge_strings *names, edge_buf *out)
{
    const char *end = pair + length;
    const char *semicolon = memchr(pair, ';', length);
    if (semicolon == NULL) {
        edge_buf_put(out, pair, length);
        return;
    }
    edge_buf_put(out, pair, (size_t) (semicolon - pair));
    for (const char *at = semicolon + 1;;) {
        edge_buf_char(out, ';');
        const char *stop = memchr(at, ';', (size_t) (end - at));
        if (stop == NULL) {
            stop = end;
        }
        size_t part_length = (size_t) (stop - at);
        const char *equals = memchr(at, '=', part_length);
        size_t name_length = equals != NULL ? (size_t) (equals - at) : part_length;
        if (equals != NULL && filtered_parameter(at, name_length, names)) {
            edge_buf_put(out, at, name_length + 1);
            edge_buf_str(out, "[FILTERED]");
        } else {
            edge_buf_put(out, at, part_length);
        }
        if (stop == end) {
            return;
        }
        at = stop + 1;
    }
}

void edge_redact_target(const char *target, size_t length, edge_query_redaction mode, const edge_strings *names,
                        edge_buf *out)
{
    const char *question = memchr(target, '?', length);
    if (question == NULL || mode == EDGE_QUERY_RAW) {
        edge_buf_put(out, target, length);
        return;
    }
    size_t path_length = (size_t) (question - target);
    edge_buf_put(out, target, path_length);
    if (mode == EDGE_QUERY_DROP) {
        return;
    }
    edge_buf_char(out, '?');
    const char *at = question + 1;
    const char *end = target + length;
    /* Pairs end at '&' only, as PHP reads them (arg_separator.input): the
     * value of token=abc;tail is "abc;tail", and all of it is filtered. */
    while (at <= end) {
        const char *stop = memchr(at, '&', (size_t) (end - at));
        if (stop == NULL) {
            stop = end;
        }
        size_t pair_length = (size_t) (stop - at);
        const char *equals = memchr(at, '=', pair_length);
        size_t name_length = equals != NULL ? (size_t) (equals - at) : pair_length;
        if (equals != NULL && filtered_parameter(at, name_length, names)) {
            edge_buf_put(out, at, name_length + 1);
            edge_buf_str(out, "[FILTERED]");
        } else {
            redact_semicolon_pairs(at, pair_length, names, out);
        }
        if (stop == end) {
            break;
        }
        edge_buf_char(out, '&');
        at = stop + 1;
    }
}
