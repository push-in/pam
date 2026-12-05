/*
 * OTLP/HTTP JSON trace export (port of src/otlp.rs).
 *
 * The loop thread only writes finished spans into a bounded single-producer
 * single-consumer ring (OTEL_BSP_MAX_QUEUE_SIZE) and never waits: a full ring
 * drops the span and counts it. One helper thread per worker batches spans
 * (OTEL_BSP_MAX_EXPORT_BATCH_SIZE / OTEL_BSP_SCHEDULE_DELAY) and posts them
 * with blocking sockets bounded by the export timeout. HTTPS uses OpenSSL
 * (already loaded by libphp) with peer and host name verification; plain HTTP
 * is accepted only for loopback collectors, as in Rust.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <netdb.h>
#include <netinet/in.h>
#include <openssl/err.h>
#include <openssl/ssl.h>
#include <openssl/x509v3.h>
#include <poll.h>
#include <pthread.h>
#include <stdatomic.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/eventfd.h>
#include <sys/socket.h>
#include <sys/time.h>
#include <time.h>
#include <unistd.h>

#include "edge.h"
#include "jsondom.h"
#include "pamc.h"

#define MAX_RESPONSE_BYTES 65536

typedef struct otlp_header {
    char *name;
    char *value;
} otlp_header;

static struct {
    bool enabled;
    bool https;
    char host[256];      /* without brackets */
    char authority[300]; /* Host header */
    char port[8];
    char *path;          /* path and query */
    otlp_header *headers;
    size_t header_count;
    char service[129];
    size_t queue_size;
    size_t batch_size;
    uint64_t delay_ms;
    uint64_t timeout_ms;
} config;

static edge_span *ring;
static _Atomic size_t ring_head; /* written by the loop thread */
static _Atomic size_t ring_tail; /* written by the exporter */
static int wake_fd = -1;
static pthread_t exporter;
static bool running;
static atomic_bool stopping;
static _Atomic uint64_t exported_total, dropped_total, error_total, rejected_total;

/* ---- configuration ---- */

static const char *env(const char *name)
{
    const char *value = getenv(name);
    return value;
}

static bool env_number(const char *name, const char *fallback, uint64_t fallback_value, uint64_t minimum, uint64_t maximum,
                       uint64_t *out, char *error, size_t error_size)
{
    const char *raw = env(name);
    if (raw == NULL && fallback != NULL) {
        raw = env(fallback);
    }
    if (raw == NULL) {
        *out = fallback_value;
        return true;
    }
    char *end = NULL;
    errno = 0;
    unsigned long long value = strtoull(raw, &end, 10);
    if (raw[0] == '\0' || raw[0] == '-' || raw[0] == '+' || *end != '\0' || errno != 0) {
        snprintf(error, error_size, "%s must be an integer", name);
        return false;
    }
    if (value < minimum || value > maximum) {
        snprintf(error, error_size, "%s must be between %llu and %llu", name, (unsigned long long) minimum,
                 (unsigned long long) maximum);
        return false;
    }
    *out = value;
    return true;
}

static int hex_value(char c)
{
    if (c >= '0' && c <= '9') {
        return c - '0';
    }
    if (c >= 'a' && c <= 'f') {
        return c - 'a' + 10;
    }
    if (c >= 'A' && c <= 'F') {
        return c - 'A' + 10;
    }
    return -1;
}

static void free_headers(void)
{
    for (size_t i = 0; i < config.header_count; i++) {
        free(config.headers[i].name);
        free(config.headers[i].value);
    }
    free(config.headers);
    config.headers = NULL;
    config.header_count = 0;
}

