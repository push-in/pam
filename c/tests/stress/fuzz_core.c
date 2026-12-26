/*
 * Deterministic unit fuzzers for the C core parsers (run under ASan+UBSan).
 *
 *   fuzz_core jsondom|base64|json|redact|http1scan ITERATIONS [SEED]
 *
 * Every input lives in a heap block of exactly its length (no terminating
 * NUL), so any over-read is an ASan report. Besides "no crash", each target
 * checks semantic invariants:
 *   - jsondom: generated valid documents parse and re-serialize to the same
 *     canonical form; parsed trees are well formed (child counts, NUL
 *     terminated strings, keys only inside objects);
 *   - base64: decode(encode(x)) == x, output never exceeds length*3/4;
 *   - json.c: string lookups always terminate within out_size;
 *   - redact (access log targets, edge_util.c): no value of a sensitive
 *     parameter survives, however its name is encoded; the path and the other
 *     parameters come out unchanged; raw and drop modes are exact;
 *   - http1scan (http1_scan.h): the head scans of the HTTP/1 parser return
 *     exactly what memmem() and strchr() return, and the field value and
 *     name checks exactly what byte-by-byte loops return (with the same
 *     lowered name), on head-like, field-like and random bytes, whole and in
 *     sub-ranges.
 * Prints "PASS <target> iterations=N ..." or "FAIL ..." and exits non-zero.
 */
#define _GNU_SOURCE
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <time.h>

#include "../../src/edge.h"
#include "../../src/http1_scan.h"
#include "../../src/jsondom.h"
#include "../../src/pamc.h"

/* ---- deterministic PRNG (xorshift64*) ---- */

static uint64_t rng_state;

static uint64_t rnd(void)
{
    rng_state ^= rng_state >> 12;
    rng_state ^= rng_state << 25;
    rng_state ^= rng_state >> 27;
    return rng_state * 2685821657736338717ull;
}

static size_t below(size_t n)
{
    return n == 0 ? 0 : (size_t) (rnd() % n);
}

static bool chance(unsigned percent)
{
    return below(100) < percent;
}

/* ---- growable byte buffer ---- */

typedef struct buf {
    char *data;
    size_t length, capacity;
} buf;

static void put(buf *b, const void *bytes, size_t length)
{
    if (length == 0) {
        return;
    }
    if (b->length + length > b->capacity) {
        size_t next = (b->length + length) * 2 + 64;
        char *grown = realloc(b->data, next);
        if (grown == NULL) {
            fprintf(stderr, "FAIL out of memory in the harness\n");
            exit(2);
        }
        b->data = grown;
        b->capacity = next;
    }
    memcpy(b->data + b->length, bytes, length);
    b->length += length;
}

static void puts_(buf *b, const char *text)
{
    put(b, text, strlen(text));
}

static void putc_(buf *b, char c)
{
    put(b, &c, 1);
}

static void putf(buf *b, const char *format, long long value)
{
    char tmp[64];
    int n = snprintf(tmp, sizeof tmp, format, value);
    put(b, tmp, (size_t) n);
}

/* exact-size heap copy (no NUL) so over-reads hit the redzone */
static char *exact_copy(const char *data, size_t length)
{
    char *copy = malloc(length == 0 ? 1 : length);
    if (copy == NULL) {
        exit(2);
    }
    if (length > 0) {
        memcpy(copy, data, length);
    }
    return copy;
}

static unsigned long long failures;

#define CHECK(cond, ...)                                                                                              \
    do {                                                                                                              \
        if (!(cond)) {                                                                                                \
            if (failures++ < 10) {                                                                                    \
                fprintf(stderr, "check failed (%s:%d): ", __FILE__, __LINE__);                                        \
                fprintf(stderr, __VA_ARGS__);                                                                         \
                fputc('\n', stderr);                                                                                  \
            }                                                                                                         \
        }                                                                                                             \
    } while (0)

/* ---- JSON generator: JSON text + canonical form of the expected tree ---- */

