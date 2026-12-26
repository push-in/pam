/*
 * Native tooling commands: dispatch, buffered output, Io colors, the Fail
 * envelope, JSON as PHP decodes and encodes it, files and project discovery
 * (Application, Io, Fail, Json, Paths and Project of c/cli/src).
 *
 * See cli_native.h: anything not modelled exactly returns CN_FALLBACK and
 * the PHP command runs unchanged.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <stdarg.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

#include "pamc.h"
#include "cli_native.h"
#include "cli_native_data.h"
#include "owner_trust.h"

cn_buf cn_out;
cn_buf cn_err;

static void *cn_alloc(size_t size)
{
    void *memory = malloc(size == 0 ? 1 : size);
    if (memory == NULL) {
        abort();
    }
    return memory;
}

static void *cn_grow(void *memory, size_t size)
{
    void *grown = realloc(memory, size == 0 ? 1 : size);
    if (grown == NULL) {
        abort();
    }
    return grown;
}

/* ---- output ------------------------------------------------------------- */

void cn_put(cn_buf *buffer, const char *text, size_t length)
{
    if (buffer->length + length + 1 > buffer->capacity) {
        size_t capacity = buffer->capacity == 0 ? 4096 : buffer->capacity;
        while (capacity < buffer->length + length + 1) {
            capacity *= 2;
        }
        buffer->data = cn_grow(buffer->data, capacity);
        buffer->capacity = capacity;
    }
    memcpy(buffer->data + buffer->length, text, length);
    buffer->length += length;
    buffer->data[buffer->length] = '\0';
}

void cn_puts(cn_buf *buffer, const char *text)
{
    cn_put(buffer, text, strlen(text));
}

static void cn_vprintf(cn_buf *buffer, const char *format, va_list arguments)
{
    char small[512];
    va_list copy;
    va_copy(copy, arguments);
    int length = vsnprintf(small, sizeof small, format, copy);
    va_end(copy);
    if (length < 0) {
        return;
    }
    if ((size_t) length < sizeof small) {
        cn_put(buffer, small, (size_t) length);
        return;
    }
    char *large = cn_alloc((size_t) length + 1);
    vsnprintf(large, (size_t) length + 1, format, arguments);
    cn_put(buffer, large, (size_t) length);
    free(large);
}

void cn_printf(cn_buf *buffer, const char *format, ...)
{
    va_list arguments;
    va_start(arguments, format);
    cn_vprintf(buffer, format, arguments);
    va_end(arguments);
}

char *cn_strdup_printf(const char *format, ...)
{
    cn_buf buffer = {0};
    va_list arguments;
    va_start(arguments, format);
    cn_vprintf(&buffer, format, arguments);
    va_end(arguments);
    if (buffer.data == NULL) {
        cn_put(&buffer, "", 0);
    }
    return buffer.data;
}

static bool write_all(int fd, const char *data, size_t length)
{
    while (length > 0) {
        ssize_t written = write(fd, data, length);
        if (written < 0 && errno == EINTR) {
            continue;
        }
        if (written <= 0) {
            return false;
        }
        data += written;
        length -= (size_t) written;
    }
    return true;
}

/* Io::colorEnabled */
bool cn_color(bool stderr_stream)
{
    const char *mode = getenv("PAM_COLOR");
    if ((mode != NULL && strcmp(mode, "never") == 0) || getenv("NO_COLOR") != NULL) {
        return false;
    }
    if (mode != NULL && strcmp(mode, "always") == 0) {
        return true;
    }
    const char *term = getenv("TERM");
    return isatty(stderr_stream ? STDERR_FILENO : STDOUT_FILENO) == 1 && (term == NULL || strcmp(term, "dumb") != 0);
}

void cn_paint(cn_buf *buffer, const char *text, const char *code, bool stderr_stream)
{
    if (cn_color(stderr_stream)) {
        cn_printf(buffer, "\x1b[%sm%s\x1b[0m", code, text);
    } else {
        cn_puts(buffer, text);
    }
}

/* ---- Fail --------------------------------------------------------------- */

static const char *const remediation[] = {
    [1] = "check that the path exists and points to the intended file",
    [2] = "check that the path exists and points to the intended file",
    [3] = "fix the reported development error, then restart `pam dev`",
    [4] = "run `pam doctor`, inspect worker logs, then retry the command",
    [5] = "run `pam --help` or `pam help <command>` for valid usage",
    [6] = "run `pam doctor --fix`, then repeat `pam doctor`",
    [7] = "run `pam doctor` and inspect the PHP runtime diagnostics",
    [8] = "inspect the server configuration and retry after `pam doctor`",
};

static bool json_errors(void)
{
    const char *cli = getenv("PAM_CLI_JSON_ERRORS");
    const char *format = getenv("PAM_ERROR_FORMAT");
    return pamc_json_errors || (cli != NULL && strcmp(cli, "1") == 0) || (format != NULL && strcmp(format, "json") == 0);
}

int cn_fail_message(int kind, const char *message, size_t length)
{
    int exit_code = kind == 1 || kind == 2 ? 66 : 70;
    const char *verify = kind == 1 || kind == 2 ? "pam doctor" : (kind == 5 ? "pam --help" : "pam doctor --json");
    if (json_errors()) {
        cn_buf text = {0};
        cn_printf(&text, "{\n  \"errorCode\": %d,\n  \"exitCode\": %d,\n  \"message\": ", kind, exit_code);
        if (!jn_encode_string(&text, message, length)) {
            free(text.data);
            return CN_FALLBACK;
        }
        cn_printf(&text, ",\n  \"remediation\": \"%s\",\n  \"schema\": 1,\n  \"verificationCommand\": \"%s\"\n}\n", remediation[kind], verify);
        cn_put(&cn_out, text.data, text.length);
        free(text.data);
        return exit_code;
    }
    char label[32];
    snprintf(label, sizeof label, "[PAM-E%03d]", kind);
    cn_paint(&cn_err, "× ERROR", "1;91", true);
    cn_puts(&cn_err, " ");
    cn_paint(&cn_err, label, CN_MUTED, true);
    cn_puts(&cn_err, " ");
    cn_put(&cn_err, message, length);
    cn_puts(&cn_err, "\n");
    char *line = cn_strdup_printf("  Fix: %s", remediation[kind]);
    cn_paint(&cn_err, line, CN_MUTED, true);
    free(line);
    cn_puts(&cn_err, "\n");
    line = cn_strdup_printf("  Verify: %s", verify);
    cn_paint(&cn_err, line, CN_MUTED, true);
    free(line);
    cn_puts(&cn_err, "\n");
    return exit_code;
}