static bool parse_headers(const char *raw, char *error, size_t error_size)
{
    const char *at = raw;
    while (*at != '\0') {
        const char *comma = strchr(at, ',');
        size_t length = comma != NULL ? (size_t) (comma - at) : strlen(at);
        const char *entry = at;
        edge_trim(&entry, &length);
        at = comma != NULL ? comma + 1 : at + strlen(at);
        if (length == 0) {
            continue;
        }
        const char *equals = memchr(entry, '=', length);
        if (equals == NULL) {
            snprintf(error, error_size, "OTLP headers must use key=value entries");
            return false;
        }
        const char *name = entry;
        size_t name_length = (size_t) (equals - entry);
        const char *value = equals + 1;
        size_t value_length = length - name_length - 1;
        edge_trim(&name, &name_length);
        edge_trim(&value, &value_length);
        if (!edge_token(name, name_length)) {
            snprintf(error, error_size, "OTLP headers contain an invalid name");
            return false;
        }
        char *decoded = malloc(value_length + 1);
        if (decoded == NULL) {
            snprintf(error, error_size, "out of memory");
            return false;
        }
        size_t n = 0;
        for (size_t i = 0; i < value_length; i++) {
            if (value[i] == '%') {
                if (i + 2 >= value_length) {
                    free(decoded);
                    snprintf(error, error_size, "OTLP header contains invalid percent encoding");
                    return false;
                }
                int high = hex_value(value[i + 1]), low = hex_value(value[i + 2]);
                if (high < 0 || low < 0) {
                    free(decoded);
                    snprintf(error, error_size, "OTLP header contains invalid percent encoding");
                    return false;
                }
                decoded[n++] = (char) (high << 4 | low);
                i += 2;
            } else {
                decoded[n++] = value[i];
            }
        }
        decoded[n] = '\0';
        for (size_t i = 0; i < n; i++) {
            unsigned char c = (unsigned char) decoded[i];
            if ((c < 32 && c != '\t') || c == 127) {
                free(decoded);
                snprintf(error, error_size, "OTLP headers contain an invalid value");
                return false;
            }
        }
        otlp_header *grown = realloc(config.headers, (config.header_count + 1) * sizeof *grown);
        char *lowered = edge_strndup(name, name_length);
        if (grown == NULL || lowered == NULL) {
            free(decoded);
            free(lowered);
            if (grown != NULL) {
                config.headers = grown;
            }
            snprintf(error, error_size, "out of memory");
            return false;
        }
        config.headers = grown;
        for (char *p = lowered; *p != '\0'; p++) {
            *p = (char) (*p >= 'A' && *p <= 'Z' ? *p + 32 : *p);
        }
        /* HeaderMap::insert: a repeated name replaces the previous value */
        bool replaced = false;
        for (size_t i = 0; i < config.header_count && !replaced; i++) {
            if (strcmp(config.headers[i].name, lowered) == 0) {
                free(config.headers[i].value);
                config.headers[i].value = decoded;
                free(lowered);
                replaced = true;
            }
        }
        if (!replaced) {
            config.headers[config.header_count].name = lowered;
            config.headers[config.header_count].value = decoded;
            config.header_count++;
        }
    }
    return true;
}

static bool is_loopback(const char *host)
{
    if (strcasecmp(host, "localhost") == 0) {
        return true;
    }
    struct in_addr v4;
    struct in6_addr v6;
    if (inet_pton(AF_INET, host, &v4) == 1) {
        return (ntohl(v4.s_addr) >> 24) == 127;
    }
    if (inet_pton(AF_INET6, host, &v6) == 1) {
        return IN6_IS_ADDR_LOOPBACK(&v6);
    }
    return false;
}

