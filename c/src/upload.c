/*
 * Streaming multipart/form-data uploads (port of src/upload.rs). See upload.h.
 *
 * Memory per upload is bounded: the parser keeps at most one part-header
 * block (16 KiB) plus one input slice, file data is staged in 64 KiB slices,
 * and only form field values (bounded by post_max_size, like PHP) are held.
 * File data is written with write(2) on the loop thread: it lands in the page
 * cache, the same cost as the socket read that produced it.
 */
#define _GNU_SOURCE
#include "upload.h"

#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/random.h>
#include <sys/stat.h>
#include <unistd.h>

#include "jsondom.h"
#include "../../native/pam.h"

#define UPLOAD_ERR_OK 0
#define UPLOAD_ERR_INI_SIZE 1
#define UPLOAD_ERR_FORM_SIZE 2
#define UPLOAD_ERR_PARTIAL 3
#define UPLOAD_ERR_NO_FILE 4
#define UPLOAD_ERR_CANT_WRITE 7

#define MAX_PART_HEADER_BYTES (16u * 1024u)
#define DISCARD_LIMIT_BYTES (64ull * 1024ull * 1024ull)
#define WRITE_SLICE_BYTES (64u * 1024u)
#define FEED_SLICE_BYTES (16u * 1024u)
#define TEMPORARY_PREFIX "php-pam-"

static pamc_upload_limits limits = {
    .enabled = true,
    .max_file_bytes = 2u * 1024u * 1024u,
    .max_post_bytes = 8u * 1024u * 1024u,
    .max_files = 20,
    .max_parts = 1020,
    .directory = "",
};
static size_t live_uploads;

/* ---- small growable buffer ---- */

typedef struct ubuf {
    char *data;
    size_t length, capacity;
} ubuf;

static bool ubuf_put(ubuf *b, const void *bytes, size_t length)
{
    if (b->length + length > b->capacity) {
        size_t next = b->capacity < 256 ? 256 : b->capacity;
        while (next < b->length + length) {
            next *= 2;
        }
        char *grown = realloc(b->data, next);
        if (grown == NULL) {
            return false;
        }
        b->data = grown;
        b->capacity = next;
    }
    if (length > 0) {
        memcpy(b->data + b->length, bytes, length);
    }
    b->length += length;
    return true;
}

static void ubuf_free(ubuf *b)
{
    free(b->data);
    *b = (ubuf) {0};
}

static void ubuf_consume(ubuf *b, size_t count)
{
    if (count >= b->length) {
        b->length = 0;
        return;
    }
    memmove(b->data, b->data + count, b->length - count);
    b->length -= count;
}

/* ---- configuration ---- */

static const char *system_temp_dir(void)
{
    const char *directory = getenv("TMPDIR");
    return directory != NULL && directory[0] != '\0' ? directory : "/tmp";
}

static const char *upload_directory(void) { return limits.directory[0] != '\0' ? limits.directory : system_temp_dir(); }

void pamc_upload_set_limits(const pamc_upload_limits *next) { limits = *next; }
const pamc_upload_limits *pamc_upload_get_limits(void) { return &limits; }

void pamc_upload_configure(const char *config_json, size_t length)
{
    jdoc doc;
    if (config_json == NULL || !jdoc_parse(&doc, config_json, length)) {
        return;
    }
    const jnode *uploads = jobj_get(doc.root, "uploads");
    if (uploads != NULL && uploads->type == J_OBJECT) {
        const jnode *node = jobj_get(uploads, "enabled");
        if (node != NULL) {
            limits.enabled = node->type == J_TRUE;
        }
        int64_t value;
        if ((value = jnode_int(jobj_get(uploads, "maxFileBytes"), -1)) >= 0) {
            limits.max_file_bytes = (uint64_t) value;
        }
        if ((value = jnode_int(jobj_get(uploads, "maxPostBytes"), -1)) >= 0) {
            limits.max_post_bytes = (uint64_t) value;
        }
        if ((value = jnode_int(jobj_get(uploads, "maxFiles"), -1)) >= 0) {
            limits.max_files = (size_t) value;
        }
        if ((value = jnode_int(jobj_get(uploads, "maxParts"), -1)) >= 0) {
            limits.max_parts = (size_t) value;
        }
        node = jobj_get(uploads, "temporaryDirectory");
        if (node != NULL && node->type == J_STRING && node->length < sizeof limits.directory) {
            memcpy(limits.directory, node->string, node->length + 1);
        }
    }
    jdoc_free(&doc);
}

/* ---- request classification ---- */

static const pamc_header_view *find_header(const pamc_request_input *head, const char *name)
{
    size_t length = strlen(name);
    for (size_t i = 0; i < head->header_count; i++) {
        if (head->headers[i].name_length == length && strncasecmp(head->headers[i].name, name, length) == 0) {
            return &head->headers[i];
        }
    }
    return NULL;
}

static bool is_multipart(const char *value, size_t length)
{
    while (length > 0 && (*value == ' ' || *value == '\t')) {
        value++;
        length--;
    }
    return length >= 19 && strncasecmp(value, "multipart/form-data", 19) == 0;
}

bool pamc_upload_applies(const pamc_request_input *head)
{
    if (head->method_length != 4 || memcmp(head->method, "POST", 4) != 0) {
        return false;
    }
    const pamc_header_view *type = find_header(head, "content-type");
    return type != NULL && is_multipart(type->value, type->value_length);
}

/* ---- upload state ---- */

typedef struct file_entry {
    char *field, *name, *full_path, *media_type;
    char *tmp_name; /* NULL: no file on disk */
    int error;
    uint64_t size;
    bool registered;
} file_entry;

typedef enum sink_kind { SINK_DISCARD, SINK_FIELD, SINK_FILE } sink_kind;

typedef enum parse_state { P_PREAMBLE, P_AFTER_DELIMITER, P_HEADERS, P_BODY, P_EPILOGUE } parse_state;