static void utf8_put(buf *b, unsigned code)
{
    if (code < 0x80) {
        putc_(b, (char) code);
    } else if (code < 0x800) {
        putc_(b, (char) (0xC0 | (code >> 6)));
        putc_(b, (char) (0x80 | (code & 0x3F)));
    } else if (code < 0x10000) {
        putc_(b, (char) (0xE0 | (code >> 12)));
        putc_(b, (char) (0x80 | ((code >> 6) & 0x3F)));
        putc_(b, (char) (0x80 | (code & 0x3F)));
    } else {
        putc_(b, (char) (0xF0 | (code >> 18)));
        putc_(b, (char) (0x80 | ((code >> 12) & 0x3F)));
        putc_(b, (char) (0x80 | ((code >> 6) & 0x3F)));
        putc_(b, (char) (0x80 | (code & 0x3F)));
    }
}

static void canon_string(buf *canon, const char *bytes, size_t length)
{
    putf(canon, "s%lld:", (long long) length);
    put(canon, bytes, length);
}

/* a valid JSON string; `decoded` receives the expected bytes */
static void gen_string(buf *json, buf *decoded, size_t max_length)
{
    size_t length = below(max_length + 1);
    putc_(json, '"');
    for (size_t i = 0; i < length; i++) {
        unsigned pick = (unsigned) below(100);
        if (pick < 60) {
            char c = (char) (' ' + below(95));
            if (c == '"' || c == '\\') {
                c = 'q';
            }
            putc_(json, c);
            putc_(decoded, c);
        } else if (pick < 70) {
            static const char escapes[] = "\"\\/bfnrt";
            static const char values[] = "\"\\/\b\f\n\r\t";
            size_t e = below(8);
            putc_(json, '\\');
            putc_(json, escapes[e]);
            putc_(decoded, values[e]);
        } else if (pick < 85) {
            unsigned code;
            do {
                code = (unsigned) below(0x10000);
            } while (code >= 0xD800 && code <= 0xDFFF);
            char tmp[8];
            snprintf(tmp, sizeof tmp, chance(50) ? "\\u%04x" : "\\u%04X", code);
            puts_(json, tmp);
            utf8_put(decoded, code);
        } else if (pick < 92) {
            unsigned code = 0x10000 + (unsigned) below(0x100000);
            unsigned high = 0xD800 + ((code - 0x10000) >> 10), low = 0xDC00 + ((code - 0x10000) & 0x3FF);
            char tmp[16];
            snprintf(tmp, sizeof tmp, "\\u%04x\\u%04X", high, low);
            puts_(json, tmp);
            utf8_put(decoded, code);
        } else {
            /* raw UTF-8 / high bytes pass through untouched */
            char c = (char) (0x80 + below(0x80));
            putc_(json, c);
            putc_(decoded, c);
        }
    }
    putc_(json, '"');
}

static void gen_value(buf *json, buf *canon, int depth, int max_depth)
{
    unsigned pick = (unsigned) below(depth >= max_depth ? 6 : 8);
    switch (pick) {
    case 0: puts_(json, "null"); puts_(canon, "n"); return;
    case 1: puts_(json, "true"); puts_(canon, "t"); return;
    case 2: puts_(json, "false"); puts_(canon, "f"); return;
    case 3: {
        long long value = (long long) (rnd() >> below(64));
        if (value == INT64_MIN) {
            value = 0;
        }
        if (chance(50)) {
            value = -value;
        }
        putf(json, "%lld", value);
        putf(canon, "i%lld", value);
        return;
    }
    case 4: {
        /* k/4 is exact in binary: the parsed double must match bit for bit */
        long long k = (long long) below(1u << 20) - (1 << 19);
        char tmp[64];
        snprintf(tmp, sizeof tmp, "%.2f", (double) k / 4.0);
        puts_(json, tmp);
        putf(canon, "d%lld", k);
        return;
    }
    case 5: {
        buf decoded = {0};
        gen_string(json, &decoded, chance(5) ? 4096 : 24);
        canon_string(canon, decoded.data, decoded.length);
        free(decoded.data);
        return;
    }
    case 6:
    case 7: {
        bool object = pick == 7;
        size_t count = below(chance(10) ? 40 : 6);
        putc_(json, object ? '{' : '[');
        puts_(canon, object ? "{" : "[");
        for (size_t i = 0; i < count; i++) {
            if (i > 0) {
                puts_(json, chance(20) ? " ,\n" : ",");
                putc_(canon, ',');
            }
            if (object) {
                buf key = {0};
                gen_string(json, &key, 12);
                canon_string(canon, key.data, key.length);
                free(key.data);
                puts_(json, chance(20) ? " : " : ":");
                putc_(canon, '=');
            }
            gen_value(json, canon, depth + 1, max_depth);
        }
        putc_(json, object ? '}' : ']');
        putc_(canon, object ? '}' : ']');
        return;
    }
    }
}

