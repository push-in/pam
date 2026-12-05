/*
 * Blocking Postgres client for the pam-pg driver (port of src/pg_client.rs
 * and src/native_pg.rs). See pg.h.
 *
 * - Every statement goes through the extended protocol with its values bound
 *   as parameters (text, or binary for large objects): the SQL text is never
 *   built from values.
 * - Statements are parsed once per session and executed by name afterwards
 *   (Parse/Describe the first time, Bind/Execute/Sync after), one write and
 *   one round trip each time.
 * - begin() is sent together with the first statement of the transaction;
 *   BEGIN followed by COMMIT with nothing in between sends nothing.
 * - Results come back in text format, the representation pdo_pgsql sees.
 *
 * Memory: the read buffer keeps at most 1 MiB between queries, the statement
 * cache holds at most 512 statements per session, a process holds at most
 * 256 sessions, and one message is at most 1 GiB (Postgres' own field limit).
 */
#define _GNU_SOURCE
#include "pg.h"

#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <netdb.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <poll.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/random.h>
#include <sys/socket.h>
#include <sys/un.h>
#include <time.h>
#include <unistd.h>

#include <openssl/err.h>
#include <openssl/evp.h>
#include <openssl/hmac.h>
#include <openssl/rand.h>
#include <openssl/ssl.h>
#include <openssl/x509v3.h>

#include "../../native/pam_pg.h"

#define STATEMENT_CACHE_LIMIT 512
#define READ_BUFFER_KEEP (1u << 20)
#define READ_CHUNK (16u * 1024u)
#define MAX_MESSAGE_BYTES (1u << 30)
#define MAX_SESSIONS 256
#define MAX_PARAMETERS 256

/* ---- errors ---- */

typedef struct pg_error {
    char sqlstate[6];
    char *message; /* malloc'd */
} pg_error;

static bool fail(pg_error *error, const char *sqlstate, const char *format, ...) __attribute__((format(printf, 3, 4)));
static bool fail(pg_error *error, const char *sqlstate, const char *format, ...)
{
    if (error == NULL || error->message != NULL) {
        return false; /* keep the first error */
    }
    va_list arguments;
    va_start(arguments, format);
    char *text = NULL;
    if (vasprintf(&text, format, arguments) < 0) {
        text = NULL;
    }
    va_end(arguments);
    memcpy(error->sqlstate, sqlstate, 5);
    error->sqlstate[5] = '\0';
    error->message = text != NULL ? text : strdup("out of memory");
    return false;
}

static void error_clear(pg_error *error)
{
    free(error->message);
    error->message = NULL;
    error->sqlstate[0] = '\0';
}

static const char *os_error(int code, char *buffer, size_t size)
{
    snprintf(buffer, size, "%s (os error %d)", strerror(code), code);
    return buffer;
}

/* ---- byte buffers ---- */

typedef struct buf {
    unsigned char *data;
    size_t length, capacity;
} buf;

static bool buf_reserve(buf *b, size_t extra)
{
    if (b->length + extra <= b->capacity) {
        return true;
    }
    size_t next = b->capacity < 256 ? 256 : b->capacity;
    while (next < b->length + extra) {
        if (next > SIZE_MAX / 2) {
            return false;
        }
        next *= 2;
    }
    unsigned char *grown = realloc(b->data, next);
    if (grown == NULL) {
        return false;
    }
    b->data = grown;
    b->capacity = next;
    return true;
}

static bool buf_put(buf *b, const void *bytes, size_t length)
{
    if (!buf_reserve(b, length)) {
        return false;
    }
    if (length > 0) {
        memcpy(b->data + b->length, bytes, length);
    }
    b->length += length;
    return true;
}

static bool buf_u8(buf *b, unsigned char value) { return buf_put(b, &value, 1); }
static bool buf_i16(buf *b, int16_t value)
{
    uint16_t net = htons((uint16_t) value);
    return buf_put(b, &net, 2);
}
static bool buf_i32(buf *b, int32_t value)
{
    uint32_t net = htonl((uint32_t) value);
    return buf_put(b, &net, 4);
}
static bool buf_cstr(buf *b, const char *text, size_t length) { return buf_put(b, text, length) && buf_u8(b, 0); }
static void buf_set_i32(buf *b, size_t at, int32_t value)
{
    uint32_t net = htonl((uint32_t) value);
    memcpy(b->data + at, &net, 4);
}
static void buf_free(buf *b)
{
    free(b->data);
    *b = (buf) {0};
}

/* A message: type byte, length placeholder; finish() patches the length. */
static size_t msg_begin(buf *b, char type)
{
    if (type != 0) {
        buf_u8(b, (unsigned char) type);
    }
    size_t at = b->length;
    buf_i32(b, 0);
    return at;
}

static bool msg_finish(buf *b, size_t at)
{
    if (b->capacity < at + 4 || b->length - at > INT32_MAX) {
        return false;
    }
    buf_set_i32(b, at, (int32_t) (b->length - at));
    return true;
}

/* ---- configuration ---- */

typedef enum ssl_mode { SSL_DISABLE, SSL_ALLOW, SSL_PREFER, SSL_REQUIRE, SSL_VERIFY_CA, SSL_VERIFY_FULL } ssl_mode;

typedef struct pg_config {
    char **hosts;
    size_t host_count;
    uint16_t *ports;
    size_t port_count;
    char *dbname, *user, *password, *application_name, *options, *ssl_root_cert;
    uint64_t connect_timeout_ms; /* 0: none */
    ssl_mode ssl;
} pg_config;

static void config_free(pg_config *c)
{
    for (size_t i = 0; i < c->host_count; i++) {
        free(c->hosts[i]);
    }
    free(c->hosts);
    free(c->ports);
    free(c->dbname);
    free(c->user);
    free(c->password);
    free(c->application_name);
    free(c->options);
    free(c->ssl_root_cert);
    memset(c, 0, sizeof *c);
}

static bool keyword_is(const pam_pg_str *key, const char *literal)
{
    return key->length == strlen(literal) && memcmp(key->data, literal, key->length) == 0;
}

static char *dup_str(const pam_pg_str *value) { return strndup(value->data != NULL ? value->data : "", value->length); }

static bool valid_utf8(const unsigned char *s, size_t n)
{
    size_t i = 0;
    while (i < n) {
        unsigned char c = s[i];
        size_t extra;
        uint32_t cp;
        if (c < 0x80) {
            i++;
            continue;
        } else if ((c & 0xe0) == 0xc0) {
            extra = 1;
            cp = c & 0x1f;
        } else if ((c & 0xf0) == 0xe0) {
            extra = 2;
            cp = c & 0x0f;
        } else if ((c & 0xf8) == 0xf0) {
            extra = 3;
            cp = c & 0x07;
        } else {
            return false;
        }
        for (size_t k = 1; k <= extra; k++) {
            if (i + k >= n || (s[i + k] & 0xc0) != 0x80) {
                return false;
            }
            cp = (cp << 6) | (s[i + k] & 0x3f);
        }
        if ((extra == 1 && cp < 0x80) || (extra == 2 && cp < 0x800) || (extra == 3 && (cp < 0x10000 || cp > 0x10ffff))
            || (cp >= 0xd800 && cp <= 0xdfff)) {
            return false;
        }
        i += extra + 1;
    }
    return true;
}

/* Splits `value` on commas into trimmed, non-empty items. */
static size_t split_list(const char *value, size_t length, char ***out)
{
    size_t count = 0;
    char **items = NULL;
    size_t start = 0;
    for (size_t i = 0; i <= length; i++) {
        if (i == length || value[i] == ',') {
            size_t a = start, z = i;
            while (a < z && (value[a] == ' ' || value[a] == '\t')) {
                a++;
            }
            while (z > a && (value[z - 1] == ' ' || value[z - 1] == '\t')) {
                z--;
            }
            char **grown = realloc(items, (count + 1) * sizeof *items);
            if (grown == NULL) {
                break;
            }
            items = grown;
            items[count] = strndup(value + a, z - a);
            if (items[count] == NULL) {
                break;
            }
            count++;
            start = i + 1;
        }
    }
    *out = items;
    return count;
}