typedef enum framing { F_NONE, F_LENGTH, F_CHUNKED } framing;

typedef enum chunk_state { CH_SIZE, CH_DATA, CH_DATA_CR, CH_DATA_LF, CH_TRAILER, CH_DONE } chunk_state;

struct pamc_upload {
    /* the request head, copied */
    char *head_block;
    pamc_header_view *headers;
    pamc_request_input input;
    /* framing */
    framing framing;
    uint64_t remaining;
    chunk_state chunk;
    char line[80];
    size_t line_length;
    size_t trailer_bytes;
    bool ended;
    /* parsing */
    bool discarding;
    uint64_t discarded;
    bool truncated_body;
    char *delimiter;
    size_t delimiter_length;
    parse_state state;
    ubuf pending; /* unparsed bytes */
    sink_kind sink;
    char *sink_name;   /* SINK_FIELD */
    ubuf sink_value;   /* SINK_FIELD */
    size_t sink_index; /* SINK_FILE */
    int sink_fd;
    ubuf sink_data;
    uint64_t sink_size, sink_limit;
    int sink_limit_error;
    bool sink_has_limit;
    ubuf fields;
    bool has_form_max;
    uint64_t form_max;
    bool skip_files; /* a file part was skipped for its name: PHP skips the rest */
    size_t parts;
    file_entry *files;
    size_t file_count, file_capacity;
    uint64_t received;
    bool post_limit_exceeded;
    /* outcome */
    int error_status;
    const char *error_message;
    char *json;
};

static char *lossy_utf8(const char *bytes, size_t length)
{
    ubuf out = {0};
    size_t i = 0;
    const unsigned char *s = (const unsigned char *) bytes;
    while (i < length) {
        unsigned char c = s[i];
        size_t extra = c < 0x80 ? 0 : (c & 0xe0) == 0xc0 ? 1 : (c & 0xf0) == 0xe0 ? 2 : (c & 0xf8) == 0xf0 ? 3 : 9;
        bool ok = extra != 9 && i + extra < length + (extra == 0);
        uint32_t cp = extra == 0 ? c : extra == 1 ? (c & 0x1fu) : extra == 2 ? (c & 0x0fu) : (c & 0x07u);
        for (size_t k = 1; ok && k <= extra; k++) {
            ok = i + k < length && (s[i + k] & 0xc0) == 0x80;
            if (ok) {
                cp = (cp << 6) | (s[i + k] & 0x3fu);
            }
        }
        if (ok && ((extra == 1 && cp < 0x80) || (extra == 2 && cp < 0x800) || (extra == 3 && (cp < 0x10000 || cp > 0x10ffff))
                   || (cp >= 0xd800 && cp <= 0xdfff))) {
            ok = false;
        }
        if (ok) {
            ubuf_put(&out, s + i, extra + 1);
            i += extra + 1;
        } else {
            ubuf_put(&out, "\xef\xbf\xbd", 3);
            i++;
        }
    }
    ubuf_put(&out, "", 1);
    return out.data;
}

static void set_error(pamc_upload *u, int status, const char *message)
{
    if (u->error_status == 0) {
        u->error_status = status;
        u->error_message = message;
    }
}

pamc_upload *pamc_upload_begin(const pamc_request_input *head, bool has_length, uint64_t content_length, bool chunked)
{
    pamc_upload *u = calloc(1, sizeof *u);
    if (u == NULL) {
        return NULL;
    }
    u->sink_fd = -1;
    /* copy method, target and headers into one block */
    size_t total = head->method_length + head->target_length + 2;
    for (size_t i = 0; i < head->header_count; i++) {
        total += head->headers[i].name_length + head->headers[i].value_length + 2;
    }
    u->head_block = malloc(total);
    u->headers = calloc(head->header_count > 0 ? head->header_count : 1, sizeof *u->headers);
    if (u->head_block == NULL || u->headers == NULL) {
        free(u->head_block);
        free(u->headers);
        free(u);
        return NULL;
    }
    char *at = u->head_block;
#define COPY(src, len)                                                                                                 \
    ({                                                                                                                 \
        char *copy_at = at;                                                                                            \
        memcpy(at, (src), (len));                                                                                      \
        at[(len)] = '\0';                                                                                              \
        at += (len) + 1;                                                                                               \
        copy_at;                                                                                                       \
    })
    u->input = *head;
    u->input.method = COPY(head->method, head->method_length);
    u->input.target = COPY(head->target, head->target_length);
    for (size_t i = 0; i < head->header_count; i++) {
        const pamc_header_view *h = &head->headers[i];
        u->headers[i].name = COPY(h->name, h->name_length);
        u->headers[i].name_length = h->name_length;
        u->headers[i].value = COPY(h->value, h->value_length);
        u->headers[i].value_length = h->value_length;
    }
#undef COPY
    u->input.headers = u->headers;
    u->input.body = "";
    u->input.body_length = 0;
    u->input.multipart_json = NULL;
    u->input.multipart_json_length = 0;

    u->framing = chunked ? F_CHUNKED : has_length ? F_LENGTH : F_NONE;
    u->remaining = content_length;
    u->ended = u->framing == F_NONE || (u->framing == F_LENGTH && content_length == 0);
    live_uploads++;

    if (limits.max_post_bytes > 0 && has_length && content_length > limits.max_post_bytes) {
        /* PHP does not parse a body over post_max_size; the application decides (Laravel: 413) */
        u->post_limit_exceeded = true;
        u->discarding = true;
        return u;
    }
    /* boundary parameter */
    const pamc_header_view *type = find_header(&u->input, "content-type");
    const char *value = type->value, *end = type->value + type->value_length;
    const char *semicolon = memchr(value, ';', (size_t) (end - value));
    while (semicolon != NULL && u->delimiter == NULL) {
        const char *parameter = semicolon + 1;
        const char *next = memchr(parameter, ';', (size_t) (end - parameter));
        const char *parameter_end = next != NULL ? next : end;
        const char *equals = memchr(parameter, '=', (size_t) (parameter_end - parameter));
        if (equals != NULL) {
            const char *name = parameter, *name_end = equals;
            while (name < name_end && (*name == ' ' || *name == '\t')) {
                name++;
            }
            while (name_end > name && (name_end[-1] == ' ' || name_end[-1] == '\t')) {
                name_end--;
            }
            if (name_end - name == 8 && strncasecmp(name, "boundary", 8) == 0) {
                const char *v = equals + 1, *v_end = parameter_end;
                while (v < v_end && (*v == ' ' || *v == '\t')) {
                    v++;
                }
                while (v_end > v && (v_end[-1] == ' ' || v_end[-1] == '\t')) {
                    v_end--;
                }
                if (v_end - v >= 2 && *v == '"' && v_end[-1] == '"') {
                    v++;
                    v_end--;
                }
                size_t boundary_length = (size_t) (v_end - v);
                if (boundary_length == 0 || boundary_length > 200) {
                    break; /* invalid: parse nothing */
                }
                u->delimiter = malloc(boundary_length + 5);
                if (u->delimiter == NULL) {
                    pamc_upload_end(u);
                    return NULL;
                }
                memcpy(u->delimiter, "\r\n--", 4);
                memcpy(u->delimiter + 4, v, boundary_length);
                u->delimiter_length = boundary_length + 4;
                break;
            }
        }
        semicolon = next;
    }
    if (u->delimiter == NULL) {
        u->discarding = true; /* PHP warns about the missing boundary and parses nothing */
        return u;
    }
    /* the leading CRLF lets the first delimiter match like every other one */
    if (!ubuf_put(&u->pending, "\r\n", 2)) {
        pamc_upload_end(u);
        return NULL;
    }
    u->state = P_PREAMBLE;
    return u;
}

