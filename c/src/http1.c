/*
 * HTTP/1.1 transport.
 *
 * Memory rules:
 *  - connections and 16 KiB read buffers are pooled; a connection goes back
 *    to the pool only after the current event batch (pamc_release_later);
 *  - a keep-alive connection holds a read buffer and a request_scratch (the
 *    head being written, the header views, the output queue) only while it
 *    has a request to read or answer: once it waits for the next one with
 *    nothing unread or unwritten, both go back to their pools (or to malloc
 *    past the pool sizes), and the next read takes them again. 10k idle
 *    keep-alives then cost 10k small connection structs;
 *  - while PHP holds a request, its method/target/headers/body point into the
 *    read buffer, so the buffer is never moved, compacted or grown until the
 *    request ends; reading pauses when it is full (TCP backpressure);
 *  - responses are written with writev() from the buffers PHP produced.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <netinet/in.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <time.h>
#include <unistd.h>

#include "decimal.h"
#include "http1.h"
#include "http1_scan.h"
#include "loop.h"
#include "request.h"
#include "hooks.h"
#include "upload.h"

#define READ_BUFFER_SIZE (16 * 1024)
/* free read buffers (and request scratches) kept for reuse: enough for the
 * requests in flight of a busy worker; past it they are freed
 * (pamc_http1_take_freed_bytes) */
#define READ_BUFFER_POOL 128
#define MAX_REQUEST_HEADERS 256
#define OUT_SLOTS 24
/* pipelined responses gathered into one write (see cork_response()) */
#define CORK_RESPONSE_MAX 4096
#define CORK_MAX (64 * 1024)
#define KEEP_ALIVE_IDLE_MS 75000 /* a connection that never sent a request */
/* hyper's HTTP/1 limits (proto/h1/role.rs, io.rs): past them the head is
 * refused before src/server.rs sees it */
#define HYPER_MAX_HEADERS 100
#define HYPER_MAX_URI 65534
#define HYPER_MAX_HEAD (8192 + 4096 * 100)

/* What a connection needs only while it reads or answers a request (13 KiB):
 * taken from a pool when a request starts, given back with the read buffer
 * when the connection goes idle (memory rules above). */
typedef struct request_scratch {
    char head[4096];
    struct iovec out[OUT_SLOTS];
    char *owned[OUT_SLOTS];
    char chunk_prefix[24];
    pamc_header_view headers[MAX_REQUEST_HEADERS];
    pamc_request_input input; /* views of the active request (valid until it ends) */
    struct request_scratch *next_free;
} request_scratch;

typedef struct connection {
    pamc_watch watch;
    pamc_timer timer;
    int fd;
    const pamc_io *io;
    void *io_ctx;
    const char *scheme;
    char *in;
    size_t in_capacity, in_length, in_offset;
    request_scratch *s; /* NULL while idle */
    /* output queue (in s) */
    int out_count;
    int owned_count;
    /* small responses answered inside the parse loop while more requests
     * wait in `in`: they leave in one write when the loop stops. Only ever
     * non-empty inside connection_try_parse(); always older than `out`. */
    char *cork;
    size_t cork_length, cork_capacity;
    /* current request */
    pamc_request *active;
    size_t active_consumed;   /* bytes of `in` the active request occupies */
    char *body_copy;          /* decoded chunked body, when chunked */
    pamc_upload *upload;      /* multipart body being streamed to disk (upload.c) */
    uint64_t started_us;
    bool keep_alive;
    bool head_only;
    bool streaming;
    bool chunked;
    bool discard_body;
    bool waiting_drain;
    /* state */
    bool parsing;
    bool read_paused;
    bool close_after_write;
    bool closed;
    bool want_write;
    bool peer_eof; /* the client sent FIN: no more input will arrive */
    bool served;          /* answered a request: idle keep-alive ends after the header read timeout */
    bool body_timed_out;  /* the body read deadline passed: answer 408 */
    bool continue_sent;   /* 100 Continue already written for this request */
    int minor;            /* HTTP/1.x minor version of the current request */
    size_t head_scanned;  /* bytes of the pending head already searched */
    char remote[64];
    uint16_t remote_port;
    /* absolute deadlines of the request being read (0 = not started): a
     * client trickling bytes must not push them back */
    uint64_t header_deadline;
    uint64_t body_deadline;
    size_t chunk_scan_at, chunk_scan_total; /* see decode_chunked() */
    struct connection *next_free;
} connection;

static pamc_server_config cfg;
static connection *free_connections;
static size_t free_connection_count;
static char **free_buffers;
static size_t free_buffer_count, free_buffer_capacity;
static size_t freed_buffer_bytes; /* buffers and scratches freed past their pools since the last take */
static request_scratch *free_scratches;
static size_t free_scratch_count;
static size_t open_connections;
static bool draining;
static char date_line[64];
static time_t date_second;

static void connection_try_parse(connection *c);
static bool connection_flush(connection *c);
static void connection_close(connection *c);
static void connection_readable_events(connection *c, uint32_t events_hint);
#define connection_readable(c) connection_readable_events((c), PAMC_HANGUP)
static bool connection_upload_step(connection *c);

/* ---- plain I/O ---- */

static ssize_t plain_recv(void *ctx, int fd, void *buffer, size_t length)
{
    (void) ctx;
    return recv(fd, buffer, length, 0);
}

static ssize_t plain_writev(void *ctx, int fd, const struct iovec *iov, int count)
{
    (void) ctx;
    struct msghdr message = {.msg_iov = (struct iovec *) iov, .msg_iovlen = (size_t) count};
    return sendmsg(fd, &message, MSG_NOSIGNAL);
}

static const pamc_io plain_io = {.recv = plain_recv, .writev = plain_writev};

/* ---- pools ---- */

static char *buffer_take(void)
{
    if (free_buffer_count > 0) {
        return free_buffers[--free_buffer_count];
    }
    return malloc(READ_BUFFER_SIZE);
}

static void buffer_give(char *buffer, size_t capacity)
{
    if (buffer == NULL) {
        return;
    }
    if (capacity != READ_BUFFER_SIZE || free_buffer_count >= READ_BUFFER_POOL) {
        free(buffer);
        freed_buffer_bytes += capacity;
        return;
    }
    if (free_buffer_count == free_buffer_capacity) {
        size_t next = free_buffer_capacity == 0 ? 64 : free_buffer_capacity * 2;
        char **grown = realloc(free_buffers, next * sizeof *grown);
        if (grown == NULL) {
            free(buffer);
            return;
        }
        free_buffers = grown;
        free_buffer_capacity = next;
    }
    free_buffers[free_buffer_count++] = buffer;
}

static bool scratch_attach(connection *c)
{
    if (c->s != NULL) {
        return true;
    }
    request_scratch *s = free_scratches;
    if (s != NULL) {
        free_scratches = s->next_free;
        free_scratch_count--;
    } else {
        s = malloc(sizeof *s);
        if (s == NULL) {
            return false;
        }
    }
    c->s = s;
    return true;
}

/* Only with nothing queued: the output queue and the request's views live in it. */
static void scratch_detach(connection *c)
{
    request_scratch *s = c->s;
    if (s == NULL) {
        return;
    }
    c->s = NULL;
    if (free_scratch_count >= READ_BUFFER_POOL) {
        free(s);
        freed_buffer_bytes += sizeof *s;
        return;
    }
    s->next_free = free_scratches;
    free_scratches = s;
    free_scratch_count++;
}

static void release_connection(void *data)
{
    connection *c = data;
    /* with the connection, not at the close: a later event of the batch, or
     * the request being abandoned, may still read the views in it */
    scratch_detach(c);
    if (free_connection_count >= 1024) {
        free(c);
        return;
    }
    c->next_free = free_connections;
    free_connections = c;
    free_connection_count++;
}

void pamc_http1_release_pools(void)
{
    while (free_connections != NULL) {
        connection *next = free_connections->next_free;
        free(free_connections);
        free_connections = next;
    }
    free_connection_count = 0;
    while (free_buffer_count > 0) {
        free(free_buffers[--free_buffer_count]);
    }
    free(free_buffers);
    free_buffers = NULL;
    free_buffer_capacity = 0;
    while (free_scratches != NULL) {
        request_scratch *next = free_scratches->next_free;
        free(free_scratches);
        free_scratches = next;
    }
    free_scratch_count = 0;
}

size_t pamc_http1_connections(void)
{
    return open_connections;
}

size_t pamc_http1_take_freed_bytes(void)
{
    size_t freed = freed_buffer_bytes;
    freed_buffer_bytes = 0;
    return freed;
}

void pamc_http1_configure(const pamc_server_config *config)
{
    cfg = *config;
}

/* ---- helpers ---- */

static uint64_t monotonic_us(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000000u + (uint64_t) ts.tv_nsec / 1000u;
}

