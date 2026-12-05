#include <stdlib.h>
#include <string.h>

#include "jsondom.h"

/* Arena: nodes and decoded strings never outgrow the source size by much, so
 * one block of (nodes estimate + source length) is reserved up front and
 * further blocks are chained only for pathological documents. */
typedef struct arena_block {
    struct arena_block *previous;
    size_t used, capacity;
    _Alignas(16) unsigned char data[];
} arena_block;

typedef struct parser {
    const char *p, *end;
    arena_block *arena;
    int depth;
} parser;

static void *arena_alloc(parser *ps, size_t size)
{
    size = (size + 15u) & ~(size_t) 15u;
    arena_block *block = ps->arena;
    if (block == NULL || block->used + size > block->capacity) {
        size_t capacity = size > 64 * 1024 ? size : 64 * 1024;
        if (block != NULL && block->capacity * 2 > capacity) {
            capacity = block->capacity * 2;
        }
        arena_block *next = malloc(sizeof *next + capacity);
        if (next == NULL) {
            return NULL;
        }
        next->previous = block;
        next->used = 0;
        next->capacity = capacity;
        ps->arena = next;
        block = next;
    }
    void *result = block->data + block->used;
    block->used += size;
    return result;
}

static void skip_space(parser *ps)
{
    while (ps->p < ps->end && (*ps->p == ' ' || *ps->p == '\n' || *ps->p == '\r' || *ps->p == '\t')) {
        ps->p++;
    }
}

static int hex_value(char c)
{
    if (c >= '0' && c <= '9') return c - '0';
    if (c >= 'a' && c <= 'f') return c - 'a' + 10;
    if (c >= 'A' && c <= 'F') return c - 'A' + 10;
    return -1;
}

static bool read_hex4(parser *ps, unsigned *out)
{
    if (ps->end - ps->p < 4) {
        return false;
    }
    unsigned value = 0;
    for (int i = 0; i < 4; i++) {
        int digit = hex_value(ps->p[i]);
        if (digit < 0) {
            return false;
        }
        value = value * 16 + (unsigned) digit;
    }
    ps->p += 4;
    *out = value;
    return true;
}

static bool parse_string(parser *ps, const char **out, size_t *out_length)
{
    /* ps->p is after the opening quote. Fast path: no escapes (memchr scans
     * long values, such as base64 response chunks, many bytes at a time). */
    const char *start = ps->p;
    const char *q = memchr(start, '"', (size_t) (ps->end - start));
    const char *escape = memchr(start, '\\', (size_t) ((q != NULL ? q : ps->end) - start));
    if (escape != NULL) {
        q = escape;
    } else if (q == NULL) {
        q = ps->end;
    }
    size_t max = (size_t) (ps->end - start);
    char *buffer = arena_alloc(ps, (q < ps->end && *q == '"' ? (size_t) (q - start) : max) + 1);
    if (buffer == NULL) {
        return false;
    }
    if (q < ps->end && *q == '"') {
        size_t length = (size_t) (q - start);
        memcpy(buffer, start, length);
        buffer[length] = '\0';
        ps->p = q + 1;
        *out = buffer;
        *out_length = length;
        return true;
    }
    size_t used = 0;
    while (ps->p < ps->end) {
        char c = *ps->p++;
        if (c == '"') {
            buffer[used] = '\0';
            *out = buffer;
            *out_length = used;
            return true;
        }
        if ((unsigned char) c < 0x20) {
            return false;
        }
        if (c != '\\') {
            buffer[used++] = c;
            continue;
        }
        if (ps->p >= ps->end) {
            return false;
        }
        c = *ps->p++;
        switch (c) {
        case '"': buffer[used++] = '"'; break;
        case '\\': buffer[used++] = '\\'; break;
        case '/': buffer[used++] = '/'; break;
        case 'b': buffer[used++] = '\b'; break;
        case 'f': buffer[used++] = '\f'; break;
        case 'n': buffer[used++] = '\n'; break;
        case 'r': buffer[used++] = '\r'; break;
        case 't': buffer[used++] = '\t'; break;
        case 'u': {
            unsigned code;
            if (!read_hex4(ps, &code)) {
                return false;
            }
            if (code >= 0xD800 && code <= 0xDBFF) {
                unsigned low;
                if (ps->end - ps->p < 6 || ps->p[0] != '\\' || ps->p[1] != 'u') {
                    return false;
                }
                ps->p += 2;
                if (!read_hex4(ps, &low) || low < 0xDC00 || low > 0xDFFF) {
                    return false;
                }
                code = 0x10000 + ((code - 0xD800) << 10) + (low - 0xDC00);
            } else if (code >= 0xDC00 && code <= 0xDFFF) {
                return false;
            }
            /* a \uXXXX escape (6 bytes) never encodes to more than 4 bytes */
            if (code < 0x80) {
                buffer[used++] = (char) code;
            } else if (code < 0x800) {
                buffer[used++] = (char) (0xC0 | (code >> 6));
                buffer[used++] = (char) (0x80 | (code & 0x3F));
            } else if (code < 0x10000) {
                buffer[used++] = (char) (0xE0 | (code >> 12));
                buffer[used++] = (char) (0x80 | ((code >> 6) & 0x3F));
                buffer[used++] = (char) (0x80 | (code & 0x3F));
            } else {
                buffer[used++] = (char) (0xF0 | (code >> 18));
                buffer[used++] = (char) (0x80 | ((code >> 12) & 0x3F));
                buffer[used++] = (char) (0x80 | ((code >> 6) & 0x3F));
                buffer[used++] = (char) (0x80 | (code & 0x3F));
            }
            break;
        }
        default:
            return false;
        }
    }
    return false;
}