static bool parse_endpoint(const char *raw, bool append_traces_path, char *error, size_t error_size)
{
    edge_buf value = {0};
    const char *start = raw;
    size_t length = strlen(raw);
    edge_trim(&start, &length);
    edge_buf_put(&value, start, length);
    if (append_traces_path) {
        while (value.length > 0 && value.data[value.length - 1] == '/') {
            value.data[--value.length] = '\0';
        }
        edge_buf_str(&value, "/v1/traces");
    }
    if (value.failed || value.data == NULL) {
        edge_buf_free(&value);
        snprintf(error, error_size, "OTLP endpoint is not a valid URI");
        return false;
    }
    const char *uri = value.data;
    const char *scheme_end = strstr(uri, "://");
    bool ok = true;
    for (const char *p = uri; *p != '\0' && ok; p++) {
        ok = (unsigned char) *p > ' ' && (unsigned char) *p < 127;
    }
    if (!ok) {
        edge_buf_free(&value);
        snprintf(error, error_size, "OTLP endpoint is not a valid URI");
        return false;
    }
    if (scheme_end == NULL || scheme_end == uri) {
        edge_buf_free(&value);
        snprintf(error, error_size, "OTLP endpoint requires a scheme");
        return false;
    }
    size_t scheme_length = (size_t) (scheme_end - uri);
    const char *authority = scheme_end + 3;
    size_t authority_length = strcspn(authority, "/?#");
    if (authority_length == 0) {
        edge_buf_free(&value);
        snprintf(error, error_size, "OTLP endpoint requires an authority");
        return false;
    }
    if (memchr(authority, '@', authority_length) != NULL) {
        edge_buf_free(&value);
        snprintf(error, error_size, "OTLP endpoint must not contain user information");
        return false;
    }
    char host[256];
    const char *port = NULL;
    size_t port_length = 0;
    if (authority[0] == '[') {
        const char *close = memchr(authority, ']', authority_length);
        if (close == NULL || (size_t) (close - authority - 1) >= sizeof host) {
            edge_buf_free(&value);
            snprintf(error, error_size, "OTLP endpoint is not a valid URI");
            return false;
        }
        memcpy(host, authority + 1, (size_t) (close - authority - 1));
        host[close - authority - 1] = '\0';
        if (close + 1 < authority + authority_length && close[1] == ':') {
            port = close + 2;
            port_length = authority_length - (size_t) (close + 2 - authority);
        }
    } else {
        const char *colon = memchr(authority, ':', authority_length);
        size_t host_length = colon != NULL ? (size_t) (colon - authority) : authority_length;
        if (host_length >= sizeof host) {
            edge_buf_free(&value);
            snprintf(error, error_size, "OTLP endpoint is not a valid URI");
            return false;
        }
        memcpy(host, authority, host_length);
        host[host_length] = '\0';
        if (colon != NULL) {
            port = colon + 1;
            port_length = authority_length - host_length - 1;
        }
    }
    bool https = scheme_length == 5 && strncasecmp(uri, "https", 5) == 0;
    bool http = scheme_length == 4 && strncasecmp(uri, "http", 4) == 0;
    if (!https && !(http && is_loopback(host))) {
        edge_buf_free(&value);
        snprintf(error, error_size, "OTLP endpoint must use HTTPS; HTTP is allowed only for loopback collectors");
        return false;
    }
    if (port_length > 5) {
        edge_buf_free(&value);
        snprintf(error, error_size, "OTLP endpoint is not a valid URI");
        return false;
    }
    config.https = https;
    snprintf(config.host, sizeof config.host, "%s", host);
    snprintf(config.authority, sizeof config.authority, "%.*s", (int) authority_length, authority);
    if (port != NULL && port_length > 0) {
        snprintf(config.port, sizeof config.port, "%.*s", (int) port_length, port);
    } else {
        snprintf(config.port, sizeof config.port, "%s", https ? "443" : "80");
    }
    const char *path = authority + authority_length;
    const char *hash = strchr(path, '#');
    size_t path_length = hash != NULL ? (size_t) (hash - path) : strlen(path);
    if (path_length == 0) {
        config.path = edge_strndup("/", 1);
    } else if (path[0] == '?') {
        config.path = malloc(path_length + 2);
        if (config.path != NULL) {
            config.path[0] = '/';
            memcpy(config.path + 1, path, path_length);
            config.path[path_length + 1] = '\0';
        }
    } else {
        config.path = edge_strndup(path, path_length);
    }
    edge_buf_free(&value);
    if (config.path == NULL) {
        snprintf(error, error_size, "out of memory");
        return false;
    }
    return true;
}