static bool config_from_pairs(const pam_pg_str *keys, const pam_pg_str *values, size_t count, pg_config *c, pg_error *error)
{
    memset(c, 0, sizeof *c);
    c->ssl = SSL_PREFER;
    for (size_t i = 0; i < count; i++) {
        const pam_pg_str *key = &keys[i], *value = &values[i];
        if (!valid_utf8((const unsigned char *) key->data, key->length)
            || !valid_utf8((const unsigned char *) value->data, value->length)) {
            return fail(error, "22021", "a connection option is not valid UTF-8");
        }
        if (keyword_is(key, "host") || keyword_is(key, "hostaddr")) {
            for (size_t h = 0; h < c->host_count; h++) {
                free(c->hosts[h]);
            }
            free(c->hosts);
            c->hosts = NULL;
            c->host_count = 0;
            char **items = NULL;
            size_t n = split_list(value->data, value->length, &items);
            for (size_t k = 0; k < n; k++) {
                if (items[k][0] == '\0') {
                    free(items[k]);
                    continue;
                }
                items[c->host_count++] = items[k];
            }
            c->hosts = items;
        } else if (keyword_is(key, "port")) {
            free(c->ports);
            c->ports = NULL;
            c->port_count = 0;
            char **items = NULL;
            size_t n = split_list(value->data, value->length, &items);
            bool ok = n > 0;
            c->ports = calloc(n > 0 ? n : 1, sizeof(uint16_t));
            ok = ok && c->ports != NULL;
            for (size_t k = 0; k < n; k++) {
                char *end = NULL;
                unsigned long port = ok && items[k][0] != '\0' ? strtoul(items[k], &end, 10) : 0;
                if (!ok || end == NULL || *end != '\0' || port > 65535 || items[k][0] == '+' || items[k][0] == '-') {
                    ok = false;
                } else {
                    c->ports[c->port_count++] = (uint16_t) port;
                }
                free(items[k]);
            }
            free(items);
            if (!ok) {
                return fail(error, "08001", "invalid port \"%.*s\"", (int) value->length, value->data);
            }
        } else if (keyword_is(key, "dbname")) {
            free(c->dbname);
            c->dbname = dup_str(value);
        } else if (keyword_is(key, "user")) {
            free(c->user);
            c->user = dup_str(value);
        } else if (keyword_is(key, "password")) {
            free(c->password);
            c->password = dup_str(value);
        } else if (keyword_is(key, "application_name")) {
            free(c->application_name);
            c->application_name = dup_str(value);
        } else if (keyword_is(key, "options")) {
            free(c->options);
            c->options = dup_str(value);
        } else if (keyword_is(key, "connect_timeout")) {
            char text[32];
            size_t a = 0, z = value->length;
            while (a < z && (value->data[a] == ' ' || value->data[a] == '\t')) {
                a++;
            }
            while (z > a && (value->data[z - 1] == ' ' || value->data[z - 1] == '\t')) {
                z--;
            }
            char *end = NULL;
            unsigned long long seconds = 0;
            bool ok = z > a && z - a < sizeof text && value->data[a] >= '0' && value->data[a] <= '9';
            if (ok) {
                memcpy(text, value->data + a, z - a);
                text[z - a] = '\0';
                errno = 0;
                seconds = strtoull(text, &end, 10);
                ok = end != NULL && *end == '\0' && errno == 0;
            }
            if (!ok) {
                return fail(error, "08001", "invalid connect_timeout \"%.*s\"", (int) value->length, value->data);
            }
            c->connect_timeout_ms = seconds == 0 ? 0 : (seconds < 2 ? 2 : seconds) * 1000;
        } else if (keyword_is(key, "sslmode")) {
            static const char *names[] = {"disable", "allow", "prefer", "require", "verify-ca", "verify-full"};
            bool found = false;
            for (int m = 0; m < 6; m++) {
                if (keyword_is(value, names[m])) {
                    c->ssl = (ssl_mode) m;
                    found = true;
                }
            }
            if (!found) {
                return fail(error, "08001", "invalid sslmode \"%.*s\"", (int) value->length, value->data);
            }
        } else if (keyword_is(key, "sslrootcert")) {
            free(c->ssl_root_cert);
            c->ssl_root_cert = dup_str(value);
        } else if (keyword_is(key, "client_encoding")
                   && ((value->length == 4 && strncasecmp(value->data, "utf8", 4) == 0)
                       || (value->length == 5 && strncasecmp(value->data, "utf-8", 5) == 0))) {
            /* accepted and meaningless: the client always speaks UTF-8 */
        } else {
            return fail(error, "08001",
                        "the pam-pg driver does not support the \"%.*s\" connection option; use the PDO driver",
                        (int) key->length, key->data);
        }
    }
    if (c->user == NULL || c->user[0] == '\0') {
        free(c->user);
        const char *user = getenv("PGUSER");
        if (user == NULL) {
            user = getenv("USER");
        }
        c->user = strdup(user != NULL ? user : "postgres");
    }
    if (c->host_count == 0) {
        free(c->hosts);
        c->hosts = malloc(sizeof(char *));
        if (c->hosts != NULL) {
            c->hosts[0] = strdup("/tmp");
            c->host_count = c->hosts[0] != NULL ? 1 : 0;
        }
    }
    if (c->port_count > 1 && c->port_count != c->host_count) {
        return fail(error, "08001", "the number of ports must match the number of hosts");
    }
    if (c->user == NULL || c->host_count == 0) {
        return fail(error, "08001", "out of memory");
    }
    return true;
}

static uint16_t config_port(const pg_config *c, size_t index)
{
    if (c->port_count == 0) {
        return 5432;
    }
    return c->port_count == 1 ? c->ports[0] : c->ports[index];
}

/* ---- placeholders ---- */

static bool ident_byte(unsigned char b) { return (b >= 'a' && b <= 'z') || (b >= 'A' && b <= 'Z') || (b >= '0' && b <= '9') || b == '_' || b >= 0x80; }
static bool name_byte(unsigned char b) { return (b >= 'a' && b <= 'z') || (b >= 'A' && b <= 'Z') || (b >= '0' && b <= '9') || b == '_'; }

void pamc_pg_placeholders_free(pamc_pg_placeholders *p)
{
    if (p->named) {
        for (size_t i = 0; i < p->count; i++) {
            free(p->names[i]);
        }
    }
    free(p->names);
    memset(p, 0, sizeof *p);
}

char *pamc_pg_rewrite(const char *sql, size_t length, pamc_pg_placeholders *out, const char **sqlstate, const char **message)
{
    const unsigned char *s = (const unsigned char *) sql;
    buf o = {0};
    size_t positional = 0, copied = 0, i = 0;
    memset(out, 0, sizeof *out);
    char **names = NULL;
    size_t name_count = 0;
    bool oom = false;
#define MIXED()                                                                                                        \
    do {                                                                                                               \
        *sqlstate = "HY093";                                                                                           \
        *message = "Invalid parameter number: mixed named and positional parameters";                                 \
        goto failed;                                                                                                   \
    } while (0)
    while (i < length) {
        unsigned char b = s[i];
        if (b == '\'') {
            bool escapes = i > 0 && (s[i - 1] == 'E' || s[i - 1] == 'e') && (i < 2 || !ident_byte(s[i - 2]));
            i++;
            while (i < length) {
                if (s[i] == '\\' && escapes) {
                    i += 2;
                } else if (s[i] == '\'' && i + 1 < length && s[i + 1] == '\'') {
                    i += 2;
                } else if (s[i] == '\'') {
                    break;
                } else {
                    i++;
                }
            }
            i++;
        } else if (b == '"') {
            i++;
            while (i < length) {
                if (s[i] == '"') {
                    if (i + 1 < length && s[i + 1] == '"') {
                        i += 2;
                        continue;
                    }
                    break;
                }
                i++;
            }
            i++;
        } else if (b == '-' && i + 1 < length && s[i + 1] == '-') {
            const unsigned char *nl = memchr(s + i, '\n', length - i);
            i = nl != NULL ? (size_t) (nl - s) : length;
        } else if (b == '/' && i + 1 < length && s[i + 1] == '*') {
            size_t depth = 1;
            i += 2;
            while (i < length && depth > 0) {
                if (s[i] == '/' && i + 1 < length && s[i + 1] == '*') {
                    depth++;
                    i += 2;
                } else if (s[i] == '*' && i + 1 < length && s[i + 1] == '/') {
                    depth--;
                    i += 2;
                } else {
                    i++;
                }
            }
        } else if (b == '$' && (i == 0 || !ident_byte(s[i - 1]))) {
            size_t start = i, end = i + 1;
            while (end < length && ident_byte(s[end]) && !(end == i + 1 && s[end] >= '0' && s[end] <= '9')) {
                end++;
            }
            if (end < length && s[end] == '$') {
                size_t tag_length = end - start + 1;
                const unsigned char *found = memmem(s + end + 1, length - end - 1, s + start, tag_length);
                i = found != NULL ? (size_t) (found - s) + tag_length : length;
            } else {
                i++;
            }
        } else if (b == '?') {
            oom |= !buf_put(&o, sql + copied, i - copied);
            if (i + 1 < length && s[i + 1] == '?') {
                oom |= !buf_u8(&o, '?');
                i += 2;
            } else {
                if (name_count > 0) {
                    MIXED();
                }
                positional++;
                char number[24];
                int n = snprintf(number, sizeof number, "$%zu", positional);
                oom |= !buf_put(&o, number, (size_t) n);
                i++;
            }
            copied = i;
        } else if (b == ':' && i + 1 < length && s[i + 1] == ':') {
            i += 2;
        } else if (b == ':' && i + 1 < length && name_byte(s[i + 1])) {
            size_t start = i + 1, end = start;
            while (end < length && name_byte(s[end])) {
                end++;
            }
            if (positional > 0) {
                MIXED();
            }
            size_t number = 0;
            for (size_t k = 0; k < name_count; k++) {
                if (strlen(names[k]) == end - start && memcmp(names[k], sql + start, end - start) == 0) {
                    number = k + 1;
                    break;
                }
            }
            if (number == 0) {
                char **grown = realloc(names, (name_count + 1) * sizeof *names);
                char *copy = strndup(sql + start, end - start);
                if (grown == NULL || copy == NULL) {
                    free(copy);
                    if (grown != NULL) {
                        names = grown;
                    }
                    oom = true;
                    break;
                }
                names = grown;
                names[name_count++] = copy;
                number = name_count;
            }
            oom |= !buf_put(&o, sql + copied, i - copied);
            char text[24];
            int n = snprintf(text, sizeof text, "$%zu", number);
            oom |= !buf_put(&o, text, (size_t) n);
            i = end;
            copied = i;
        } else {
            i++;
        }
    }
    if (oom) {
        *sqlstate = "HY001";
        *message = "out of memory";
        goto failed;
    }
    if (copied == 0) {
        buf_free(&o);
        char *same = malloc(length + 1);
        if (same == NULL) {
            *sqlstate = "HY001";
            *message = "out of memory";
            goto failed;
        }
        memcpy(same, sql, length);
        same[length] = '\0';
        out->named = false;
        out->count = 0;
        return same;
    }
    if (copied < length && !buf_put(&o, sql + copied, length - copied)) {
        *sqlstate = "HY001";
        *message = "out of memory";
        goto failed;
    }
    if (!buf_u8(&o, 0)) {
        *sqlstate = "HY001";
        *message = "out of memory";
        goto failed;
    }
    if (name_count > 0) {
        out->named = true;
        out->count = name_count;
        out->names = names;
    } else {
        out->named = false;
        out->count = positional;
    }
    return (char *) o.data;
failed:
    for (size_t k = 0; k < name_count; k++) {
        free(names[k]);
    }
    free(names);
    buf_free(&o);
    return NULL;
#undef MIXED
}

/* ---- statements ---- */

typedef struct columns {
    size_t refs;
    size_t count;
    pam_pg_column *items; /* names point into `names` */
    char *names;
} columns;

static columns empty_columns = {.refs = 1};

static columns *columns_ref(columns *c)
{
    if (c != &empty_columns) {
        c->refs++;
    }
    return c;
}

static void columns_unref(columns *c)
{
    if (c == NULL || c == &empty_columns) {
        return;
    }
    if (--c->refs == 0) {
        free(c->items);
        free(c->names);
        free(c);
    }
}

typedef struct statement {
    char *sql;
    size_t sql_length;
    uint64_t hash;
    char name[32];
    pamc_pg_placeholders placeholders;
    columns *columns;
    struct statement *next;
} statement;

#define STATEMENT_BUCKETS 1024

typedef struct closing_name {
    char name[32];
} closing_name;

/* ---- connection ---- */