/* canonical form of a parsed tree; also checks structural invariants */
static void canon_node(buf *canon, const jnode *node, bool in_object)
{
    CHECK(in_object == (node->key != NULL), "key presence does not match the container");
    if (in_object) {
        CHECK(node->key[node->key_length] == '\0', "key not NUL terminated");
        canon_string(canon, node->key, node->key_length);
        putc_(canon, '=');
    }
    switch (node->type) {
    case J_NULL: puts_(canon, "n"); break;
    case J_TRUE: puts_(canon, "t"); break;
    case J_FALSE: puts_(canon, "f"); break;
    case J_NUMBER:
        if (node->is_integer) {
            putf(canon, "i%lld", (long long) node->integer);
        } else {
            putf(canon, "d%lld", (long long) (node->number * 4.0));
        }
        break;
    case J_STRING:
        CHECK(node->string[node->length] == '\0', "string not NUL terminated");
        canon_string(canon, node->string, node->length);
        break;
    case J_ARRAY:
    case J_OBJECT: {
        bool object = node->type == J_OBJECT;
        putc_(canon, object ? '{' : '[');
        size_t count = 0;
        for (const jnode *child = node->first; child != NULL; child = child->next) {
            if (count++ > 0) {
                putc_(canon, ',');
            }
            canon_node(canon, child, object);
        }
        CHECK(count == node->length, "child count %zu != length %zu", count, node->length);
        putc_(canon, object ? '}' : ']');
        break;
    }
    }
}

/* walk without canonical comparison (mutated inputs) */
static size_t walk(const jnode *node, int depth)
{
    CHECK(depth <= 66, "tree deeper than the parser limit");
    size_t n = 1;
    if (node->type == J_STRING) {
        CHECK(node->string[node->length] == '\0', "string not NUL terminated");
    }
    size_t count = 0;
    for (const jnode *child = node->first; child != NULL; child = child->next) {
        count++;
        n += walk(child, depth + 1);
    }
    if (node->type == J_ARRAY || node->type == J_OBJECT) {
        CHECK(count == node->length, "child count mismatch");
    }
    return n;
}

static const char *const dictionary[] = {
    "\\u", "\\uD800", "\\uDBFF\\uDFFF", "\\uDC00", "\\ud83d\\ude00", "\\uD800\\u0041", "\\uD800\\", "\\x", "\\",
    "\"", "[", "]", "{", "}", ",", ":", "null", "tru", "1e999", "-1e999", "1e-999", "-", "--1", "1.", ".5", "1e",
    "99999999999999999999999999", "-9223372036854775809", "9223372036854775808", "1.7976931348623157e309",
    "\x00", "\x1f", "\xff", "\xc3\x28", "\xed\xa0\x80", "  \n\t\r", "0x10", "NaN", "Infinity", "\"\\u0000\"",
};

static void mutate(buf *b)
{
    int rounds = 1 + (int) below(8);
    for (int r = 0; r < rounds; r++) {
        size_t at = below(b->length + 1);
        switch (below(7)) {
        case 0: /* flip a byte */
            if (b->length > 0) {
                b->data[below(b->length)] = (char) rnd();
            }
            break;
        case 1: { /* insert a dictionary token */
            const char *token = dictionary[below(sizeof dictionary / sizeof *dictionary)];
            size_t length = token[0] == '\0' ? 1 : strlen(token);
            buf next = {0};
            put(&next, b->data, at);
            put(&next, token, length);
            put(&next, b->data + at, b->length - at);
            free(b->data);
            *b = next;
            break;
        }
        case 2: /* delete a range */
            if (b->length > 0) {
                size_t length = below(b->length - at + 1);
                memmove(b->data + at, b->data + at + length, b->length - at - length);
                b->length -= length;
            }
            break;
        case 3: /* truncate */
            b->length = at;
            break;
        case 4: { /* duplicate a range */
            size_t length = below(b->length - at + 1);
            if (length > 0 && b->length < (1u << 20)) {
                buf next = {0};
                put(&next, b->data, at + length);
                put(&next, b->data + at, b->length - at);
                free(b->data);
                *b = next;
            }
            break;
        }
        case 5: /* insert random bytes */ {
            size_t length = 1 + below(8);
            char tmp[8];
            for (size_t i = 0; i < length; i++) {
                tmp[i] = (char) rnd();
            }
            buf next = {0};
            put(&next, b->data, at);
            put(&next, tmp, length);
            put(&next, b->data + at, b->length - at);
            free(b->data);
            *b = next;
            break;
        }
        default: /* swap two bytes */
            if (b->length > 1) {
                size_t x = below(b->length), y = below(b->length);
                char t = b->data[x];
                b->data[x] = b->data[y];
                b->data[y] = t;
            }
        }
    }
}