static const char *date_header(void)
{
    time_t now = time(NULL);
    if (now != date_second) {
        date_second = now;
        struct tm tm;
        gmtime_r(&now, &tm);
        strftime(date_line, sizeof date_line, "date: %a, %d %b %Y %H:%M:%S GMT\r\n", &tm);
    }
    return date_line;
}

static const char *reason_phrase(int status)
{
    switch (status) {
    case 100: return "Continue";
    case 101: return "Switching Protocols";
    case 200: return "OK";
    case 201: return "Created";
    case 202: return "Accepted";
    case 203: return "Non-Authoritative Information";
    case 204: return "No Content";
    case 206: return "Partial Content";
    case 301: return "Moved Permanently";
    case 302: return "Found";
    case 303: return "See Other";
    case 304: return "Not Modified";
    case 307: return "Temporary Redirect";
    case 308: return "Permanent Redirect";
    case 400: return "Bad Request";
    case 401: return "Unauthorized";
    case 403: return "Forbidden";
    case 404: return "Not Found";
    case 405: return "Method Not Allowed";
    case 408: return "Request Timeout";
    case 409: return "Conflict";
    case 410: return "Gone";
    case 411: return "Length Required";
    case 413: return "Payload Too Large";
    case 414: return "URI Too Long";
    case 415: return "Unsupported Media Type";
    case 422: return "Unprocessable Entity";
    case 429: return "Too Many Requests";
    case 431: return "Request Header Fields Too Large";
    case 500: return "Internal Server Error";
    case 501: return "Not Implemented";
    case 502: return "Bad Gateway";
    case 503: return "Service Unavailable";
    case 504: return "Gateway Timeout";
    default: return "";
    }
}

static bool header_is(const char *name, size_t length, const char *literal)
{
    size_t literal_length = strlen(literal);
    return length == literal_length && strncasecmp(name, literal, length) == 0;
}

/* header block builder: inline buffer first, heap when larger */
typedef struct head_builder {
    char *data;
    size_t length, capacity;
    bool heap, failed;
} head_builder;

static void head_append(head_builder *b, const char *bytes, size_t length)
{
    if (b->failed) {
        return;
    }
    if (b->length + length > b->capacity) {
        size_t next = (b->length + length) * 2;
        char *grown = b->heap ? realloc(b->data, next) : malloc(next);
        if (grown == NULL) {
            b->failed = true;
            return;
        }
        if (!b->heap) {
            memcpy(grown, b->data, b->length);
        }
        b->data = grown;
        b->capacity = next;
        b->heap = true;
    }
    memcpy(b->data + b->length, bytes, length);
    b->length += length;
}

static void head_append_str(head_builder *b, const char *text)
{
    head_append(b, text, strlen(text));
}

/* "HTTP/1.x <status> <reason>\r\n", the bytes "%d %s" would give */
static void append_status_line(head_builder *b, int minor, int status)
{
    const char *reason = reason_phrase(status);
    size_t reason_length = strlen(reason);
    /* "HTTP/1.x " + an int + ' ' + the longest reason phrase (31 bytes) + CRLF */
    char line[64];
    memcpy(line, minor == 0 ? "HTTP/1.0 " : "HTTP/1.1 ", 9);
    size_t n = 9 + pamc_decimal_i64(line + 9, status);
    line[n++] = ' ';
    memcpy(line + n, reason, reason_length);
    n += reason_length;
    memcpy(line + n, "\r\n", 2);
    head_append(b, line, n + 2);
}

static bool queue(connection *c, void *base, size_t length, char *owned)
{
    int limit = c->cork_length > 0 ? OUT_SLOTS - 1 : OUT_SLOTS; /* connection_flush() puts the cork first */
    if (c->out_count >= limit || (owned != NULL && c->owned_count >= limit)) {
        pamc_owned_free(owned);
        return false;
    }
    if (length > 0) {
        c->s->out[c->out_count++] = (struct iovec) {base, length};
    }
    if (owned != NULL) {
        c->s->owned[c->owned_count++] = owned;
    }
    return true;
}

static bool queue_head(connection *c, head_builder *b)
{
    if (b->failed) {
        if (b->heap) {
            free(b->data);
        }
        return false;
    }
    return queue(c, b->data, b->length, b->heap ? b->data : NULL);
}

static void release_output(connection *c)
{
    for (int i = 0; i < c->owned_count; i++) {
        pamc_owned_free(c->s->owned[i]);
    }
    c->owned_count = 0;
    c->out_count = 0;
}

static bool cork_append(connection *c, const void *data, size_t length)
{
    if (c->cork_length + length > c->cork_capacity) {
        size_t next = c->cork_capacity > 0 ? c->cork_capacity : 8192;
        while (next < c->cork_length + length) {
            next *= 2;
        }
        char *grown = realloc(c->cork, next);
        if (grown == NULL) {
            return false;
        }
        c->cork = grown;
        c->cork_capacity = next;
    }
    memcpy(c->cork + c->cork_length, data, length);
    c->cork_length += length;
    return true;
}

/* Pipelining: the response just queued is small and the client already sent
 * more. Copy it behind the earlier ones instead of writing it now: the parse
 * loop goes on with the next request, and connection_flush() writes the whole
 * batch at once when the loop stops (one write per response made 16 requests
 * in flight 5-11x slower than actix and may-minihttp, which write one per
 * batch). Without input waiting the response leaves at once, as before.
 * Returns false when the response stays queued, to be written now. */
static bool cork_response(connection *c)
{
    if (!c->parsing || c->closed || c->close_after_write || c->in_offset >= c->in_length) {
        return false;
    }
    size_t total = 0;
    for (int i = 0; i < c->out_count; i++) {
        total += c->s->out[i].iov_len;
    }
    if (total > CORK_RESPONSE_MAX || c->cork_length + total > CORK_MAX) {
        return false;
    }
    size_t before = c->cork_length;
    for (int i = 0; i < c->out_count; i++) {
        if (!cork_append(c, c->s->out[i].iov_base, c->s->out[i].iov_len)) {
            c->cork_length = before; /* the response is still whole in `out` */
            return false;
        }
    }
    release_output(c);
    return true;
}

/* The corked responses go first: they are older than anything in `out`
 * (queue() keeps a slot free for them). */
static void uncork(connection *c)
{
    if (c->cork_length == 0) {
        return;
    }
    memmove(c->s->out + 1, c->s->out, (size_t) c->out_count * sizeof *c->s->out);
    c->s->out[0] = (struct iovec) {c->cork, c->cork_length};
    c->out_count++;
    c->s->owned[c->owned_count++] = c->cork; /* freed once written */
    c->cork = NULL;
    c->cork_length = 0;
    c->cork_capacity = 0;
}

static void simple_response(connection *c, int status, const char *message, bool close_connection)
{
    head_builder b = {.data = c->s->head, .capacity = sizeof c->s->head};
    char line[160];
    size_t body_length = strlen(message) + 1;
    int n = snprintf(line, sizeof line, "HTTP/1.1 %d %s\r\ncontent-type: text/plain; charset=utf-8\r\ncontent-length: %zu\r\n",
                     status, reason_phrase(status), body_length);
    head_append(&b, line, (size_t) n);
    head_append_str(&b, date_header());
    if (close_connection) {
        head_append_str(&b, "connection: close\r\n");
    }
    head_append(&b, "\r\n", 2);
    head_append(&b, message, strlen(message));
    head_append(&b, "\n", 1);
    c->close_after_write = c->close_after_write || close_connection;
    if (!queue_head(c, &b)) {
        connection_close(c);
        return;
    }
    connection_flush(c);
}

/* hyper's automatic answer to a head it cannot parse (proto/h1/role.rs
 * on_error): no body, and the connection closes. */
static void protocol_error(connection *c, int status)
{
    head_builder b = {.data = c->s->head, .capacity = sizeof c->s->head};
    char line[160];
    int n = snprintf(line, sizeof line, "HTTP/1.1 %d %s\r\nconnection: close\r\ncontent-length: 0\r\n", status,
                     reason_phrase(status));
    head_append(&b, line, (size_t) n);
    head_append_str(&b, date_header());
    head_append(&b, "\r\n", 2);
    c->close_after_write = true;
    if (!queue_head(c, &b)) {
        connection_close(c);
        return;
    }
    connection_flush(c);
}

static void reset_read_state(connection *c)
{
    c->header_deadline = 0;
    c->body_deadline = 0;
    c->chunk_scan_at = 0;
    c->chunk_scan_total = 0;
    c->body_timed_out = false;
    c->continue_sent = false;
    c->head_scanned = 0;
}

/* The views of a parsed head (method, target, headers): errors answered
 * before the body is read use them like a request PHP would see. */