typedef struct connection {
    int fd;
    SSL *ssl;
    SSL_CTX *ssl_ctx;
    buf read;
    size_t read_offset;
    buf write;
    statement **buckets;
    size_t statement_count;
    uint64_t next_statement;
    closing_name *closing;
    size_t closing_count, closing_capacity;
    size_t close_syncs;
    unsigned char status;
    bool pending_begin;
    bool broken;
    pid_t owner;
    char **parameter_names;
    char **parameter_values;
    size_t parameter_count;
    uint64_t deadline_ms; /* 0: none */
} connection;

static uint64_t now_ms(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000u + (uint64_t) ts.tv_nsec / 1000000u;
}

/* Waits for `events` on the socket until the session deadline. */
static int wait_fd(connection *c, short events)
{
    for (;;) {
        int timeout = -1;
        if (c->deadline_ms != 0) {
            uint64_t now = now_ms();
            if (now >= c->deadline_ms) {
                errno = ETIMEDOUT;
                return -1;
            }
            uint64_t left = c->deadline_ms - now;
            timeout = left > INT32_MAX ? INT32_MAX : (int) left;
        }
        struct pollfd p = {.fd = c->fd, .events = events};
        int n = poll(&p, 1, timeout);
        if (n > 0) {
            return 0;
        }
        if (n == 0) {
            errno = EAGAIN; /* "Resource temporarily unavailable", like a socket timeout */
            return -1;
        }
        if (errno != EINTR) {
            return -1;
        }
    }
}

static const char *ssl_failure(char *buffer, size_t size)
{
    unsigned long code = ERR_get_error();
    if (code == 0) {
        snprintf(buffer, size, "%s", errno != 0 ? strerror(errno) : "TLS error");
    } else {
        ERR_error_string_n(code, buffer, size);
    }
    ERR_clear_error();
    return buffer;
}

/* Writes everything; false with errno / TLS error set. */
static bool io_write_all(connection *c, const unsigned char *data, size_t length, char *why, size_t why_size)
{
    size_t done = 0;
    while (done < length) {
        if (c->ssl != NULL) {
            ERR_clear_error();
            int n = SSL_write(c->ssl, data + done, (int) (length - done > INT32_MAX ? INT32_MAX : length - done));
            if (n > 0) {
                done += (size_t) n;
                continue;
            }
            int e = SSL_get_error(c->ssl, n);
            if ((e == SSL_ERROR_WANT_WRITE && wait_fd(c, POLLOUT) == 0) || (e == SSL_ERROR_WANT_READ && wait_fd(c, POLLIN) == 0)) {
                continue;
            }
            if (e == SSL_ERROR_WANT_READ || e == SSL_ERROR_WANT_WRITE) {
                os_error(errno, why, why_size);
            } else {
                ssl_failure(why, why_size);
            }
            return false;
        }
        ssize_t n = send(c->fd, data + done, length - done, MSG_NOSIGNAL);
        if (n > 0) {
            done += (size_t) n;
            continue;
        }
        if (n < 0 && errno == EINTR) {
            continue;
        }
        if (n < 0 && (errno == EAGAIN || errno == EWOULDBLOCK) && wait_fd(c, POLLOUT) == 0) {
            continue;
        }
        os_error(errno, why, why_size);
        return false;
    }
    return true;
}

/* Reads at least one byte. >0 bytes, 0 closed, -1 error (why filled). */
static ssize_t io_read(connection *c, unsigned char *into, size_t length, char *why, size_t why_size)
{
    for (;;) {
        if (c->ssl != NULL) {
            ERR_clear_error();
            int n = SSL_read(c->ssl, into, (int) (length > INT32_MAX ? INT32_MAX : length));
            if (n > 0) {
                return n;
            }
            int e = SSL_get_error(c->ssl, n);
            if (e == SSL_ERROR_ZERO_RETURN) {
                return 0;
            }
            if ((e == SSL_ERROR_WANT_READ && wait_fd(c, POLLIN) == 0) || (e == SSL_ERROR_WANT_WRITE && wait_fd(c, POLLOUT) == 0)) {
                continue;
            }
            if (e == SSL_ERROR_SYSCALL && ERR_peek_error() == 0 && errno == 0) {
                return 0; /* unexpected EOF */
            }
            if (e == SSL_ERROR_WANT_READ || e == SSL_ERROR_WANT_WRITE) {
                os_error(errno, why, why_size);
            } else {
                ssl_failure(why, why_size);
            }
            return -1;
        }
        ssize_t n = recv(c->fd, into, length, 0);
        if (n >= 0) {
            return n;
        }
        if (errno == EINTR) {
            continue;
        }
        if ((errno == EAGAIN || errno == EWOULDBLOCK) && wait_fd(c, POLLIN) == 0) {
            continue;
        }
        os_error(errno, why, why_size);
        return -1;
    }
}

static bool conn_flush(connection *c, pg_error *error)
{
    char why[256];
    if (!io_write_all(c, c->write.data, c->write.length, why, sizeof why)) {
        c->broken = true;
        return fail(error, "08006", "Postgres connection lost: %s", why);
    }
    return true;
}

typedef struct message {
    char type;
    const unsigned char *body;
    size_t length;
} message;

static bool protocol_error(connection *c, pg_error *error, const char *what)
{
    c->broken = true;
    return fail(error, "08P01", "Postgres protocol error: %s", what);
}

/* Next backend message; its body stays valid until the next call. */
static bool next_message(connection *c, message *m, pg_error *error)
{
    for (;;) {
        size_t available = c->read.length - c->read_offset;
        if (available >= 5) {
            const unsigned char *at = c->read.data + c->read_offset;
            uint32_t net;
            memcpy(&net, at + 1, 4);
            uint32_t length = ntohl(net);
            if (length < 4 || length > MAX_MESSAGE_BYTES) {
                return protocol_error(c, error, "invalid message length");
            }
            if (available >= (size_t) length + 1) {
                m->type = (char) at[0];
                m->body = at + 5;
                m->length = length - 4;
                c->read_offset += (size_t) length + 1;
                return true;
            }
            if (c->read_offset > 0) {
                memmove(c->read.data, at, available);
                c->read.length = available;
                c->read_offset = 0;
            }
            if (!buf_reserve(&c->read, (size_t) length + 1 - available)) {
                c->broken = true;
                return fail(error, "08006", "Postgres connection lost: out of memory");
            }
        } else if (c->read_offset > 0) {
            if (available > 0) {
                memmove(c->read.data, c->read.data + c->read_offset, available);
            }
            c->read.length = available;
            c->read_offset = 0;
        }
        if (!buf_reserve(&c->read, READ_CHUNK)) {
            c->broken = true;
            return fail(error, "08006", "Postgres connection lost: out of memory");
        }
        char why[256];
        ssize_t got = io_read(c, c->read.data + c->read.length, c->read.capacity - c->read.length, why, sizeof why);
        if (got == 0) {
            c->broken = true;
            return fail(error, "08006", "server closed the connection unexpectedly");
        }
        if (got < 0) {
            c->broken = true;
            return fail(error, "08006", "Postgres connection lost: %s", why);
        }
        c->read.length += (size_t) got;
    }
}

static void trim_buffers(connection *c)
{
    if (c->read_offset == c->read.length) {
        c->read.length = 0;
        c->read_offset = 0;
        if (c->read.capacity > READ_BUFFER_KEEP) {
            buf_free(&c->read);
        }
    }
    if (c->write.capacity > READ_BUFFER_KEEP) {
        buf_free(&c->write);
    }
}

/* ---- message field helpers ---- */

typedef struct reader {
    const unsigned char *data;
    size_t length, at;
    bool bad;
} reader;

static const char *rd_cstr(reader *r, size_t *length)
{
    if (r->bad || r->at >= r->length) {
        r->bad = true;
        return NULL;
    }
    const unsigned char *nul = memchr(r->data + r->at, 0, r->length - r->at);
    if (nul == NULL) {
        r->bad = true;
        return NULL;
    }
    const char *text = (const char *) r->data + r->at;
    *length = (size_t) (nul - (r->data + r->at));
    r->at += *length + 1;
    return text;
}

static uint32_t rd_u32(reader *r)
{
    if (r->bad || r->length - r->at < 4) {
        r->bad = true;
        return 0;
    }
    uint32_t net;
    memcpy(&net, r->data + r->at, 4);
    r->at += 4;
    return ntohl(net);
}

static uint16_t rd_u16(reader *r)
{
    if (r->bad || r->length - r->at < 2) {
        r->bad = true;
        return 0;
    }
    uint16_t net;
    memcpy(&net, r->data + r->at, 2);
    r->at += 2;
    return ntohs(net);
}

/* ErrorResponse: "SEVERITY:  message" plus DETAIL and HINT lines. */
static void error_from_fields(const message *m, pg_error *error)
{
    char sqlstate[6] = "XX000";
    const char *severity = NULL, *text = "", *detail = NULL, *hint = NULL;
    size_t severity_length = 0, text_length = 0, detail_length = 0, hint_length = 0;
    bool verbose_severity = false;
    reader r = {m->body, m->length, 0, false};
    while (!r.bad && r.at < r.length && r.data[r.at] != 0) {
        char type = (char) r.data[r.at++];
        size_t length;
        const char *value = rd_cstr(&r, &length);
        if (value == NULL) {
            break;
        }
        switch (type) {
        case 'C':
            if (length == 5) {
                memcpy(sqlstate, value, 5);
            }
            break;
        case 'V':
            severity = value;
            severity_length = length;
            verbose_severity = true;
            break;
        case 'S':
            if (!verbose_severity) {
                severity = value;
                severity_length = length;
            }
            break;
        case 'M':
            text = value;
            text_length = length;
            break;
        case 'D':
            detail = value;
            detail_length = length;
            break;
        case 'H':
            hint = value;
            hint_length = length;
            break;
        default:
            break;
        }
    }
    buf out = {0};
    if (severity != NULL && severity_length > 0) {
        buf_put(&out, severity, severity_length);
        buf_put(&out, ":  ", 3);
    }
    buf_put(&out, text, text_length);
    if (detail != NULL && detail_length > 0) {
        buf_put(&out, "\nDETAIL:  ", 10);
        buf_put(&out, detail, detail_length);
    }
    if (hint != NULL && hint_length > 0) {
        buf_put(&out, "\nHINT:  ", 8);
        buf_put(&out, hint, hint_length);
    }
    buf_u8(&out, 0);
    for (size_t i = 0; out.data != NULL && i + 1 < out.length; i++) {
        if (out.data[i] == 0) {
            out.data[i] = ' ';
        }
    }
    memcpy(error->sqlstate, sqlstate, 6);
    error->message = out.data != NULL ? (char *) out.data : strdup("out of memory");
}