bool edge_otlp_configure(bool *enabled, char *error, size_t error_size)
{
    *enabled = false;
    free(config.path);
    config.path = NULL;
    free_headers();
    config.enabled = false;
    const char *traces = env("OTEL_EXPORTER_OTLP_TRACES_ENDPOINT");
    const char *global = env("OTEL_EXPORTER_OTLP_ENDPOINT");
    const char *raw = traces != NULL ? traces : global;
    if (raw == NULL) {
        return true;
    }
    const char *protocol = env("OTEL_EXPORTER_OTLP_TRACES_PROTOCOL");
    if (protocol == NULL) {
        protocol = env("OTEL_EXPORTER_OTLP_PROTOCOL");
    }
    if (protocol == NULL) {
        protocol = "http/protobuf";
    }
    if (strcmp(protocol, "http/json") != 0) {
        snprintf(error, error_size, "OTLP endpoint requires OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=http/json (got \"%s\")", protocol);
        return false;
    }
    if (!parse_endpoint(raw, traces == NULL, error, error_size)) {
        return false;
    }
    const char *headers = env("OTEL_EXPORTER_OTLP_TRACES_HEADERS");
    if (headers == NULL) {
        headers = env("OTEL_EXPORTER_OTLP_HEADERS");
    }
    if (headers != NULL && !parse_headers(headers, error, error_size)) {
        return false;
    }
    uint64_t queue, batch, delay, timeout;
    if (!env_number("OTEL_BSP_MAX_QUEUE_SIZE", NULL, 2048, 1, 65536, &queue, error, error_size)
        || !env_number("OTEL_BSP_MAX_EXPORT_BATCH_SIZE", NULL, queue < 512 ? queue : 512, 1, queue, &batch, error, error_size)
        || !env_number("OTEL_BSP_SCHEDULE_DELAY", NULL, 5000, 1, 60000, &delay, error, error_size)
        || !env_number("OTEL_EXPORTER_OTLP_TRACES_TIMEOUT", "OTEL_EXPORTER_OTLP_TIMEOUT", 10000, 1, 120000, &timeout, error,
                       error_size)) {
        return false;
    }
    const char *service = env("OTEL_SERVICE_NAME");
    if (service == NULL) {
        service = "pam";
    }
    size_t service_length = strlen(service);
    bool printable = service_length > 0 && service_length <= 128;
    for (size_t i = 0; i < service_length && printable; i++) {
        unsigned char c = (unsigned char) service[i];
        printable = c >= 32 && c != 127;
    }
    if (!printable) {
        snprintf(error, error_size, "OTEL_SERVICE_NAME must contain 1..128 printable characters");
        return false;
    }
    snprintf(config.service, sizeof config.service, "%s", service);
    config.queue_size = (size_t) queue;
    config.batch_size = (size_t) batch;
    config.delay_ms = delay;
    config.timeout_ms = timeout;
    config.enabled = true;
    *enabled = true;
    return true;
}

bool edge_otlp_enabled(void)
{
    return config.enabled;
}

void edge_otlp_counters(uint64_t *exported, uint64_t *dropped, uint64_t *errors, uint64_t *rejected)
{
    *exported = atomic_load_explicit(&exported_total, memory_order_relaxed);
    *dropped = atomic_load_explicit(&dropped_total, memory_order_relaxed);
    *errors = atomic_load_explicit(&error_total, memory_order_relaxed);
    *rejected = atomic_load_explicit(&rejected_total, memory_order_relaxed);
}

/* ---- payload ---- */

static void string_attribute(edge_buf *b, const char *key, const char *value)
{
    edge_buf_str(b, "{\"key\":");
    edge_buf_json_string(b, key, strlen(key));
    edge_buf_str(b, ",\"value\":{\"stringValue\":");
    edge_buf_json_string(b, value, strlen(value));
    edge_buf_str(b, "}}");
}