int cn_fail(int kind, const char *format, ...)
{
    cn_buf message = {0};
    va_list arguments;
    va_start(arguments, format);
    cn_vprintf(&message, format, arguments);
    va_end(arguments);
    int status = cn_fail_message(kind, message.data == NULL ? "" : message.data, message.length);
    free(message.data);
    return status;
}

/* ---- JSON decode -------------------------------------------------------- */

typedef struct {
    const unsigned char *at;
    const unsigned char *end;
    int depth;
    int max_depth;
} jn_parser;

jn *jn_new(int type)
{
    jn *value = cn_alloc(sizeof *value);
    memset(value, 0, sizeof *value);
    value->type = type;
    return value;
}

jn *jn_int(long long integer)
{
    jn *value = jn_new(JN_INT);
    value->integer = integer;
    return value;
}

jn *jn_bool(bool flag)
{
    return jn_new(flag ? JN_TRUE : JN_FALSE);
}

jn *jn_strn(const char *text, size_t length)
{
    jn *value = jn_new(JN_STRING);
    value->string = cn_alloc(length + 1);
    memcpy(value->string, text, length);
    value->string[length] = '\0';
    value->length = length;
    return value;
}

jn *jn_str(const char *text)
{
    return jn_strn(text, strlen(text));
}

static void jn_reserve(jn *container)
{
    if (container->length < container->capacity) {
        return;
    }
    container->capacity = container->capacity == 0 ? 8 : container->capacity * 2;
    container->items = cn_grow(container->items, container->capacity * sizeof *container->items);
    if (container->type == JN_OBJECT) {
        container->keys = cn_grow(container->keys, container->capacity * sizeof *container->keys);
        container->key_lengths = cn_grow(container->key_lengths, container->capacity * sizeof *container->key_lengths);
    }
}

void jn_push(jn *array, jn *value)
{
    jn_reserve(array);
    array->items[array->length++] = value;
}

static void jn_set_n(jn *object, const char *key, size_t key_length, jn *value)
{
    jn_reserve(object);
    object->keys[object->length] = cn_alloc(key_length + 1);
    memcpy(object->keys[object->length], key, key_length);
    object->keys[object->length][key_length] = '\0';
    object->key_lengths[object->length] = key_length;
    object->items[object->length++] = value;
}

void jn_set(jn *object, const char *key, jn *value)
{
    jn_set_n(object, key, strlen(key), value);
}

jn *jn_get(const jn *object, const char *key)
{
    if (object == NULL || object->type != JN_OBJECT) {
        return NULL;
    }
    size_t length = strlen(key);
    for (size_t i = 0; i < object->length; i++) {
        if (object->key_lengths[i] == length && memcmp(object->keys[i], key, length) == 0) {
            return object->items[i];
        }
    }
    return NULL;
}

bool jn_has(const jn *object, const char *key)
{
    return jn_get(object, key) != NULL;
}

bool jn_is_list(const jn *value)
{
    return value != NULL && (value->type == JN_ARRAY || (value->type == JN_OBJECT && value->length == 0));
}

static void jn_space(jn_parser *parser)
{
    while (parser->at < parser->end && (*parser->at == ' ' || *parser->at == '\t' || *parser->at == '\n' || *parser->at == '\r')) {
        parser->at++;
    }
}

/* Length of the valid UTF-8 sequence at p (PHP json scanner classes), 0 if invalid. */
static size_t utf8_sequence(const unsigned char *p, const unsigned char *end)
{
    size_t available = (size_t) (end - p);
    unsigned char c = p[0];
    if (c < 0x80) {
        return 1;
    }
    if (c >= 0xC2 && c <= 0xDF) {
        return available >= 2 && (p[1] & 0xC0) == 0x80 ? 2 : 0;
    }
    if (c >= 0xE0 && c <= 0xEF) {
        if (available < 3 || (p[1] & 0xC0) != 0x80 || (p[2] & 0xC0) != 0x80) {
            return 0;
        }
        if ((c == 0xE0 && p[1] < 0xA0) || (c == 0xED && p[1] > 0x9F)) {
            return 0;
        }
        return 3;
    }
    if (c >= 0xF0 && c <= 0xF4) {
        if (available < 4 || (p[1] & 0xC0) != 0x80 || (p[2] & 0xC0) != 0x80 || (p[3] & 0xC0) != 0x80) {
            return 0;
        }
        if ((c == 0xF0 && p[1] < 0x90) || (c == 0xF4 && p[1] > 0x8F)) {
            return 0;
        }
        return 4;
    }
    return 0;
}

bool cn_utf8_valid(const char *text, size_t length)
{
    const unsigned char *p = (const unsigned char *) text;
    const unsigned char *end = p + length;
    while (p < end) {
        size_t step = utf8_sequence(p, end);
        if (step == 0) {
            return false;
        }
        p += step;
    }
    return true;
}

size_t cn_utf8_length(const char *text, size_t length)
{
    size_t count = 0;
    for (size_t i = 0; i < length; i++) {
        if (((unsigned char) text[i] & 0xC0) != 0x80) {
            count++;
        }
    }
    return count;
}

static void put_utf8(cn_buf *buffer, unsigned long code)
{
    char bytes[4];
    size_t length;
    if (code < 0x80) {
        bytes[0] = (char) code;
        length = 1;
    } else if (code < 0x800) {
        bytes[0] = (char) (0xC0 | (code >> 6));
        bytes[1] = (char) (0x80 | (code & 0x3F));
        length = 2;
    } else if (code < 0x10000) {
        bytes[0] = (char) (0xE0 | (code >> 12));
        bytes[1] = (char) (0x80 | ((code >> 6) & 0x3F));
        bytes[2] = (char) (0x80 | (code & 0x3F));
        length = 3;
    } else {
        bytes[0] = (char) (0xF0 | (code >> 18));
        bytes[1] = (char) (0x80 | ((code >> 12) & 0x3F));
        bytes[2] = (char) (0x80 | ((code >> 6) & 0x3F));
        bytes[3] = (char) (0x80 | (code & 0x3F));
        length = 4;
    }
    cn_put(buffer, bytes, length);
}