static void parameter_status(connection *c, const message *m)
{
    reader r = {m->body, m->length, 0, false};
    size_t name_length, value_length;
    const char *name = rd_cstr(&r, &name_length);
    const char *value = rd_cstr(&r, &value_length);
    if (name == NULL || value == NULL) {
        return;
    }
    for (size_t i = 0; i < c->parameter_count; i++) {
        if (strcmp(c->parameter_names[i], name) == 0) {
            char *copy = strndup(value, value_length);
            if (copy != NULL) {
                free(c->parameter_values[i]);
                c->parameter_values[i] = copy;
            }
            return;
        }
    }
    if (c->parameter_count >= MAX_PARAMETERS) {
        return;
    }
    char **names = realloc(c->parameter_names, (c->parameter_count + 1) * sizeof *names);
    if (names == NULL) {
        return;
    }
    c->parameter_names = names;
    char **values = realloc(c->parameter_values, (c->parameter_count + 1) * sizeof *values);
    if (values == NULL) {
        return;
    }
    c->parameter_values = values;
    char *name_copy = strndup(name, name_length), *value_copy = strndup(value, value_length);
    if (name_copy == NULL || value_copy == NULL) {
        free(name_copy);
        free(value_copy);
        return;
    }
    c->parameter_names[c->parameter_count] = name_copy;
    c->parameter_values[c->parameter_count] = value_copy;
    c->parameter_count++;
}

/* ---- authentication ---- */

static void b64_encode(const unsigned char *in, size_t length, char *out)
{
    EVP_EncodeBlock((unsigned char *) out, in, (int) length);
}

static int b64_decode(const char *in, size_t length, unsigned char *out, size_t out_size)
{
    if (length % 4 != 0 || length / 4 * 3 > out_size) {
        return -1;
    }
    int n = EVP_DecodeBlock(out, (const unsigned char *) in, (int) length);
    if (n < 0) {
        return -1;
    }
    if (length >= 1 && in[length - 1] == '=') {
        n--;
    }
    if (length >= 2 && in[length - 2] == '=') {
        n--;
    }
    return n;
}

static bool hmac256(const unsigned char *key, size_t key_length, const void *data, size_t length, unsigned char out[32])
{
    unsigned int out_length = 32;
    return HMAC(EVP_sha256(), key, (int) key_length, data, length, out, &out_length) != NULL;
}

static bool sha256(const void *data, size_t length, unsigned char out[32])
{
    unsigned int out_length = 32;
    return EVP_Digest(data, length, out, &out_length, EVP_sha256(), NULL) == 1;
}

static bool scram_keys(const char *password, const unsigned char *salt, size_t salt_length, unsigned iterations,
                       unsigned char salted[32])
{
    return PKCS5_PBKDF2_HMAC(password, (int) strlen(password), salt, (int) salt_length, (int) iterations, EVP_sha256(), 32,
                             salted)
        == 1;
}

bool pamc_pg_scram_proof(const char *password, const unsigned char *salt, size_t salt_length, unsigned iterations,
                         const char *auth_message, char *proof_b64, size_t proof_size, char *server_signature_b64,
                         size_t server_signature_size)
{
    unsigned char salted[32], client_key[32], stored_key[32], signature[32], proof[32], server_key[32], server_sig[32];
    if (proof_size < 45 || server_signature_size < 45 || !scram_keys(password, salt, salt_length, iterations, salted)
        || !hmac256(salted, 32, "Client Key", 10, client_key) || !sha256(client_key, 32, stored_key)
        || !hmac256(stored_key, 32, auth_message, strlen(auth_message), signature)
        || !hmac256(salted, 32, "Server Key", 10, server_key)
        || !hmac256(server_key, 32, auth_message, strlen(auth_message), server_sig)) {
        return false;
    }
    for (int i = 0; i < 32; i++) {
        proof[i] = client_key[i] ^ signature[i];
    }
    b64_encode(proof, 32, proof_b64);
    b64_encode(server_sig, 32, server_signature_b64);
    return true;
}

static void md5_hex(const void *data, size_t length, char out[33])
{
    unsigned char digest[16];
    unsigned int digest_length = 16;
    EVP_Digest(data, length, digest, &digest_length, EVP_md5(), NULL);
    for (int i = 0; i < 16; i++) {
        snprintf(out + i * 2, 3, "%02x", digest[i]);
    }
}

typedef struct scram_state {
    char nonce[32];
    char client_first_bare[64];
    char *auth_message;
    unsigned char server_signature[32];
    bool active, finished;
} scram_state;

static bool send_password_message(connection *c, const void *bytes, size_t length, bool nul, pg_error *error)
{
    c->write.length = 0;
    size_t at = msg_begin(&c->write, 'p');
    buf_put(&c->write, bytes, length);
    if (nul) {
        buf_u8(&c->write, 0);
    }
    if (!msg_finish(&c->write, at)) {
        return fail(error, "08006", "Postgres connection lost: out of memory");
    }
    return conn_flush(c, error);
}

static bool scram_start(connection *c, scram_state *state, const pg_config *config, pg_error *error)
{
    static const char alphabet[] = "!\"#$%&'()*+-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~";
    unsigned char random[24];
    if (RAND_bytes(random, sizeof random) != 1 && getrandom(random, sizeof random, 0) != (ssize_t) sizeof random) {
        return fail(error, "08006", "cannot generate a SCRAM nonce");
    }
    for (int i = 0; i < 24; i++) {
        state->nonce[i] = alphabet[random[i] % (sizeof alphabet - 1)];
    }
    state->nonce[24] = '\0';
    snprintf(state->client_first_bare, sizeof state->client_first_bare, "n=,r=%s", state->nonce);
    char first[96];
    int first_length = snprintf(first, sizeof first, "n,,%s", state->client_first_bare);
    (void) config;
    c->write.length = 0;
    size_t at = msg_begin(&c->write, 'p');
    buf_cstr(&c->write, "SCRAM-SHA-256", 13);
    buf_i32(&c->write, first_length);
    buf_put(&c->write, first, (size_t) first_length);
    if (!msg_finish(&c->write, at)) {
        return fail(error, "08006", "Postgres connection lost: out of memory");
    }
    state->active = true;
    return conn_flush(c, error);
}

static bool scram_continue(connection *c, scram_state *state, const pg_config *config, const unsigned char *data,
                           size_t length, pg_error *error)
{
    char *server_first = strndup((const char *) data, length);
    if (server_first == NULL) {
        return fail(error, "28000", "SCRAM authentication failed: out of memory");
    }
    const char *nonce = NULL, *salt = NULL;
    size_t nonce_length = 0, salt_length = 0;
    unsigned long iterations = 0;
    bool ok = true;
    for (char *part = server_first, *next; part != NULL && *part != '\0'; part = next) {
        next = strchr(part, ',');
        size_t part_length = next != NULL ? (size_t) (next - part) : strlen(part);
        if (next != NULL) {
            next++;
        }
        if (part_length < 2 || part[1] != '=') {
            ok = false;
            break;
        }
        if (part[0] == 'r') {
            nonce = part + 2;
            nonce_length = part_length - 2;
        } else if (part[0] == 's') {
            salt = part + 2;
            salt_length = part_length - 2;
        } else if (part[0] == 'i') {
            char digits[16];
            if (part_length - 2 >= sizeof digits || part_length == 2) {
                ok = false;
                break;
            }
            memcpy(digits, part + 2, part_length - 2);
            digits[part_length - 2] = '\0';
            char *end = NULL;
            iterations = strtoul(digits, &end, 10);
            ok = end != NULL && *end == '\0' && iterations > 0 && iterations <= 100000000ul;
        }
    }
    size_t own_nonce = strlen(state->nonce);
    if (!ok || nonce == NULL || salt == NULL || iterations == 0 || nonce_length <= own_nonce
        || memcmp(nonce, state->nonce, own_nonce) != 0) {
        free(server_first);
        return fail(error, "28000", "SCRAM authentication failed: invalid message");
    }
    unsigned char salt_bytes[256];
    int salt_size = b64_decode(salt, salt_length, salt_bytes, sizeof salt_bytes);
    if (salt_size <= 0) {
        free(server_first);
        return fail(error, "28000", "SCRAM authentication failed: invalid message");
    }
    buf without_proof = {0};
    buf_put(&without_proof, "c=biws,r=", 9);
    buf_put(&without_proof, nonce, nonce_length);
    buf auth = {0};
    buf_put(&auth, state->client_first_bare, strlen(state->client_first_bare));
    buf_u8(&auth, ',');
    buf_put(&auth, data, length);
    buf_u8(&auth, ',');
    buf_put(&auth, without_proof.data, without_proof.length);
    buf_u8(&auth, 0);
    free(server_first);
    char proof[64], server_signature[64];
    if (auth.data == NULL || without_proof.data == NULL
        || !pamc_pg_scram_proof(config->password, salt_bytes, (size_t) salt_size, (unsigned) iterations, (char *) auth.data,
                                proof, sizeof proof, server_signature, sizeof server_signature)) {
        buf_free(&auth);
        buf_free(&without_proof);
        return fail(error, "28000", "SCRAM authentication failed: crypto failure");
    }
    unsigned char decoded[48];
    if (b64_decode(server_signature, strlen(server_signature), decoded, sizeof decoded) != 32) {
        buf_free(&auth);
        buf_free(&without_proof);
        return fail(error, "28000", "SCRAM authentication failed: crypto failure");
    }
    memcpy(state->server_signature, decoded, 32);
    buf_free(&auth);
    buf_put(&without_proof, ",p=", 3);
    buf_put(&without_proof, proof, strlen(proof));
    bool sent = without_proof.data != NULL && send_password_message(c, without_proof.data, without_proof.length, false, error);
    buf_free(&without_proof);
    return sent;
}

static bool scram_final(scram_state *state, const unsigned char *data, size_t length, pg_error *error)
{
    if (length >= 2 && data[0] == 'e' && data[1] == '=') {
        return fail(error, "28000", "SCRAM server signature mismatch: SCRAM error: %.*s", (int) (length - 2), data + 2);
    }
    unsigned char signature[48];
    size_t end = length;
    for (size_t i = 0; i < length; i++) {
        if (data[i] == ',') {
            end = i;
            break;
        }
    }
    if (end < 2 || data[0] != 'v' || data[1] != '=') {
        return fail(error, "28000", "SCRAM server signature mismatch: invalid message");
    }
    int n = b64_decode((const char *) data + 2, end - 2, signature, sizeof signature);
    if (n != 32 || CRYPTO_memcmp(signature, state->server_signature, 32) != 0) {
        return fail(error, "28000", "SCRAM server signature mismatch: invalid server signature");
    }
    state->finished = true;
    return true;
}