static void set_input(connection *c, const char *method, size_t method_length, const char *target, size_t target_length,
                      size_t header_count, int minor)
{
    c->s->input = (pamc_request_input) {
        .method = method,
        .method_length = method_length,
        .target = target,
        .target_length = target_length,
        .headers = c->s->headers,
        .header_count = header_count,
        .protocol_version = minor == 0 ? "1.0" : "1.1",
        .scheme = c->scheme,
        .remote_address = c->remote,
        .remote_port = c->remote_port,
    };
    c->minor = minor;
}

static void responder_respond(void *transport, const pamc_response_head *head, const struct iovec *parts, int part_count,
                              size_t body_length, char *owned);

/* An error src/server.rs answers itself for a parsed head (431, 413, 408,
 * PHP failures): JSON with the telemetry and CORS headers of any response.
 * The caller sets c->active_consumed (what to skip) and close_after_write. */
static void answer_error(connection *c, int status, const char *message, unsigned flags)
{
    pamc_error_reply reply;
    pamc_error_reply_build(status, message, &reply);
    if (reply.body == NULL) {
        c->active_consumed = 0;
        protocol_error(c, 503);
        return;
    }
    c->s->input.answer_flags |= flags;
    if (c->s->input.request_id[0] == '\0') {
        pamc_request_identify(&c->s->input);
    }
    pamc_header_view headers[2];
    size_t count = 0;
    if (reply.content_type != NULL) {
        headers[count++] = (pamc_header_view) {"content-type", 12, reply.content_type, strlen(reply.content_type)};
    }
    if (reply.retry_after != NULL) {
        headers[count++] = (pamc_header_view) {"retry-after", 11, reply.retry_after, strlen(reply.retry_after)};
    }
    pamc_response_head head = {.status = status, .headers = headers, .header_count = count};
    struct iovec part = {reply.body, reply.body_length};
    reset_read_state(c);
    pamc_timer_stop(&c->timer);
    responder_respond(c, &head, &part, 1, reply.body_length, reply.body);
}

/* ---- request end bookkeeping ---- */

static void request_ended(connection *c)
{
    c->active = NULL;
    c->served = true;
    free(c->body_copy);
    c->body_copy = NULL;
    c->in_offset += c->active_consumed;
    c->active_consumed = 0;
    c->streaming = false;
    c->waiting_drain = false;
    pamc_upload_end(c->upload); /* deletes the files PHP did not move */
    c->upload = NULL;
}

/* A connection waiting for its next request with nothing unread or unwritten
 * gives its read buffer and its scratch back (memory rules above); the next
 * read takes a buffer, the next parse a scratch. */
static void release_idle_input(connection *c)
{
    if (c->in == NULL || c->closed || c->parsing || c->active != NULL || c->upload != NULL || c->out_count > 0
        || c->cork_length > 0 || c->read_paused || c->in_length != c->in_offset) {
        return;
    }
    /* an empty cork left by a failed cork_response() must not stay on an
     * idle connection either */
    free(c->cork);
    c->cork = NULL;
    c->cork_capacity = 0;
    scratch_detach(c);
    buffer_give(c->in, c->in_capacity);
    c->in = NULL;
    c->in_capacity = 0;
    c->in_length = 0;
    c->in_offset = 0;
    c->head_scanned = 0;
}

/* After a response finished asynchronously, continue with the next request. */
static void continue_connection(connection *c)
{
    if (c->closed || c->parsing) {
        return; /* the parse loop on the stack continues by itself */
    }
    if (c->out_count == 0) {
        if (c->read_paused) {
            c->read_paused = false;
            connection_readable(c);
        } else {
            connection_try_parse(c);
            release_idle_input(c);
        }
    }
}

/* ---- responder ---- */

/* The Content-Length PHP set, when it is one plain decimal number. */
static size_t declared_content_length(const pamc_response_head *head, size_t fallback)
{
    for (size_t i = 0; i < head->header_count; i++) {
        const pamc_header_view *h = &head->headers[i];
        if (!header_is(h->name, h->name_length, "content-length")) {
            continue;
        }
        size_t value = 0;
        if (h->value_length == 0 || h->value_length > 19) {
            return fallback;
        }
        for (size_t j = 0; j < h->value_length; j++) {
            if (h->value[j] < '0' || h->value[j] > '9') {
                return fallback;
            }
            value = value * 10 + (size_t) (h->value[j] - '0');
        }
        return value;
    }
    return fallback;
}

/* hyper's Connection header: `close` for an HTTP/1.1 connection that ends,
 * `keep-alive` for an HTTP/1.0 one that stays; it comes before Date. */
static void append_connection(head_builder *b, const connection *c, bool keep_alive)
{
    if (c->minor == 0 ? keep_alive : !keep_alive) {
        head_append_str(b, keep_alive ? "connection: keep-alive\r\n" : "connection: close\r\n");
    }
}

static void responder_respond(void *transport, const pamc_response_head *head, const struct iovec *parts, int part_count,
                              size_t body_length, char *owned)
{
    connection *c = transport;
    bool keep_alive = c->keep_alive && !draining;
    bool head_only = c->head_only;
    uint64_t duration_us = monotonic_us() - c->started_us;
    pamc_hook_after_response(&c->s->input, head, parts, part_count, body_length, duration_us);
    head = pamc_hook_response_head(&c->s->input, head, false, duration_us);
    head_builder b = {.data = c->s->head, .capacity = sizeof c->s->head};
    append_status_line(&b, c->minor, head->status);
    for (size_t i = 0; i < head->header_count; i++) {
        const pamc_header_view *h = &head->headers[i];
        if (header_is(h->name, h->name_length, "content-length") || header_is(h->name, h->name_length, "transfer-encoding")
            || header_is(h->name, h->name_length, "connection") || header_is(h->name, h->name_length, "date")
            || !pamc_header_line_safe(h)) {
            continue;
        }
        head_append(&b, h->name, h->name_length);
        head_append(&b, ": ", 2);
        head_append(&b, h->value, h->value_length);
        head_append(&b, "\r\n", 2);
    }
    bool no_body = head->status == 204 || head->status == 304 || (head->status >= 100 && head->status < 200);
    /* HEAD whose body PHP emptied (Symfony's prepare(), Nimbus) without
     * declaring a length: no content-length, since 0 is not the GET body's
     * size (RFC 9110 8.6) */
    if (!no_body && !(head_only && body_length == 0 && !head->has_content_length)) {
        size_t length = body_length;
        if (head_only && body_length == 0) {
            /* HEAD: the length PHP declared for the GET body it dropped
             * (Symfony's prepare()), as hyper kept it in the Rust server */
            length = declared_content_length(head, body_length);
        }
        char line[16 + PAMC_DECIMAL_MAX + 2];
        memcpy(line, "content-length: ", 16);
        size_t n = 16 + pamc_decimal_u64(line + 16, length);
        memcpy(line + n, "\r\n", 2);
        head_append(&b, line, n + 2);
    }
    append_connection(&b, c, keep_alive);
    head_append_str(&b, date_header());
    head_append(&b, "\r\n", 2);
    c->close_after_write = c->close_after_write || !keep_alive;
    /* the head is built: the request's views (header values echoed in it,
     * an upload's copies) are no longer needed */
    request_ended(c);
    if (!queue_head(c, &b)) {
        pamc_owned_free(owned);
        simple_response(c, 500, "response headers too large", true);
        return;
    }
    struct iovec joined_part;
    if (!head_only && !no_body && part_count > OUT_SLOTS - 2) {
        /* more parts than iovec slots: join them (the head is already copied,
         * so nothing points into `owned` any more) */
        char *joined = malloc(body_length > 0 ? body_length : 1);
        if (joined == NULL) {
            pamc_owned_free(owned);
            connection_close(c);
            return;
        }
        size_t at = 0;
        for (int i = 0; i < part_count && at + parts[i].iov_len <= body_length; i++) {
            memcpy(joined + at, parts[i].iov_base, parts[i].iov_len);
            at += parts[i].iov_len;
        }
        pamc_owned_free(owned);
        owned = joined;
        joined_part = (struct iovec) {joined, at};
        parts = &joined_part;
        part_count = 1;
    }
    bool queued = true;
    if (!head_only && !no_body) {
        for (int i = 0; i < part_count && queued; i++) {
            queued = queue(c, parts[i].iov_base, parts[i].iov_len, NULL);
        }
    }
    if (!queued) {
        pamc_owned_free(owned);
        connection_close(c);
        return;
    }
    if (!queue(c, NULL, 0, owned)) {
        connection_close(c);
        return;
    }
    if (cork_response(c)) {
        return; /* the parse loop on the stack answers the next request */
    }
    if (connection_flush(c)) {
        continue_connection(c);
    }
}

