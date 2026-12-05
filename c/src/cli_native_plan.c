/*
 * Native `pam plan` and the argument and pam.toml errors of `pam apply`
 * (Ops/Manager/Ecosystem.php, Toml.php, Validate.php).
 *
 * The TOML reader covers the pam.toml shapes in use: [table] headers with
 * bare keys, key = value with bare (dotted) keys, basic and literal strings,
 * decimal integers, booleans and arrays of those. Anything else (quoted
 * keys, inline tables, arrays of tables, multiline strings, floats, dates,
 * signs, hex, \u escapes) and every TOML syntax error run in PHP, as do
 * plan --json, environment files, health check URLs, extension profiles and
 * applications that already have a manager record.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <stdarg.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>

#include "cli_native.h"
#include "cli_native_data.h"

enum { T_TABLE, T_STRING, T_INTEGER, T_BOOLEAN, T_ARRAY };

typedef struct tnode tnode;
struct tnode {
    int kind;
    size_t start;
    size_t end;
    /* table */
    size_t count;
    char **keys;
    size_t *key_start;
    size_t *key_end;
    tnode **values;
    bool defined;
    /* scalars and arrays */
    char *string;
    size_t length;
    long long integer;
    bool boolean;
    tnode **items;
    size_t item_count;
};

typedef struct {
    const char *source;
    size_t length;
    size_t at;
    tnode *root;
    tnode *current;
} toml;

typedef struct { char *key; size_t start; size_t end; } tkey;

static tnode *tnew(int kind, size_t start, size_t end)
{
    tnode *node = calloc(1, sizeof *node);
    if (node == NULL) {
        abort();
    }
    node->kind = kind;
    node->start = start;
    node->end = end;
    return node;
}

static tnode *table_get(const tnode *table, const char *key, size_t *index)
{
    for (size_t i = 0; i < table->count; i++) {
        if (strcmp(table->keys[i], key) == 0) {
            if (index != NULL) {
                *index = i;
            }
            return table->values[i];
        }
    }
    return NULL;
}

static void table_add(tnode *table, const tkey *key, tnode *value)
{
    size_t n = table->count + 1;
    table->keys = realloc(table->keys, n * sizeof *table->keys);
    table->key_start = realloc(table->key_start, n * sizeof *table->key_start);
    table->key_end = realloc(table->key_end, n * sizeof *table->key_end);
    table->values = realloc(table->values, n * sizeof *table->values);
    if (table->keys == NULL || table->key_start == NULL || table->key_end == NULL || table->values == NULL) {
        abort();
    }
    table->keys[table->count] = key->key;
    table->key_start[table->count] = key->start;
    table->key_end[table->count] = key->end;
    table->values[table->count] = value;
    table->count = n;
}

static char peek(const toml *t, size_t offset)
{
    return t->at + offset < t->length ? t->source[t->at + offset] : '\0';
}

static void spaces(toml *t)
{
    while (t->at < t->length && (t->source[t->at] == ' ' || t->source[t->at] == '\t')) {
        t->at++;
    }
}

static void skip_blank(toml *t)
{
    while (t->at < t->length) {
        char c = t->source[t->at];
        if (c == ' ' || c == '\t' || c == '\n' || c == '\r') {
            t->at++;
        } else if (c == '#') {
            const char *end = memchr(t->source + t->at, '\n', t->length - t->at);
            t->at = end == NULL ? t->length : (size_t) (end - t->source);
        } else {
            return;
        }
    }
}

static bool end_of_line(toml *t)
{
    spaces(t);
    if (t->at < t->length && t->source[t->at] == '#') {
        const char *end = memchr(t->source + t->at, '\n', t->length - t->at);
        t->at = end == NULL ? t->length : (size_t) (end - t->source);
    }
    if (t->at < t->length && t->source[t->at] == '\r') {
        t->at++;
    }
    return !(t->at < t->length && t->source[t->at] != '\n');
}

/* PHP turns these array keys into integers. */
static bool numeric_key(const char *key)
{
    const char *p = key[0] == '-' ? key + 1 : key;
    size_t digits = strlen(p);
    if (digits == 0 || strspn(p, "0123456789") != digits) {
        return false;
    }
    return !(p[0] == '0' && (digits > 1 || p != key));
}