static bool parse_exact(const char *data, size_t length, jdoc *doc)
{
    char *copy = exact_copy(data, length);
    bool ok = jdoc_parse(doc, copy, length);
    free(copy);
    return ok;
}

static unsigned long long accepted, rejected;

static void fuzz_jsondom_one(unsigned long long i)
{
    buf json = {0}, canon = {0};
    unsigned mode = (unsigned) (i % 16);
    if (mode < 6) {
        /* valid document: must parse and match */
        gen_value(&json, &canon, 0, 1 + (int) below(10));
        jdoc doc;
        bool ok = parse_exact(json.data, json.length, &doc);
        CHECK(ok, "valid document rejected: %.*s", (int) (json.length > 200 ? 200 : json.length), json.data);
        if (ok) {
            buf got = {0};
            canon_node(&got, doc.root, false);
            CHECK(got.length == canon.length && memcmp(got.data, canon.data, got.length) == 0,
                  "canonical mismatch for %.*s", (int) (json.length > 200 ? 200 : json.length), json.data);
            free(got.data);
            jdoc_free(&doc);
            accepted++;
        }
    } else if (mode < 12) {
        /* mutated document: any verdict, never a crash or a malformed tree */
        gen_value(&json, &canon, 0, 1 + (int) below(8));
        mutate(&json);
        jdoc doc;
        if (parse_exact(json.data, json.length, &doc)) {
            walk(doc.root, 0);
            jdoc_free(&doc);
            accepted++;
        } else {
            rejected++;
        }
    } else if (mode == 12) {
        /* deep nesting around the 64 limit */
        size_t depth = 1 + below(200);
        bool object = chance(30);
        for (size_t d = 0; d < depth; d++) {
            puts_(&json, object ? "{\"k\":" : "[");
        }
        puts_(&json, "1");
        for (size_t d = 0; d < depth && !chance(2); d++) {
            puts_(&json, object ? "}" : "]");
        }
        jdoc doc;
        if (parse_exact(json.data, json.length, &doc)) {
            CHECK(depth <= 64, "nesting %zu accepted beyond the limit", depth);
            walk(doc.root, 0);
            jdoc_free(&doc);
            accepted++;
        } else {
            rejected++;
        }
    } else if (mode == 13) {
        /* random bytes */
        size_t length = below(256);
        for (size_t k = 0; k < length; k++) {
            putc_(&json, chance(50) ? "[]{}\":,\\u0123456789eE.-+ ntrfals"[below(33)] : (char) rnd());
        }
        jdoc doc;
        if (parse_exact(json.data, json.length, &doc)) {
            walk(doc.root, 0);
            jdoc_free(&doc);
            accepted++;
        } else {
            rejected++;
        }
    } else if (mode == 14) {
        /* huge string (rarely), with escapes and truncation at a random point */
        size_t length = below(1000) < 5 ? (1u << 20) + below(1u << 20) : below(70000);
        putc_(&json, '"');
        for (size_t k = 0; k < length; k++) {
            if (chance(3)) {
                puts_(&json, chance(50) ? "\\n" : "\\u00e9");
            } else {
                putc_(&json, 'a');
            }
        }
        if (!chance(10)) {
            putc_(&json, '"');
        }
        jdoc doc;
        if (parse_exact(json.data, json.length, &doc)) {
            CHECK(doc.root->type == J_STRING, "string document parsed as another type");
            walk(doc.root, 0);
            jdoc_free(&doc);
            accepted++;
        } else {
            rejected++;
        }
    } else {
        /* invalid escapes and surrogates must be rejected */
        static const char *const bad[] = {
            "\"\\uD800\"", "\"\\uDBFF\"", "\"\\uDC00\"", "\"\\uDFFF\"", "\"\\uD800\\u0041\"", "\"\\uD800\\uD800\"",
            "\"\\uD800x\"", "\"\\uD800\\\"", "\"\\u12\"", "\"\\u12G4\"", "\"\\x41\"", "\"\\", "\"\\u", "\"\\uD83D\\u",
            "\"\\uD83D\\uDE0",
        };
        const char *sample = bad[below(sizeof bad / sizeof *bad)];
        puts_(&json, sample);
        jdoc doc;
        bool ok = parse_exact(json.data, json.length, &doc);
        CHECK(!ok, "invalid string accepted: %s", sample);
        if (ok) {
            jdoc_free(&doc);
        }
        rejected++;
    }
    free(json.data);
    free(canon.data);
}