static bool responder_stream_start(void *transport, const pamc_response_head *head)
{
    connection *c = transport;
    bool keep_alive = c->keep_alive && !draining;
    head = pamc_hook_response_head(&c->s->input, head, true, monotonic_us() - c->started_us);
    head_builder b = {.data = c->s->head, .capacity = sizeof c->s->head};
    append_status_line(&b, c->minor, head->status);
    for (size_t i = 0; i < head->header_count; i++) {
        const pamc_header_view *h = &head->headers[i];
        if (header_is(h->name, h->name_length, "transfer-encoding") || header_is(h->name, h->name_length, "connection")
            || header_is(h->name, h->name_length, "date") || !pamc_header_line_safe(h)) {
            continue;
        }
        head_append(&b, h->name, h->name_length);
        head_append(&b, ": ", 2);
        head_append(&b, h->value, h->value_length);
        head_append(&b, "\r\n", 2);
    }
    bool no_body = head->status == 204 || head->status == 304 || (head->status >= 100 && head->status < 200);
    bool delimited = head->has_content_length || no_body || c->head_only;
    c->chunked = !delimited && c->minor == 1;
    c->discard_body = no_body || c->head_only;
    if (c->chunked) {
        head_append_str(&b, "transfer-encoding: chunked\r\n");
    } else if (!delimited) {
        keep_alive = false; /* HTTP/1.0 has no chunked coding: the close ends the body */
    }
    append_connection(&b, c, keep_alive);
    head_append_str(&b, date_header());
    head_append(&b, "\r\n", 2);
    c->keep_alive = keep_alive;
    if (!queue_head(c, &b)) {
        return false;
    }
    c->streaming = true;
    return true;
}

static bool responder_stream_data(void *transport, char *owned, size_t length)
{
    connection *c = transport;
    if (c->discard_body) {
        free(owned);
    } else if (c->chunked) {
        if (c->out_count + 3 > OUT_SLOTS || c->owned_count >= OUT_SLOTS) {
            free(owned); /* the transport owns the chunk even when it refuses it */
            return false;
        }
        int n = snprintf(c->s->chunk_prefix, sizeof c->s->chunk_prefix, "%zx\r\n", length);
        if (!queue(c, c->s->chunk_prefix, (size_t) n, NULL) || !queue(c, owned, length, owned) || !queue(c, "\r\n", 2, NULL)) {
            return false;
        }
    } else if (!queue(c, owned, length, owned)) {
        return false;
    }
    c->waiting_drain = true;
    if (connection_flush(c) && c->out_count == 0 && c->active != NULL) {
        c->waiting_drain = false;
        pamc_request_drained(c->active);
    }
    return !c->closed;
}

static void responder_stream_end(void *transport)
{
    connection *c = transport;
    if (c->chunked && !c->discard_body) {
        queue(c, "0\r\n\r\n", 5, NULL);
    }
    c->close_after_write = c->close_after_write || !c->keep_alive;
    request_ended(c);
    if (connection_flush(c)) {
        continue_connection(c);
    }
}

static void responder_fail(void *transport, int status, const char *message)
{
    connection *c = transport;
    bool streamed = c->streaming;
    if (status == 0 || streamed) {
        if (status != 0) {
            pamc_hook_response_failed(&c->s->input, status, monotonic_us() - c->started_us);
        }
        request_ended(c);
        connection_close(c); /* the head is out: the only honest end is an abort */
        return;
    }
    /* a server-made error, answered like src/server.rs answers it */
    answer_error(c, status, message, 0);
}

static pamc_upload *responder_take_upload(void *transport)
{
    connection *c = transport;
    pamc_upload *upload = c->upload;
    c->upload = NULL;
    return upload;
}

/* fastcgi_finish_request(): the handler goes on with PHP on the parse loop's
 * stack, so an answer cork_response() kept back would wait for the handler's
 * work. Write it now, with the corked answers before it. */
static void responder_flush(void *transport)
{
    connection *c = transport;
    if (c->cork_length > 0) {
        connection_flush(c);
    }
}

static int responder_watchdog_socket(void *transport, int *http_minor)
{
    connection *c = transport;
    /* a 504 only fits a plain connection with nothing of a response out,
     * nor earlier answers still corked (the watchdog writes on the socket) */
    bool clean = c->io == &plain_io && !c->streaming && c->out_count == 0 && c->cork_length == 0;
    *http_minor = clean ? (c->s->input.protocol_version != NULL && strcmp(c->s->input.protocol_version, "1.0") == 0 ? 0 : 1) : -1;
    return c->fd;
}

static const pamc_responder responder = {
    .respond = responder_respond,
    .stream_start = responder_stream_start,
    .stream_data = responder_stream_data,
    .stream_end = responder_stream_end,
    .fail = responder_fail,
    .watchdog_socket = responder_watchdog_socket,
    .take_upload = responder_take_upload,
    .flush = responder_flush,
};

/* ---- writing ---- */

static void update_interest(connection *c)
{
    if (c->closed) {
        return;
    }
    uint32_t interest = PAMC_READ;
    if (c->out_count > 0 || (c->io->wants_write != NULL && c->io->wants_write(c->io_ctx))) {
        interest |= PAMC_WRITE;
    }
    pamc_watch_set(&c->watch, interest);
}

/* Returns false when the connection was closed. */
static bool connection_flush(connection *c)
{
    if (c->closed) {
        return false;
    }
    uncork(c);
    while (c->out_count > 0) {
        ssize_t written = c->io->writev(c->io_ctx, c->fd, c->s->out, c->out_count > 64 ? 64 : c->out_count);
        if (written < 0) {
            if (errno == EINTR) {
                continue;
            }
            if (errno == EAGAIN || errno == EWOULDBLOCK) {
                if (c->active == NULL) {
                    /* write stall: on_timer() closes the connection if the
                     * client reads nothing for a whole request timeout (a
                     * stream is bounded by its request's deadline instead) */
                    pamc_timer_start(&c->timer, pamc_now_ms() + cfg.request_timeout_ms);
                }
                update_interest(c);
                return true;
            }
            connection_close(c);
            return false;
        }
        size_t left = (size_t) written;
        int first = 0;
        while (first < c->out_count && left >= c->s->out[first].iov_len) {
            left -= c->s->out[first].iov_len;
            first++;
        }
        if (first < c->out_count) {
            c->s->out[first].iov_base = (char *) c->s->out[first].iov_base + left;
            c->s->out[first].iov_len -= left;
        }
        if (first > 0) {
            memmove(c->s->out, c->s->out + first, (size_t) (c->out_count - first) * sizeof(struct iovec));
            c->out_count -= first;
        }
    }
    release_output(c);
    update_interest(c);
    if (c->close_after_write && c->active == NULL) {
        /* bytes the client already sent and nobody read turn the close into a
         * reset that can destroy the answer in flight: read them away first */
        if (c->io == &plain_io) {
            char sink[16384];
            for (int i = 0; i < 64 && recv(c->fd, sink, sizeof sink, MSG_DONTWAIT) > 0; i++) {
            }
        }
        connection_close(c);
        return false;
    }
    return true;
}

/* ---- connection lifecycle ---- */

/* Bytes the loop has not read yet (a request, or a TLS record). */
static bool input_waiting(const connection *c)
{
    char byte;
    return recv(c->fd, &byte, 1, MSG_PEEK | MSG_DONTWAIT) > 0;
}

static void on_timer(pamc_timer *timer)
{
    connection *c = timer->data;
    if (c->closed || c->active != NULL) {
        return;
    }
    if (c->out_count > 0) {
        connection_close(c); /* the client stopped reading */
        return;
    }
    if (c->upload != NULL) {
        /* an idle upload: 408 like src/upload.rs */
        pamc_upload *upload = c->upload;
        c->upload = NULL;
        c->s->input = *pamc_upload_input(upload);
        c->s->input.answer_flags = 0;
        c->s->input.request_id[0] = '\0';
        c->in_offset = c->in_length;
        c->active_consumed = 0;
        c->close_after_write = true;
        answer_error(c, 408, "request body was not received before its timeout", 0);
        pamc_upload_end(upload);
    } else if (c->body_deadline != 0) {
        c->body_timed_out = true; /* the parser answers 408 with the request's views */
        connection_try_parse(c);
    } else if (c->header_deadline == 0 && input_waiting(c)) {
        /* Idle past its limit only because the loop was held up (a handler
         * kept the PHP thread, then was stopped): the client's next request
         * waits unread in the socket. Read it; closing now reset the
         * connection with that request. A head that stays incomplete still
         * gets the header deadline. */
        connection_readable(c);
    } else {
        /* idle, or a head that never completed: hyper closes without an answer */
        connection_close(c);
    }
}