static int hex4(const unsigned char *p, const unsigned char *end, unsigned long *code)
{
    if (end - p < 4) {
        return -1;
    }
    unsigned long value = 0;
    for (int i = 0; i < 4; i++) {
        unsigned char c = p[i];
        value <<= 4;
        if (c >= '0' && c <= '9') {
            value |= (unsigned long) (c - '0');
        } else if (c >= 'a' && c <= 'f') {
            value |= (unsigned long) (c - 'a' + 10);
        } else if (c >= 'A' && c <= 'F') {
            value |= (unsigned long) (c - 'A' + 10);
        } else {
            return -1;
        }
    }
    *code = value;
    return 0;
}

/* A JSON string at parser->at (the opening quote); false on anything invalid. */
static bool jn_string(jn_parser *parser, cn_buf *out)
{
    parser->at++;
    for (;;) {
        if (parser->at >= parser->end) {
            return false;
        }
        unsigned char c = *parser->at;
        if (c == '"') {
            parser->at++;
            if (out->data == NULL) {
                cn_put(out, "", 0);
            }
            return true;
        }
        if (c < 0x20) {
            return false;
        }
        if (c != '\\') {
            size_t step = utf8_sequence(parser->at, parser->end);
            if (step == 0) {
                return false;
            }
            cn_put(out, (const char *) parser->at, step);
            parser->at += step;
            continue;
        }
        if (parser->end - parser->at < 2) {
            return false;
        }
        unsigned char escape = parser->at[1];
        parser->at += 2;
        switch (escape) {
        case '"': cn_put(out, "\"", 1); break;
        case '\\': cn_put(out, "\\", 1); break;
        case '/': cn_put(out, "/", 1); break;
        case 'b': cn_put(out, "\b", 1); break;
        case 'f': cn_put(out, "\f", 1); break;
        case 'n': cn_put(out, "\n", 1); break;
        case 'r': cn_put(out, "\r", 1); break;
        case 't': cn_put(out, "\t", 1); break;
        case 'u': {
            unsigned long code;
            if (hex4(parser->at, parser->end, &code) != 0) {
                return false;
            }
            parser->at += 4;
            if (code >= 0xD800 && code <= 0xDBFF) {
                unsigned long low;
                if (parser->end - parser->at < 6 || parser->at[0] != '\\' || parser->at[1] != 'u'
                    || hex4(parser->at + 2, parser->end, &low) != 0 || low < 0xDC00 || low > 0xDFFF) {
                    return false;
                }
                parser->at += 6;
                code = 0x10000 + ((code - 0xD800) << 10) + (low - 0xDC00);
            } else if (code >= 0xDC00 && code <= 0xDFFF) {
                return false;
            }
            put_utf8(out, code);
            break;
        }
        default:
            return false;
        }
    }
}

/* ZEND_HANDLE_NUMERIC_STR: keys PHP turns into integers. */
static bool numeric_key(const char *key, size_t length)
{
    const char *p = key;
    size_t digits = length;
    if (length > 0 && *p == '-') {
        p++;
        digits--;
    }
    if (digits == 0 || digits > 19) {
        return false;
    }
    if (p[0] == '0' && (digits > 1 || p != key)) {
        return false;
    }
    for (size_t i = 0; i < digits; i++) {
        if (p[i] < '0' || p[i] > '9') {
            return false;
        }
    }
    if (digits == 19) {
        return false; /* near the long range: let PHP decide */
    }
    return true;
}

static jn *jn_value(jn_parser *parser)
{
    jn_space(parser);
    if (parser->at >= parser->end) {
        return NULL;
    }
    unsigned char c = *parser->at;
    if (c == '{' || c == '[') {
        if (++parser->depth > parser->max_depth) {
            return NULL;
        }
        bool object = c == '{';
        jn *container = jn_new(object ? JN_OBJECT : JN_ARRAY);
        parser->at++;
        jn_space(parser);
        if (parser->at < parser->end && *parser->at == (object ? '}' : ']')) {
            parser->at++;
            parser->depth--;
            return container;
        }
        for (;;) {
            if (object) {
                jn_space(parser);
                if (parser->at >= parser->end || *parser->at != '"') {
                    return NULL;
                }
                cn_buf key = {0};
                if (!jn_string(parser, &key)) {
                    free(key.data);
                    return NULL;
                }
                if (memchr(key.data, '\0', key.length) != NULL || numeric_key(key.data, key.length)) {
                    free(key.data);
                    return NULL;
                }
                for (size_t i = 0; i < container->length; i++) {
                    if (container->key_lengths[i] == key.length && memcmp(container->keys[i], key.data, key.length) == 0) {
                        free(key.data);
                        return NULL;
                    }
                }
                jn_space(parser);
                if (parser->at >= parser->end || *parser->at != ':') {
                    free(key.data);
                    return NULL;
                }
                parser->at++;
                jn *member = jn_value(parser);
                if (member == NULL) {
                    free(key.data);
                    return NULL;
                }
                jn_set_n(container, key.data, key.length, member);
                free(key.data);
            } else {
                jn *item = jn_value(parser);
                if (item == NULL) {
                    return NULL;
                }
                jn_push(container, item);
            }
            jn_space(parser);
            if (parser->at >= parser->end) {
                return NULL;
            }
            if (*parser->at == ',') {
                parser->at++;
                continue;
            }
            if (*parser->at == (object ? '}' : ']')) {
                parser->at++;
                parser->depth--;
                return container;
            }
            return NULL;
        }
    }
    if (c == '"') {
        cn_buf text = {0};
        if (!jn_string(parser, &text)) {
            free(text.data);
            return NULL;
        }
        jn *value = jn_new(JN_STRING);
        value->string = text.data;
        value->length = text.length;
        return value;
    }
    static const struct { const char *word; int type; } literals[] = {{"true", JN_TRUE}, {"false", JN_FALSE}, {"null", JN_NULL}};
    for (size_t i = 0; i < 3; i++) {
        size_t length = strlen(literals[i].word);
        if ((size_t) (parser->end - parser->at) >= length && memcmp(parser->at, literals[i].word, length) == 0) {
            parser->at += length;
            return jn_new(literals[i].type);
        }
    }
    /* number: -?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)? */
    const unsigned char *start = parser->at;
    const unsigned char *p = start;
    if (p < parser->end && *p == '-') {
        p++;
    }
    if (p >= parser->end || *p < '0' || *p > '9') {
        return NULL;
    }
    if (*p == '0') {
        p++;
    } else {
        while (p < parser->end && *p >= '0' && *p <= '9') {
            p++;
        }
    }
    bool is_float = false;
    if (p < parser->end && *p == '.') {
        p++;
        if (p >= parser->end || *p < '0' || *p > '9') {
            return NULL;
        }
        while (p < parser->end && *p >= '0' && *p <= '9') {
            p++;
        }
        is_float = true;
    }
    if (p < parser->end && (*p == 'e' || *p == 'E')) {
        p++;
        if (p < parser->end && (*p == '+' || *p == '-')) {
            p++;
        }
        if (p >= parser->end || *p < '0' || *p > '9') {
            return NULL;
        }
        while (p < parser->end && *p >= '0' && *p <= '9') {
            p++;
        }
        is_float = true;
    }
    parser->at = p;
    if (is_float) {
        return jn_new(JN_FLOAT);
    }
    char digits[32];
    size_t length = (size_t) (p - start);
    if (length >= sizeof digits) {
        return NULL;
    }
    memcpy(digits, start, length);
    digits[length] = '\0';
    errno = 0;
    long long integer = strtoll(digits, NULL, 10);
    if (errno == ERANGE) {
        return NULL; /* big integer: float or string in PHP */
    }
    return jn_int(integer);
}