/* ---- connect ---- */

static bool tls_setup(connection *c, const pg_config *config, const char *host, pg_error *error)
{
    c->write.length = 0;
    buf_i32(&c->write, 8);
    buf_i32(&c->write, 80877103);
    if (!conn_flush(c, error)) {
        return false;
    }
    unsigned char answer;
    char why[256];
    ssize_t got = io_read(c, &answer, 1, why, sizeof why);
    if (got <= 0) {
        return fail(error, "08006", "Postgres connection lost: %s", got == 0 ? "failed to fill whole buffer" : why);
    }
    if (answer != 'S') {
        if (config->ssl >= SSL_REQUIRE) {
            return fail(error, "08001", "server does not support SSL, but SSL was required");
        }
        return true;
    }
    SSL_CTX *ctx = SSL_CTX_new(TLS_client_method());
    if (ctx == NULL) {
        return fail(error, "08001", "TLS setup failed: %s", ssl_failure(why, sizeof why));
    }
    SSL_CTX_set_min_proto_version(ctx, TLS1_2_VERSION);
    c->ssl_ctx = ctx;
    if (config->ssl >= SSL_VERIFY_CA) {
        int loaded = config->ssl_root_cert == NULL || strcmp(config->ssl_root_cert, "system") == 0
                       ? SSL_CTX_set_default_verify_paths(ctx)
                       : SSL_CTX_load_verify_locations(ctx, config->ssl_root_cert, NULL);
        if (loaded != 1) {
            return fail(error, "08001", "could not read root certificate file \"%s\": %s",
                        config->ssl_root_cert != NULL ? config->ssl_root_cert : "system", ssl_failure(why, sizeof why));
        }
        SSL_CTX_set_verify(ctx, SSL_VERIFY_PEER, NULL);
    } else {
        SSL_CTX_set_verify(ctx, SSL_VERIFY_NONE, NULL); /* prefer/require: encrypted, not authenticated (libpq) */
    }
    c->ssl = SSL_new(ctx);
    if (c->ssl == NULL || SSL_set_fd(c->ssl, c->fd) != 1) {
        return fail(error, "08001", "TLS setup failed: %s", ssl_failure(why, sizeof why));
    }
    struct in6_addr probe;
    bool literal = inet_pton(AF_INET, host, &probe) == 1 || inet_pton(AF_INET6, host, &probe) == 1;
    if (!literal) {
        SSL_set_tlsext_host_name(c->ssl, host);
    }
    if (config->ssl == SSL_VERIFY_FULL) {
        if (literal) {
            X509_VERIFY_PARAM_set1_ip_asc(SSL_get0_param(c->ssl), host);
        } else {
            SSL_set1_host(c->ssl, host);
        }
    }
    for (;;) {
        ERR_clear_error();
        int n = SSL_connect(c->ssl);
        if (n == 1) {
            return true;
        }
        int e = SSL_get_error(c->ssl, n);
        if ((e == SSL_ERROR_WANT_READ && wait_fd(c, POLLIN) == 0) || (e == SSL_ERROR_WANT_WRITE && wait_fd(c, POLLOUT) == 0)) {
            continue;
        }
        long verify = SSL_get_verify_result(c->ssl);
        if (verify != X509_V_OK) {
            return fail(error, "08001", "SSL handshake failed: %s", X509_verify_cert_error_string(verify));
        }
        return fail(error, "08001", "SSL handshake failed: %s", ssl_failure(why, sizeof why));
    }
}

static bool startup(connection *c, const pg_config *config, pg_error *error)
{
    c->write.length = 0;
    size_t at = msg_begin(&c->write, 0);
    buf_i32(&c->write, 196608);
    const char *keys[5] = {"user", "client_encoding", NULL, NULL, NULL};
    const char *values[5] = {config->user, "UTF8", NULL, NULL, NULL};
    int count = 2;
    if (config->dbname != NULL) {
        keys[count] = "database";
        values[count++] = config->dbname;
    }
    if (config->application_name != NULL) {
        keys[count] = "application_name";
        values[count++] = config->application_name;
    }
    if (config->options != NULL) {
        keys[count] = "options";
        values[count++] = config->options;
    }
    for (int i = 0; i < count; i++) {
        buf_cstr(&c->write, keys[i], strlen(keys[i]));
        buf_cstr(&c->write, values[i], strlen(values[i]));
    }
    buf_u8(&c->write, 0);
    if (!msg_finish(&c->write, at) || !conn_flush(c, error)) {
        return fail(error, "08006", "Postgres connection lost: out of memory");
    }
    scram_state scram = {0};
    bool ok = false;
    for (;;) {
        message m;
        if (!next_message(c, &m, error)) {
            break;
        }
        if (m.type == 'R') {
            reader r = {m.body, m.length, 0, false};
            uint32_t kind = rd_u32(&r);
            if (r.bad) {
                protocol_error(c, error, "invalid authentication message");
                break;
            }
            if (kind == 0) {
                continue; /* AuthenticationOk */
            }
            if ((kind == 3 || kind == 5 || kind == 10) && config->password == NULL) {
                fail(error, "08004", "fe_sendauth: no password supplied");
                break;
            }
            if (kind == 3) {
                if (!send_password_message(c, config->password, strlen(config->password), true, error)) {
                    break;
                }
            } else if (kind == 5) {
                if (m.length < 8) {
                    protocol_error(c, error, "invalid MD5 message");
                    break;
                }
                char inner[33], outer[36];
                buf text = {0};
                buf_put(&text, config->password, strlen(config->password));
                buf_put(&text, config->user, strlen(config->user));
                md5_hex(text.data != NULL ? text.data : (unsigned char *) "", text.length, inner);
                text.length = 0;
                buf_put(&text, inner, 32);
                buf_put(&text, m.body + 4, 4);
                memcpy(outer, "md5", 3);
                md5_hex(text.data, text.length, outer + 3);
                buf_free(&text);
                if (!send_password_message(c, outer, 35, true, error)) {
                    break;
                }
            } else if (kind == 10) {
                bool offered = false;
                size_t length;
                const char *mechanism;
                while ((mechanism = rd_cstr(&r, &length)) != NULL && length > 0) {
                    offered |= length == 13 && memcmp(mechanism, "SCRAM-SHA-256", 13) == 0;
                }
                if (!offered) {
                    fail(error, "08004", "the server requires a SASL mechanism the pam-pg driver does not support");
                    break;
                }
                if (!scram_start(c, &scram, config, error)) {
                    break;
                }
            } else if (kind == 11) {
                if (!scram.active) {
                    fail(error, "08P01", "unexpected SASL continuation");
                    break;
                }
                if (!scram_continue(c, &scram, config, m.body + 4, m.length - 4, error)) {
                    break;
                }
            } else if (kind == 12) {
                if (!scram.active) {
                    fail(error, "08P01", "unexpected SASL final message");
                    break;
                }
                if (!scram_final(&scram, m.body + 4, m.length - 4, error)) {
                    break;
                }
            } else if (kind == 2 || kind == 6 || kind == 7 || kind == 8 || kind == 9) {
                fail(error, "08004", "the server requires an authentication method the pam-pg driver does not support");
                break;
            } else {
                protocol_error(c, error, "unknown authentication message");
                break;
            }
        } else if (m.type == 'K' || m.type == 'N') {
            continue;
        } else if (m.type == 'S') {
            parameter_status(c, &m);
        } else if (m.type == 'E') {
            error_from_fields(&m, error);
            break;
        } else if (m.type == 'Z') {
            c->status = m.length >= 1 ? m.body[0] : 'I';
            ok = true;
            break;
        } else {
            fail(error, "08P01", "unexpected message during startup");
            break;
        }
    }
    free(scram.auth_message);
    return ok;
}

static void connection_free(connection *c);