static void connection_close(connection *c)
{
    if (c->closed) {
        return;
    }
    c->closed = true;
    pamc_timer_stop(&c->timer);
    if (c->active != NULL) {
        pamc_request *r = c->active;
        c->active = NULL;
        pamc_request_abandon(r);
    }
    pamc_upload_end(c->upload); /* also a client gone mid-upload: no temp file survives */
    c->upload = NULL;
    pamc_watch_stop(&c->watch);
    if (c->io->destroy != NULL) {
        c->io->destroy(c->io_ctx);
    }
    close(c->fd);
    release_output(c);
    free(c->cork);
    c->cork = NULL;
    c->cork_length = 0;
    c->cork_capacity = 0;
    free(c->body_copy);
    c->body_copy = NULL;
    buffer_give(c->in, c->in_capacity);
    c->in = NULL;
    open_connections--;
    pamc_release_later(release_connection, c);
    pamc_server_connection_closed();
}

static void on_io(pamc_watch *watch, uint32_t events)
{
    connection *c = watch->data;
    if (events & PAMC_ERROR) {
        connection_close(c);
        return;
    }
    if ((events & PAMC_WRITE) && (c->out_count > 0 || (c->io->wants_write != NULL && c->io->wants_write(c->io_ctx)))) {
        if (c->out_count > 0) {
            if (!connection_flush(c)) {
                return;
            }
            if (c->out_count == 0) {
                if (c->waiting_drain && c->active != NULL) {
                    c->waiting_drain = false;
                    pamc_request_drained(c->active);
                } else {
                    continue_connection(c);
                }
            }
        } else {
            connection_readable(c); /* TLS handshake / renegotiation progress */
        }
        if (c->closed) {
            return;
        }
    }
    if (events & (PAMC_READ | PAMC_HANGUP)) {
        connection_readable_events(c, events);
    }
}

static void connection_readable_events(connection *c, uint32_t events_hint)
{
    for (;;) {
        bool full = false;
        for (;;) {
            if (c->closed) {
                return;
            }
            if (c->in == NULL) {
                c->in = buffer_take();
                if (c->in == NULL) {
                    connection_close(c);
                    return;
                }
                c->in_capacity = READ_BUFFER_SIZE;
            }
            if (c->active == NULL && c->in_offset > 0) {
                /* compact (safe: nothing points into the buffer) */
                size_t remaining = c->in_length - c->in_offset;
                if (remaining > 0) {
                    memmove(c->in, c->in + c->in_offset, remaining);
                }
                c->in_length = remaining;
                c->in_offset = 0;
            }
            if (c->in_length == c->in_capacity) {
                if (c->active != NULL) {
                    c->read_paused = true; /* resume after the request ends */
                    return;
                }
                if (c->upload != NULL) {
                    connection_try_parse(c); /* the upload drains the buffer to disk */
                    if (c->closed) {
                        return;
                    }
                    continue;
                }
                full = true;
                break; /* full: the parser decides (431, 413 or grow) */
            }
            size_t room = c->in_capacity - c->in_length;
            ssize_t got = c->io->recv(c->io_ctx, c->fd, c->in + c->in_length, room);
            if (got > 0) {
                c->in_length += (size_t) got;
                if (c->io == &plain_io && (size_t) got < room && !(events_hint & PAMC_HANGUP)) {
                    /* a short read drained the socket: skip the recv that would
                     * only return EAGAIN (edge triggered: new data re-arms) */
                    break;
                }
                continue; /* edge triggered: read until EAGAIN */
            }
            if (got == 0) {
                if (c->upload != NULL) {
                    connection_try_parse(c);
                    if (c->closed) {
                        return;
                    }
                    if (c->upload != NULL) {
                        connection_close(c); /* the client aborted mid-upload */
                        return;
                    }
                }
                /* peer closed its side: finish what we owe, then close */
                if (c->active != NULL) {
                    connection_close(c); /* nobody will read the answer */
                    return;
                }
                c->peer_eof = true; /* answer what is complete, then close */
                if (c->in_length == c->in_offset && c->out_count == 0) {
                    connection_close(c);
                    return;
                }
                break;
            }
            if (errno == EINTR) {
                continue;
            }
            if (errno == EAGAIN || errno == EWOULDBLOCK) {
                break;
            }
            connection_close(c);
            return;
        }
        if (c->active == NULL) {
            connection_try_parse(c);
        }
        if (c->closed) {
            return;
        }
        if (!full) {
            break;
        }
        /* The read stopped on a full buffer, not on EAGAIN: edge-triggered
         * epoll reports no new event for bytes already queued in the kernel,
         * so read again as soon as the parser made room. */
        if (c->active != NULL || c->out_count > 0) {
            c->read_paused = true; /* continue_connection() reads again */
            break;
        }
        if (c->in_offset == 0 && c->in_length == c->in_capacity) {
            break; /* no room was made (the parser answered): do not spin */
        }
    }
    release_idle_input(c);
    update_interest(c);
}

/* ---- parsing ---- */

/* A bare LF in [from, to) of a head (a LF not preceded by CR). */
static bool bare_lf(const char *head, size_t from, size_t to)
{
    for (const char *p = memchr(head + from, '\n', to - from); p != NULL;
         p = (size_t) (p - head) + 1 < to ? memchr(p + 1, '\n', to - (size_t) (p - head) - 1) : NULL) {
        if (p == head || p[-1] != '\r') {
            return true;
        }
    }
    return false;
}

/* `token` among the comma-separated values (ASCII case-insensitive). */
static bool has_token(const char *value, size_t length, const char *token)
{
    size_t token_length = strlen(token);
    size_t at = 0;
    while (at <= length) {
        const char *comma = memchr(value + at, ',', length - at);
        size_t end = comma != NULL ? (size_t) (comma - value) : length;
        size_t from = at, to = end;
        while (from < to && (value[from] == ' ' || value[from] == '\t')) {
            from++;
        }
        while (to > from && (value[to - 1] == ' ' || value[to - 1] == '\t')) {
            to--;
        }
        if (to - from == token_length && strncasecmp(value + from, token, token_length) == 0) {
            return true;
        }
        at = end + 1;
    }
    return false;
}

/*
 * The request-target forms of RFC 9112 section 3.2 that reach PHP:
 * - origin-form, "/path?query": as it is;
 * - asterisk-form, "*": with OPTIONS only (section 3.2.4);
 * - absolute-form, "http://authority/path?query" or "https://...", in any
 *   case: its path and query ("/" when the path is empty), while the Host
 *   header still names the host, as in the Rust runtime (hyper). The "/" of
 *   an empty path takes the place of the authority's last byte, which
 *   nothing reads after this;
 * - anything else is refused (400): authority-form, "@host/x", ".suffix/x",
 *   ":port/x", a bare word, another scheme. PHP and applications build the
 *   URL as scheme://Host + target, so such a target would choose its host or
 *   port ("@evil.example/x" after "app.test" is the host evil.example).
 */
static bool request_target_form(const char *method, size_t method_length, char **target, size_t *length)
{
    char *value = *target;
    size_t size = *length;
    if (value[0] == '/') {
        return true;
    }
    if (size == 1 && value[0] == '*') {
        return method_length == 7 && memcmp(method, "OPTIONS", 7) == 0;
    }
    size_t authority;
    if (size >= 7 && strncasecmp(value, "http://", 7) == 0) {
        authority = 7;
    } else if (size >= 8 && strncasecmp(value, "https://", 8) == 0) {
        authority = 8;
    } else {
        return false;
    }
    size_t path = authority;
    while (path < size && value[path] != '/' && value[path] != '?' && value[path] != '#') {
        path++;
    }
    if (path == authority) {
        return false; /* no host: "http:///x" */
    }
    if (path < size && value[path] == '/') {
        *target = value + path;
        *length = size - path;
    } else {
        value[path - 1] = '/';
        *target = value + path - 1;
        *length = size - path + 1;
    }
    return true;
}

/* hyper's is_chunked_(): chunked is the final transfer coding. */
static bool last_coding_is_chunked(const char *value, size_t length)
{
    size_t from = length;
    while (from > 0 && value[from - 1] != ',') {
        from--;
    }
    while (from < length && (value[from] == ' ' || value[from] == '\t')) {
        from++;
    }
    size_t to = length;
    while (to > from && (value[to - 1] == ' ' || value[to - 1] == '\t')) {
        to--;
    }
    return to - from == 7 && strncasecmp(value + from, "chunked", 7) == 0;
}

/* src/server.rs header_bytes(): what maxHeaderBytes limits. */
static size_t rust_header_bytes(const pamc_header_view *headers, size_t count)
{
    size_t total = 0;
    for (size_t i = 0; i < count; i++) {
        total += headers[i].name_length + headers[i].value_length + 4;
    }
    return total;
}

static int hex_value(char ch)
{
    return ch >= '0' && ch <= '9' ? ch - '0' : ch >= 'a' && ch <= 'f' ? ch - 'a' + 10 : ch >= 'A' && ch <= 'F' ? ch - 'A' + 10 : -1;
}