/* ---- base64 ---- */

static const char b64[] = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";

static void encode64(buf *out, const unsigned char *in, size_t length, bool pad)
{
    size_t i = 0;
    for (; i + 3 <= length; i += 3) {
        uint32_t v = ((uint32_t) in[i] << 16) | ((uint32_t) in[i + 1] << 8) | in[i + 2];
        char quad[4] = {b64[v >> 18], b64[(v >> 12) & 63], b64[(v >> 6) & 63], b64[v & 63]};
        put(out, quad, 4);
    }
    if (length - i == 1) {
        uint32_t v = (uint32_t) in[i] << 16;
        char quad[4] = {b64[v >> 18], b64[(v >> 12) & 63], '=', '='};
        put(out, quad, pad ? 4 : 2);
    } else if (length - i == 2) {
        uint32_t v = ((uint32_t) in[i] << 16) | ((uint32_t) in[i + 1] << 8);
        char quad[4] = {b64[v >> 18], b64[(v >> 12) & 63], b64[(v >> 6) & 63], '='};
        put(out, quad, pad ? 4 : 3);
    }
}

static void fuzz_base64_one(unsigned long long i)
{
    buf text = {0};
    unsigned char raw[512];
    size_t raw_length = below(chance(1) ? sizeof raw : 48);
    for (size_t k = 0; k < raw_length; k++) {
        raw[k] = (unsigned char) rnd();
    }
    bool roundtrip = i % 3 != 0;
    if (roundtrip) {
        encode64(&text, raw, raw_length, chance(70));
    } else {
        size_t length = below(80);
        for (size_t k = 0; k < length; k++) {
            putc_(&text, chance(80) ? b64[below(64)] : (chance(50) ? '=' : (char) rnd()));
        }
    }
    /* the documented contract: out needs length*3/4 bytes */
    size_t capacity = text.length * 3 / 4;
    unsigned char *out = malloc(capacity == 0 ? 1 : capacity);
    char *in = exact_copy(text.data, text.length);
    size_t out_length = SIZE_MAX;
    bool ok = base64_decode(in, text.length, out, &out_length);
    if (ok) {
        CHECK(out_length <= capacity, "decoded %zu bytes into %zu", out_length, capacity);
        accepted++;
    } else {
        rejected++;
    }
    if (roundtrip) {
        CHECK(ok && out_length == raw_length && memcmp(out, raw, raw_length) == 0, "base64 roundtrip of %zu bytes",
              raw_length);
    }
    free(in);
    free(out);
    free(text.data);
}

/* ---- json.c (configuration lookups) ---- */

static const char *const config_keys[] = {"host", "port", "maxBodyBytes", "maxHeaderBytes", "requestTimeoutMs", "k", ""};

static void fuzz_json_one(unsigned long long i)
{
    buf json = {0};
    /* a config-like object, then mutated */
    puts_(&json, "{");
    size_t members = below(6);
    for (size_t m = 0; m < members; m++) {
        if (m > 0) {
            puts_(&json, chance(20) ? " , " : ",");
        }
        const char *key = config_keys[below(sizeof config_keys / sizeof *config_keys)];
        putc_(&json, '"');
        puts_(&json, key);
        putc_(&json, '"');
        puts_(&json, chance(20) ? " : " : ":");
        if (chance(50)) {
            putf(&json, "%lld", (long long) (rnd() >> below(64)));
        } else {
            buf decoded = {0};
            gen_string(&json, &decoded, 40);
            free(decoded.data);
        }
    }
    puts_(&json, "}");
    if (i % 2 == 0) {
        mutate(&json);
    }
    char *in = exact_copy(json.data, json.length);
    const char *key = config_keys[below(sizeof config_keys / sizeof *config_keys)];
    size_t out_size = below(64);
    char *out = malloc(out_size == 0 ? 1 : out_size);
    if (pamc_json_string(in, json.length, key, out, out_size)) {
        CHECK(out_size > 0 && strnlen(out, out_size) < out_size, "unterminated string lookup");
        accepted++;
    } else {
        rejected++;
    }
    uint64_t value;
    if (pamc_json_u64(in, json.length, key, &value)) {
        accepted++;
    }
    free(out);
    free(in);
    free(json.data);
}