void edge_otlp_payload(const char *service, const edge_span *spans, size_t count, edge_buf *b)
{
    edge_buf_str(b, "{\"resourceSpans\":[{\"resource\":{\"attributes\":[");
    string_attribute(b, "service.name", service);
    edge_buf_char(b, ',');
    string_attribute(b, "service.version", PAMC_VERSION);
    edge_buf_str(b, "]},\"scopeSpans\":[{\"scope\":{\"name\":\"pam.runtime\",\"version\":");
    edge_buf_json_string(b, PAMC_VERSION, strlen(PAMC_VERSION));
    edge_buf_str(b, "},\"spans\":[");
    for (size_t i = 0; i < count; i++) {
        const edge_span *s = &spans[i];
        if (i > 0) {
            edge_buf_char(b, ',');
        }
        edge_buf_str(b, "{\"traceId\":");
        edge_buf_json_string(b, s->trace_id, strlen(s->trace_id));
        edge_buf_str(b, ",\"spanId\":");
        edge_buf_json_string(b, s->span_id, strlen(s->span_id));
        if (s->parent_span_id[0] != '\0') {
            edge_buf_str(b, ",\"parentSpanId\":");
            edge_buf_json_string(b, s->parent_span_id, strlen(s->parent_span_id));
        }
        edge_buf_str(b, ",\"name\":");
        char name[40];
        snprintf(name, sizeof name, "HTTP %s", s->method);
        edge_buf_json_string(b, name, strlen(name));
        edge_buf_printf(b, ",\"kind\":2,\"startTimeUnixNano\":\"%llu\",\"endTimeUnixNano\":\"%llu\",\"attributes\":[",
                        (unsigned long long) s->start_unix_nano, (unsigned long long) s->end_unix_nano);
        edge_buf_str(b, "{\"key\":\"http.request.method\",\"value\":{\"stringValue\":");
        edge_buf_json_string(b, s->method, strlen(s->method));
        edge_buf_printf(b, "}},{\"key\":\"http.response.status_code\",\"value\":{\"intValue\":\"%u\"}}", (unsigned) s->status);
        if (s->route[0] != '\0') {
            edge_buf_str(b, ",{\"key\":\"http.route\",\"value\":{\"stringValue\":");
            edge_buf_json_string(b, s->route, strlen(s->route));
            edge_buf_str(b, "}}");
        }
        edge_buf_printf(b, "],\"status\":{\"code\":%d},\"flags\":%u}", s->status >= 500 ? 2 : 0, (unsigned) s->flags);
    }
    edge_buf_str(b, "]}]}]}");
}

/* ---- export ---- */

void edge_otlp_export(const edge_span *span)
{
    if (!running) {
        return;
    }
    size_t head = atomic_load_explicit(&ring_head, memory_order_relaxed);
    size_t tail = atomic_load_explicit(&ring_tail, memory_order_acquire);
    if (head - tail >= config.queue_size) {
        atomic_fetch_add_explicit(&dropped_total, 1, memory_order_relaxed);
        return;
    }
    ring[head % config.queue_size] = *span;
    atomic_store_explicit(&ring_head, head + 1, memory_order_release);
    size_t queued = head + 1 - tail;
    if (queued == 1 || queued == config.batch_size) {
        uint64_t one = 1;
        ssize_t ignored = write(wake_fd, &one, sizeof one);
        (void) ignored;
    }
}

static uint64_t now_ms(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000u + (uint64_t) ts.tv_nsec / 1000000u;
}

/* Waits on the wake eventfd for at most timeout_ms (-1: forever). */
static void wait_wake(int timeout_ms)
{
    struct pollfd p = {.fd = wake_fd, .events = POLLIN};
    if (poll(&p, 1, timeout_ms) > 0) {
        uint64_t value;
        ssize_t ignored = read(wake_fd, &value, sizeof value);
        (void) ignored;
    }
}