/*
 * Decodes a chunked body into a new buffer (out == NULL: only measures it).
 * 1 done, 0 incomplete, -1 invalid, -2 out of memory, -3 over the limit. Like hyper's decoder behind to_bytes()
 * in src/server.rs, the limit counts the data that arrived (a large declared
 * chunk waits for its bytes) and a chunk size is at most 64 bits.
 * *scan_at / *scan_total carry the validated prefix (a chunk boundary and the
 * body bytes before it) between calls, so a body trickled in small reads is
 * validated once instead of from the start on every read.
 */
static int decode_chunked(const char *data, size_t length, size_t limit, char **out, size_t *out_length, size_t *consumed,
                          size_t *scan_at, size_t *scan_total)
{
    size_t read_at = *scan_at, total = *scan_total;
    /* first pass: validate and size */
    for (;;) {
        *scan_at = read_at; /* chunk boundary: everything before is valid */
        *scan_total = total;
        size_t at = read_at;
        uint64_t size = 0;
        int digits = 0;
        while (at < length && hex_value(data[at]) >= 0) {
            if (++digits > 16) {
                return -1; /* overflows 64 bits */
            }
            size = size * 16 + (uint64_t) hex_value(data[at]);
            at++;
        }
        if (at == length) {
            return 0;
        }
        if (digits == 0 || (data[at] != '\r' && data[at] != ';' && data[at] != ' ' && data[at] != '\t')) {
            return -1;
        }
        const char *line_end = memmem(data + at, length - at, "\r\n", 2);
        const char *newline = memchr(data + at, '\n', (line_end != NULL ? (size_t) (line_end - data) + 1 : length) - at);
        if (newline != NULL && (line_end == NULL || newline != line_end + 1)) {
            return -1; /* a bare LF in the size line or its extension */
        }
        if (line_end == NULL) {
            return length - read_at > 16384 + 32 ? -1 : 0; /* hyper bounds chunk extensions */
        }
        read_at = (size_t) (line_end - data) + 2;
        if (size == 0) {
            /* trailers end with an empty line */
            for (;;) {
                const char *trailer_end = memmem(data + read_at, length - read_at, "\r\n", 2);
                if (trailer_end == NULL) {
                    return length - read_at > 8192 ? -1 : 0;
                }
                size_t line_length = (size_t) (trailer_end - (data + read_at));
                read_at += line_length + 2;
                if (line_length == 0) {
                    break;
                }
            }
            break;
        }
        size_t here = length - read_at;
        uint64_t arrived = size < here ? size : here;
        if (arrived > limit || total > limit - arrived) {
            return -3;
        }
        if (here < size) {
            return 0;
        }
        if (here - size < 2) {
            if (here - size == 1 && data[read_at + size] != '\r') {
                return -1;
            }
            return 0;
        }
        if (data[read_at + size] != '\r' || data[read_at + size + 1] != '\n') {
            return -1;
        }
        total += size;
        read_at += size + 2;
    }
    if (out == NULL) {
        *consumed = read_at; /* measuring only */
        return 1;
    }
    char *body = malloc(total + 1);
    if (body == NULL) {
        return -2;
    }
    /* second pass: copy */
    size_t at = 0, used = 0;
    for (;;) {
        const char *line_end = memmem(data + at, length - at, "\r\n", 2);
        size_t size = strtoull(data + at, NULL, 16);
        at = (size_t) (line_end - data) + 2;
        if (size == 0) {
            break;
        }
        memcpy(body + used, data + at, size);
        used += size;
        at += size + 2;
    }
    *out = body;
    *out_length = used;
    *consumed = read_at;
    return 1;
}

static void send_continue(connection *c)
{
    c->continue_sent = true;
    static const char line[] = "HTTP/1.1 100 Continue\r\n\r\n";
    if (c->cork_length > 0) {
        /* behind the answers still corked; without memory the client sends
         * the body after its own wait (RFC 9110 10.1.1) */
        cork_append(c, line, sizeof line - 1);
        return;
    }
    struct iovec iov = {(void *) line, sizeof line - 1};
    ssize_t ignored = c->io->writev(c->io_ctx, c->fd, &iov, 1);
    (void) ignored;
}

static bool grow_input(connection *c, size_t needed)
{
    if (needed <= c->in_capacity) {
        return true;
    }
    size_t next = needed + 4096;
    char *grown = c->in_capacity == READ_BUFFER_SIZE ? malloc(next) : realloc(c->in, next);
    if (grown == NULL) {
        return false;
    }
    if (c->in_capacity == READ_BUFFER_SIZE) {
        memcpy(grown, c->in, c->in_length);
        buffer_give(c->in, READ_BUFFER_SIZE);
    }
    c->in = grown;
    c->in_capacity = next;
    return true;
}

/* The connection now belongs to another module (WebSocket): forget it without closing the fd. */
static void connection_detach(connection *c)
{
    c->closed = true;
    pamc_timer_stop(&c->timer);
    pamc_watch_stop(&c->watch);
    release_output(c);
    free(c->body_copy);
    c->body_copy = NULL;
    buffer_give(c->in, c->in_capacity);
    c->in = NULL;
    open_connections--;
    pamc_release_later(release_connection, c);
}

/*
 * Feeds buffered bytes to the upload in progress. Returns true when the
 * upload's request was dispatched (or answered), false when more bytes are
 * needed or the connection is answering an error.
 */
static bool connection_upload_step(connection *c)
{
    size_t consumed = 0;
    pamc_upload_state state = pamc_upload_feed(c->upload, c->in + c->in_offset, c->in_length - c->in_offset, &consumed);
    c->in_offset += consumed;
    if (state == PAMC_UPLOAD_MORE) {
        pamc_timer_start(&c->timer, pamc_now_ms() + cfg.body_read_timeout_ms);
        return false;
    }
    if (state == PAMC_UPLOAD_ERROR || !pamc_upload_register(c->upload)) {
        const char *message = "PHP refused a temporary upload";
        int status = state == PAMC_UPLOAD_ERROR ? pamc_upload_error(c->upload, &message) : 500;
        char text[160];
        snprintf(text, sizeof text, "%s", message);
        pamc_upload *upload = c->upload;
        c->upload = NULL;
        c->s->input = *pamc_upload_input(upload);
        c->s->input.answer_flags = 0;
        c->s->input.request_id[0] = '\0';
        c->active_consumed = 0;
        c->close_after_write = true;
        answer_error(c, status, text, 0);
        pamc_upload_end(upload);
        return false;
    }
    pamc_timer_stop(&c->timer);
    if (pamc_upload_must_close(c->upload)) {
        c->keep_alive = false; /* part of an oversized body is still unread */
        c->close_after_write = true;
    }
    c->s->input = *pamc_upload_input(c->upload);
    c->active_consumed = 0;
    c->body_copy = NULL;
    c->streaming = false;
    c->chunked = false;
    c->discard_body = false;
    c->waiting_drain = false;
    c->started_us = monotonic_us();
    if (pamc_hook_before_dispatch(&c->s->input, &responder, c)) {
        return true;
    }
    pamc_request_dispatch(&c->s->input, &responder, c, &c->active);
    if (c->active == NULL && c->upload != NULL) {
        request_ended(c); /* allocation failure before any callback */
    }
    if (pamc_request_engine_failed()) {
        c->close_after_write = true;
    }
    return true;
}