static jnode *parse_value(parser *ps);

static jnode *new_node(parser *ps, jnode_type type)
{
    jnode *node = arena_alloc(ps, sizeof *node);
    if (node != NULL) {
        memset(node, 0, sizeof *node);
        node->type = type;
    }
    return node;
}

static jnode *parse_container(parser *ps, bool object)
{
    jnode *node = new_node(ps, object ? J_OBJECT : J_ARRAY);
    if (node == NULL || ++ps->depth > 64) {
        return NULL;
    }
    jnode **tail = &node->first;
    skip_space(ps);
    if (ps->p < ps->end && *ps->p == (object ? '}' : ']')) {
        ps->p++;
        ps->depth--;
        return node;
    }
    for (;;) {
        const char *key = NULL;
        size_t key_length = 0;
        skip_space(ps);
        if (object) {
            if (ps->p >= ps->end || *ps->p != '"') {
                return NULL;
            }
            ps->p++;
            if (!parse_string(ps, &key, &key_length)) {
                return NULL;
            }
            skip_space(ps);
            if (ps->p >= ps->end || *ps->p != ':') {
                return NULL;
            }
            ps->p++;
        }
        jnode *child = parse_value(ps);
        if (child == NULL) {
            return NULL;
        }
        child->key = key;
        child->key_length = key_length;
        *tail = child;
        tail = &child->next;
        node->length++;
        skip_space(ps);
        if (ps->p >= ps->end) {
            return NULL;
        }
        if (*ps->p == ',') {
            ps->p++;
            continue;
        }
        if (*ps->p == (object ? '}' : ']')) {
            ps->p++;
            ps->depth--;
            return node;
        }
        return NULL;
    }
}