/* ---- access log query redaction (edge_util.c) ---- */

static const char *const redact_names[] = {"token", "access_token", "refresh_token", "id_token", "jwt", "code", "state",
                                           "password", "secret", "client_secret", "api_key", "apikey", "key",
                                           "signature", "sig", "x-amz-signature", "x-amz-security-token",
                                           "x-amz-credential"};
static const char *const plain_names[] = {"page", "q", "tokens", "mytoken", "codes", "x", ""};

/* `name` with random case, percent-encoding, and the '.'/' ' spellings PHP
 * reads as '_' (the redactor applies them to every key). */
static void spell(buf *b, const char *name)
{
    for (const char *p = name; *p != '\0'; p++) {
        char c = *p;
        if (c == '_' && chance(30)) {
            c = chance(50) ? '.' : ' ';
        }
        if (c >= 'a' && c <= 'z' && chance(30)) {
            c = (char) (c - 32);
        }
        if (chance(15) || c == ' ' || c == '&' || c == ';' || c == '=') {
            if (c == ' ' && chance(50)) {
                putc_(b, '+');
            } else {
                putf(b, "%%%02llX", (long long) (unsigned char) c);
            }
        } else {
            putc_(b, c);
        }
    }
}

static void fuzz_redact_one(unsigned long long i)
{
    char *items[sizeof redact_names / sizeof *redact_names];
    memcpy(items, redact_names, sizeof items);
    edge_strings names = {items, sizeof items / sizeof *items};
    buf target = {0};
    puts_(&target, chance(50) ? "/reset" : "/a/b");
    putc_(&target, '?');
    size_t params = below(8);
    /* PHP splits pairs on '&' only: after "token=v;", a plain "page=keep" is
     * part of the token's value and is filtered with it. */
    bool previous_sensitive = false;
    bool keep_may_hide = false;
    for (size_t k = 0; k < params; k++) {
        if (k > 0) {
            bool semicolon = chance(25);
            putc_(&target, semicolon ? ';' : '&');
            if (semicolon && previous_sensitive) {
                keep_may_hide = true;
            }
        }
        bool sensitive = chance(50);
        previous_sensitive = sensitive;
        if (sensitive) {
            const char *name = redact_names[below(sizeof redact_names / sizeof *redact_names)];
            if (chance(20)) {
                puts_(&target, "user");
                puts_(&target, chance(50) ? "[" : "%5B");
                spell(&target, name);
                puts_(&target, chance(50) ? "]" : "%5D");
            } else {
                spell(&target, name);
                if (chance(10)) {
                    puts_(&target, "[]");
                }
            }
            putf(&target, "=zq9leak%lld", (long long) k);
        } else {
            puts_(&target, plain_names[below(sizeof plain_names / sizeof *plain_names)]);
            puts_(&target, chance(80) ? "=keep" : "");
        }
    }
    bool mutated = i % 2 == 1;
    if (mutated) {
        mutate(&target);
    }
    char *in = exact_copy(target.data, target.length);
    const char *question = memchr(in, '?', target.length);
    size_t path = question != NULL ? (size_t) (question - in) : target.length;

    edge_buf raw = {0}, drop = {0}, filtered = {0};
    edge_redact_target(in, target.length, EDGE_QUERY_RAW, &names, &raw);
    edge_redact_target(in, target.length, EDGE_QUERY_DROP, &names, &drop);
    edge_redact_target(in, target.length, EDGE_QUERY_FILTER, &names, &filtered);
    CHECK(raw.length == target.length && (raw.length == 0 || memcmp(raw.data, in, raw.length) == 0), "raw mode changed the target");
    CHECK(drop.length == path && (path == 0 || memcmp(drop.data, in, path) == 0), "drop mode kept more than the path");
    CHECK(filtered.length >= path && (path == 0 || memcmp(filtered.data, in, path) == 0), "filter mode changed the path");
    if (!mutated) {
        CHECK(memmem(filtered.data, filtered.length, "zq9leak", 7) == NULL, "a sensitive value leaked: %.*s",
              (int) filtered.length, filtered.data);
        CHECK(keep_may_hide || memmem(in, target.length, "keep", 4) == NULL
                  || memmem(filtered.data, filtered.length, "keep", 4) != NULL,
              "a plain value was filtered");
        accepted++;
    } else {
        rejected++;
    }
    edge_buf_free(&raw);
    edge_buf_free(&drop);
    edge_buf_free(&filtered);
    free(in);
    free(target.data);
}