static void connection_try_parse(connection *c)
{
    if (c->parsing) {
        return;
    }
    if (c->s == NULL && (c->in_length > c->in_offset || c->upload != NULL) && !scratch_attach(c)) {
        connection_close(c);
        return;
    }
    c->parsing = true;
    while (!c->closed && c->active == NULL && c->out_count == 0) {
        if (draining && !c->close_after_write) {
            c->close_after_write = true;
        }
        if (c->upload != NULL) {
            if (!connection_upload_step(c)) {
                break;
            }
            continue;
        }
        /* skip CRLF between pipelined requests */
        while (c->in_length - c->in_offset >= 2 && c->in[c->in_offset] == '\r' && c->in[c->in_offset + 1] == '\n') {
            c->in_offset += 2;
        }
        size_t available = c->in_length - c->in_offset;
        char *start = available > 0 ? c->in + c->in_offset : NULL;
        if (available == 0) {
            c->header_deadline = 0;
            c->body_deadline = 0;
            if (c->close_after_write || c->peer_eof) {
                connection_close(c);
            } else {
                /* hyper's header read timer runs while a keep-alive connection
                 * waits for its next request; a connection that never sent
                 * one gets the longer idle limit (browser preconnects; hyper
                 * never times those out at all) */
                pamc_timer_start(&c->timer, pamc_now_ms() + (c->served ? cfg.header_read_timeout_ms : KEEP_ALIVE_IDLE_MS));
            }
            break;
        }
        /* resume where the last pass stopped: a head trickled in byte by byte
         * is not rescanned from its start (it may grow to HYPER_MAX_HEAD) */
        size_t scan_from = c->head_scanned > 3 ? c->head_scanned - 3 : 0;
        char *head_end = scan_from < available ? http1_find_head_end(start + scan_from, available - scan_from) : NULL;
        size_t scan_end = head_end != NULL ? (size_t) (head_end - start) + 4 : available;
        c->head_scanned = head_end != NULL ? (size_t) (head_end - start) : available;
        if (bare_lf(start, scan_from, scan_end)) {
            /* Deliberate difference from src/server.rs: hyper (httparse)
             * takes a bare LF as a line end, but a front proxy that does not
             * would see other headers (request smuggling). 400 like any
             * malformed head. */
            protocol_error(c, 400);
            break;
        }
        if (head_end == NULL) {
            if (available >= HYPER_MAX_HEAD) {
                protocol_error(c, 431); /* hyper's read buffer filled before the head ended */
            } else {
                if (c->in_offset > 0 || c->in_length == c->in_capacity) {
                    /* make room for the rest of the header block */
                    memmove(c->in, start, available);
                    c->in_offset = 0;
                    c->in_length = available;
                    if (c->in_length == c->in_capacity && !grow_input(c, c->in_capacity * 2 < HYPER_MAX_HEAD ? c->in_capacity * 2 : HYPER_MAX_HEAD)) {
                        protocol_error(c, 503);
                        break;
                    }
                }
                if (c->header_deadline == 0) {
                    c->header_deadline = pamc_now_ms() + cfg.header_read_timeout_ms;
                }
                pamc_timer_start(&c->timer, c->header_deadline);
            }
            break;
        }
        size_t head_length = (size_t) (head_end - start) + 4;
        char *line_end = http1_find_crlf(start, head_length);
        char *space = memchr(start, ' ', (size_t) (line_end - start));
        if (space == NULL || space == start) {
            protocol_error(c, 400);
            break;
        }
        size_t method_length = (size_t) (space - start);
        bool method_ok = true;
        for (size_t i = 0; i < method_length; i++) {
            method_ok = method_ok && http1_token_char((unsigned char) start[i]);
        }
        char *target = space + 1;
        char *space2 = memchr(target, ' ', (size_t) (line_end - target));
        if (!method_ok || space2 == NULL || space2 == target || line_end - space2 != 9 || memcmp(space2 + 1, "HTTP/1.", 7) != 0
            || (space2[8] != '0' && space2[8] != '1')) {
            protocol_error(c, 400);
            break;
        }
        size_t target_length = (size_t) (space2 - target);
        bool target_ok = true;
        for (size_t i = 0; i < target_length && target_ok; i++) {
            unsigned char ch = (unsigned char) target[i];
            target_ok = ch > 32 && ch != 127;
        }
        if (!target_ok) {
            protocol_error(c, 400);
            break;
        }
        if (target_length > HYPER_MAX_URI) {
            protocol_error(c, 414);
            break;
        }
        if (!request_target_form(start, method_length, &target, &target_length)) {
            protocol_error(c, 400);
            break;
        }
        int minor = space2[8] - '0';

        /* framing like hyper (proto/h1/role.rs): Transfer-Encoding wins over
         * Content-Length (the connection then closes after the answer) */
        size_t header_count = 0, content_length = 0;
        bool has_length = false, chunked = false, has_te = false, keep_alive = minor == 1, expect = false, bad = false;
        int bad_status = 400;
        size_t hosts = 0;
        char *p = line_end + 2;
        while (p < head_end + 2) {
            char *end = http1_find_crlf(p, (size_t) (head_end + 2 - p));
            if (end == NULL || end == p) {
                break;
            }
            if (*p == ' ' || *p == '\t') {
                bad = true; /* obsolete line folding */
                break;
            }
            char *colon = memchr(p, ':', (size_t) (end - p));
            if (colon == NULL || colon == p) {
                bad = true;
                break;
            }
            size_t name_length = (size_t) (colon - p);
            /* a bad value on the previous line ends the scan here, with 400 */
            if (bad || !http1_token_lower(p, name_length)) {
                bad = true;
                break;
            }
            if (header_count >= HYPER_MAX_HEADERS) {
                bad = true;
                bad_status = 431; /* more headers than hyper parses */
                break;
            }
            char *value = colon + 1;
            while (value < end && (*value == ' ' || *value == '\t')) {
                value++;
            }
            char *value_end = end;
            while (value_end > value && (value_end[-1] == ' ' || value_end[-1] == '\t')) {
                value_end--;
            }
            /* CTLs (NUL, bare CR, ...) and DEL are invalid in a field value */
            if (!http1_field_value_ok(value, (size_t) (value_end - value))) {
                bad = true;
            }
            pamc_header_view *h = &c->s->headers[header_count++];
            *h = (pamc_header_view) {p, name_length, value, (size_t) (value_end - value)};
            if (name_length == 14 && memcmp(p, "content-length", 14) == 0 && !has_te) {
                char *digits_end = NULL;
                if (value == value_end || *value < '0' || *value > '9' || value_end - value > 18) {
                    bad = true;
                    break;
                }
                unsigned long long parsed = strtoull(value, &digits_end, 10);
                if (digits_end != value_end || (has_length && parsed != content_length)) {
                    bad = true;
                    break;
                }
                has_length = true;
                content_length = parsed;
            } else if (name_length == 17 && memcmp(p, "transfer-encoding", 17) == 0) {
                if (minor == 0) {
                    bad = true; /* HTTP/1.0 cannot have Transfer-Encoding */
                    break;
                }
                has_te = true;
                has_length = false;
                content_length = 0;
                chunked = last_coding_is_chunked(value, (size_t) (value_end - value));
            } else if (name_length == 10 && memcmp(p, "connection", 10) == 0) {
                keep_alive = keep_alive ? !has_token(value, (size_t) (value_end - value), "close")
                                        : has_token(value, (size_t) (value_end - value), "keep-alive");
            } else if (name_length == 6 && memcmp(p, "expect", 6) == 0) {
                expect = h->value_length == 12 && strncasecmp(value, "100-continue", 12) == 0;
            } else if (name_length == 4 && memcmp(p, "host", 4) == 0) {
                hosts++;
                if (!pamc_host_valid(value, h->value_length)) {
                    bad = true;
                    break;
                }
            }
            p = end + 2;
        }
        /* RFC 9112 section 3.2: 400 to an HTTP/1.1 request without Host and to
         * any request with more than one (an HTTP/1.0 request may have none) */
        if (!bad && (hosts > 1 || (hosts == 0 && minor == 1))) {
            bad = true;
        }
        if (bad || (has_te && !chunked)) {
            protocol_error(c, bad ? bad_status : 400);
            break;
        }
        bool saw_length = false;
        for (size_t i = 0; i < header_count && has_te && !saw_length; i++) {
            saw_length = c->s->headers[i].name_length == 14 && memcmp(c->s->headers[i].name, "content-length", 14) == 0;
        }
        if (saw_length) {
            keep_alive = false; /* Content-Length beside Transfer-Encoding: hyper closes afterwards */
        }
        if (c->body_deadline == 0) {
            c->started_us = monotonic_us(); /* the request begins once its head is read (src/server.rs) */
        }
        /* the views of this request: the answers below (errors) and PHP use them */
        set_input(c, start, method_length, target, target_length, header_count, minor);
        c->keep_alive = keep_alive;
        c->head_only = method_length == 4 && memcmp(start, "HEAD", 4) == 0;
        if (header_count > cfg.max_headers || rust_header_bytes(c->s->headers, header_count) > cfg.max_header_bytes) {
            /* src/server.rs answers this before reading the body */
            size_t whole = chunked ? 0 : head_length + content_length;
            bool skip = !chunked && whole <= available;
            c->active_consumed = skip ? whole : 0;
            if (!skip) {
                c->close_after_write = true; /* its body is not here to skip */
            }
            answer_error(c, 431, "request headers exceed the configured limit", PAMC_ANSWER_NO_CORS);
            continue;
        }
        {
            /* multipart uploads stream to temporary files (upload.c), bounded by post_max_size */
            pamc_request_input head = {.method = start, .method_length = method_length, .target = target,
                                       .target_length = (size_t) (space2 - target), .headers = c->s->headers,
                                       .header_count = header_count, .protocol_version = minor == 0 ? "1.0" : "1.1",
                                       .scheme = c->scheme, .remote_address = c->remote, .remote_port = c->remote_port};
            if (pamc_upload_applies(&head)) {
                c->upload = pamc_upload_begin(&head, has_length, content_length, chunked);
                if (c->upload == NULL) {
                    protocol_error(c, 503);
                    break;
                }
                c->keep_alive = keep_alive;
                c->head_only = false;
                c->in_offset += head_length;
                /* like a buffered request: the next head on this connection is
                 * scanned from its start, not from where this one ended */
                reset_read_state(c);
                if (expect && available == head_length) {
                    send_continue(c);
                }
                continue;
            }
        }
        const char *body = head_end + 4;
        size_t body_available = available - head_length;
        size_t body_length = 0, consumed = 0;
        char *body_copy = NULL;
        if (chunked) {
            int state = decode_chunked(body, body_available, cfg.max_body_bytes, &body_copy, &body_length, &consumed,
                                       &c->chunk_scan_at, &c->chunk_scan_total);
            if (state == -2) {
                protocol_error(c, 503);
                break;
            }
            if (state < 0) {
                /* src/server.rs: any body error reads as "too large" (to_bytes);
                 * a well-formed body already here is skipped like hyper drains it */
                size_t skip = 0, scan_at = 0, scan_total = 0;
                if (state == -3 && decode_chunked(body, body_available, SIZE_MAX, NULL, NULL, &skip, &scan_at, &scan_total) == 1) {
                    c->active_consumed = head_length + skip;
                } else {
                    c->close_after_write = true;
                    c->active_consumed = 0;
                }
                answer_error(c, 413, "request body exceeds the configured limit", 0);
                continue;
            }
            if (state == 0) {
                if (c->body_timed_out) {
                    c->close_after_write = true;
                    c->active_consumed = 0;
                    answer_error(c, 408, "request body was not received before its timeout", 0);
                    continue;
                }
                if (expect && !c->continue_sent) {
                    send_continue(c);
                }
                size_t wanted = available + READ_BUFFER_SIZE;
                if (wanted > head_length + cfg.max_body_bytes * 8 + 65536) {
                    c->close_after_write = true; /* chunk framing overhead past any sane body */
                    c->active_consumed = 0;
                    answer_error(c, 413, "request body exceeds the configured limit", 0);
                    continue;
                }
                memmove(c->in, start, available);
                c->in_offset = 0;
                c->in_length = available;
                if (c->in_length == c->in_capacity && !grow_input(c, wanted)) {
                    protocol_error(c, 503);
                    break;
                }
                if (c->body_deadline == 0) {
                    c->body_deadline = pamc_now_ms() + cfg.body_read_timeout_ms;
                }
                pamc_timer_start(&c->timer, c->body_deadline);
                break;
            }
            body = body_copy;
            consumed += head_length;
        } else {
            if (content_length > cfg.max_body_bytes && body_available > cfg.max_body_bytes) {
                /* like to_bytes() in src/server.rs: too large once more than
                 * the limit arrived; the rest is skipped when already here */
                bool whole = body_available >= content_length;
                c->active_consumed = whole ? head_length + content_length : 0;
                if (!whole) {
                    c->close_after_write = true;
                }
                answer_error(c, 413, "request body exceeds the configured limit", 0);
                continue;
            }
            if (body_available < content_length) {
                if (c->body_timed_out) {
                    c->close_after_write = true;
                    c->active_consumed = 0;
                    answer_error(c, 408, "request body was not received before its timeout", 0);
                    continue;
                }
                if (expect && !c->continue_sent) {
                    send_continue(c);
                }
                size_t wanted = head_length + (content_length > cfg.max_body_bytes ? cfg.max_body_bytes + 1 : content_length);
                memmove(c->in, start, available);
                c->in_offset = 0;
                c->in_length = available;
                if (!grow_input(c, wanted)) {
                    protocol_error(c, 503);
                    break;
                }
                if (c->body_deadline == 0) {
                    c->body_deadline = pamc_now_ms() + cfg.body_read_timeout_ms;
                }
                pamc_timer_start(&c->timer, c->body_deadline);
                break;
            }
            body_length = content_length;
            consumed = head_length + content_length;
        }
        pamc_timer_stop(&c->timer);
        reset_read_state(c);
        /* method and target end in spaces: terminate copies are not needed (lengths are passed) */
        c->active_consumed = consumed;
        c->body_copy = body_copy;
        c->keep_alive = keep_alive;
        c->head_only = method_length == 4 && memcmp(start, "HEAD", 4) == 0;
        c->streaming = false;
        c->chunked = false;
        c->discard_body = false;
        c->waiting_drain = false;
        bool upgrade = false;
        for (size_t i = 0; i < header_count && !upgrade; i++) {
            if (c->s->headers[i].name_length == 7 && memcmp(c->s->headers[i].name, "upgrade", 7) == 0) {
                for (size_t j = 0; j < header_count; j++) {
                    if (c->s->headers[j].name_length == 10 && memcmp(c->s->headers[j].name, "connection", 10) == 0
                        && (memmem(c->s->headers[j].value, c->s->headers[j].value_length, "pgrade", 6) != NULL)) {
                        upgrade = true;
                    }
                }
            }
        }
        pamc_request_input input = {
            .method = start,
            .method_length = method_length,
            .target = target,
            .target_length = target_length,
            .headers = c->s->headers,
            .header_count = header_count,
            .body = body,
            .body_length = body_length,
            .protocol_version = minor == 0 ? "1.0" : "1.1",
            .scheme = c->scheme,
            .remote_address = c->remote,
            .remote_port = c->remote_port,
        };
        c->s->input = input;
        if (upgrade && minor == 1 && !chunked && content_length == 0 && c->cork_length > 0) {
            /* the hook may write its 101 on the socket itself: the answers
             * before it go out first, and this head is parsed again once
             * they are written */
            if (!connection_flush(c) || c->out_count > 0) {
                break;
            }
        }
        if (upgrade && minor == 1 && !chunked && content_length == 0) {
            pamc_upgrade up = {
                .fd = c->fd,
                .io = c->io,
                .io_ctx = c->io_ctx,
                .request = &c->s->input,
                .leftover = c->in + c->in_offset + consumed,
                .leftover_length = c->in_length - c->in_offset - consumed,
            };
            if (pamc_hook_upgrade(&up)) {
                connection_detach(c);
                break;
            }
        }
        if (pamc_hook_before_dispatch(&c->s->input, &responder, c)) {
            continue; /* answered without PHP */
        }
        /* c->active is set before PHP runs; a callback that ends the request clears it */
        pamc_request_dispatch(&c->s->input, &responder, c, &c->active);
        if (c->active == NULL && c->active_consumed > 0) {
            request_ended(c); /* allocation failure before any callback */
        }
        if (pamc_request_engine_failed()) {
            c->close_after_write = true;
        }
    }
    c->parsing = false;
    if (c->cork_length > 0 && !c->closed) {
        connection_flush(c); /* the batch the loop answered */
    }
    if (c->peer_eof && !c->closed && c->active == NULL && c->out_count == 0) {
        /* every complete request was answered; the rest (half a head or a
         * body before the FIN) can never complete */
        connection_close(c);
    }
}