/* ---- temporary files ---- */

static const char *pid_namespace(void)
{
    static char namespace_id[32];
    if (namespace_id[0] == '\0') {
        char link[64];
        ssize_t n = readlink("/proc/self/ns/pid", link, sizeof link - 1);
        size_t used = 0;
        for (ssize_t i = 0; n > 0 && i < n && used + 1 < sizeof namespace_id; i++) {
            if (link[i] >= '0' && link[i] <= '9') {
                namespace_id[used++] = link[i];
            }
        }
        if (used == 0) {
            namespace_id[used++] = '0';
        }
        namespace_id[used] = '\0';
    }
    return namespace_id;
}

static int create_temporary(char **path_out)
{
    static const char alphabet[] = "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789";
    const char *directory = upload_directory();
    for (int attempt = 0; attempt < 16; attempt++) {
        unsigned char random[8];
        if (getrandom(random, sizeof random, 0) != (ssize_t) sizeof random) {
            return -1;
        }
        char suffix[9];
        for (int i = 0; i < 8; i++) {
            suffix[i] = alphabet[random[i] % (sizeof alphabet - 1)];
        }
        suffix[8] = '\0';
        char *path = NULL;
        if (asprintf(&path, "%s%s" TEMPORARY_PREFIX "%s-%d-%s", directory,
                     directory[strlen(directory) - 1] == '/' ? "" : "/", pid_namespace(), (int) getpid(), suffix)
            < 0) {
            errno = ENOMEM;
            return -1;
        }
        int fd = open(path, O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
        if (fd >= 0) {
            *path_out = path;
            return fd;
        }
        free(path);
        if (errno != EEXIST) {
            return -1;
        }
    }
    errno = EEXIST;
    return -1;
}

static size_t sweep_directory(const char *directory, bool own)
{
    DIR *dir = opendir(directory);
    if (dir == NULL) {
        return 0;
    }
    char prefix[64];
    int prefix_length = snprintf(prefix, sizeof prefix, TEMPORARY_PREFIX "%s-", pid_namespace());
    pid_t self = getpid();
    size_t removed = 0;
    struct dirent *entry;
    while ((entry = readdir(dir)) != NULL) {
        if (strncmp(entry->d_name, prefix, (size_t) prefix_length) != 0) {
            continue;
        }
        char *end = NULL;
        long pid = strtol(entry->d_name + prefix_length, &end, 10);
        if (end == NULL || *end != '-' || pid <= 0) {
            continue;
        }
        bool remove;
        if (own) {
            remove = pid == self;
        } else {
            remove = pid != self && kill((pid_t) pid, 0) != 0 && errno == ESRCH;
        }
        if (remove && unlinkat(dirfd(dir), entry->d_name, 0) == 0) {
            removed++;
        }
    }
    closedir(dir);
    return removed;
}

static size_t sweep(bool own)
{
    const char *directory = upload_directory();
    size_t removed = sweep_directory(directory, own);
    const char *system = system_temp_dir();
    if (strcmp(system, directory) != 0) {
        removed += sweep_directory(system, own);
    }
    return removed;
}

size_t pamc_upload_sweep_orphans(void) { return sweep(false); }
size_t pamc_upload_sweep_own(void) { return sweep(true); }
size_t pamc_upload_live(void) { return live_uploads; }

/* ---- parts ---- */

static file_entry *push_file(pamc_upload *u, char *field, char *name, char *full_path, char *media_type, char *tmp_name,
                             int error)
{
    if (u->file_count == u->file_capacity) {
        size_t next = u->file_capacity == 0 ? 4 : u->file_capacity * 2;
        file_entry *grown = realloc(u->files, next * sizeof *grown);
        if (grown == NULL) {
            free(field);
            free(name);
            free(full_path);
            free(media_type);
            if (tmp_name != NULL) {
                unlink(tmp_name);
                free(tmp_name);
            }
            set_error(u, 503, "server is out of memory");
            return NULL;
        }
        u->files = grown;
        u->file_capacity = next;
    }
    file_entry *entry = &u->files[u->file_count++];
    *entry = (file_entry) {field, name, full_path, media_type, tmp_name, error, 0, false};
    return entry;
}

typedef struct parameter {
    char *name;
    char *value;
} parameter;

static void trim(const char **start, const char **end)
{
    while (*start < *end && (**start == ' ' || **start == '\t' || **start == '\r' || **start == '\n')) {
        (*start)++;
    }
    while (*end > *start && ((*end)[-1] == ' ' || (*end)[-1] == '\t' || (*end)[-1] == '\r' || (*end)[-1] == '\n')) {
        (*end)--;
    }
}

/* Content-Disposition parameters, with quoted strings and backslash escapes handled like PHP. */
static size_t disposition_parameters(const char *value, parameter *out, size_t max)
{
    size_t count = 0;
    const char *rest = strchr(value, ';');
    if (rest == NULL) {
        return 0;
    }
    rest++;
    const char *end = value + strlen(value);
    while (count < max) {
        while (rest < end && (*rest == ' ' || *rest == '\t' || *rest == ';')) {
            rest++;
        }
        if (rest >= end) {
            break;
        }
        const char *equals = memchr(rest, '=', (size_t) (end - rest));
        if (equals == NULL) {
            break;
        }
        const char *name_start = rest, *name_end = equals;
        trim(&name_start, &name_end);
        char *name = strndup(name_start, (size_t) (name_end - name_start));
        if (name == NULL) {
            break;
        }
        for (char *p = name; *p; p++) {
            if (*p >= 'A' && *p <= 'Z') {
                *p = (char) (*p + 32);
            }
        }
        rest = equals + 1;
        while (rest < end && (*rest == ' ' || *rest == '\t' || *rest == '\r' || *rest == '\n')) {
            rest++;
        }
        char *parsed;
        if (rest < end && *rest == '"') {
            const char *quoted = rest + 1;
            ubuf unescaped = {0};
            const char *p = quoted, *stop = end;
            while (p < end) {
                if (*p == '\\') {
                    if (p + 1 < end && (p[1] == '"' || p[1] == '\\')) {
                        ubuf_put(&unescaped, p + 1, 1);
                        p += 2;
                    } else {
                        ubuf_put(&unescaped, "\\", 1);
                        p++;
                    }
                } else if (*p == '"') {
                    stop = p + 1;
                    break;
                } else {
                    ubuf_put(&unescaped, p, 1);
                    p++;
                }
            }
            ubuf_put(&unescaped, "", 1);
            parsed = unescaped.data;
            rest = stop;
        } else {
            const char *semicolon = memchr(rest, ';', (size_t) (end - rest));
            const char *value_end = semicolon != NULL ? semicolon : end;
            const char *value_start = rest;
            trim(&value_start, &value_end);
            parsed = strndup(value_start, (size_t) (value_end - value_start));
            rest = semicolon != NULL ? semicolon : end;
        }
        if (parsed == NULL) {
            free(name);
            break;
        }
        out[count++] = (parameter) {name, parsed};
    }
    return count;
}

static const char *parameter_value(const parameter *list, size_t count, const char *name)
{
    for (size_t i = 0; i < count; i++) {
        if (strcmp(list[i].name, name) == 0) {
            return list[i].value;
        }
    }
    return NULL;
}

/* PHP's rfc1867 handler skips a file part whose name it will not repair
 * ("never repair potential malicious user input"): brackets that do not
 * balance, or anything but "[" after a "]". It skips it before the upload
 * is stored or counted against max_file_uploads, and its skip_upload flag
 * stays set, so every later file part of the body is skipped too. */
static bool file_field_name_is_well_formed(const char *name)
{
    long depth = 0;
    for (const char *p = name; *p; p++) {
        if (*p == '[') {
            depth++;
        } else if (*p == ']') {
            depth--;
            if (p[1] != '\0' && p[1] != '[') {
                return false;
            }
        }
        if (depth < 0) {
            return false;
        }
    }
    return depth == 0;
}

static void start_part(pamc_upload *u, const char *raw, size_t length)
{
    u->sink = SINK_DISCARD;
    char *headers = lossy_utf8(raw, length);
    if (headers == NULL) {
        set_error(u, 503, "server is out of memory");
        return;
    }
    char *disposition = NULL, *media_type = NULL;
    for (char *line = headers, *next; line != NULL && *line != '\0'; line = next) {
        next = strstr(line, "\r\n");
        if (next != NULL) {
            *next = '\0';
            next += 2;
        }
        char *colon = strchr(line, ':');
        if (colon == NULL) {
            continue;
        }
        const char *name = line, *name_end = colon;
        trim(&name, &name_end);
        const char *value = colon + 1, *value_end = colon + 1 + strlen(colon + 1);
        trim(&value, &value_end);
        if ((size_t) (name_end - name) == 19 && strncasecmp(name, "content-disposition", 19) == 0) {
            free(disposition);
            disposition = strndup(value, (size_t) (value_end - value));
        } else if ((size_t) (name_end - name) == 12 && strncasecmp(name, "content-type", 12) == 0) {
            /* PHP keeps the value up to the first ';', with only its leading spaces dropped */
            const char *type_start = colon + 1;
            while (*type_start != '\0' && strchr(" \t\n\r\v\f", *type_start) != NULL) {
                type_start++;
            }
            const char *type_end = strchr(type_start, ';');
            free(media_type);
            media_type = type_end != NULL ? strndup(type_start, (size_t) (type_end - type_start)) : strdup(type_start);
        }
    }
    free(headers);
    if (disposition == NULL) {
        free(media_type);
        return;
    }
    parameter list[16];
    size_t count = disposition_parameters(disposition, list, 16);
    free(disposition);
    const char *field = parameter_value(list, count, "name");
    const char *filename = parameter_value(list, count, "filename");
    if (field == NULL || field[0] == '\0') {
        goto done;
    }
    if (filename == NULL) {
        u->sink = SINK_FIELD;
        u->sink_name = strdup(field);
        u->sink_value.length = 0;
        if (u->sink_name == NULL) {
            set_error(u, 503, "server is out of memory");
        }
        goto done;
    }
    if (!limits.enabled) {
        goto done;
    }
    if (u->skip_files || !file_field_name_is_well_formed(field)) {
        u->skip_files = true;
        goto done;
    }
    const char *base = filename;
    for (const char *p = filename; *p; p++) {
        if (*p == '/' || *p == '\\') {
            base = p + 1;
        }
    }
    if (filename[0] == '\0') {
        /* a file input left empty */
        push_file(u, strdup(field), strdup(base), strdup(filename), strdup(media_type != NULL ? media_type : ""), NULL,
                  UPLOAD_ERR_NO_FILE);
        goto done;
    }
    size_t uploaded = 0;
    for (size_t i = 0; i < u->file_count; i++) {
        uploaded += u->files[i].error != UPLOAD_ERR_NO_FILE;
    }
    if (uploaded >= limits.max_files) {
        goto done; /* PHP skips files beyond max_file_uploads */
    }
    /* PHP checks upload_max_filesize first, then MAX_FILE_SIZE */
    u->sink_has_limit = false;
    if (limits.max_file_bytes > 0 && (!u->has_form_max || limits.max_file_bytes <= u->form_max)) {
        u->sink_has_limit = true;
        u->sink_limit = limits.max_file_bytes;
        u->sink_limit_error = UPLOAD_ERR_INI_SIZE;
    } else if (u->has_form_max) {
        u->sink_has_limit = true;
        u->sink_limit = u->form_max;
        u->sink_limit_error = UPLOAD_ERR_FORM_SIZE;
    }
    char *path = NULL;
    int fd = create_temporary(&path);
    if (fd < 0) {
        fprintf(stderr, "pam: cannot create a temporary upload file: %s\n", strerror(errno));
        push_file(u, strdup(field), strdup(base), strdup(filename), strdup(media_type != NULL ? media_type : ""), NULL,
                  UPLOAD_ERR_CANT_WRITE);
        goto done;
    }
    if (push_file(u, strdup(field), strdup(base), strdup(filename), strdup(media_type != NULL ? media_type : ""), path,
                  UPLOAD_ERR_OK)
        == NULL) {
        close(fd);
        goto done;
    }
    u->sink = SINK_FILE;
    u->sink_index = u->file_count - 1;
    u->sink_fd = fd;
    u->sink_size = 0;
    u->sink_data.length = 0;
done:
    for (size_t i = 0; i < count; i++) {
        free(list[i].name);
        free(list[i].value);
    }
    free(media_type);
    if (u->file_count > 0) {
        file_entry *last = &u->files[u->file_count - 1];
        if (last->field == NULL || last->name == NULL || last->full_path == NULL || last->media_type == NULL) {
            set_error(u, 503, "server is out of memory");
        }
    }
}

/* Stops storing a file part: deletes what was written and records `error`. */
static void cancel_file(pamc_upload *u, int error)
{
    if (u->sink_fd >= 0) {
        close(u->sink_fd);
        u->sink_fd = -1;
    }
    ubuf_free(&u->sink_data);
    file_entry *entry = &u->files[u->sink_index];
    if (entry->tmp_name != NULL) {
        unlink(entry->tmp_name);
        free(entry->tmp_name);
        entry->tmp_name = NULL;
    }
    entry->error = error;
    entry->size = 0;
}

static void flush_file(pamc_upload *u)
{
    size_t done = 0;
    while (done < u->sink_data.length) {
        ssize_t n = write(u->sink_fd, u->sink_data.data + done, u->sink_data.length - done);
        if (n < 0 && errno == EINTR) {
            continue;
        }
        if (n <= 0) {
            fprintf(stderr, "pam: cannot write an uploaded file: %s\n", strerror(n < 0 ? errno : EIO));
            cancel_file(u, UPLOAD_ERR_CANT_WRITE);
            return;
        }
        done += (size_t) n;
    }
    u->sink_data.length = 0;
}

static void write_part(pamc_upload *u, const char *data, size_t length)
{
    if (length == 0) {
        return;
    }
    if (u->sink == SINK_FIELD) {
        if (!ubuf_put(&u->sink_value, data, length)) {
            set_error(u, 503, "server is out of memory");
        }
        return;
    }
    if (u->sink != SINK_FILE || u->sink_fd < 0) {
        return;
    }
    u->sink_size += length;
    if (u->sink_has_limit && u->sink_size > u->sink_limit) {
        cancel_file(u, u->sink_limit_error);
        return;
    }
    if (!ubuf_put(&u->sink_data, data, length)) {
        cancel_file(u, UPLOAD_ERR_CANT_WRITE);
        return;
    }
    if (u->sink_data.length >= WRITE_SLICE_BYTES) {
        flush_file(u);
    }
}

/* rawurlencode(): everything but unreserved characters is escaped. */
static bool percent_encode(ubuf *out, const char *input, size_t length)
{
    static const char hex[] = "0123456789ABCDEF";
    for (size_t i = 0; i < length; i++) {
        unsigned char b = (unsigned char) input[i];
        bool plain = (b >= 'a' && b <= 'z') || (b >= 'A' && b <= 'Z') || (b >= '0' && b <= '9') || b == '-' || b == '_'
                  || b == '.' || b == '~';
        char escaped[3] = {'%', hex[b >> 4], hex[b & 15]};
        if (!(plain ? ubuf_put(out, &input[i], 1) : ubuf_put(out, escaped, 3))) {
            return false;
        }
    }
    return true;
}

static void finish_part(pamc_upload *u, bool truncated)
{
    sink_kind kind = u->sink;
    u->sink = SINK_DISCARD;
    if (kind == SINK_FIELD) {
        char *name = u->sink_name;
        u->sink_name = NULL;
        if (!truncated && name != NULL) {
            if (strcasecmp(name, "MAX_FILE_SIZE") == 0) {
                /* PHP reads it with strtoll(): leading digits count ("2x" is 2), 0 sets no limit, and a
                 * negative value refuses any file with data */
                const char *p = u->sink_value.data != NULL ? u->sink_value.data : "";
                const char *end = p + u->sink_value.length;
                while (p < end && *p != '\0' && strchr(" \t\n\v\f\r", *p) != NULL) {
                    p++;
                }
                bool negative = p < end && *p == '-';
                if (p < end && (*p == '-' || *p == '+')) {
                    p++;
                }
                uint64_t value = 0;
                for (; p < end && *p >= '0' && *p <= '9'; p++) {
                    value = value > (UINT64_MAX - 9) / 10 ? UINT64_MAX : value * 10 + (uint64_t) (*p - '0');
                }
                u->has_form_max = value != 0;
                u->form_max = negative ? 0 : value;
            }
            bool ok = (u->fields.length == 0 || ubuf_put(&u->fields, "&", 1)) && percent_encode(&u->fields, name, strlen(name))
                   && ubuf_put(&u->fields, "=", 1)
                   && percent_encode(&u->fields, u->sink_value.data != NULL ? u->sink_value.data : "", u->sink_value.length);
            if (!ok) {
                set_error(u, 503, "server is out of memory");
            }
        }
        free(name);
        u->sink_value.length = 0;
        if (u->sink_value.capacity > 64 * 1024) {
            ubuf_free(&u->sink_value);
        }
        return;
    }
    if (kind != SINK_FILE) {
        return;
    }
    if (u->sink_fd >= 0) {
        flush_file(u);
    }
    if (u->sink_fd >= 0) {
        close(u->sink_fd);
        u->sink_fd = -1;
    }
    ubuf_free(&u->sink_data);
    file_entry *entry = &u->files[u->sink_index];
    if (entry->tmp_name == NULL) {
        return;
    }
    if (truncated) {
        unlink(entry->tmp_name);
        free(entry->tmp_name);
        entry->tmp_name = NULL;
        entry->error = UPLOAD_ERR_PARTIAL;
        entry->size = 0;
    } else {
        entry->size = u->sink_size;
    }
}

static void drop_parsed(pamc_upload *u)
{
    if (u->sink == SINK_FILE && u->sink_fd >= 0) {
        close(u->sink_fd);
        u->sink_fd = -1;
    }
    free(u->sink_name);
    u->sink_name = NULL;
    u->sink = SINK_DISCARD;
    ubuf_free(&u->sink_data);
    ubuf_free(&u->sink_value);
    for (size_t i = 0; i < u->file_count; i++) {
        file_entry *f = &u->files[i];
        if (f->tmp_name != NULL) {
            unlink(f->tmp_name);
        }
        free(f->tmp_name);
        free(f->field);
        free(f->name);
        free(f->full_path);
        free(f->media_type);
    }
    free(u->files);
    u->files = NULL;
    u->file_count = u->file_capacity = 0;
    ubuf_free(&u->fields);
    ubuf_free(&u->pending);
}

static const char *find_bytes(const char *haystack, size_t length, const char *needle, size_t needle_length)
{
    return memmem(haystack, length, needle, needle_length);
}

/* Runs the multipart state machine over u->pending. */
static void run_parser(pamc_upload *u)
{
    for (;;) {
        if (u->error_status != 0) {
            return;
        }
        char *data = u->pending.data;
        size_t available = u->pending.length;
        switch (u->state) {
        case P_PREAMBLE: {
            const char *found = find_bytes(data, available, u->delimiter, u->delimiter_length);
            if (found != NULL) {
                ubuf_consume(&u->pending, (size_t) (found - data) + u->delimiter_length);
                u->state = P_AFTER_DELIMITER;
                continue;
            }
            size_t keep = u->delimiter_length - 1;
            if (available > keep) {
                ubuf_consume(&u->pending, available - keep);
            }
            return;
        }
        case P_AFTER_DELIMITER: {
            if (available < 2) {
                return;
            }
            if (data[0] == '-' && data[1] == '-') {
                u->state = P_EPILOGUE;
                continue;
            }
            const char *line_end = find_bytes(data, available, "\r\n", 2);
            if (line_end != NULL) {
                ubuf_consume(&u->pending, (size_t) (line_end - data) + 2); /* transport padding is ignored */
                u->state = P_HEADERS;
                continue;
            }
            if (available > 256) {
                set_error(u, 400, "malformed multipart body: invalid delimiter line");
            }
            return;
        }
        case P_HEADERS: {
            size_t header_bytes;
            if (available >= 2 && data[0] == '\r' && data[1] == '\n') {
                header_bytes = 0;
            } else {
                const char *end = find_bytes(data, available, "\r\n\r\n", 4);
                if (end == NULL) {
                    if (available > MAX_PART_HEADER_BYTES) {
                        set_error(u, 400, "malformed multipart body: part headers are too large");
                    }
                    return;
                }
                header_bytes = (size_t) (end - data) + 2;
            }
            u->parts++;
            if (limits.max_parts > 0 && u->parts > limits.max_parts) {
                set_error(u, 400, "malformed multipart body: too many parts");
                return;
            }
            start_part(u, data, header_bytes);
            ubuf_consume(&u->pending, header_bytes + 2);
            u->state = P_BODY;
            continue;
        }
        case P_BODY: {
            const char *found = find_bytes(data, available, u->delimiter, u->delimiter_length);
            if (found != NULL) {
                write_part(u, data, (size_t) (found - data));
                ubuf_consume(&u->pending, (size_t) (found - data) + u->delimiter_length);
                finish_part(u, false);
                u->state = P_AFTER_DELIMITER;
                continue;
            }
            size_t keep = u->delimiter_length - 1;
            if (available > keep) {
                write_part(u, data, available - keep);
                ubuf_consume(&u->pending, available - keep);
            }
            return;
        }
        case P_EPILOGUE:
            u->pending.length = 0;
            return;
        }
    }
}

/* Body payload bytes (after transfer decoding). */
static void body_bytes(pamc_upload *u, const char *data, size_t length)
{
    u->received += length;
    if (u->discarding) {
        u->discarded += length;
        return;
    }
    if (limits.max_post_bytes > 0 && u->received > limits.max_post_bytes) {
        /* a body without Content-Length that outgrew post_max_size */
        drop_parsed(u);
        u->post_limit_exceeded = true;
        u->discarding = true;
        return;
    }
    while (length > 0 && u->error_status == 0) {
        size_t slice = length < FEED_SLICE_BYTES ? length : FEED_SLICE_BYTES;
        if (!ubuf_put(&u->pending, data, slice)) {
            set_error(u, 503, "server is out of memory");
            return;
        }
        data += slice;
        length -= slice;
        run_parser(u);
    }
}

static int hex_value(char ch)
{
    return ch >= '0' && ch <= '9' ? ch - '0' : ch >= 'a' && ch <= 'f' ? ch - 'a' + 10 : ch >= 'A' && ch <= 'F' ? ch - 'A' + 10 : -1;
}

/* Chunked transfer decoding; returns bytes of `data` consumed. */
static size_t decode_chunked(pamc_upload *u, const char *data, size_t length)
{
    size_t at = 0;
    while (at < length && !u->ended && u->error_status == 0) {
        switch (u->chunk) {
        case CH_SIZE:
        case CH_TRAILER: {
            char ch = data[at++];
            if (u->chunk == CH_TRAILER && ++u->trailer_bytes > 8192) {
                set_error(u, 400, "request body was interrupted"); /* src/upload.rs Aborted */
                break;
            }
            if (ch != '\n') {
                if (u->line_length >= sizeof u->line - 1) {
                    if (u->chunk == CH_SIZE) {
                        set_error(u, 400, "request body was interrupted"); /* src/upload.rs Aborted */
                    }
                    continue; /* long trailer lines are skipped */
                }
                u->line[u->line_length++] = ch;
                continue;
            }
            if (u->line_length == 0 || u->line[u->line_length - 1] != '\r') {
                set_error(u, 400, "request body was interrupted"); /* src/upload.rs Aborted */
                break;
            }
            size_t line_length = u->line_length - 1;
            u->line_length = 0;
            if (u->chunk == CH_TRAILER) {
                if (line_length == 0) {
                    u->chunk = CH_DONE;
                    u->ended = true;
                }
                continue;
            }
            uint64_t size = 0;
            size_t digits = 0;
            while (digits < line_length && hex_value(u->line[digits]) >= 0) {
                if (digits >= 15) {
                    break;
                }
                size = size * 16 + (uint64_t) hex_value(u->line[digits]);
                digits++;
            }
            if (digits == 0 || digits >= 15
                || (digits < line_length && u->line[digits] != ';' && u->line[digits] != ' ' && u->line[digits] != '\t')) {
                set_error(u, 400, "request body was interrupted"); /* src/upload.rs Aborted */
                break;
            }
            if (size == 0) {
                u->chunk = CH_TRAILER;
            } else {
                u->remaining = size;
                u->chunk = CH_DATA;
            }
            continue;
        }
        case CH_DATA: {
            size_t take = length - at < u->remaining ? length - at : (size_t) u->remaining;
            body_bytes(u, data + at, take);
            at += take;
            u->remaining -= take;
            if (u->remaining == 0) {
                u->chunk = CH_DATA_CR;
            }
            continue;
        }
        case CH_DATA_CR:
            if (data[at++] != '\r') {
                set_error(u, 400, "request body was interrupted"); /* src/upload.rs Aborted */
            }
            u->chunk = CH_DATA_LF;
            continue;
        case CH_DATA_LF:
            if (data[at++] != '\n') {
                set_error(u, 400, "request body was interrupted"); /* src/upload.rs Aborted */
            }
            u->chunk = CH_SIZE;
            continue;
        case CH_DONE:
            u->ended = true;
            break;
        }
    }
    return at;
}

static void json_string(ubuf *out, const char *text)
{
    static const char hex[] = "0123456789abcdef";
    ubuf_put(out, "\"", 1);
    for (const unsigned char *p = (const unsigned char *) text; *p; p++) {
        switch (*p) {
        case '"': ubuf_put(out, "\\\"", 2); break;
        case '\\': ubuf_put(out, "\\\\", 2); break;
        case '\n': ubuf_put(out, "\\n", 2); break;
        case '\r': ubuf_put(out, "\\r", 2); break;
        case '\t': ubuf_put(out, "\\t", 2); break;
        case '\b': ubuf_put(out, "\\b", 2); break;
        case '\f': ubuf_put(out, "\\f", 2); break;
        default:
            if (*p < 0x20) {
                char escaped[6] = {'\\', 'u', '0', '0', hex[*p >> 4], hex[*p & 15]};
                ubuf_put(out, escaped, 6);
            } else {
                ubuf_put(out, p, 1);
            }
        }
    }
    ubuf_put(out, "\"", 1);
}

static void json_lossy(ubuf *out, const char *text)
{
    char *clean = lossy_utf8(text != NULL ? text : "", text != NULL ? strlen(text) : 0);
    json_string(out, clean != NULL ? clean : "");
    free(clean);
}

static bool build_json(pamc_upload *u)
{
    ubuf out = {0};
    ubuf_put(&out, "{\"fields\":", 10);
    if (!u->post_limit_exceeded && u->fields.length > 0 && ubuf_put(&u->fields, "", 1)) {
        json_string(&out, u->fields.data);
        u->fields.length--;
    } else {
        json_string(&out, "");
    }
    ubuf_put(&out, ",\"files\":[", 10);
    for (size_t i = 0; i < u->file_count; i++) {
        file_entry *f = &u->files[i];
        char numbers[96];
        if (i > 0) {
            ubuf_put(&out, ",", 1);
        }
        ubuf_put(&out, "{\"field\":", 9);
        json_lossy(&out, f->field);
        ubuf_put(&out, ",\"name\":", 8);
        json_lossy(&out, f->name);
        ubuf_put(&out, ",\"fullPath\":", 12);
        json_lossy(&out, f->full_path);
        ubuf_put(&out, ",\"type\":", 8);
        json_lossy(&out, f->media_type);
        ubuf_put(&out, ",\"tmpName\":", 11);
        json_lossy(&out, f->tmp_name != NULL ? f->tmp_name : "");
        int n = snprintf(numbers, sizeof numbers, ",\"error\":%d,\"size\":%llu}", f->error, (unsigned long long) f->size);
        ubuf_put(&out, numbers, (size_t) n);
    }
    ubuf_put(&out, "],\"postLimitExceeded\":", 22);
    ubuf_put(&out, u->post_limit_exceeded ? "true}" : "false}", u->post_limit_exceeded ? 5 : 6);
    if (!ubuf_put(&out, "", 1) || out.data == NULL) {
        ubuf_free(&out);
        return false;
    }
    u->json = out.data;
    u->input.multipart_json = out.data;
    u->input.multipart_json_length = out.length - 1;
    return true;
}

static pamc_upload_state complete(pamc_upload *u)
{
    if (!u->discarding && u->delimiter != NULL) {
        run_parser(u);
        if (u->error_status == 0 && u->state == P_BODY) {
            /* the body ended inside a part: keep what was complete, report a partial file */
            finish_part(u, true);
        }
    }
    if (u->error_status != 0) {
        drop_parsed(u);
        return PAMC_UPLOAD_ERROR;
    }
    if (u->post_limit_exceeded) {
        drop_parsed(u);
    }
    ubuf_free(&u->pending);
    if (!build_json(u)) {
        set_error(u, 503, "server is out of memory");
        drop_parsed(u);
        return PAMC_UPLOAD_ERROR;
    }
    return PAMC_UPLOAD_DONE;
}

pamc_upload_state pamc_upload_feed(pamc_upload *u, const char *data, size_t length, size_t *consumed)
{
    size_t at = 0;
    if (u->json != NULL) {
        *consumed = 0;
        return PAMC_UPLOAD_DONE;
    }
    if (u->error_status != 0) {
        *consumed = 0;
        return PAMC_UPLOAD_ERROR;
    }
    while (at < length && !u->ended && u->error_status == 0) {
        if (u->framing == F_LENGTH) {
            size_t take = length - at < u->remaining ? length - at : (size_t) u->remaining;
            body_bytes(u, data + at, take);
            at += take;
            u->remaining -= take;
            if (u->remaining == 0) {
                u->ended = true;
            }
        } else if (u->framing == F_CHUNKED) {
            at += decode_chunked(u, data + at, length - at);
        } else {
            u->ended = true;
        }
        if (u->discarding && u->discarded >= DISCARD_LIMIT_BYTES && !u->ended) {
            /* a rejected body is read up to a bound so the client sees the response; past it, close */
            u->truncated_body = true;
            break;
        }
    }
    *consumed = at;
    if (u->error_status != 0) {
        drop_parsed(u);
        return PAMC_UPLOAD_ERROR;
    }
    if (u->ended || u->truncated_body) {
        return complete(u);
    }
    return PAMC_UPLOAD_MORE;
}

pamc_upload_state pamc_upload_eof(pamc_upload *u)
{
    if (u->json != NULL) {
        return PAMC_UPLOAD_DONE;
    }
    set_error(u, 400, "request body was interrupted");
    drop_parsed(u);
    return PAMC_UPLOAD_ERROR;
}

int pamc_upload_error(const pamc_upload *u, const char **message)
{
    *message = u->error_message != NULL ? u->error_message : "malformed multipart body";
    return u->error_status != 0 ? u->error_status : 400;
}

bool pamc_upload_must_close(const pamc_upload *u) { return u->truncated_body; }

const pamc_request_input *pamc_upload_input(pamc_upload *u) { return &u->input; }

bool pamc_upload_register(pamc_upload *u)
{
    bool ok = true;
    for (size_t i = 0; i < u->file_count; i++) {
        file_entry *f = &u->files[i];
        if (f->tmp_name == NULL) {
            continue;
        }
        if (ok && pam_php_register_upload(f->tmp_name, strlen(f->tmp_name)) == 0) {
            f->registered = true;
            continue;
        }
        ok = false;
        unlink(f->tmp_name);
        free(f->tmp_name);
        f->tmp_name = NULL;
    }
    return ok;
}

void pamc_upload_end(pamc_upload *u)
{
    if (u == NULL) {
        return;
    }
    /* files PHP registered are deleted unless the application moved them */
    for (size_t i = 0; i < u->file_count; i++) {
        file_entry *f = &u->files[i];
        if (f->tmp_name != NULL && f->registered) {
            if (pam_php_release_upload(f->tmp_name, strlen(f->tmp_name)) != 1) {
                free(f->tmp_name); /* moved by move_uploaded_file() */
                f->tmp_name = NULL;
            }
        }
    }
    drop_parsed(u);
    free(u->delimiter);
    free(u->json);
    free(u->head_block);
    free(u->headers);
    free(u);
    live_uploads--;
}