jn *jn_parse(const char *text, size_t length, int depth)
{
    jn_parser parser = {(const unsigned char *) text, (const unsigned char *) text + length, 0, depth};
    jn *value = jn_value(&parser);
    if (value == NULL) {
        return NULL;
    }
    jn_space(&parser);
    return parser.at == parser.end ? value : NULL;
}

static int key_compare(const char *a, size_t al, const char *b, size_t bl)
{
    int order = memcmp(a, b, al < bl ? al : bl);
    return order != 0 ? order : (al < bl ? -1 : (al > bl ? 1 : 0));
}

void jn_sort(jn *value)
{
    if (value == NULL) {
        return;
    }
    if (value->type == JN_OBJECT) {
        /* insertion sort: objects here are small */
        for (size_t i = 1; i < value->length; i++) {
            for (size_t j = i; j > 0 && key_compare(value->keys[j - 1], value->key_lengths[j - 1], value->keys[j], value->key_lengths[j]) > 0; j--) {
                char *key = value->keys[j];
                value->keys[j] = value->keys[j - 1];
                value->keys[j - 1] = key;
                size_t key_length = value->key_lengths[j];
                value->key_lengths[j] = value->key_lengths[j - 1];
                value->key_lengths[j - 1] = key_length;
                jn *item = value->items[j];
                value->items[j] = value->items[j - 1];
                value->items[j - 1] = item;
            }
        }
    }
    if (value->type == JN_OBJECT || value->type == JN_ARRAY) {
        for (size_t i = 0; i < value->length; i++) {
            jn_sort(value->items[i]);
        }
    }
}

/* ---- JSON encode -------------------------------------------------------- */

bool jn_encode_string(cn_buf *buffer, const char *text, size_t length)
{
    const unsigned char *p = (const unsigned char *) text;
    const unsigned char *end = p + length;
    cn_put(buffer, "\"", 1);
    while (p < end) {
        unsigned char c = *p;
        size_t step = utf8_sequence(p, end);
        if (step == 0) {
            return false;
        }
        if (step == 3 && p[0] == 0xE2 && p[1] == 0x80 && (p[2] == 0xA8 || p[2] == 0xA9)) {
            cn_puts(buffer, p[2] == 0xA8 ? "\\u2028" : "\\u2029");
        } else if (c == '"') {
            cn_put(buffer, "\\\"", 2);
        } else if (c == '\\') {
            cn_put(buffer, "\\\\", 2);
        } else if (c == '\b') {
            cn_put(buffer, "\\b", 2);
        } else if (c == '\f') {
            cn_put(buffer, "\\f", 2);
        } else if (c == '\n') {
            cn_put(buffer, "\\n", 2);
        } else if (c == '\r') {
            cn_put(buffer, "\\r", 2);
        } else if (c == '\t') {
            cn_put(buffer, "\\t", 2);
        } else if (c < 0x20) {
            cn_printf(buffer, "\\u%04x", c);
        } else {
            cn_put(buffer, (const char *) p, step);
        }
        p += step;
    }
    cn_put(buffer, "\"", 1);
    return true;
}

static void indent(cn_buf *buffer, int depth)
{
    for (int i = 0; i < depth; i++) {
        cn_put(buffer, "  ", 2);
    }
}

static bool jn_encode_at(cn_buf *buffer, const jn *value, bool pretty, int depth)
{
    switch (value->type) {
    case JN_NULL: cn_puts(buffer, "null"); return true;
    case JN_TRUE: cn_puts(buffer, "true"); return true;
    case JN_FALSE: cn_puts(buffer, "false"); return true;
    case JN_INT: cn_printf(buffer, "%lld", value->integer); return true;
    case JN_FLOAT: return false;
    case JN_STRING: return jn_encode_string(buffer, value->string, value->length);
    default: break;
    }
    bool object = value->type == JN_OBJECT;
    if (value->length == 0) {
        cn_puts(buffer, object ? "{}" : "[]");
        return true;
    }
    cn_puts(buffer, object ? "{" : "[");
    for (size_t i = 0; i < value->length; i++) {
        if (i > 0) {
            cn_puts(buffer, ",");
        }
        if (pretty) {
            cn_puts(buffer, "\n");
            indent(buffer, depth + 1);
        }
        if (object) {
            if (!jn_encode_string(buffer, value->keys[i], value->key_lengths[i])) {
                return false;
            }
            cn_puts(buffer, pretty ? ": " : ":");
        }
        if (!jn_encode_at(buffer, value->items[i], pretty, depth + 1)) {
            return false;
        }
    }
    if (pretty) {
        cn_puts(buffer, "\n");
        indent(buffer, depth);
    }
    cn_puts(buffer, object ? "}" : "]");
    return true;
}

bool jn_encode(cn_buf *buffer, const jn *value, bool pretty)
{
    return jn_encode_at(buffer, value, pretty, 0);
}

/* ---- files -------------------------------------------------------------- */