static jnode *parse_value(parser *ps)
{
    skip_space(ps);
    if (ps->p >= ps->end) {
        return NULL;
    }
    char c = *ps->p;
    if (c == '{' || c == '[') {
        ps->p++;
        return parse_container(ps, c == '{');
    }
    if (c == '"') {
        ps->p++;
        jnode *node = new_node(ps, J_STRING);
        if (node == NULL || !parse_string(ps, &node->string, &node->length)) {
            return NULL;
        }
        return node;
    }
    if (ps->end - ps->p >= 4 && memcmp(ps->p, "null", 4) == 0) {
        ps->p += 4;
        return new_node(ps, J_NULL);
    }
    if (ps->end - ps->p >= 4 && memcmp(ps->p, "true", 4) == 0) {
        ps->p += 4;
        return new_node(ps, J_TRUE);
    }
    if (ps->end - ps->p >= 5 && memcmp(ps->p, "false", 5) == 0) {
        ps->p += 5;
        return new_node(ps, J_FALSE);
    }
    if (c == '-' || (c >= '0' && c <= '9')) {
        char number[64];
        size_t length = 0;
        bool integer = true;
        while (ps->p < ps->end && length < sizeof number - 1) {
            char d = *ps->p;
            if ((d >= '0' && d <= '9') || d == '-' || d == '+') {
                number[length++] = d;
            } else if (d == '.' || d == 'e' || d == 'E') {
                integer = false;
                number[length++] = d;
            } else {
                break;
            }
            ps->p++;
        }
        number[length] = '\0';
        jnode *node = new_node(ps, J_NUMBER);
        if (node == NULL) {
            return NULL;
        }
        node->number = strtod(number, NULL);
        node->is_integer = integer;
        if (integer) {
            node->integer = strtoll(number, NULL, 10);
        } else if (node->number >= -9223372036854775808.0 && node->number < 9223372036854775808.0) {
            node->integer = (int64_t) node->number;
        } else {
            /* out of range (1e999 is inf): converting would be undefined */
            node->integer = node->number > 0 ? INT64_MAX : node->number < 0 ? INT64_MIN : 0;
        }
        return node;
    }
    return NULL;
}

bool jdoc_parse(jdoc *doc, const char *json, size_t length)
{
    parser ps = {.p = json, .end = json + length};
    doc->root = parse_value(&ps);
    doc->arena = ps.arena;
    if (doc->root == NULL) {
        jdoc_free(doc);
        return false;
    }
    skip_space(&ps);
    if (ps.p != ps.end) {
        jdoc_free(doc);
        return false;
    }
    return true;
}

void jdoc_free(jdoc *doc)
{
    arena_block *block = doc->arena;
    while (block != NULL) {
        arena_block *previous = block->previous;
        free(block);
        block = previous;
    }
    doc->arena = NULL;
    doc->root = NULL;
}

const jnode *jobj_get(const jnode *object, const char *key)
{
    if (object == NULL || object->type != J_OBJECT) {
        return NULL;
    }
    size_t key_length = strlen(key);
    for (const jnode *child = object->first; child != NULL; child = child->next) {
        if (child->key_length == key_length && memcmp(child->key, key, key_length) == 0) {
            return child;
        }
    }
    return NULL;
}

int64_t jnode_int(const jnode *node, int64_t fallback)
{
    return node != NULL && node->type == J_NUMBER ? node->integer : fallback;
}

bool base64_decode(const char *in, size_t length, unsigned char *out, size_t *out_length)
{
    static signed char table[256];
    static bool ready;
    if (!ready) {
        memset(table, -1, sizeof table);
        const char *alphabet = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
        for (int i = 0; i < 64; i++) {
            table[(unsigned char) alphabet[i]] = (signed char) i;
        }
        ready = true;
    }
    size_t used = 0;
    size_t i = 0;
    /* Whole groups of four symbols first (3 bytes each): streamed response
     * chunks arrive base64-encoded, so this runs over every byte they carry.
     * A group with '=' or an invalid symbol ends it; the loop below then
     * decides from that group on, exactly as it would have from the start
     * (a finished group leaves no pending bits). */
    while (i + 4 <= length) {
        int a = table[(unsigned char) in[i]], b = table[(unsigned char) in[i + 1]];
        int c = table[(unsigned char) in[i + 2]], d = table[(unsigned char) in[i + 3]];
        if ((a | b | c | d) < 0) {
            break;
        }
        uint32_t value = (uint32_t) a << 18 | (uint32_t) b << 12 | (uint32_t) c << 6 | (uint32_t) d;
        out[used] = (unsigned char) (value >> 16);
        out[used + 1] = (unsigned char) (value >> 8);
        out[used + 2] = (unsigned char) value;
        used += 3;
        i += 4;
    }
    uint32_t accumulator = 0;
    int bits = 0;
    for (; i < length; i++) {
        unsigned char c = (unsigned char) in[i];
        if (c == '=') {
            break;
        }
        if (table[c] < 0) {
            return false;
        }
        accumulator = (accumulator << 6) | (uint32_t) table[c];
        bits += 6;
        if (bits >= 8) {
            bits -= 8;
            out[used++] = (unsigned char) (accumulator >> bits);
        }
    }
    *out_length = used;
    return true;
}