static int connect_with_timeout(uint64_t deadline)
{
    struct addrinfo hints = {.ai_family = AF_UNSPEC, .ai_socktype = SOCK_STREAM}, *list = NULL;
    if (getaddrinfo(config.host, config.port, &hints, &list) != 0) {
        return -1;
    }
    int fd = -1;
    for (struct addrinfo *a = list; a != NULL && fd < 0; a = a->ai_next) {
        fd = socket(a->ai_family, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
        if (fd < 0) {
            continue;
        }
        if (connect(fd, a->ai_addr, a->ai_addrlen) != 0 && errno != EINPROGRESS) {
            close(fd);
            fd = -1;
            continue;
        }
        uint64_t now = now_ms();
        struct pollfd p = {.fd = fd, .events = POLLOUT};
        int error = 0;
        socklen_t length = sizeof error;
        if (now >= deadline || poll(&p, 1, (int) (deadline - now)) != 1
            || getsockopt(fd, SOL_SOCKET, SO_ERROR, &error, &length) != 0 || error != 0) {
            close(fd);
            fd = -1;
        }
    }
    freeaddrinfo(list);
    if (fd >= 0) {
        /* back to blocking I/O, bounded by the socket timeouts */
        int flags = fcntl(fd, F_GETFL);
        fcntl(fd, F_SETFL, flags & ~O_NONBLOCK);
        uint64_t now = now_ms();
        uint64_t left = deadline > now ? deadline - now : 1;
        struct timeval tv = {.tv_sec = (time_t) (left / 1000u), .tv_usec = (suseconds_t) (left % 1000u) * 1000};
        setsockopt(fd, SOL_SOCKET, SO_RCVTIMEO, &tv, sizeof tv);
        setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &tv, sizeof tv);
    }
    return fd;
}

typedef struct connection {
    int fd;
    SSL *ssl;
} connection;

static SSL_CTX *tls_context;

static bool tls_setup(void)
{
    if (tls_context != NULL) {
        return true;
    }
    tls_context = SSL_CTX_new(TLS_client_method());
    if (tls_context == NULL) {
        return false;
    }
    SSL_CTX_set_min_proto_version(tls_context, TLS1_2_VERSION);
    SSL_CTX_set_verify(tls_context, SSL_VERIFY_PEER, NULL);
    const char *bundle = getenv("SSL_CERT_FILE");
    if (bundle == NULL || SSL_CTX_load_verify_locations(tls_context, bundle, NULL) != 1) {
        static const char *const bundles[] = {"/etc/ssl/certs/ca-certificates.crt", "/etc/pki/tls/certs/ca-bundle.crt",
                                              "/etc/ssl/cert.pem", NULL};
        bool loaded = SSL_CTX_set_default_verify_paths(tls_context) == 1;
        for (int i = 0; bundles[i] != NULL; i++) {
            if (access(bundles[i], R_OK) == 0 && SSL_CTX_load_verify_locations(tls_context, bundles[i], NULL) == 1) {
                loaded = true;
                break;
            }
        }
        (void) loaded;
    }
    return true;
}

static bool open_connection(connection *c, uint64_t deadline)
{
    c->ssl = NULL;
    c->fd = connect_with_timeout(deadline);
    if (c->fd < 0) {
        return false;
    }
    if (!config.https) {
        return true;
    }
    if (!tls_setup() || (c->ssl = SSL_new(tls_context)) == NULL) {
        close(c->fd);
        return false;
    }
    SSL_set_fd(c->ssl, c->fd);
    SSL_set_tlsext_host_name(c->ssl, config.host);
    SSL_set1_host(c->ssl, config.host);
    if (SSL_connect(c->ssl) != 1) {
        SSL_free(c->ssl);
        close(c->fd);
        ERR_clear_error();
        return false;
    }
    return true;
}

static void close_connection(connection *c)
{
    if (c->ssl != NULL) {
        SSL_shutdown(c->ssl);
        SSL_free(c->ssl);
        ERR_clear_error();
    }
    if (c->fd >= 0) {
        close(c->fd);
    }
}

static bool send_all(connection *c, const char *data, size_t length)
{
    while (length > 0) {
        ssize_t n = c->ssl != NULL ? SSL_write(c->ssl, data, (int) (length > 1 << 30 ? 1 << 30 : length))
                                   : send(c->fd, data, length, MSG_NOSIGNAL);
        if (n <= 0) {
            if (c->ssl == NULL && n < 0 && errno == EINTR) {
                continue;
            }
            return false;
        }
        data += n;
        length -= (size_t) n;
    }
    return true;
}

static ssize_t receive(connection *c, char *buffer, size_t size)
{
    for (;;) {
        ssize_t n = c->ssl != NULL ? SSL_read(c->ssl, buffer, (int) size) : recv(c->fd, buffer, size, 0);
        if (n < 0 && c->ssl == NULL && errno == EINTR) {
            continue;
        }
        return n;
    }
}