/* ---- http1scan: the head scans of http1.c against memmem()/strchr() and byte loops ---- */

static const char *const head_lines[] = {
    "GET /a?b=1 HTTP/1.1", "host: x", "Cookie: a=1; b=2", "user-agent: fuzz", "accept: */*",
    "content-length: 5", "transfer-encoding: chunked", "x: \r", " folded", "\tfolded", "", "bad header",
};

static void fuzz_http1scan_one(unsigned long long i)
{
    if (i == 0) {
        for (int ch = 0; ch < 256; ch++) {
            bool reference = ch > 32 && ch < 127 && strchr("()<>@,;:\\\"/[]?={}", ch) == NULL;
            CHECK(http1_token_char((unsigned char) ch) == reference, "token_char(0x%02x)", ch);
            bool byte_reference = !((ch < 0x20 && ch != '\t') || ch == 0x7f);
            CHECK(http1_field_byte_ok((unsigned char) ch) == byte_reference, "field_byte_ok(0x%02x)", ch);
        }
        /* every byte value at every position of a value made of one valid
         * background byte, with the boundary bytes of the word tests around it */
        static const unsigned char backgrounds[] = {'a', 0x20, 0x21, 0x7e, 0x80, 0xff, '\t'};
        for (size_t g = 0; g < sizeof backgrounds; g++) {
            for (size_t length = 1; length <= 24; length++) {
                for (size_t at = 0; at < length; at++) {
                    for (int ch = 0; ch < 256; ch++) {
                        char *value = malloc(length);
                        memset(value, backgrounds[g], length);
                        value[at] = (char) ch;
                        bool reference = !((ch < 0x20 && ch != '\t') || ch == 0x7f);
                        CHECK(http1_field_value_ok(value, length) == reference,
                              "field_value_ok(0x%02x at %zu of %zu on 0x%02x)", ch, at, length, backgrounds[g]);
                        free(value);
                    }
                }
            }
        }
    }
    buf b = {0};
    unsigned kind = (unsigned) below(3);
    if (kind == 2) {
        /* a field value or name: printable, sometimes a HTAB, rarely a CTL, DEL or high byte */
        size_t length = below(chance(20) ? 300 : 40);
        for (size_t k = 0; k < length; k++) {
            unsigned roll = (unsigned) below(1000);
            putc_(&b, roll < 30 ? '\t' : roll < 33 ? (char) below(0x20) : roll < 35 ? (char) 0x7f
                     : roll < 40 ? (char) (0x80 + below(0x80)) : (char) (0x20 + below(0x5f)));
        }
    } else if (kind == 1) {
        /* a head-like input: lines with CRLF, bare LF, bare CR or nothing between them */
        size_t lines = below(40);
        for (size_t l = 0; l < lines; l++) {
            puts_(&b, head_lines[below(sizeof head_lines / sizeof *head_lines)]);
            static const char *const ends[] = {"\r\n", "\r\n", "\r\n", "\n", "\r", "\r\r\n", ""};
            puts_(&b, ends[below(sizeof ends / sizeof *ends)]);
        }
        if (chance(60)) {
            puts_(&b, "\r\n");
        }
    } else {
        /* short random runs over an alphabet heavy in CR and LF */
        static const char alphabet[] = "\r\n\r\n\r\na: \t\0";
        size_t length = below(300);
        for (size_t k = 0; k < length; k++) {
            putc_(&b, chance(10) ? (char) below(256) : alphabet[below(sizeof alphabet - 1)]);
        }
    }
    /* the whole input and a few sub-ranges, each in an exact-size block */
    for (int round = 0; round < 4; round++) {
        size_t from = round == 0 || b.length == 0 ? 0 : below(b.length);
        size_t to = round == 0 ? b.length : from + below(b.length - from + 1);
        size_t n = to - from;
        char *in = exact_copy(b.data != NULL ? b.data + from : "", n);
        char *crlf = http1_find_crlf(in, n);
        char *crlf_reference = memmem(in, n, "\r\n", 2);
        CHECK(crlf == crlf_reference, "find_crlf at %td, memmem at %td (length %zu)", crlf ? crlf - in : -1,
              crlf_reference ? crlf_reference - in : -1, n);
        char *head_end = http1_find_head_end(in, n);
        char *head_end_reference = memmem(in, n, "\r\n\r\n", 4);
        CHECK(head_end == head_end_reference, "find_head_end at %td, memmem at %td (length %zu)",
              head_end ? head_end - in : -1, head_end_reference ? head_end_reference - in : -1, n);
        if (head_end != NULL) {
            accepted++;
        } else {
            rejected++;
        }
        /* the field value check and the name check against byte-by-byte loops */
        bool value_reference = true;
        for (size_t k = 0; k < n && value_reference; k++) {
            unsigned char ch = (unsigned char) in[k];
            value_reference = !((ch < 0x20 && ch != '\t') || ch == 0x7f);
        }
        CHECK(http1_field_value_ok(in, n) == value_reference, "field_value_ok != reference %d (length %zu)",
              value_reference, n);
        bool token_reference = true;
        for (size_t k = 0; k < n && token_reference; k++) {
            unsigned char ch = (unsigned char) in[k];
            token_reference = ch > 32 && ch < 127 && strchr("()<>@,;:\\\"/[]?={}", ch) == NULL;
        }
        char *lowered = exact_copy(in, n);
        CHECK(http1_token_lower(lowered, n) == token_reference, "token_lower != reference %d (length %zu)",
              token_reference, n);
        if (token_reference) {
            for (size_t k = 0; k < n; k++) {
                char expected = in[k] >= 'A' && in[k] <= 'Z' ? (char) (in[k] + 32) : in[k];
                CHECK(lowered[k] == expected, "token_lower byte %zu: 0x%02x, expected 0x%02x", k,
                      (unsigned char) lowered[k], (unsigned char) expected);
            }
        }
        free(lowered);
        free(in);
    }
    free(b.data);
}