bool cn_plain_path(const char *path)
{
    size_t length = strlen(path);
    if (length == 0 || length >= 2048) {
        return false;
    }
    /* php_stream_locate_url_wrapper: scheme://... and data: */
    size_t n = 0;
    while (path[n] != '\0' && ((path[n] >= 'a' && path[n] <= 'z') || (path[n] >= 'A' && path[n] <= 'Z')
        || (path[n] >= '0' && path[n] <= '9') || path[n] == '+' || path[n] == '-' || path[n] == '.')) {
        n++;
    }
    if (path[n] == ':' && n > 1) {
        return false;
    }
    if (strcmp(path, ".") == 0 || strcmp(path, "/") == 0) {
        return true;
    }
    if (path[length - 1] == '/' || strstr(path, "//") != NULL) {
        return false;
    }
    const char *component = path;
    for (;;) {
        const char *slash = strchr(component, '/');
        size_t size = slash == NULL ? strlen(component) : (size_t) (slash - component);
        if ((size == 1 && component[0] == '.') || (size == 2 && component[0] == '.' && component[1] == '.')) {
            return false;
        }
        if (slash == NULL) {
            return true;
        }
        component = slash + 1;
    }
}

bool cn_realpath(const char *path, char *resolved)
{
    char buffer[PATH_MAX];
    if (realpath(path, buffer) == NULL) {
        return false;
    }
    snprintf(resolved, 4096, "%s", buffer);
    return true;
}

bool cn_is_file(const char *path)
{
    struct stat info;
    return stat(path, &info) == 0 && S_ISREG(info.st_mode);
}

bool cn_is_dir(const char *path)
{
    struct stat info;
    return stat(path, &info) == 0 && S_ISDIR(info.st_mode);
}

bool cn_is_link(const char *path)
{
    struct stat info;
    return lstat(path, &info) == 0 && S_ISLNK(info.st_mode);
}

bool cn_exists(const char *path)
{
    struct stat info;
    return stat(path, &info) == 0;
}

void cn_join(char *out, const char *base, const char *relative)
{
    if (relative[0] == '\0' || strcmp(relative, ".") == 0) {
        snprintf(out, 4096, "%s", base);
        return;
    }
    if (relative[0] == '/') {
        snprintf(out, 4096, "%s", relative);
        return;
    }
    size_t length = strlen(base);
    while (length > 0 && base[length - 1] == '/') {
        length--;
    }
    if (length == 0) {
        snprintf(out, 4096, "/%s", relative);
    } else {
        snprintf(out, 4096, "%.*s/%s", (int) length, base, relative);
    }
}

bool cn_starts_with_path(const char *path, const char *prefix)
{
    if (strcmp(prefix, "/") == 0) {
        return path[0] == '/';
    }
    size_t length = strlen(prefix);
    while (length > 0 && prefix[length - 1] == '/') {
        length--;
    }
    return strncmp(path, prefix, length) == 0 && (path[length] == '\0' || path[length] == '/');
}

char *cn_read_file(const char *path, size_t *length, size_t limit)
{
    int fd = open(path, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        return NULL;
    }
    cn_buf data = {0};
    char chunk[16384];
    for (;;) {
        ssize_t got = read(fd, chunk, sizeof chunk);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got < 0) {
            int saved = errno;
            close(fd);
            free(data.data);
            errno = saved;
            return NULL;
        }
        if (got == 0) {
            break;
        }
        cn_put(&data, chunk, (size_t) got);
        if (data.length > limit) {
            break;
        }
    }
    close(fd);
    if (data.data == NULL) {
        cn_put(&data, "", 0);
    }
    *length = data.length;
    return data.data;
}

const char *cn_os_error(const char *path)
{
    static char text[256];
    int error = 0;
    if (access(path, F_OK) != 0) {
        error = errno;
    } else if (access(path, R_OK) != 0) {
        error = errno;
    }
    if (error == 0) {
        error = 2;
    }
    snprintf(text, sizeof text, "%s (os error %d)", strerror(error), error);
    return text;
}

void cn_bytes(char *out, size_t size, long long bytes)
{
    static const char *const units[] = {"B", "KiB", "MiB", "GiB", "TiB"};
    double value = (double) bytes;
    int unit = 0;
    while (value >= 1024.0 && unit < 4) {
        value /= 1024.0;
        unit++;
    }
    if (unit == 0) {
        snprintf(out, size, "%lld B", bytes);
    } else {
        snprintf(out, size, "%.1f %s", value, units[unit]);
    }
}

const char *cn_version(void)
{
    const char *override = getenv("PAM_VERSION");
    return override != NULL && override[0] != '\0' ? override : CND_VERSION;
}

/* ---- projects ----------------------------------------------------------- */

const char *cn_project_label(int kind)
{
    return kind >= 1 && kind <= 6 ? cnd_project_labels[kind] : "";
}

/* Decoded JSON file: 1 decoded, 0 missing or unreadable (PHP gets false/""),
 * CN_FALLBACK when it may decode differently in PHP. */
static int decode_file(const char *path, jn **value)
{
    size_t length;
    char *text = cn_read_file(path, &length, SIZE_MAX / 2);
    if (text == NULL) {
        *value = NULL;
        return 0;
    }
    if (length == 0) {
        free(text);
        *value = NULL;
        return 0;
    }
    *value = jn_parse(text, length, 512);
    free(text);
    return *value == NULL ? CN_FALLBACK : 1;
}

/* Project::manifestKind: kind, 0 or CN_FALLBACK. */
static int manifest_kind(const char *directory)
{
    char path[4096];
    cn_join(path, directory, "pam.json");
    jn *manifest;
    int status = decode_file(path, &manifest);
    if (status <= 0) {
        return status;
    }
    jn *kind = manifest->type == JN_OBJECT ? jn_get(manifest, "type") : NULL;
    return kind != NULL && kind->type == JN_INT && kind->integer >= 1 && kind->integer <= 6 ? (int) kind->integer : 0;
}

static bool any_name(const jn *require, bool (*test)(const char *))
{
    for (size_t i = 0; i < require->length; i++) {
        if (test(require->keys[i])) {
            return true;
        }
    }
    return false;
}