/* Decodes a chunked body in place; false when malformed. */
static bool dechunk(char *body, size_t *length)
{
    size_t in = 0, out = 0, total = *length;
    for (;;) {
        char *line_end = memmem(body + in, total - in, "\r\n", 2);
        if (line_end == NULL) {
            return false;
        }
        size_t size = strtoul(body + in, NULL, 16);
        in = (size_t) (line_end - body) + 2;
        if (size == 0) {
            *length = out;
            return true;
        }
        if (in + size + 2 > total) {
            return false;
        }
        memmove(body + out, body + in, size);
        out += size;
        in += size + 2;
    }
}

/* One POST. Returns the HTTP status (0: transport failure) and the rejected span count. */
static int post(const edge_buf *body, uint64_t *rejected)
{
    *rejected = 0;
    uint64_t deadline = now_ms() + config.timeout_ms;
    connection c;
    if (!open_connection(&c, deadline)) {
        return 0;
    }
    edge_buf request = {0};
    edge_buf_printf(&request,
                    "POST %s HTTP/1.1\r\nhost: %s\r\ncontent-type: application/json\r\nuser-agent: pam/%s\r\n"
                    "content-length: %zu\r\nconnection: close\r\n",
                    config.path, config.authority, PAMC_VERSION, body->length);
    for (size_t i = 0; i < config.header_count; i++) {
        edge_buf_printf(&request, "%s: %s\r\n", config.headers[i].name, config.headers[i].value);
    }
    edge_buf_str(&request, "\r\n");
    bool sent = !request.failed && send_all(&c, request.data, request.length) && send_all(&c, body->data, body->length);
    edge_buf_free(&request);
    if (!sent) {
        close_connection(&c);
        return 0;
    }
    size_t capacity = MAX_RESPONSE_BYTES + 16384, used = 0;
    char *response = malloc(capacity + 1);
    if (response == NULL) {
        close_connection(&c);
        return 0;
    }
    bool overflow = false;
    for (;;) {
        if (used == capacity) {
            overflow = true;
            break;
        }
        ssize_t n = receive(&c, response + used, capacity - used);
        if (n <= 0) {
            break;
        }
        used += (size_t) n;
        if (now_ms() > deadline) {
            break;
        }
    }
    close_connection(&c);
    response[used] = '\0';
    int status = 0;
    if (used < 12 || strncmp(response, "HTTP/1.", 7) != 0) {
        free(response);
        return 0;
    }
    status = atoi(response + 9);
    char *head_end = strstr(response, "\r\n\r\n");
    if (status >= 200 && status < 300) {
        if (head_end == NULL || overflow) {
            free(response);
            return -1; /* unreadable success: an error, not retried */
        }
        char *payload = head_end + 4;
        size_t payload_length = used - (size_t) (payload - response);
        *head_end = '\0';
        bool chunked = strcasestr(response, "\r\ntransfer-encoding: chunked") != NULL;
        if (chunked && !dechunk(payload, &payload_length)) {
            free(response);
            return -1;
        }
        payload[payload_length] = '\0';
        if (payload_length > MAX_RESPONSE_BYTES) {
            free(response);
            return -1;
        }
        if (payload_length > 0) {
            jdoc doc;
            if (!jdoc_parse(&doc, payload, payload_length)) {
                free(response);
                return -1;
            }
            const jnode *partial = jobj_get(doc.root, "partialSuccess");
            const jnode *count = partial != NULL ? jobj_get(partial, "rejectedSpans") : NULL;
            if (count != NULL && count->type == J_NUMBER && count->is_integer && count->integer >= 0) {
                *rejected = (uint64_t) count->integer;
            }
            jdoc_free(&doc);
        }
    }
    free(response);
    return status;
}

static bool retryable(int status)
{
    return status == 0 || status == 429 || status == 502 || status == 503 || status == 504;
}