int main(int argc, char **argv)
{
    if (argc < 3) {
        fprintf(stderr, "usage: %s jsondom|base64|json|redact|http1scan ITERATIONS [SEED]\n", argv[0]);
        return 2;
    }
    const char *target = argv[1];
    unsigned long long iterations = strtoull(argv[2], NULL, 10);
    unsigned long long seed = argc > 3 ? strtoull(argv[3], NULL, 10) : 1;
    rng_state = seed * 0x9E3779B97F4A7C15ull + 1;
    void (*one)(unsigned long long);
    if (strcmp(target, "jsondom") == 0) {
        one = fuzz_jsondom_one;
    } else if (strcmp(target, "base64") == 0) {
        one = fuzz_base64_one;
    } else if (strcmp(target, "json") == 0) {
        one = fuzz_json_one;
    } else if (strcmp(target, "redact") == 0) {
        one = fuzz_redact_one;
    } else if (strcmp(target, "http1scan") == 0) {
        one = fuzz_http1scan_one;
    } else {
        fprintf(stderr, "unknown target %s\n", target);
        return 2;
    }
    struct timespec t0, t1;
    clock_gettime(CLOCK_MONOTONIC, &t0);
    for (unsigned long long i = 0; i < iterations; i++) {
        one(i);
    }
    clock_gettime(CLOCK_MONOTONIC, &t1);
    double seconds = (double) (t1.tv_sec - t0.tv_sec) + (double) (t1.tv_nsec - t0.tv_nsec) / 1e9;
    printf("%s %s iterations=%llu seed=%llu accepted=%llu rejected=%llu failures=%llu seconds=%.1f\n",
           failures == 0 ? "PASS" : "FAIL", target, iterations, seed, accepted, rejected, failures, seconds);
    return failures == 0 ? 0 : 1;
}