static bool name_native(const char *name) { return strstr(name, "pam-native") != NULL; }
static bool name_desktop(const char *name) { return strcmp(name, "pushinbr/pam-desktop") == 0 || strstr(name, "pam/desktop") != NULL; }
/* pushinbr/nimbus: a Nimbus application without pam.json (composer create-project pushinbr/nimbus-skeleton). */
static bool name_api(const char *name) { return strncmp(name, "pam/", 4) == 0 || strcmp(name, "pushinbr/nimbus") == 0; }
/* Project::RUNTIME_BRIDGES: another framework's application served from PAM workers. */
static bool name_raw(const char *name)
{
    return strcmp(name, "pushinbr/pam-codeigniter") == 0 || strcmp(name, "pushinbr/pam-leaf") == 0
        || strcmp(name, "pushinbr/pam-symfony-runtime") == 0;
}

/* Project::composerKind */
static int composer_kind(const char *directory)
{
    char path[4096];
    cn_join(path, directory, "composer.json");
    jn *manifest;
    int status = decode_file(path, &manifest);
    if (status <= 0) {
        return status;
    }
    jn *require = manifest->type == JN_OBJECT ? jn_get(manifest, "require") : NULL;
    if (require == NULL || require->type != JN_OBJECT) {
        return 0;
    }
    if (any_name(require, name_native)) {
        return 2;
    }
    if (jn_has(require, "laravel/framework")) {
        return 3;
    }
    if (any_name(require, name_desktop)) {
        return 4;
    }
    if (any_name(require, name_api)) {
        return 1;
    }
    if (any_name(require, name_raw)) {
        return 5;
    }
    return 0;
}

/*
 * Paths::untilUntrusted(): a lookup walk stops at a directory another user
 * could have written (pamc_trusted_path()). 1 when `path` may be looked
 * into (or is missing: nothing to read there), 0 when the walk stops with no
 * project file at or above `path`, CN_FALLBACK when there is one, so that PHP
 * answers and says on stderr why it is ignored.
 */
static int lookup_allowed(const char *path)
{
    struct stat info;
    if (stat(path, &info) != 0 || pamc_trusted_path(path, &info, true)) {
        return 1;
    }
    static const char *const markers[] = {"pam.json", "pam-native.json", "artisan", "composer.json"};
    char directory[4096];
    snprintf(directory, sizeof directory, "%s", path);
    for (;;) {
        for (size_t i = 0; i < sizeof markers / sizeof markers[0]; i++) {
            char file[4096];
            cn_join(file, directory, markers[i]);
            if (cn_is_file(file)) {
                return CN_FALLBACK;
            }
        }
        char *slash = strrchr(directory, '/');
        if (slash == NULL || strcmp(directory, "/") == 0) {
            return 0;
        }
        if (slash == directory) {
            directory[1] = '\0';
        } else {
            *slash = '\0';
        }
    }
}

/* Project::trustedRegistrations(): false when another user could have written `file`. */
static bool registrations_trusted(const char *file)
{
    struct stat info;
    return stat(file, &info) == 0 && pamc_trusted_path(file, &info, true);
}

int cn_project_discover(const char *start, cn_project *project)
{
    char path[4096];
    if (start[0] != '/' || strlen(start) >= sizeof path) {
        return CN_FALLBACK;
    }
    snprintf(path, sizeof path, "%s", start);
    if (cn_is_file(path)) {
        char *slash = strrchr(path, '/');
        if (slash == path) {
            path[1] = '\0';
        } else {
            *slash = '\0';
        }
    }
    size_t length = strlen(path);
    while (length > 1 && path[length - 1] == '/') {
        path[--length] = '\0';
    }
    for (;;) {
        int allowed = lookup_allowed(path);
        if (allowed != 1) {
            return allowed;
        }
        char file[4096];
        int kind = manifest_kind(path);
        if (kind == CN_FALLBACK) {
            return CN_FALLBACK;
        }
        if (kind == 0) {
            cn_join(file, path, "pam-native.json");
            if (cn_is_file(file)) {
                kind = 2;
            } else {
                cn_join(file, path, "artisan");
                if (cn_is_file(file)) {
                    kind = 3;
                } else {
                    kind = composer_kind(path);
                    if (kind == CN_FALLBACK) {
                        return CN_FALLBACK;
                    }
                }
            }
        }
        if (kind > 0) {
            snprintf(project->root, sizeof project->root, "%s", path);
            project->kind = kind;
            return 1;
        }
        if (strcmp(path, "/") == 0) {
            return 0;
        }
        char *slash = strrchr(path, '/');
        if (slash == path) {
            path[1] = '\0';
        } else {
            *slash = '\0';
        }
    }
}

int cn_project_current(cn_project *project)
{
    char cwd[4096];
    if (getcwd(cwd, sizeof cwd) == NULL) {
        return CN_FALLBACK;
    }
    return cn_project_discover(cwd, project);
}

static bool listed(const char *const *names, const char *name)
{
    for (size_t i = 0; names[i] != NULL; i++) {
        if (strcmp(names[i], name) == 0) {
            return true;
        }
    }
    return false;
}

/* /^[a-z0-9:_-]+$/ and at most 96 bytes */
static bool valid_command_name(const char *name, size_t length)
{
    if (length == 0 || length > 96) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        char c = name[i];
        if (!((c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == ':' || c == '_' || c == '-')) {
            return false;
        }
    }
    return true;
}

static bool safe_text(const jn *value, size_t limit)
{
    return value->type == JN_STRING && value->length <= limit && memchr(value->string, '\0', value->length) == NULL
        && memchr(value->string, '\n', value->length) == NULL && memchr(value->string, '\r', value->length) == NULL;
}