static bool connect_socket(connection *c, const pg_config *config, const char *host, uint16_t port, pg_error *error)
{
    char why[256];
    bool unix_socket = host[0] == '/' || host[0] == '@';
    if (unix_socket) {
        struct sockaddr_un address = {.sun_family = AF_UNIX};
        int n = snprintf(address.sun_path, sizeof address.sun_path, "%s/.s.PGSQL.%u", host, port);
        if (n < 0 || (size_t) n >= sizeof address.sun_path) {
            return fail(error, "08006", "connection to server at \"%s\", port %u failed: path must be shorter than SUN_LEN",
                        host, port);
        }
        socklen_t length = (socklen_t) (offsetof(struct sockaddr_un, sun_path) + (size_t) n + 1);
        if (host[0] == '@') {
            address.sun_path[0] = '\0';
            length--;
        }
        c->fd = socket(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0);
        if (c->fd < 0 || connect(c->fd, (struct sockaddr *) &address, length) != 0) {
            return fail(error, "08006", "connection to server at \"%s\", port %u failed: %s", host, port,
                        os_error(errno, why, sizeof why));
        }
        fcntl(c->fd, F_SETFL, fcntl(c->fd, F_GETFL) | O_NONBLOCK);
        return true;
    }
    char service[8];
    snprintf(service, sizeof service, "%u", port);
    struct addrinfo hints = {.ai_socktype = SOCK_STREAM, .ai_family = AF_UNSPEC}, *list = NULL;
    int resolved = getaddrinfo(host, service, &hints, &list);
    if (resolved != 0) {
        return fail(error, "08006", "connection to server at \"%s\", port %u failed: %s", host, port,
                    resolved == EAI_SYSTEM ? os_error(errno, why, sizeof why) : gai_strerror(resolved));
    }
    int last = ENOENT;
    for (struct addrinfo *a = list; a != NULL; a = a->ai_next) {
        int fd = socket(a->ai_family, SOCK_STREAM | SOCK_CLOEXEC | SOCK_NONBLOCK, 0);
        if (fd < 0) {
            last = errno;
            continue;
        }
        c->fd = fd;
        if (connect(fd, a->ai_addr, a->ai_addrlen) == 0) {
            break;
        }
        if (errno == EINPROGRESS) {
            if (wait_fd(c, POLLOUT) == 0) {
                int so_error = 0;
                socklen_t size = sizeof so_error;
                getsockopt(fd, SOL_SOCKET, SO_ERROR, &so_error, &size);
                if (so_error == 0) {
                    break;
                }
                last = so_error;
            } else {
                last = errno == EAGAIN ? ETIMEDOUT : errno;
            }
        } else {
            last = errno;
        }
        close(fd);
        c->fd = -1;
    }
    freeaddrinfo(list);
    if (c->fd < 0) {
        return fail(error, "08006", "connection to server at \"%s\", port %u failed: %s", host, port,
                    os_error(last, why, sizeof why));
    }
    int one = 1;
    setsockopt(c->fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    if (config->ssl != SSL_DISABLE && config->ssl != SSL_ALLOW) {
        return tls_setup(c, config, host, error);
    }
    return true;
}

static connection *connect_host(const pg_config *config, const char *host, uint16_t port, uint64_t deadline,
                                 pg_error *error)
{
    connection *c = calloc(1, sizeof *c);
    if (c == NULL) {
        fail(error, "08001", "out of memory");
        return NULL;
    }
    c->fd = -1;
    c->status = 'I';
    c->owner = getpid();
    c->deadline_ms = deadline;
    if (!connect_socket(c, config, host, port, error) || !startup(c, config, error)) {
        c->broken = true;
        connection_free(c);
        return NULL;
    }
    c->deadline_ms = 0;
    return c;
}

static connection *pg_connect(const pg_config *config, pg_error *error)
{
    uint64_t deadline = config->connect_timeout_ms != 0 ? now_ms() + config->connect_timeout_ms : 0;
    for (size_t i = 0; i < config->host_count; i++) {
        pg_error attempt = {{0}, NULL};
        connection *c = connect_host(config, config->hosts[i], config_port(config, i), deadline, &attempt);
        if (c != NULL) {
            error_clear(error);
            return c;
        }
        /* a server that refused the credentials or database answers the same on every host */
        bool network = strncmp(attempt.sqlstate, "08", 2) == 0;
        error_clear(error);
        *error = attempt;
        if (!network) {
            return NULL;
        }
    }
    if (error->message == NULL) {
        fail(error, "08001", "no Postgres host to connect to");
    }
    return NULL;
}

/* ---- statement cache ---- */

static uint64_t fnv(const char *data, size_t length)
{
    uint64_t hash = 0xcbf29ce484222325ull;
    for (size_t i = 0; i < length; i++) {
        hash = (hash ^ (unsigned char) data[i]) * 0x100000001b3ull;
    }
    return hash;
}

static statement *cache_find(connection *c, const char *sql, size_t length, uint64_t hash)
{
    if (c->buckets == NULL) {
        return NULL;
    }
    for (statement *s = c->buckets[hash % STATEMENT_BUCKETS]; s != NULL; s = s->next) {
        if (s->hash == hash && s->sql_length == length && memcmp(s->sql, sql, length) == 0) {
            return s;
        }
    }
    return NULL;
}

static void statement_free(statement *s)
{
    free(s->sql);
    pamc_pg_placeholders_free(&s->placeholders);
    columns_unref(s->columns);
    free(s);
}

static bool push_closing(connection *c, const char *name)
{
    if (c->closing_count == c->closing_capacity) {
        size_t next = c->closing_capacity == 0 ? 16 : c->closing_capacity * 2;
        closing_name *grown = realloc(c->closing, next * sizeof *grown);
        if (grown == NULL) {
            return false;
        }
        c->closing = grown;
        c->closing_capacity = next;
    }
    snprintf(c->closing[c->closing_count++].name, sizeof c->closing[0].name, "%s", name);
    return true;
}

static void cache_remove(connection *c, const char *sql, size_t length, bool close_it)
{
    if (c->buckets == NULL) {
        return;
    }
    uint64_t hash = fnv(sql, length);
    statement **link = &c->buckets[hash % STATEMENT_BUCKETS];
    while (*link != NULL) {
        statement *s = *link;
        if (s->hash == hash && s->sql_length == length && memcmp(s->sql, sql, length) == 0) {
            *link = s->next;
            if (close_it && !push_closing(c, s->name)) {
                c->broken = true; /* cannot remember to close it: the session must not be trusted */
            }
            statement_free(s);
            c->statement_count--;
            return;
        }
        link = &s->next;
    }
}

static void forget_statements(connection *c, bool close_them)
{
    if (c->buckets == NULL) {
        return;
    }
    for (size_t b = 0; b < STATEMENT_BUCKETS; b++) {
        statement *s = c->buckets[b];
        while (s != NULL) {
            statement *next = s->next;
            if (close_them && !push_closing(c, s->name)) {
                c->broken = true;
            }
            statement_free(s);
            s = next;
        }
        c->buckets[b] = NULL;
    }
    c->statement_count = 0;
}

/* ---- commands ---- */

static bool check(connection *c, pg_error *error)
{
    if (c->broken) {
        return fail(error, "08006", "The Postgres session was interrupted and must reconnect.");
    }
    if (c->owner != getpid()) {
        return fail(error, "08006", "The Postgres session belongs to the parent process and must reconnect.");
    }
    return true;
}

static bool in_transaction(connection *c) { return c->pending_begin || c->status == 'T' || c->status == 'E'; }

static bool encode_closes(connection *c)
{
    if (c->closing_count == 0) {
        return true;
    }
    for (size_t i = 0; i < c->closing_count; i++) {
        size_t at = msg_begin(&c->write, 'C');
        buf_u8(&c->write, 'S');
        buf_cstr(&c->write, c->closing[i].name, strlen(c->closing[i].name));
        msg_finish(&c->write, at);
    }
    c->closing_count = 0;
    size_t at = msg_begin(&c->write, 'S'); /* own Sync group: a failure here does not touch the command */
    msg_finish(&c->write, at);
    c->close_syncs++;
    return c->write.data != NULL;
}

typedef struct result_rows {
    buf arena;          /* DataRow bodies, back to back */
    size_t *offsets;    /* start of each row in arena */
    size_t *lengths;
    size_t count, capacity;
} result_rows;

static void rows_clear(result_rows *r)
{
    r->arena.length = 0;
    r->count = 0;
}

static void rows_free(result_rows *r)
{
    buf_free(&r->arena);
    free(r->offsets);
    free(r->lengths);
    memset(r, 0, sizeof *r);
}

static bool rows_push(result_rows *r, const unsigned char *body, size_t length)
{
    if (r->count == r->capacity) {
        size_t next = r->capacity == 0 ? 16 : r->capacity * 2;
        size_t *offsets = realloc(r->offsets, next * sizeof *offsets);
        if (offsets == NULL) {
            return false;
        }
        r->offsets = offsets;
        size_t *lengths = realloc(r->lengths, next * sizeof *lengths);
        if (lengths == NULL) {
            return false;
        }
        r->lengths = lengths;
        r->capacity = next;
    }
    r->offsets[r->count] = r->arena.length;
    r->lengths[r->count] = length;
    if (!buf_put(&r->arena, body, length)) {
        return false;
    }
    r->count++;
    return true;
}

static columns *columns_from_description(const message *m, bool *bad)
{
    reader r = {m->body, m->length, 0, false};
    uint16_t count = rd_u16(&r);
    columns *c = calloc(1, sizeof *c);
    if (c == NULL) {
        *bad = true;
        return NULL;
    }
    c->refs = 1;
    c->count = count;
    c->items = calloc(count > 0 ? count : 1, sizeof *c->items);
    c->names = malloc(m->length > 0 ? m->length : 1);
    if (c->items == NULL || c->names == NULL) {
        columns_unref(c);
        *bad = true;
        return NULL;
    }
    size_t used = 0;
    for (uint16_t i = 0; i < count; i++) {
        size_t length;
        const char *name = rd_cstr(&r, &length);
        rd_u32(&r);              /* table oid */
        rd_u16(&r);              /* column attribute */
        uint32_t oid = rd_u32(&r);
        rd_u16(&r);              /* type size */
        rd_u32(&r);              /* type modifier */
        rd_u16(&r);              /* format */
        if (r.bad || name == NULL) {
            columns_unref(c);
            *bad = true;
            return NULL;
        }
        memcpy(c->names + used, name, length);
        c->items[i] = (pam_pg_column) {c->names + used, length, oid};
        used += length;
    }
    return c;
}

typedef struct query_result {
    columns *columns;
    result_rows rows;
    uint64_t affected;
} query_result;

/*
 * Reads responses until the command's ReadyForQuery; *command_error gets the
 * first server error of the command. describe receives the statement's
 * columns; with `begin`, the first completion is the pipelined BEGIN's. The
 * Sync groups of pending closes come first and their outcome is not the
 * command's. Returns false on a connection or protocol failure (error filled).
 */
static bool read_until_ready(connection *c, query_result *result, columns **describe, bool begin, bool keep_rows,
                             pg_error *command_error, pg_error *error)
{
    bool awaiting_description = describe != NULL;
    for (;;) {
        message m;
        if (!next_message(c, &m, error)) {
            return false;
        }
        switch (m.type) {
        case 'D':
            if (c->close_syncs == 0 && keep_rows && !rows_push(&result->rows, m.body, m.length)) {
                c->broken = true;
                return fail(error, "08006", "Postgres connection lost: out of memory");
            }
            break;
        case 'C': {
            if (c->close_syncs > 0) {
                break;
            }
            if (begin) {
                begin = false;
                break;
            }
            const unsigned char *nul = memchr(m.body, 0, m.length);
            size_t tag_length = nul != NULL ? (size_t) (nul - m.body) : m.length;
            size_t start = tag_length;
            while (start > 0 && m.body[start - 1] != ' ') {
                start--;
            }
            uint64_t affected = 0;
            bool digits = start < tag_length;
            for (size_t i = start; i < tag_length && digits; i++) {
                if (m.body[i] < '0' || m.body[i] > '9' || affected > (UINT64_MAX - 9) / 10) {
                    digits = false;
                } else {
                    affected = affected * 10 + (uint64_t) (m.body[i] - '0');
                }
            }
            result->affected = digits ? affected : 0;
            break;
        }
        case 'n':
            if (awaiting_description && c->close_syncs == 0) {
                *describe = columns_ref(&empty_columns);
                awaiting_description = false;
            }
            break;
        case '1': case '2': case '3': case 'I': case 's': case 't':
            break;
        case 'T': {
            bool bad = false;
            columns *described = columns_from_description(&m, &bad);
            if (bad) {
                return protocol_error(c, error, "invalid row description");
            }
            if (awaiting_description) {
                awaiting_description = false;
                columns_unref(*describe);
                *describe = described;
            } else {
                /* simple query: the description of the rows that follow */
                columns_unref(result->columns);
                result->columns = described;
                rows_clear(&result->rows);
            }
            break;
        }
        case 'E':
            begin = false;
            if (c->close_syncs == 0 && command_error->message == NULL) {
                error_from_fields(&m, command_error);
            }
            break;
        case 'Z':
            c->status = m.length >= 1 ? m.body[0] : 'I';
            if (c->close_syncs > 0) {
                c->close_syncs--;
                break;
            }
            return true;
        case 'G': {
            buf saved = c->write;
            c->write = (buf) {0};
            size_t at = msg_begin(&c->write, 'f');
            static const char reason[] = "COPY FROM STDIN is not supported by the pam-pg driver";
            buf_cstr(&c->write, reason, sizeof reason - 1);
            msg_finish(&c->write, at);
            bool flushed = c->write.data != NULL && conn_flush(c, error);
            buf_free(&c->write);
            c->write = saved;
            if (!flushed) {
                return fail(error, "08006", "Postgres connection lost: out of memory");
            }
            break;
        }
        case 'H': case 'd': case 'c': case 'N': case 'A': case 'K':
            break;
        case 'S':
            parameter_status(c, &m);
            break;
        default:
            return protocol_error(c, error, "unexpected message");
        }
    }
}

static bool round_trip_simple(connection *c, const char *sql, size_t length, uint64_t *affected, pg_error *error)
{
    c->write.length = 0;
    encode_closes(c);
    size_t at = msg_begin(&c->write, 'Q');
    buf_cstr(&c->write, sql, length);
    if (c->write.data == NULL || !msg_finish(&c->write, at)) {
        return fail(error, "54000", "the statement is too large for Postgres");
    }
    if (!conn_flush(c, error)) {
        return false;
    }
    query_result result = {.columns = columns_ref(&empty_columns)};
    pg_error command = {{0}, NULL};
    bool ok = read_until_ready(c, &result, NULL, false, false, &command, error);
    columns_unref(result.columns);
    rows_free(&result.rows);
    trim_buffers(c);
    if (!ok) {
        error_clear(&command);
        return false;
    }
    if (command.message != NULL) {
        *error = command;
        return false;
    }
    if (affected != NULL) {
        *affected = result.affected;
    }
    return true;
}

static bool pg_simple(connection *c, const char *sql, size_t length, uint64_t *affected, pg_error *error)
{
    if (!check(c, error)) {
        return false;
    }
    if (memchr(sql, 0, length) != NULL) {
        return fail(error, "22021", "the statement contains a NUL byte");
    }
    if (c->pending_begin) {
        c->pending_begin = false;
        if (!round_trip_simple(c, "BEGIN", 5, NULL, error)) {
            return false;
        }
    }
    return round_trip_simple(c, sql, length, affected, error);
}

static void encode_unnamed(buf *w, const char *sql)
{
    size_t at = msg_begin(w, 'P');
    buf_cstr(w, "", 0);
    buf_cstr(w, sql, strlen(sql));
    buf_i16(w, 0);
    msg_finish(w, at);
    at = msg_begin(w, 'B');
    buf_cstr(w, "", 0);
    buf_cstr(w, "", 0);
    buf_i16(w, 0);
    buf_i16(w, 0);
    buf_i16(w, 0);
    msg_finish(w, at);
    at = msg_begin(w, 'E');
    buf_cstr(w, "", 0);
    buf_i32(w, 0);
    msg_finish(w, at);
}

/* Values in $n order, checked against the placeholders like PDO does. */
static const pam_pg_param **order_params(const pamc_pg_placeholders *p, const pam_pg_param *params, size_t count,
                                         pg_error *error)
{
    const pam_pg_param **ordered = calloc(count > 0 ? count : 1, sizeof *ordered);
    if (ordered == NULL) {
        fail(error, "HY001", "out of memory");
        return NULL;
    }
    if (!p->named) {
        for (size_t i = 0; i < count; i++) {
            if (params[i].name != NULL) {
                free(ordered);
                fail(error, "HY093", "Invalid parameter number: parameter was not defined");
                return NULL;
            }
        }
        if (count != p->count) {
            free(ordered);
            fail(error, "HY093", "Invalid parameter number: number of bound variables does not match number of tokens");
            return NULL;
        }
        for (size_t i = 0; i < count; i++) {
            ordered[i] = &params[i];
        }
        return ordered;
    }
    if (count != p->count) {
        free(ordered);
        fail(error, "HY093", "Invalid parameter number: number of bound variables does not match number of tokens");
        return NULL;
    }
    for (size_t n = 0; n < p->count; n++) {
        size_t name_length = strlen(p->names[n]);
        for (size_t i = 0; i < count; i++) {
            if (params[i].name != NULL && params[i].name_length == name_length
                && memcmp(params[i].name, p->names[n], name_length) == 0) {
                ordered[n] = &params[i];
                break;
            }
        }
        if (ordered[n] == NULL) {
            free(ordered);
            fail(error, "HY093", "Invalid parameter number: parameter was not defined");
            return NULL;
        }
    }
    return ordered;
}

static bool execute_once(connection *c, const char *sql, size_t length, const pam_pg_param *params, size_t count,
                         query_result *result, pg_error *error)
{
    if (memchr(sql, 0, length) != NULL) {
        return fail(error, "22021", "the statement contains a NUL byte");
    }
    uint64_t hash = fnv(sql, length);
    statement *cached = cache_find(c, sql, length, hash);
    statement *fresh = NULL;
    char *rewritten = NULL;
    const pamc_pg_placeholders *placeholders;
    const char *name;
    if (cached != NULL) {
        placeholders = &cached->placeholders;
        name = cached->name;
    } else {
        if (c->statement_count >= STATEMENT_CACHE_LIMIT) {
            forget_statements(c, true);
        }
        fresh = calloc(1, sizeof *fresh);
        if (fresh == NULL) {
            return fail(error, "HY001", "out of memory");
        }
        const char *sqlstate = NULL, *message = NULL;
        rewritten = pamc_pg_rewrite(sql, length, &fresh->placeholders, &sqlstate, &message);
        if (rewritten == NULL) {
            free(fresh);
            return fail(error, sqlstate, "%s", message);
        }
        c->next_statement++;
        snprintf(fresh->name, sizeof fresh->name, "pam%llu", (unsigned long long) c->next_statement);
        placeholders = &fresh->placeholders;
        name = fresh->name;
    }
    const pam_pg_param **ordered = order_params(placeholders, params, count, error);
    if (ordered == NULL) {
        if (fresh != NULL) {
            statement_free(fresh);
        }
        free(rewritten);
        return false;
    }

    buf *w = &c->write;
    w->length = 0;
    encode_closes(c);
    bool begin = c->pending_begin;
    c->pending_begin = false;
    if (begin) {
        encode_unnamed(w, "BEGIN"); /* same pipeline: an error in BEGIN skips the statement too */
    }
    if (rewritten != NULL) {
        size_t at = msg_begin(w, 'P');
        buf_cstr(w, name, strlen(name));
        buf_cstr(w, rewritten, strlen(rewritten));
        buf_i16(w, 0);
        msg_finish(w, at);
        at = msg_begin(w, 'D');
        buf_u8(w, 'S');
        buf_cstr(w, name, strlen(name));
        msg_finish(w, at);
    }
    bool too_large = count > INT16_MAX;
    size_t at = msg_begin(w, 'B');
    buf_cstr(w, "", 0);
    buf_cstr(w, name, strlen(name));
    buf_i16(w, (int16_t) count);
    for (size_t i = 0; i < count; i++) {
        buf_i16(w, ordered[i]->kind == 2 ? 1 : 0);
    }
    buf_i16(w, (int16_t) count);
    for (size_t i = 0; i < count && !too_large; i++) {
        if (ordered[i]->kind == 0) {
            buf_i32(w, -1);
        } else if (ordered[i]->value_length > INT32_MAX) {
            too_large = true;
        } else {
            buf_i32(w, (int32_t) ordered[i]->value_length);
            buf_put(w, ordered[i]->value, ordered[i]->value_length);
        }
    }
    buf_i16(w, 0);
    too_large = too_large || !msg_finish(w, at);
    free(ordered);
    if (too_large) {
        /* nothing was sent: drop the encoded pipeline and keep the session usable */
        c->pending_begin = begin;
        w->length = 0;
        if (fresh != NULL) {
            statement_free(fresh);
        }
        free(rewritten);
        return fail(error, "54000", "too many parameters or a parameter too large for Postgres");
    }
    at = msg_begin(w, 'E');
    buf_cstr(w, "", 0);
    buf_i32(w, 0);
    msg_finish(w, at);
    at = msg_begin(w, 'S');
    msg_finish(w, at);
    free(rewritten);
    if (w->data == NULL) {
        if (fresh != NULL) {
            statement_free(fresh);
        }
        return fail(error, "HY001", "out of memory");
    }
    if (!conn_flush(c, error)) {
        if (fresh != NULL) {
            statement_free(fresh);
        }
        return false;
    }

    result->columns = cached != NULL ? columns_ref(cached->columns) : columns_ref(&empty_columns);
    columns *described = NULL;
    pg_error command = {{0}, NULL};
    bool ok = read_until_ready(c, result, fresh != NULL ? &described : NULL, begin, true, &command, error);
    trim_buffers(c);
    if (fresh != NULL) {
        if (ok && described != NULL) {
            /* parsed on the server: cache it even when Bind or Execute failed */
            if (result->columns->count == 0) {
                columns_unref(result->columns);
                result->columns = columns_ref(described);
            }
            fresh->columns = described;
            fresh->sql = malloc(length + 1);
            if (fresh->sql == NULL || (c->buckets == NULL && (c->buckets = calloc(STATEMENT_BUCKETS, sizeof *c->buckets)) == NULL)) {
                /* cannot cache: close it on the server with the next command */
                push_closing(c, fresh->name);
                statement_free(fresh);
            } else {
                memcpy(fresh->sql, sql, length);
                fresh->sql[length] = '\0';
                fresh->sql_length = length;
                fresh->hash = hash;
                fresh->next = c->buckets[hash % STATEMENT_BUCKETS];
                c->buckets[hash % STATEMENT_BUCKETS] = fresh;
                c->statement_count++;
            }
        } else {
            columns_unref(described);
            statement_free(fresh);
        }
    }
    if (!ok) {
        error_clear(&command);
        return false;
    }
    if (command.message != NULL) {
        /* a Bind/placeholder count mismatch is the caller's error, not a broken connection */
        if (strcmp(command.sqlstate, "08P01") == 0 && strstr(command.message, "bind message supplies") != NULL) {
            memcpy(command.sqlstate, "HY093", 6);
        }
        *error = command;
        return false;
    }
    return true;
}

static void query_result_free(query_result *r)
{
    columns_unref(r->columns);
    r->columns = NULL;
    rows_free(&r->rows);
}

static bool pg_execute(connection *c, const char *sql, size_t length, const pam_pg_param *params, size_t count,
                       query_result *result, pg_error *error)
{
    if (!check(c, error)) {
        return false;
    }
    if (execute_once(c, sql, length, params, count, result, error)) {
        return true;
    }
    /* the statement went stale (DDL changed its result shape, or the session lost it):
     * outside a transaction it is prepared again */
    bool stale_plan = strcmp(error->sqlstate, "0A000") == 0 && error->message != NULL && strstr(error->message, "cached plan") != NULL;
    bool missing = strcmp(error->sqlstate, "26000") == 0;
    if (!stale_plan && !missing) {
        return false;
    }
    if (missing) {
        forget_statements(c, false);
    } else {
        cache_remove(c, sql, length, true);
    }
    if (in_transaction(c) || c->broken) {
        return false;
    }
    error_clear(error);
    query_result_free(result);
    *result = (query_result) {0};
    return execute_once(c, sql, length, params, count, result, error);
}

static bool finish_transaction(connection *c, const char *command, pg_error *error)
{
    if (!check(c, error)) {
        return false;
    }
    if (c->pending_begin) {
        c->pending_begin = false; /* nothing ran inside it */
        return true;
    }
    if (c->status == 'I') {
        return fail(error, "25P01", "There is no active transaction");
    }
    return pg_simple(c, command, strlen(command), NULL, error);
}

static void connection_free(connection *c)
{
    if (c == NULL) {
        return;
    }
    if (c->fd >= 0 && !c->broken && c->owner == getpid()) {
        c->write.length = 0;
        size_t at = msg_begin(&c->write, 'X');
        msg_finish(&c->write, at);
        c->deadline_ms = now_ms() + 100;
        char why[64];
        if (c->write.data != NULL) {
            io_write_all(c, c->write.data, c->write.length, why, sizeof why);
        }
    }
    if (c->ssl != NULL) {
        SSL_free(c->ssl);
    }
    if (c->ssl_ctx != NULL) {
        SSL_CTX_free(c->ssl_ctx);
    }
    if (c->fd >= 0) {
        close(c->fd);
    }
    forget_statements(c, false);
    free(c->buckets);
    free(c->closing);
    buf_free(&c->read);
    buf_free(&c->write);
    for (size_t i = 0; i < c->parameter_count; i++) {
        free(c->parameter_names[i]);
        free(c->parameter_values[i]);
    }
    free(c->parameter_names);
    free(c->parameter_values);
    free(c);
}

/* ---- sessions (per process) ---- */

typedef struct session {
    uint64_t handle;
    connection *connection;
} session;

static session sessions[MAX_SESSIONS];
static size_t session_count;
static uint64_t next_handle = 1;

static connection *session_get(uint64_t handle)
{
    for (size_t i = 0; i < session_count; i++) {
        if (sessions[i].handle == handle) {
            return sessions[i].connection;
        }
    }
    return NULL;
}

static void out_error(pam_pg_error *out, pg_error *error)
{
    if (out == NULL) {
        error_clear(error);
        return;
    }
    memcpy(out->sqlstate, error->sqlstate, 5);
    out->sqlstate[5] = '\0';
    out->message = error->message;
    error->message = NULL;
}

static uint64_t op_connect(const pam_pg_str *keys, const pam_pg_str *values, size_t count, pam_pg_error *out)
{
    pg_error error = {{0}, NULL};
    pg_config config;
    if (!config_from_pairs(keys, values, count, &config, &error)) {
        config_free(&config);
        out_error(out, &error);
        return 0;
    }
    if (session_count >= MAX_SESSIONS) {
        config_free(&config);
        fail(&error, "53300", "this worker already has %d open pam-pg sessions", MAX_SESSIONS);
        out_error(out, &error);
        return 0;
    }
    connection *c = pg_connect(&config, &error);
    config_free(&config);
    if (c == NULL) {
        out_error(out, &error);
        return 0;
    }
    uint64_t handle = next_handle++;
    sessions[session_count++] = (session) {handle, c};
    return handle;
}

static void op_close(uint64_t handle)
{
    for (size_t i = 0; i < session_count; i++) {
        if (sessions[i].handle == handle) {
            connection *c = sessions[i].connection;
            sessions[i] = sessions[--session_count];
            connection_free(c);
            return;
        }
    }
}

void pamc_pg_close_all(void)
{
    while (session_count > 0) {
        op_close(sessions[session_count - 1].handle);
    }
}

typedef struct owned_result {
    columns *columns;
    result_rows rows;
    pam_pg_cell *cells;
} owned_result;

static int op_execute(uint64_t handle, const char *sql, size_t sql_length, const pam_pg_param *params, size_t count,
                      int simple, pam_pg_result *out, pam_pg_error *out_err)
{
    pg_error error = {{0}, NULL};
    connection *c = session_get(handle);
    if (c == NULL) {
        fail(&error, "08003", "The Postgres session is closed.");
        out_error(out_err, &error);
        return 0;
    }
    if (!valid_utf8((const unsigned char *) sql, sql_length)) {
        fail(&error, "22021", "the statement is not valid UTF-8");
        out_error(out_err, &error);
        return 0;
    }
    if (simple) {
        uint64_t affected = 0;
        if (!pg_simple(c, sql, sql_length, &affected, &error)) {
            out_error(out_err, &error);
            return 0;
        }
        *out = (pam_pg_result) {.owner = NULL, .columns = NULL, .column_count = 0, .cells = NULL, .row_count = 0,
                                .affected = affected};
        return 1;
    }
    for (size_t i = 0; i < count; i++) {
        if (params[i].name != NULL && !valid_utf8((const unsigned char *) params[i].name, params[i].name_length)) {
            fail(&error, "HY093", "Invalid parameter number: parameter was not defined");
            out_error(out_err, &error);
            return 0;
        }
    }
    query_result result = {0};
    if (!pg_execute(c, sql, sql_length, params, count, &result, &error)) {
        query_result_free(&result);
        out_error(out_err, &error);
        return 0;
    }
    /* flatten rows into cells pointing into the arena */
    size_t width = result.columns->count;
    owned_result *owned = calloc(1, sizeof *owned);
    size_t cell_count = width * result.rows.count;
    pam_pg_cell *cells = owned != NULL ? calloc(cell_count > 0 ? cell_count : 1, sizeof *cells) : NULL;
    if (cells == NULL) {
        free(owned);
        query_result_free(&result);
        fail(&error, "HY001", "out of memory");
        out_error(out_err, &error);
        return 0;
    }
    for (size_t row = 0; row < result.rows.count; row++) {
        reader r = {result.rows.arena.data + result.rows.offsets[row], result.rows.lengths[row], 0, false};
        uint16_t seen = rd_u16(&r);
        if (r.bad || seen != width) {
            free(cells);
            free(owned);
            query_result_free(&result);
            fail(&error, "08P01", "Postgres protocol error: row width does not match its description");
            out_error(out_err, &error);
            return 0;
        }
        for (size_t column = 0; column < width; column++) {
            int32_t length = (int32_t) rd_u32(&r);
            pam_pg_cell *cell = &cells[row * width + column];
            if (r.bad || length < -1 || (length > 0 && (size_t) length > r.length - r.at)) {
                free(cells);
                free(owned);
                query_result_free(&result);
                fail(&error, "08P01", "Postgres protocol error: invalid data row");
                out_error(out_err, &error);
                return 0;
            }
            if (length < 0) {
                *cell = (pam_pg_cell) {NULL, -1};
            } else {
                *cell = (pam_pg_cell) {r.data + r.at, length};
                r.at += (size_t) length;
            }
        }
    }
    owned->columns = result.columns;
    owned->rows = result.rows;
    owned->cells = cells;
    *out = (pam_pg_result) {
        .owner = owned,
        .columns = owned->columns->items,
        .column_count = width,
        .cells = cells,
        .row_count = width > 0 ? result.rows.count : 0,
        .affected = result.affected,
    };
    return 1;
}

static void op_result_free(void *owner)
{
    owned_result *owned = owner;
    if (owned == NULL) {
        return;
    }
    columns_unref(owned->columns);
    rows_free(&owned->rows);
    free(owned->cells);
    free(owned);
}

static void op_release(uint64_t handle, const char *sql, size_t sql_length)
{
    connection *c = session_get(handle);
    if (c != NULL && valid_utf8((const unsigned char *) sql, sql_length)) {
        cache_remove(c, sql, sql_length, true);
    }
}

static int op_transaction(uint64_t handle, int operation, pam_pg_error *out)
{
    pg_error error = {{0}, NULL};
    connection *c = session_get(handle);
    bool ok;
    if (c == NULL) {
        ok = fail(&error, "08003", "The Postgres session is closed.");
    } else if (operation == 0) {
        ok = check(c, &error);
        if (ok && in_transaction(c)) {
            ok = fail(&error, "25001", "There is already an active transaction");
        }
        if (ok) {
            c->pending_begin = true;
        }
    } else {
        ok = finish_transaction(c, operation == 1 ? "COMMIT" : "ROLLBACK", &error);
    }
    if (!ok) {
        out_error(out, &error);
        return 0;
    }
    return 1;
}

static int op_status(uint64_t handle)
{
    connection *c = session_get(handle);
    if (c == NULL || c->broken || c->owner != getpid()) {
        return -1;
    }
    if (c->pending_begin || c->status == 'T') {
        return 1;
    }
    return c->status == 'E' ? 2 : 0;
}

static int op_parameter(uint64_t handle, const char *name, size_t length, char **value)
{
    connection *c = session_get(handle);
    if (c == NULL) {
        return 0;
    }
    for (size_t i = 0; i < c->parameter_count; i++) {
        if (strlen(c->parameter_names[i]) == length && memcmp(c->parameter_names[i], name, length) == 0) {
            *value = strdup(c->parameter_values[i]);
            return *value != NULL;
        }
    }
    return 0;
}

static void op_free_string(char *value) { free(value); }

static const pam_pg_ops pg_ops = {
    .version = PAM_PG_OPS_VERSION,
    .connect = op_connect,
    .close = op_close,
    .execute = op_execute,
    .result_free = op_result_free,
    .release = op_release,
    .transaction = op_transaction,
    .status = op_status,
    .parameter = op_parameter,
    .free_string = op_free_string,
};

void pamc_pg_register(void) { pam_php_register_pg_ops(&pg_ops); }