static void send_batch(const edge_span *spans, size_t count)
{
    edge_buf body = {0};
    edge_otlp_payload(config.service, spans, count, &body);
    if (body.failed) {
        edge_buf_free(&body);
        atomic_fetch_add(&error_total, 1);
        atomic_fetch_add(&dropped_total, count);
        return;
    }
    bool delivered = false;
    uint64_t rejected = 0;
    for (unsigned attempt = 0; attempt < 3 && !atomic_load(&stopping); attempt++) {
        int status = post(&body, &rejected);
        if (status >= 200 && status < 300) {
            delivered = true;
            break;
        }
        if (!retryable(status)) {
            break;
        }
        if (attempt < 2) {
            uint64_t pause = 100u * (1u << attempt) + body.length % 47;
            struct timespec ts = {.tv_sec = (time_t) (pause / 1000u), .tv_nsec = (long) (pause % 1000u) * 1000000L};
            nanosleep(&ts, NULL);
        }
    }
    edge_buf_free(&body);
    if (delivered) {
        atomic_fetch_add(&exported_total, count > rejected ? count - rejected : 0);
        atomic_fetch_add(&rejected_total, rejected);
    } else {
        atomic_fetch_add(&error_total, 1);
        atomic_fetch_add(&dropped_total, count);
    }
}

static void *run(void *unused)
{
    (void) unused;
    edge_span *batch = malloc(config.batch_size * sizeof *batch);
    if (batch == NULL) {
        return NULL;
    }
    while (!atomic_load(&stopping)) {
        size_t tail = atomic_load_explicit(&ring_tail, memory_order_relaxed);
        if (atomic_load_explicit(&ring_head, memory_order_acquire) == tail) {
            wait_wake(-1);
            continue;
        }
        /* the first span is here: wait for a full batch or the delay */
        uint64_t deadline = now_ms() + config.delay_ms;
        for (;;) {
            size_t queued = atomic_load_explicit(&ring_head, memory_order_acquire) - tail;
            uint64_t now = now_ms();
            if (queued >= config.batch_size || now >= deadline || atomic_load(&stopping)) {
                break;
            }
            wait_wake((int) (deadline - now));
        }
        size_t head = atomic_load_explicit(&ring_head, memory_order_acquire);
        size_t count = head - tail;
        if (count > config.batch_size) {
            count = config.batch_size;
        }
        for (size_t i = 0; i < count; i++) {
            batch[i] = ring[(tail + i) % config.queue_size];
        }
        atomic_store_explicit(&ring_tail, tail + count, memory_order_release);
        send_batch(batch, count);
    }
    free(batch);
    return NULL;
}

void edge_otlp_start(void)
{
    if (!config.enabled || running) {
        return;
    }
    ring = calloc(config.queue_size, sizeof *ring);
    wake_fd = eventfd(0, EFD_NONBLOCK | EFD_CLOEXEC);
    if (ring == NULL || wake_fd < 0) {
        free(ring);
        ring = NULL;
        if (wake_fd >= 0) {
            close(wake_fd);
            wake_fd = -1;
        }
        return;
    }
    atomic_store(&ring_head, 0);
    atomic_store(&ring_tail, 0);
    atomic_store(&stopping, false);
    pthread_attr_t attributes;
    pthread_attr_init(&attributes);
    pthread_attr_setstacksize(&attributes, 512 * 1024);
    running = pthread_create(&exporter, &attributes, run, NULL) == 0;
    pthread_attr_destroy(&attributes);
    if (!running) {
        free(ring);
        ring = NULL;
        close(wake_fd);
        wake_fd = -1;
    }
}

void edge_otlp_stop(void)
{
    if (running) {
        atomic_store(&stopping, true);
        uint64_t one = 1;
        ssize_t ignored = write(wake_fd, &one, sizeof one);
        (void) ignored;
        pthread_join(exporter, NULL);
        running = false;
        free(ring);
        ring = NULL;
        close(wake_fd);
        wake_fd = -1;
    }
    if (tls_context != NULL) {
        SSL_CTX_free(tls_context);
        tls_context = NULL;
    }
    free(config.path);
    config.path = NULL;
    free_headers();
}