/* Project::collectCommands for pam.json; false = PHP fails or differs. */
static bool collect_commands(const jn *value, const char *base, cn_command **list, int *count)
{
    if (!(value->type == JN_OBJECT || (value->type == JN_ARRAY && value->length == 0))) {
        return false;
    }
    char root[4096];
    if (!cn_plain_path(base) || !cn_realpath(base, root)) {
        return false;
    }
    for (size_t i = 0; value->type == JN_OBJECT && i < value->length; i++) {
        const char *name = value->keys[i];
        if (!valid_command_name(name, value->key_lengths[i])) {
            return false;
        }
        const jn *definition = value->items[i];
        const jn *target;
        const char *description = "Application command";
        if (definition->type == JN_STRING) {
            target = definition;
        } else {
            if (definition->type != JN_OBJECT) {
                return false;
            }
            const jn *script = jn_get(definition, "script");
            const jn *bin = jn_get(definition, "bin");
            bool has_script = script != NULL && script->type == JN_STRING;
            bool has_bin = bin != NULL && bin->type == JN_STRING;
            if (has_script == has_bin) {
                return false;
            }
            target = has_script ? script : bin;
            const jn *text = jn_get(definition, "description");
            if (text != NULL && text->type == JN_STRING) {
                if (memchr(text->string, '\0', text->length) != NULL) {
                    return false;
                }
                description = text->string;
            }
            const jn *arguments = jn_get(definition, "arguments");
            if (arguments != NULL) {
                if (!jn_is_list(arguments) || arguments->length > 32) {
                    return false;
                }
                for (size_t j = 0; arguments->type == JN_ARRAY && j < arguments->length; j++) {
                    if (!safe_text(arguments->items[j], 4096)) {
                        return false;
                    }
                }
            }
            const jn *environment = jn_get(definition, "environment");
            if (environment != NULL) {
                if (!(environment->type == JN_OBJECT || (environment->type == JN_ARRAY && environment->length == 0)) || environment->length > 32) {
                    return false;
                }
                for (size_t j = 0; environment->type == JN_OBJECT && j < environment->length; j++) {
                    const char *key = environment->keys[j];
                    size_t key_length = environment->key_lengths[j];
                    if (key_length == 0 || key_length > 128) {
                        return false;
                    }
                    for (size_t k = 0; k < key_length; k++) {
                        char c = key[k];
                        if (!((c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '_')) {
                            return false;
                        }
                    }
                    if (!safe_text(environment->items[j], 4096)) {
                        return false;
                    }
                }
            }
        }
        if (memchr(target->string, '\0', target->length) != NULL || target->length >= 2048) {
            return false;
        }
        char joined[4096];
        char resolved[4096];
        cn_join(joined, base, target->string);
        if (!cn_plain_path(joined) || !cn_realpath(joined, resolved)) {
            return false;
        }
        if (!cn_starts_with_path(resolved, root) || !cn_is_file(resolved)) {
            return false;
        }
        *list = cn_grow(*list, (size_t) (*count + 1) * sizeof **list);
        (*list)[*count].name = strdup(name);
        (*list)[*count].description = strdup(description);
        (*count)++;
    }
    return true;
}

static int command_order(const void *a, const void *b)
{
    return strcmp(((const cn_command *) a)->name, ((const cn_command *) b)->name);
}

/* Composer::discover($root) -> the vendor directory of its result (or root/vendor). */
static int composer_vendor(const char *root, char *vendor)
{
    char path[4096];
    snprintf(path, sizeof path, "%s", root);
    char nearest[4096] = "";
    char nearest_root[4096] = "";
    char found_root[4096] = "";
    char found_vendor[4096] = "";
    for (;;) {
        int allowed = lookup_allowed(path);
        if (allowed == CN_FALLBACK) {
            return CN_FALLBACK;
        }
        if (allowed == 0) {
            break;
        }
        char manifest[4096];
        cn_join(manifest, path, "composer.json");
        if (cn_is_file(manifest)) {
            size_t length;
            char *text = cn_read_file(manifest, &length, SIZE_MAX / 2);
            if (text == NULL) {
                return CN_FALLBACK;
            }
            jn *composer = jn_parse(text, length, 512);
            free(text);
            if (composer == NULL) {
                return CN_FALLBACK;
            }
            const jn *config = jn_get(composer, "config");
            const jn *dir = config != NULL ? jn_get(config, "vendor-dir") : NULL;
            char candidate[4096];
            if (dir != NULL && dir->type == JN_STRING) {
                if (memchr(dir->string, '\0', dir->length) != NULL) {
                    return CN_FALLBACK;
                }
                cn_join(candidate, path, dir->string);
            } else {
                cn_join(candidate, path, "vendor");
            }
            char autoload[4096];
            cn_join(autoload, candidate, "autoload.php");
            if (cn_is_file(autoload)) {
                snprintf(found_root, sizeof found_root, "%s", path);
                snprintf(found_vendor, sizeof found_vendor, "%s", candidate);
                break;
            }
            if (nearest[0] == '\0') {
                snprintf(nearest, sizeof nearest, "%s", candidate);
                snprintf(nearest_root, sizeof nearest_root, "%s", path);
            }
        }
        if (strcmp(path, "/") == 0) {
            break;
        }
        char *slash = strrchr(path, '/');
        if (slash == path) {
            path[1] = '\0';
        } else {
            *slash = '\0';
        }
    }
    if (found_root[0] == '\0' && nearest[0] != '\0') {
        snprintf(found_root, sizeof found_root, "%s", nearest_root);
        snprintf(found_vendor, sizeof found_vendor, "%s", nearest);
    }
    if (found_root[0] != '\0' && strcmp(found_root, root) == 0) {
        snprintf(vendor, 4096, "%s", found_vendor);
    } else {
        cn_join(vendor, root, "vendor");
    }
    return 0;
}

int cn_registered_commands(const cn_project *project, cn_command **commands)
{
    cn_command *list = NULL;
    int count = 0;
    char manifest[4096];
    cn_join(manifest, project->root, "pam.json");
    if (cn_is_file(manifest)) {
        if (!registrations_trusted(manifest)) {
            return CN_FALLBACK; /* PHP ignores them and says why */
        }
        size_t length;
        char *text = cn_read_file(manifest, &length, SIZE_MAX / 2);
        if (text == NULL) {
            return CN_FALLBACK;
        }
        jn *data = jn_parse(text, length, 512);
        free(text);
        if (data == NULL) {
            return CN_FALLBACK;
        }
        const jn *declared = data->type == JN_OBJECT ? jn_get(data, "commands") : NULL;
        if (declared != NULL && !collect_commands(declared, project->root, &list, &count)) {
            return CN_FALLBACK;
        }
    }
    char vendor[4096];
    if (composer_vendor(project->root, vendor) != 0) {
        return CN_FALLBACK;
    }
    char installed[4096];
    cn_join(installed, vendor, "composer/installed.json");
    if (cn_is_file(installed)) {
        return CN_FALLBACK; /* package commands: PHP reads them */
    }
    if (count > 1) {
        qsort(list, (size_t) count, sizeof *list, command_order);
    }
    for (int i = 0; i < count; i++) {
        if (listed(cnd_catalog_names, list[i].name) && !listed(cnd_package_overridable, list[i].name)) {
            return CN_FALLBACK;
        }
    }
    *commands = list;
    return count;
}

bool pamc_cli_project_first(const char *name)
{
    cn_project project;
    int found = cn_project_current(&project);
    if (found == 0) {
        return false;
    }
    if (found == CN_FALLBACK) {
        return name != NULL; /* a script runs unless the project is known to be broken */
    }
    if (name != NULL && project.kind == 2 && strcmp(name, "start") == 0) {
        return true;
    }
    char manifest[4096];
    cn_join(manifest, project.root, "pam.json");
    if (!cn_is_file(manifest)) {
        return false;
    }
    if (!registrations_trusted(manifest)) {
        return true;
    }
    size_t length;
    char *text = cn_read_file(manifest, &length, SIZE_MAX / 2);
    if (text == NULL) {
        return true;
    }
    jn *data = jn_parse(text, length, 512);
    free(text);
    if (data == NULL) {
        return true;
    }
    const jn *declared = data->type == JN_OBJECT ? jn_get(data, "commands") : NULL;
    cn_command *list = NULL;
    int count = 0;
    if (declared != NULL && !collect_commands(declared, project.root, &list, &count)) {
        return true;
    }
    for (int i = 0; i < count; i++) {
        if ((name != NULL && strcmp(list[i].name, name) == 0)
            || (listed(cnd_catalog_names, list[i].name) && !listed(cnd_package_overridable, list[i].name))) {
            return true;
        }
    }
    return false;
}

/* ---- dispatch ----------------------------------------------------------- */

static const struct { const char *name; cn_handler handler; } native_commands[] = {
    {"info", cn_cmd_info},
    {"clean", cn_cmd_clean},
    {"commands", cn_cmd_commands},
    {"packages", cn_cmd_packages},
    {"doctor", cn_cmd_doctor},
    {"support", cn_cmd_support},
    {"catalog", cn_cmd_catalog},
    {"benchmark", cn_cmd_benchmark},
    {"top", cn_cmd_top},
    {"dev", cn_cmd_dev},
    {"timeline", cn_cmd_timeline},
    {"plan", cn_cmd_plan},
    {"apply", cn_cmd_apply},
    {"completion", cn_cmd_completion},
    {"extensions", cn_cmd_extensions},
    {"logs", cn_cmd_logs},
};

/* Application::run before the built-in command: a project command of the
 * same name wins (and a broken registration fails), so those run in PHP. */
static bool builtin_applies(const char *name)
{
    if (strcmp(name, "completion") == 0 || strcmp(name, "catalog") == 0) {
        return true;
    }
    cn_project project;
    int found = cn_project_current(&project);
    if (found == CN_FALLBACK) {
        return false;
    }
    if (found == 0) {
        return true;
    }
    cn_command *commands = NULL;
    int count = cn_registered_commands(&project, &commands);
    if (count == CN_FALLBACK) {
        return false;
    }
    for (int i = 0; i < count; i++) {
        if (strcmp(commands[i].name, name) == 0) {
            return false;
        }
    }
    return true;
}

/* Application::run for a name no command implements, no project or package
 * registers and no file holds: Fail::cannotOpen. Everything else (a
 * built-in, a tooling name, a registration PHP may find, an existing path)
 * runs in PHP. */
static int unknown_command(const char *name)
{
    if (listed(cnd_registry_names, name) || listed(cnd_catalog_names, name) || listed(cnd_tooling_extra, name)) {
        return CN_FALLBACK;
    }
    /* `serve` in a PAM Native project forwards to `dev` (Application::run) */
    if (strcmp(name, "serve") == 0) {
        return CN_FALLBACK;
    }
    for (size_t i = 0; cnd_tooling_prefixes[i] != NULL; i++) {
        if (strncmp(name, cnd_tooling_prefixes[i], strlen(cnd_tooling_prefixes[i])) == 0) {
            return CN_FALLBACK;
        }
    }
    if (!cn_plain_path(name) || strcmp(name, ".") == 0 || cn_exists(name) || cn_is_link(name)) {
        return CN_FALLBACK;
    }
    cn_project project;
    int found = cn_project_current(&project);
    if (found == CN_FALLBACK) {
        return CN_FALLBACK;
    }
    if (found == 1) {
        cn_command *commands = NULL;
        int count = cn_registered_commands(&project, &commands);
        if (count == CN_FALLBACK) {
            return CN_FALLBACK;
        }
        for (int i = 0; i < count; i++) {
            if (strcmp(commands[i].name, name) == 0) {
                return CN_FALLBACK;
            }
        }
    }
    return cn_fail(CN_E_SCRIPT_UNAVAILABLE, "cannot open %s: No such file or directory (os error 2)", name);
}

int pamc_cli_native(char **arguments, int argument_count)
{
    if (argument_count < 1 || getenv("PAM_CLI_NATIVE_OFF") != NULL) {
        return CN_FALLBACK;
    }
    cn_handler handler = NULL;
    for (size_t i = 0; i < sizeof native_commands / sizeof native_commands[0]; i++) {
        if (strcmp(arguments[0], native_commands[i].name) == 0) {
            handler = native_commands[i].handler;
            break;
        }
    }
    int status;
    if (handler == NULL) {
        status = unknown_command(arguments[0]);
    } else if (!builtin_applies(arguments[0])) {
        return CN_FALLBACK;
    } else if (argument_count > 1 && (strcmp(arguments[1], "--help") == 0 || strcmp(arguments[1], "-h") == 0)
               && pamc_print_command_help(arguments[0])) {
        return 0; /* `pam <command> --help` is `pam help <command>` */
    } else {
        status = handler(arguments + 1, argument_count - 1);
    }
    if (status < 0) {
        free(cn_out.data);
        free(cn_err.data);
        memset(&cn_out, 0, sizeof cn_out);
        memset(&cn_err, 0, sizeof cn_err);
        return CN_FALLBACK;
    }
    fflush(stdout);
    fflush(stderr);
    if (cn_out.length > 0) {
        write_all(STDOUT_FILENO, cn_out.data, cn_out.length);
    }
    if (cn_err.length > 0) {
        write_all(STDERR_FILENO, cn_err.data, cn_err.length);
    }
    return status;
}