bool pamc_http1_accept(int fd, const struct sockaddr *address, socklen_t address_length, const pamc_io *io, void *io_ctx,
                       const char *scheme)
{
    connection *c = free_connections;
    if (c != NULL) {
        free_connections = c->next_free;
        free_connection_count--;
    } else {
        c = malloc(sizeof *c);
        if (c == NULL) {
            return false;
        }
    }
    memset(c, 0, sizeof *c);
    c->fd = fd;
    c->io = io != NULL ? io : &plain_io;
    c->io_ctx = io_ctx;
    c->scheme = scheme != NULL ? scheme : "http";
    /* c->in stays NULL: the first read takes a buffer (connection_readable_events) */
    if (address->sa_family == AF_INET) {
        const struct sockaddr_in *in = (const struct sockaddr_in *) address;
        inet_ntop(AF_INET, &in->sin_addr, c->remote, sizeof c->remote);
        c->remote_port = ntohs(in->sin_port);
    } else if (address->sa_family == AF_INET6) {
        const struct sockaddr_in6 *in6 = (const struct sockaddr_in6 *) address;
        inet_ntop(AF_INET6, &in6->sin6_addr, c->remote, sizeof c->remote);
        c->remote_port = ntohs(in6->sin6_port);
    }
    (void) address_length;
    pamc_watch_init(&c->watch, fd, on_io, c);
    c->watch.edge = true;
    pamc_timer_init(&c->timer, on_timer, c);
    open_connections++;
    if (pamc_watch_set(&c->watch, PAMC_READ) != 0) {
        connection_close(c);
        return true;
    }
    pamc_timer_start(&c->timer, pamc_now_ms() + cfg.header_read_timeout_ms);
    connection_readable(c);
    return true;
}

static void drain_idle(void *data)
{
    (void) data;
}

void pamc_http1_drain(void)
{
    draining = true;
    (void) drain_idle;
}