static bool bare(char c)
{
    return (c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '_' || c == '-';
}

static int key_path(toml *t, tkey *keys)
{
    int count = 0;
    for (;;) {
        size_t start = t->at;
        while (t->at < t->length && bare(t->source[t->at])) {
            t->at++;
        }
        if (t->at == start || count == 16) {
            return -1; /* quoted keys and errors */
        }
        keys[count].key = strndup(t->source + start, t->at - start);
        keys[count].start = start;
        keys[count].end = t->at;
        if (numeric_key(keys[count].key)) {
            return -1;
        }
        count++;
        spaces(t);
        if (peek(t, 0) != '.') {
            return count;
        }
        t->at++;
        spaces(t);
    }
}

static bool open_table(toml *t, const tkey *keys, int count, size_t start, size_t end)
{
    tnode *table = t->root;
    for (int i = 0; i < count; i++) {
        tnode *node = table_get(table, keys[i].key, NULL);
        if (i == count - 1) {
            if (node != NULL) {
                if (node->kind != T_TABLE || node->defined) {
                    return false;
                }
                node->defined = true;
                node->start = start;
                node->end = end;
            } else {
                node = tnew(T_TABLE, start, end);
                node->defined = true;
                table_add(table, &keys[i], node);
            }
            t->current = node;
            return true;
        }
        if (node == NULL) {
            node = tnew(T_TABLE, keys[i].start, keys[i].end);
            table_add(table, &keys[i], node);
        }
        if (node->kind != T_TABLE) {
            return false;
        }
        table = node;
    }
    return false;
}

static bool insert(tnode *table, const tkey *keys, int count, tnode *value)
{
    for (int i = 0; i < count; i++) {
        tnode *node = table_get(table, keys[i].key, NULL);
        if (i == count - 1) {
            if (node != NULL) {
                return false;
            }
            table_add(table, &keys[i], value);
            return true;
        }
        if (node == NULL) {
            node = tnew(T_TABLE, keys[i].start, keys[i].end);
            node->defined = true;
            table_add(table, &keys[i], node);
        } else if (node->kind != T_TABLE) {
            return false;
        }
        table = node;
    }
    return false;
}

static tnode *value(toml *t, int depth)
{
    size_t start = t->at;
    char c = peek(t, 0);
    if (depth > 32) {
        return NULL;
    }
    if (c == '"') {
        if (peek(t, 1) == '"' && peek(t, 2) == '"') {
            return NULL;
        }
        t->at++;
        cn_buf text = {0};
        cn_put(&text, "", 0);
        for (;;) {
            if (t->at >= t->length || t->source[t->at] == '\n') {
                return NULL;
            }
            char ch = t->source[t->at++];
            if (ch == '"') {
                break;
            }
            if (ch != '\\') {
                cn_put(&text, &ch, 1);
                continue;
            }
            char escape = peek(t, 0);
            t->at++;
            const char *mapped = escape == 'b' ? "\b" : escape == 't' ? "\t" : escape == 'n' ? "\n" : escape == 'f' ? "\f"
                : escape == 'r' ? "\r" : escape == 'e' ? "\x1b" : escape == '"' ? "\"" : escape == '\\' ? "\\" : NULL;
            if (mapped == NULL) {
                return NULL;
            }
            cn_put(&text, mapped, 1);
        }
        tnode *node = tnew(T_STRING, start, t->at);
        node->string = text.data;
        node->length = text.length;
        return node;
    }
    if (c == '\'') {
        if (peek(t, 1) == '\'' && peek(t, 2) == '\'') {
            return NULL;
        }
        t->at++;
        const char *end = memchr(t->source + t->at, '\'', t->length - t->at);
        const char *newline = memchr(t->source + t->at, '\n', t->length - t->at);
        if (end == NULL || (newline != NULL && newline < end)) {
            return NULL;
        }
        tnode *node = tnew(T_STRING, start, 0);
        node->length = (size_t) (end - (t->source + t->at));
        node->string = strndup(t->source + t->at, node->length);
        t->at = (size_t) (end - t->source) + 1;
        node->end = t->at;
        return node;
    }
    if (c == '[') {
        t->at++;
        tnode *node = tnew(T_ARRAY, start, 0);
        for (;;) {
            skip_blank(t);
            if (peek(t, 0) == ']') {
                t->at++;
                break;
            }
            tnode *item = value(t, depth + 1);
            if (item == NULL) {
                return NULL;
            }
            node->items = realloc(node->items, (node->item_count + 1) * sizeof *node->items);
            if (node->items == NULL) {
                abort();
            }
            node->items[node->item_count++] = item;
            skip_blank(t);
            char next = peek(t, 0);
            if (next == ',') {
                t->at++;
            } else if (next == ']') {
                t->at++;
                break;
            } else {
                return NULL;
            }
        }
        node->end = t->at;
        return node;
    }
    for (int flag = 0; flag < 2; flag++) {
        const char *word = flag ? "true" : "false";
        size_t length = strlen(word);
        if (t->length - t->at >= length && memcmp(t->source + t->at, word, length) == 0 && !bare(peek(t, length))) {
            t->at += length;
            tnode *node = tnew(T_BOOLEAN, start, t->at);
            node->boolean = flag;
            return node;
        }
    }
    /* decimal integers only: 0 or [1-9][0-9]*, not followed by anything a
     * float, a date, a time or another base would continue with */
    if (c < '0' || c > '9') {
        return NULL;
    }
    size_t digits = 0;
    while (peek(t, digits) >= '0' && peek(t, digits) <= '9') {
        digits++;
    }
    char after = peek(t, digits);
    if ((c == '0' && digits > 1) || digits > 18 || after == '.' || after == 'e' || after == 'E' || after == '_'
        || after == '-' || after == ':' || after == 'x' || after == 'o' || after == 'b' || after == 'T' || after == 't') {
        return NULL;
    }
    long long integer = 0;
    for (size_t i = 0; i < digits; i++) {
        integer = integer * 10 + (t->source[t->at + i] - '0');
    }
    t->at += digits;
    tnode *node = tnew(T_INTEGER, start, t->at);
    node->integer = integer;
    return node;
}

static bool key_value(toml *t)
{
    if (t->current == NULL) {
        t->current = t->root;
    }
    tkey keys[16];
    int count = key_path(t, keys);
    if (count < 0) {
        return false;
    }
    spaces(t);
    if (peek(t, 0) != '=') {
        return false;
    }
    t->at++;
    spaces(t);
    tnode *node = value(t, 0);
    return node != NULL && insert(t->current, keys, count, node);
}

/* Toml::parse, or NULL for anything this reader leaves to PHP. */
static tnode *toml_parse(const char *source, size_t length)
{
    toml t = {source, length, 0, tnew(T_TABLE, 0, 0), NULL};
    t.root->defined = true;
    skip_blank(&t);
    while (t.at < t.length) {
        if (t.source[t.at] == '[') {
            size_t start = t.at;
            if (peek(&t, 1) == '[') {
                return NULL;
            }
            t.at++;
            spaces(&t);
            tkey keys[16];
            int count = key_path(&t, keys);
            if (count < 0) {
                return NULL;
            }
            spaces(&t);
            if (peek(&t, 0) != ']') {
                return NULL;
            }
            t.at++;
            size_t end = t.at;
            if (!end_of_line(&t) || !open_table(&t, keys, count, start, end)) {
                return NULL;
            }
        } else if (!key_value(&t) || !end_of_line(&t)) {
            return NULL;
        }
        skip_blank(&t);
    }
    return t.root;
}

/* ---- typed decoding (Ecosystem::decode*) ------------------------------------ */

typedef struct {
    const char *source;
    size_t length;
    char *error;        /* rendered "invalid pam.toml: ..." */
    bool fallback;
} decoder;

/* Toml::render */
static void render(decoder *d, size_t start, size_t end, const char *message)
{
    if (start > d->length) {
        start = d->length;
    }
    size_t line_start = start;
    while (line_start > 0 && d->source[line_start - 1] != '\n') {
        line_start--;
    }
    const char *newline = memchr(d->source + start, '\n', d->length - start);
    size_t line_end = newline == NULL ? d->length : (size_t) (newline - d->source);
    size_t line = 1;
    for (size_t i = 0; i < start; i++) {
        line += d->source[i] == '\n';
    }
    size_t text_end = line_end;
    while (text_end > line_start && d->source[text_end - 1] == '\r') {
        text_end--;
    }
    size_t column = cn_utf8_length(d->source + line_start, start - line_start) + 1;
    size_t span_end = end < line_end ? end : line_end;
    size_t width = span_end > start ? cn_utf8_length(d->source + start, span_end - start) : 0;
    if (width < 1) {
        width = 1;
    }
    char number[32];
    int digits = snprintf(number, sizeof number, "%zu", line);
    cn_buf out = {0};
    cn_printf(&out, "invalid pam.toml: TOML parse error at line %zu, column %zu\n", line, column);
    cn_printf(&out, "%*s|\n%zu | ", digits + 1, "", line);
    cn_put(&out, d->source + line_start, text_end - line_start);
    cn_printf(&out, "\n%*s| ", digits + 1, "");
    for (size_t i = 1; i < column; i++) {
        cn_puts(&out, " ");
    }
    for (size_t i = 0; i < width; i++) {
        cn_puts(&out, "^");
    }
    cn_printf(&out, "\n%s\n", message);
    d->error = out.data;
}

/* serde Unexpected */
static char *unexpected(const tnode *node)
{
    switch (node->kind) {
    case T_STRING: {
        cn_buf out = {0};
        cn_puts(&out, "string ");
        jn_encode_string(&out, node->string, node->length);
        return out.data;
    }
    case T_INTEGER: return cn_strdup_printf("integer `%lld`", node->integer);
    case T_BOOLEAN: return cn_strdup_printf("boolean `%s`", node->boolean ? "true" : "false");
    case T_ARRAY: return strdup("sequence");
    default: return strdup("map");
    }
}

static bool type_error(decoder *d, const tnode *node, const char *expected)
{
    char *found = unexpected(node);
    char *message = cn_strdup_printf("invalid type: %s, expected %s", found, expected);
    render(d, node->start, node->end, message);
    free(found);
    free(message);
    return false;
}

typedef struct {
    long long integer;
    bool boolean;
    bool present;       /* not the default of an optional field */
    const tnode *node;
} field_value;

static bool decode_value(decoder *d, const tnode *node, const char *type, field_value *out)
{
    const char *base = type[0] == '?' ? type + 1 : type;
    out->node = node;
    out->present = true;
    long long limit = strcmp(base, "u8") == 0 ? 255 : strcmp(base, "u32") == 0 ? 4294967295LL
        : (strcmp(base, "u64") == 0 || strcmp(base, "usize") == 0) ? INT64_MAX : -1;
    if (limit >= 0) {
        if (node->kind != T_INTEGER) {
            return type_error(d, node, base);
        }
        if (node->integer < 0 || node->integer > limit) {
            char *message = cn_strdup_printf("invalid value: integer `%lld`, expected %s", node->integer, base);
            render(d, node->start, node->end, message);
            free(message);
            return false;
        }
        out->integer = node->integer;
        return true;
    }
    if (strcmp(base, "bool") == 0) {
        if (node->kind != T_BOOLEAN) {
            return type_error(d, node, "a boolean");
        }
        out->boolean = node->boolean;
        return true;
    }
    if (strcmp(base, "string") == 0 || strcmp(base, "path") == 0) {
        return node->kind == T_STRING ? true : type_error(d, node, strcmp(base, "path") == 0 ? "path string" : "a string");
    }
    if (strcmp(base, "map") == 0) {
        return node->kind == T_TABLE ? true : type_error(d, node, "a map");
    }
    if (strcmp(base, "strings") == 0) {
        if (node->kind != T_ARRAY) {
            return type_error(d, node, "a sequence");
        }
        for (size_t i = 0; i < node->item_count; i++) {
            if (node->items[i]->kind != T_STRING) {
                return type_error(d, node->items[i], "a string");
            }
        }
        return true;
    }
    d->fallback = true; /* extension profiles */
    return false;
}

static char *expected_fields(const cnd_field *fields)
{
    size_t count = 0;
    while (fields[count].name != NULL) {
        count++;
    }
    cn_buf out = {0};
    if (count == 1) {
        cn_printf(&out, "expected `%s`", fields[0].name);
    } else if (count == 2) {
        cn_printf(&out, "expected `%s` or `%s`", fields[0].name, fields[1].name);
    } else {
        cn_puts(&out, "expected one of ");
        for (size_t i = 0; i < count; i++) {
            cn_printf(&out, "%s`%s`", i == 0 ? "" : ", ", fields[i].name);
        }
    }
    return out.data;
}

/* Ecosystem::decodeStruct into values[] (one per field) */
static bool decode_struct(decoder *d, const tnode *node, const cnd_field *fields, const char *expected, field_value *values)
{
    if (node->kind != T_TABLE) {
        return type_error(d, node, expected);
    }
    size_t field_count = 0;
    while (fields[field_count].name != NULL) {
        values[field_count].present = false;
        values[field_count].node = NULL;
        field_count++;
    }
    for (size_t i = 0; i < node->count; i++) {
        size_t f = 0;
        while (f < field_count && strcmp(fields[f].name, node->keys[i]) != 0) {
            f++;
        }
        if (f == field_count) {
            char *list = expected_fields(fields);
            char *message = cn_strdup_printf("unknown field `%s`, %s", node->keys[i], list);
            render(d, node->key_start[i], node->key_end[i], message);
            free(list);
            free(message);
            return false;
        }
        if (!decode_value(d, node->values[i], fields[f].type, &values[f])) {
            return false;
        }
    }
    for (size_t f = 0; f < field_count; f++) {
        if (values[f].present) {
            continue;
        }
        if (!fields[f].has_default && fields[f].type[0] != '?') {
            char *message = cn_strdup_printf("missing field `%s`", fields[f].name);
            render(d, node->start, node->end, message);
            free(message);
            return false;
        }
        values[f].integer = fields[f].value;
        values[f].boolean = fields[f].value != 0;
    }
    return true;
}

static const cnd_field config_fields[] = {
    {"schema_version", "u8", 0, 0, NULL},
    {"applications", "map", 0, 0, NULL},
    {NULL, NULL, 0, 0, NULL},
};

/* ---- application fields --------------------------------------------------- */

static int field_index(const char *name)
{
    for (int i = 0; cnd_application_fields[i].name != NULL; i++) {
        if (strcmp(cnd_application_fields[i].name, name) == 0) {
            return i;
        }
    }
    return -1;
}

typedef struct {
    const char *name;
    field_value values[32];
} application;

static const field_value *app_field(const application *app, const char *name)
{
    int index = field_index(name);
    return index < 0 ? NULL : &app->values[index];
}

static long long app_int(const application *app, const char *name)
{
    return app_field(app, name)->integer;
}

static bool app_set(const application *app, const char *name)
{
    return app_field(app, name)->present;
}

/* ?u64 value or -1 when absent */
static long long app_optional(const application *app, const char *name)
{
    const field_value *value = app_field(app, name);
    return value->present ? value->integer : -1;
}

static const char *app_string(const application *app, const char *name, const char *fallback)
{
    const field_value *value = app_field(app, name);
    return value->present ? value->node->string : fallback;
}

static int command_error(const char *format, ...) __attribute__((format(printf, 1, 2)));
static int command_error(const char *format, ...)
{
    char message[8192];
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(message, sizeof message, format, arguments);
    va_end(arguments);
    return cn_fail_message(CN_E_COMMAND, message, strlen(message));
}

static bool beneath(const char *path, const char *root)
{
    size_t length = strlen(root);
    while (length > 0 && root[length - 1] == '/') {
        length--;
    }
    return strcmp(path, root) == 0 || (strncmp(path, root, length) == 0 && path[length] == '/');
}

/* realpath() of "<root>/<relative>" or an absolute path: 1, 0 (false) or CN_FALLBACK */
static int resolve_under(const char *root, const char *path, char *joined, char *resolved)
{
    if (path[0] == '/') {
        snprintf(joined, 4096, "%s", path);
    } else if (strcmp(path, ".") == 0) {
        snprintf(joined, 4096, "%s/.", root);
        return cn_realpath(root, resolved) ? 1 : 0;
    } else {
        snprintf(joined, 4096, "%s/%s", root, path);
    }
    if (!cn_plain_path(joined)) {
        return CN_FALLBACK;
    }
    return cn_realpath(joined, resolved) ? 1 : 0;
}

static bool valid_extension(const char *value)
{
    size_t length = strlen(value);
    size_t valid = 0;
    while (valid < length && bare(value[valid])) {
        valid++;
    }
    /* preg `$` also matches before one final newline */
    bool shape = valid > 0 && (valid == length || (valid == length - 1 && value[valid] == '\n'));
    return length > 0 && length <= 64 && shape;
}

/* Ecosystem::validateApplication and the plan action; the action code, an
 * error exit status through *status, or CN_FALLBACK. */
static int plan_application(const char *root, const application *app, const char *base, int *status)
{
    *status = -1;
    const char *name = app->name;
    size_t name_length = strlen(name);
    if (name_length == 0 || name_length > 64) {
        *status = command_error("application name must contain 1-64 ASCII letters, digits, '.', '-' or '_'");
        return 0;
    }
    cn_buf quoted_buffer = {0};
    jn_encode_string(&quoted_buffer, name, name_length);
    const char *quoted = quoted_buffer.data;
    long long kind = app_int(app, "kind_code");
    if (kind != 1 && kind != 2) {
        *status = command_error("application %s kind_code must be 1 or 2", quoted);
        return 0;
    }
    long long workers = app_int(app, "workers");
    if (workers == 0 || workers > 256) {
        *status = command_error("application %s workers must be 1-256", quoted);
        return 0;
    }
    long long memory_warning = app_optional(app, "memory_warning_bytes");
    long long task_warning = app_optional(app, "task_warning_count");
    long long memory_max = app_optional(app, "memory_max_bytes");
    long long task_max = app_optional(app, "task_max_count");
    if (memory_warning == 0 || task_warning == 0 || memory_max == 0 || task_max == 0) {
        *status = command_error("application %s resource thresholds must be positive", quoted);
        return 0;
    }
    if ((memory_warning >= 0 && memory_max >= 0 && memory_warning > memory_max) || (task_warning >= 0 && task_max >= 0 && task_warning > task_max)) {
        *status = command_error("application %s warning cannot exceed its hard limit", quoted);
        return 0;
    }
    long long delay = app_int(app, "restart_delay_millis");
    long long backoff = app_int(app, "restart_backoff_max_millis");
    long long restarts = app_int(app, "max_unstable_restarts");
    long long uptime = app_int(app, "min_uptime_millis");
    if (delay < 10 || delay > 60000) {
        *status = command_error("restart delay must be 10-60000 milliseconds");
        return 0;
    }
    if (backoff < delay || backoff > 300000) {
        *status = command_error("restart backoff maximum must be at least the delay and at most 300000 milliseconds");
        return 0;
    }
    if (restarts < 1 || restarts > 100) {
        *status = command_error("maximum unstable restarts must be 1-100");
        return 0;
    }
    if (uptime < 1000 || uptime > 3600000) {
        *status = command_error("minimum stable uptime must be 1000-3600000 milliseconds");
        return 0;
    }
    long long shutdown = app_int(app, "shutdown_timeout_millis");
    if (shutdown < CND_MIN_SHUTDOWN_TIMEOUT_MILLIS || shutdown > CND_MAX_SHUTDOWN_TIMEOUT_MILLIS) {
        *status = command_error("shutdown timeout must be between %lld and %lld milliseconds", CND_MIN_SHUTDOWN_TIMEOUT_MILLIS, CND_MAX_SHUTDOWN_TIMEOUT_MILLIS);
        return 0;
    }
    bool health_url = app_set(app, "health_check_url");
    long long start_period = app_int(app, "health_check_start_period_millis");
    if (start_period > CND_MAX_HEALTH_START_PERIOD_MILLIS) {
        *status = command_error("health check start period must be 0-%lld milliseconds", CND_MAX_HEALTH_START_PERIOD_MILLIS);
        return 0;
    }
    if (start_period > 0 && !health_url) {
        *status = command_error("health check start period requires a health check URL");
        return 0;
    }
    if (app_set(app, "env_file")) {
        return CN_FALLBACK;
    }
    long long interval = app_int(app, "health_check_interval_millis");
    long long timeout = app_int(app, "health_check_timeout_millis");
    long long threshold = app_int(app, "health_check_failure_threshold");
    if (interval < 250 || interval > 3600000) {
        *status = command_error("health check interval must be 250-3600000 milliseconds");
        return 0;
    }
    if (timeout < 50 || timeout > 5000 || timeout >= interval) {
        *status = command_error("health check timeout must be 50-5000 milliseconds and less than the interval");
        return 0;
    }
    if (threshold < 1 || threshold > 100) {
        *status = command_error("health check failure threshold must be 1-100");
        return 0;
    }
    if (health_url) {
        return CN_FALLBACK;
    }
    if (kind == CND_KIND_LARAVEL_OCTANE && app_set(app, "script")) {
        *status = command_error("Laravel application %s cannot set script", quoted);
        return 0;
    }
    /* target(): scopedCwd, then the script */
    const char *cwd = app_string(app, "cwd", ".");
    const char *script = kind == CND_KIND_LARAVEL_OCTANE ? "artisan" : app_string(app, "script", "index.php");
    if (app_set(app, "cwd") && strlen(cwd) != app_field(app, "cwd")->node->length) {
        return CN_FALLBACK; /* NUL in the path */
    }
    if (app_set(app, "script") && strlen(script) != app_field(app, "script")->node->length) {
        return CN_FALLBACK;
    }
    char joined[4096];
    char scoped[4096];
    int found = resolve_under(root, cwd, joined, scoped);
    if (found == CN_FALLBACK) {
        return CN_FALLBACK;
    }
    if (found == 0) {
        *status = command_error("cannot resolve service cwd: No such file or directory (os error 2)");
        return 0;
    }
    if (!beneath(scoped, root)) {
        *status = command_error("service cwd must stay beneath the pam.toml directory");
        return 0;
    }
    char target_path[4096];
    char target[4096];
    found = resolve_under(scoped, script, target_path, target);
    if (found == CN_FALLBACK || strcmp(script, ".") == 0) {
        return CN_FALLBACK;
    }
    if (found == 0) {
        *status = command_error("application %s cannot resolve target %s: No such file or directory (os error 2)", quoted, target_path);
        return 0;
    }
    if (!beneath(target, root) || !cn_is_file(target)) {
        *status = command_error("application %s target must be a regular file beneath %s", quoted, root);
        return 0;
    }
    const field_value *arguments = app_field(app, "arguments");
    for (size_t i = 0; arguments->present && i < arguments->node->item_count; i++) {
        const tnode *item = arguments->node->items[i];
        if (memchr(item->string, '\0', item->length) || memchr(item->string, '\n', item->length) || memchr(item->string, '\r', item->length)) {
            *status = command_error("application %s contains invalid argument controls", quoted);
            return 0;
        }
    }
    const field_value *extensions = app_field(app, "php_extensions");
    if (extensions->present) {
        if (extensions->node->item_count > 64) {
            *status = command_error("application %s cannot select more than 64 PHP extensions", quoted);
            return 0;
        }
        for (size_t i = 0; i < extensions->node->item_count; i++) {
            const tnode *item = extensions->node->items[i];
            if (strlen(item->string) != item->length) {
                return CN_FALLBACK;
            }
            if (!valid_extension(item->string)) {
                *status = command_error("--php-extension requires a 1-64 character module name containing only letters, digits, '_' or '-'");
                return 0;
            }
        }
    }
    /* reconcile(): the record decides between created and the rest */
    if (!app_field(app, "autostart")->boolean) {
        return 5;
    }
    char record[4096];
    if ((size_t) snprintf(record, sizeof record, "%s/applications/%s.json", base, name) >= sizeof record) {
        return CN_FALLBACK;
    }
    struct stat info;
    if (stat(record, &info) == 0 || errno != ENOENT) {
        return CN_FALLBACK; /* an existing record: PHP compares it */
    }
    return 1;
}

static int application_order(const void *a, const void *b)
{
    return strcmp(((const application *) a)->name, ((const application *) b)->name);
}

/* plan (apply = false) / apply (apply = true; only its errors before any
 * state change are native). */
static int reconcile(char **arguments, int count, bool apply)
{
    const char *command = apply ? "apply" : "plan";
    const char *path = NULL;
    bool json = false;
    for (int i = 0; i < count; i++) {
        if (strcmp(arguments[i], "--json") == 0) {
            json = true;
        } else if (arguments[i][0] == '-' || path != NULL) {
            return command_error("%s accepts a pam.toml path and optional --json", command);
        } else {
            path = arguments[i];
        }
    }
    if (path == NULL) {
        path = "pam.toml";
    }
    if (!cn_plain_path(path)) {
        return CN_FALLBACK;
    }
    /* load() */
    if (cn_is_link(path)) {
        return command_error("refusing symlink ecosystem configuration %s", path);
    }
    char resolved[4096];
    if (!cn_realpath(path, resolved)) {
        return command_error("cannot resolve %s: No such file or directory (os error 2)", path);
    }
    struct stat info;
    if (stat(resolved, &info) != 0 || !S_ISREG(info.st_mode) || info.st_size > 1048576) {
        return command_error("invalid ecosystem configuration %s", resolved);
    }
    size_t length;
    char *text = cn_read_file(resolved, &length, SIZE_MAX / 2);
    if (text == NULL) {
        return CN_FALLBACK;
    }
    if (!cn_utf8_valid(text, length)) {
        return command_error("cannot read %s: stream did not contain valid UTF-8", resolved);
    }
    tnode *document = toml_parse(text, length);
    if (document == NULL) {
        return CN_FALLBACK;
    }
    decoder d = {text, length, NULL, false};
    field_value config[2];
    if (!decode_struct(&d, document, config_fields, "", config)) {
        return d.fallback || d.error == NULL ? CN_FALLBACK : cn_fail_message(CN_E_COMMAND, d.error, strlen(d.error));
    }
    const tnode *table = config[1].node;
    size_t total = table->count;
    application *apps = calloc(total == 0 ? 1 : total, sizeof *apps);
    if (apps == NULL) {
        return CN_FALLBACK;
    }
    for (size_t i = 0; i < total; i++) {
        apps[i].name = table->keys[i];
        if (!decode_struct(&d, table->values[i], cnd_application_fields, "struct EcosystemApplication", apps[i].values)) {
            return d.fallback || d.error == NULL ? CN_FALLBACK : cn_fail_message(CN_E_COMMAND, d.error, strlen(d.error));
        }
    }
    if (config[0].integer != 1 || total == 0 || total > (size_t) CND_MAX_APPLICATIONS) {
        return command_error("pam.toml requires schema_version = 1 and 1-1024 applications");
    }
    if (apply || json) {
        return CN_FALLBACK; /* apply changes state; --json needs the hashes */
    }
    qsort(apps, total, sizeof *apps, application_order);
    /* Paths::locate() */
    char base[4096];
    const char *state = getenv("PAM_MANAGER_STATE_DIR");
    if (state != NULL && state[0] != '\0') {
        snprintf(base, sizeof base, "%s", state);
    } else {
        const char *xdg = getenv("XDG_STATE_HOME");
        const char *home = getenv("HOME");
        if (xdg != NULL && xdg[0] != '\0') {
            snprintf(base, sizeof base, "%s/pam", xdg);
        } else if (home != NULL && home[0] != '\0') {
            snprintf(base, sizeof base, "%s/.local/state/pam", home);
        } else {
            return command_error("cannot locate PAM state; set XDG_STATE_HOME");
        }
    }
    char root[4096];
    snprintf(root, sizeof root, "%s", resolved);
    char *slash = strrchr(root, '/');
    if (slash == root) {
        root[1] = '\0';
    } else if (slash != NULL) {
        *slash = '\0';
    }
    int *actions = calloc(total, sizeof *actions);
    if (actions == NULL) {
        return CN_FALLBACK;
    }
    for (size_t i = 0; i < total; i++) {
        int status;
        int action = plan_application(root, &apps[i], base, &status);
        if (action == CN_FALLBACK) {
            return CN_FALLBACK;
        }
        if (action == 0) {
            return status;
        }
        actions[i] = action;
    }
    cn_printf(&cn_out, "Planned %zu applications from %s\n", total, path);
    for (size_t i = 0; i < total; i++) {
        cn_printf(&cn_out, "%s\taction %d\n", apps[i].name, actions[i]);
    }
    return 0;
}

int cn_cmd_plan(char **arguments, int count)
{
    return reconcile(arguments, count, false);
}

int cn_cmd_apply(char **arguments, int count)
{
    return reconcile(arguments, count, true);
}
