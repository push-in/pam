/*
 * HTTP/1.1 transport.
 *
 * Memory rules:
 *  - connections and 16 KiB read buffers are pooled; a connection goes back
 *    to the pool only after the current event batch (pamc_release_later);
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

#include "http1.h"
#include "loop.h"
#include "request.h"
#include "hooks.h"
#include "upload.h"

#define READ_BUFFER_SIZE (16 * 1024)
#define MAX_REQUEST_HEADERS 256
#define OUT_SLOTS 24
#define KEEP_ALIVE_IDLE_MS 75000

typedef struct connection {
    pamc_watch watch;
    pamc_timer timer;
    int fd;
    const pamc_io *io;
    void *io_ctx;
    const char *scheme;
    char *in;
    size_t in_capacity, in_length, in_offset;
    /* output queue */
    char head[4096];
    struct iovec out[OUT_SLOTS];
    int out_count;
    char *owned[OUT_SLOTS];
    int owned_count;
    char chunk_prefix[24];
    /* current request */
    pamc_request *active;
    size_t active_consumed;   /* bytes of `in` the active request occupies */
    pamc_header_view headers[MAX_REQUEST_HEADERS];
    char *body_copy;          /* decoded chunked body, when chunked */
    pamc_upload *upload;      /* multipart body being streamed to disk (upload.c) */
    pamc_request_input input; /* views of the active request (valid until it ends) */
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
    if (capacity != READ_BUFFER_SIZE || free_buffer_count >= 1024) {
        free(buffer);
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

static void release_connection(void *data)
{
    connection *c = data;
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
}

size_t pamc_http1_connections(void)
{
    return open_connections;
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

static bool queue(connection *c, void *base, size_t length, char *owned)
{
    if (c->out_count >= OUT_SLOTS || (owned != NULL && c->owned_count >= OUT_SLOTS)) {
        free(owned);
        return false;
    }
    if (length > 0) {
        c->out[c->out_count++] = (struct iovec) {base, length};
    }
    if (owned != NULL) {
        c->owned[c->owned_count++] = owned;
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
        free(c->owned[i]);
    }
    c->owned_count = 0;
    c->out_count = 0;
}

static void simple_response(connection *c, int status, const char *message, bool close_connection)
{
    head_builder b = {.data = c->head, .capacity = sizeof c->head};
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

/* ---- request end bookkeeping ---- */

static void request_ended(connection *c)
{
    c->active = NULL;
    free(c->body_copy);
    c->body_copy = NULL;
    c->in_offset += c->active_consumed;
    c->active_consumed = 0;
    c->streaming = false;
    c->waiting_drain = false;
    pamc_upload_end(c->upload); /* deletes the files PHP did not move */
    c->upload = NULL;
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

static void responder_respond(void *transport, const pamc_response_head *head, const struct iovec *parts, int part_count,
                              size_t body_length, char *owned)
{
    connection *c = transport;
    bool keep_alive = c->keep_alive && !draining;
    bool head_only = c->head_only;
    uint64_t duration_us = monotonic_us() - c->started_us;
    pamc_hook_after_response(&c->input, head, parts, part_count, body_length, duration_us);
    head = pamc_hook_response_head(&c->input, head, false, duration_us);
    request_ended(c);
    head_builder b = {.data = c->head, .capacity = sizeof c->head};
    char line[64];
    int n = snprintf(line, sizeof line, "HTTP/1.1 %d %s\r\n", head->status, reason_phrase(head->status));
    head_append(&b, line, (size_t) n);
    for (size_t i = 0; i < head->header_count; i++) {
        const pamc_header_view *h = &head->headers[i];
        if (header_is(h->name, h->name_length, "content-length") || header_is(h->name, h->name_length, "transfer-encoding")
            || header_is(h->name, h->name_length, "connection") || header_is(h->name, h->name_length, "date")
            || memchr(h->value, '\n', h->value_length) != NULL || memchr(h->value, '\r', h->value_length) != NULL) {
            continue;
        }
        head_append(&b, h->name, h->name_length);
        head_append(&b, ": ", 2);
        head_append(&b, h->value, h->value_length);
        head_append(&b, "\r\n", 2);
    }
    bool no_body = head->status == 204 || head->status == 304 || (head->status >= 100 && head->status < 200);
    if (!no_body) {
        size_t length = body_length;
        if (head_only && body_length == 0 && head->has_content_length) {
            /* HEAD: the length PHP declared for the GET body it dropped
             * (Symfony's prepare()), as hyper kept it in the Rust server */
            length = declared_content_length(head, body_length);
        }
        n = snprintf(line, sizeof line, "content-length: %zu\r\n", length);
        head_append(&b, line, (size_t) n);
    }
    head_append_str(&b, date_header());
    if (!keep_alive) {
        head_append_str(&b, "connection: close\r\n");
    }
    head_append(&b, "\r\n", 2);
    c->close_after_write = c->close_after_write || !keep_alive;
    if (!queue_head(c, &b)) {
        free(owned);
        simple_response(c, 500, "response headers too large", true);
        return;
    }
    struct iovec joined_part;
    if (!head_only && !no_body && part_count > OUT_SLOTS - 2) {
        /* more parts than iovec slots: join them (the head is already copied,
         * so nothing points into `owned` any more) */
        char *joined = malloc(body_length > 0 ? body_length : 1);
        if (joined == NULL) {
            free(owned);
            connection_close(c);
            return;
        }
        size_t at = 0;
        for (int i = 0; i < part_count && at + parts[i].iov_len <= body_length; i++) {
            memcpy(joined + at, parts[i].iov_base, parts[i].iov_len);
            at += parts[i].iov_len;
        }
        free(owned);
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
        free(owned);
        connection_close(c);
        return;
    }
    if (!queue(c, NULL, 0, owned)) {
        connection_close(c);
        return;
    }
    if (connection_flush(c)) {
        continue_connection(c);
    }
}

static bool responder_stream_start(void *transport, const pamc_response_head *head)
{
    connection *c = transport;
    bool keep_alive = c->keep_alive && !draining;
    head = pamc_hook_response_head(&c->input, head, true, monotonic_us() - c->started_us);
    head_builder b = {.data = c->head, .capacity = sizeof c->head};
    char line[64];
    int n = snprintf(line, sizeof line, "HTTP/1.1 %d %s\r\n", head->status, reason_phrase(head->status));
    head_append(&b, line, (size_t) n);
    for (size_t i = 0; i < head->header_count; i++) {
        const pamc_header_view *h = &head->headers[i];
        if (header_is(h->name, h->name_length, "transfer-encoding") || header_is(h->name, h->name_length, "connection")
            || header_is(h->name, h->name_length, "date") || memchr(h->value, '\n', h->value_length) != NULL
            || memchr(h->value, '\r', h->value_length) != NULL) {
            continue;
        }
        head_append(&b, h->name, h->name_length);
        head_append(&b, ": ", 2);
        head_append(&b, h->value, h->value_length);
        head_append(&b, "\r\n", 2);
    }
    bool no_body = head->status == 204 || head->status == 304 || (head->status >= 100 && head->status < 200);
    c->chunked = !head->has_content_length && !no_body && !c->head_only;
    c->discard_body = no_body || c->head_only;
    if (c->chunked) {
        head_append_str(&b, "transfer-encoding: chunked\r\n");
    }
    head_append_str(&b, date_header());
    if (!keep_alive) {
        head_append_str(&b, "connection: close\r\n");
    }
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
        int n = snprintf(c->chunk_prefix, sizeof c->chunk_prefix, "%zx\r\n", length);
        if (!queue(c, c->chunk_prefix, (size_t) n, NULL) || !queue(c, owned, length, owned) || !queue(c, "\r\n", 2, NULL)) {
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
    if (status != 0 && !streamed) {
        pamc_hook_response_failed(&c->input, status, monotonic_us() - c->started_us);
    }
    request_ended(c);
    if (status == 0 || streamed) {
        connection_close(c); /* the head is out: the only honest end is an abort */
        return;
    }
    simple_response(c, status, message, true);
}

static int responder_watchdog_socket(void *transport, int *http_minor)
{
    connection *c = transport;
    /* a 504 only fits a plain connection with nothing of a response out */
    bool clean = c->io == &plain_io && !c->streaming && c->out_count == 0;
    *http_minor = clean ? (c->input.protocol_version != NULL && strcmp(c->input.protocol_version, "1.0") == 0 ? 0 : 1) : -1;
    return c->fd;
}

static const pamc_responder responder = {
    .respond = responder_respond,
    .stream_start = responder_stream_start,
    .stream_data = responder_stream_data,
    .stream_end = responder_stream_end,
    .fail = responder_fail,
    .watchdog_socket = responder_watchdog_socket,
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
    while (c->out_count > 0) {
        ssize_t written = c->io->writev(c->io_ctx, c->fd, c->out, c->out_count > 64 ? 64 : c->out_count);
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
        while (first < c->out_count && left >= c->out[first].iov_len) {
            left -= c->out[first].iov_len;
            first++;
        }
        if (first < c->out_count) {
            c->out[first].iov_base = (char *) c->out[first].iov_base + left;
            c->out[first].iov_len -= left;
        }
        if (first > 0) {
            memmove(c->out, c->out + first, (size_t) (c->out_count - first) * sizeof(struct iovec));
            c->out_count -= first;
        }
    }
    release_output(c);
    update_interest(c);
    if (c->close_after_write && c->active == NULL) {
        connection_close(c);
        return false;
    }
    return true;
}

/* ---- connection lifecycle ---- */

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
        pamc_upload_end(c->upload); /* idle upload: 408 like src/upload.rs */
        c->upload = NULL;
        c->in_offset = c->in_length;
        simple_response(c, 408, "request body was not received before its timeout", true);
    } else if (c->in_length > c->in_offset) {
        simple_response(c, 408,
                        c->body_deadline != 0 ? "request body was not received before its timeout" : "request read timed out",
                        true);
    } else {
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
    update_interest(c);
}

/* ---- parsing ---- */

static void lowercase(char *text, size_t length)
{
    for (size_t i = 0; i < length; i++) {
        if (text[i] >= 'A' && text[i] <= 'Z') {
            text[i] = (char) (text[i] + 32);
        }
    }
}

static bool token_char(unsigned char ch)
{
    return ch > 32 && ch < 127 && strchr("()<>@,;:\\\"/[]?={}", ch) == NULL;
}

/*
 * Decodes a chunked body into a new buffer. 1 done, 0 incomplete, -1 invalid.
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
        const char *line_end = memmem(data + read_at, length - read_at, "\r\n", 2);
        if (line_end == NULL) {
            return length - read_at > 64 ? -1 : 0;
        }
        size_t size = 0;
        const char *p = data + read_at;
        int digits = 0;
        while (p < line_end) {
            char ch = *p;
            int value = ch >= '0' && ch <= '9' ? ch - '0' : ch >= 'a' && ch <= 'f' ? ch - 'a' + 10 : ch >= 'A' && ch <= 'F' ? ch - 'A' + 10 : -1;
            if (value < 0) {
                break;
            }
            if (++digits > 15) {
                return -1;
            }
            size = size * 16 + (size_t) value;
            p++;
        }
        if (digits == 0 || (p < line_end && *p != ';' && *p != ' ' && *p != '\t')) {
            return -1;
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
        if (total + size > limit) {
            return -1;
        }
        if (length - read_at < size + 2) {
            return 0;
        }
        if (data[read_at + size] != '\r' || data[read_at + size + 1] != '\n') {
            return -1;
        }
        total += size;
        read_at += size + 2;
    }
    char *body = malloc(total + 1);
    if (body == NULL) {
        return -1;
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
    static const char line[] = "HTTP/1.1 100 Continue\r\n\r\n";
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
        pamc_upload_end(c->upload);
        c->upload = NULL;
        simple_response(c, status, text, true);
        return false;
    }
    pamc_timer_stop(&c->timer);
    if (pamc_upload_must_close(c->upload)) {
        c->keep_alive = false; /* part of an oversized body is still unread */
        c->close_after_write = true;
    }
    c->input = *pamc_upload_input(c->upload);
    c->active_consumed = 0;
    c->body_copy = NULL;
    c->streaming = false;
    c->chunked = false;
    c->discard_body = false;
    c->waiting_drain = false;
    c->started_us = monotonic_us();
    if (pamc_hook_before_dispatch(&c->input, &responder, c)) {
        return true;
    }
    pamc_request_dispatch(&c->input, &responder, c, &c->active);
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
        char *start = c->in + c->in_offset;
        size_t available = c->in_length - c->in_offset;
        if (available == 0) {
            c->header_deadline = 0;
            c->body_deadline = 0;
            if (c->close_after_write || c->peer_eof) {
                connection_close(c);
            } else {
                pamc_timer_start(&c->timer, pamc_now_ms() + KEEP_ALIVE_IDLE_MS);
            }
            break;
        }
        char *head_end = memmem(start, available, "\r\n\r\n", 4);
        if (head_end == NULL) {
            if (available >= cfg.max_header_bytes) {
                simple_response(c, 431, "request header fields too large", true);
            } else {
                if (c->in_offset > 0 || c->in_length == c->in_capacity) {
                    /* make room for the rest of the header block */
                    memmove(c->in, start, available);
                    c->in_offset = 0;
                    c->in_length = available;
                    if (c->in_length == c->in_capacity && !grow_input(c, cfg.max_header_bytes + 4)) {
                        simple_response(c, 503, "server is out of memory", true);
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
        if (head_length > cfg.max_header_bytes) {
            simple_response(c, 431, "request header fields too large", true);
            break;
        }
        char *line_end = memmem(start, head_length, "\r\n", 2);
        char *space = memchr(start, ' ', (size_t) (line_end - start));
        if (space == NULL || space == start) {
            simple_response(c, 400, "malformed request line", true);
            break;
        }
        size_t method_length = (size_t) (space - start);
        bool method_ok = true;
        for (size_t i = 0; i < method_length; i++) {
            method_ok = method_ok && token_char((unsigned char) start[i]);
        }
        char *target = space + 1;
        char *space2 = memchr(target, ' ', (size_t) (line_end - target));
        if (!method_ok || space2 == NULL || space2 == target || line_end - space2 != 9 || memcmp(space2 + 1, "HTTP/1.", 7) != 0
            || (space2[8] != '0' && space2[8] != '1')) {
            simple_response(c, 400, "malformed request line", true);
            break;
        }
        size_t target_length = (size_t) (space2 - target);
        bool target_ok = target[0] == '/' || target[0] == '*' || strncasecmp(target, "http", 4) == 0;
        for (size_t i = 0; i < target_length && target_ok; i++) {
            unsigned char ch = (unsigned char) target[i];
            target_ok = ch > 32 && ch != 127;
        }
        if (!target_ok) {
            simple_response(c, 400, "malformed request target", true);
            break;
        }
        int minor = space2[8] - '0';

        size_t header_count = 0, content_length = 0;
        bool has_length = false, chunked = false, keep_alive = minor == 1, expect = false, bad = false;
        char *p = line_end + 2;
        while (p < head_end + 2) {
            char *end = memmem(p, (size_t) (head_end + 2 - p), "\r\n", 2);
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
            for (size_t i = 0; i < name_length && !bad; i++) {
                bad = !token_char((unsigned char) p[i]);
            }
            if (bad) {
                break;
            }
            if (header_count >= cfg.max_headers || header_count >= MAX_REQUEST_HEADERS) {
                simple_response(c, 431, "too many request headers", true);
                goto done;
            }
            char *value = colon + 1;
            while (value < end && (*value == ' ' || *value == '\t')) {
                value++;
            }
            char *value_end = end;
            while (value_end > value && (value_end[-1] == ' ' || value_end[-1] == '\t')) {
                value_end--;
            }
            for (char *v = value; v < value_end && !bad; v++) {
                /* CTLs (NUL, bare CR or LF, ...) and DEL are invalid in a field
                 * value; a bare LF would hide a header from this parser that a
                 * proxy splitting on LF sees (request smuggling) */
                unsigned char ch = (unsigned char) *v;
                bad = (ch < 0x20 && ch != '\t') || ch == 0x7f;
            }
            lowercase(p, name_length);
            pamc_header_view *h = &c->headers[header_count++];
            *h = (pamc_header_view) {p, name_length, value, (size_t) (value_end - value)};
            if (name_length == 14 && memcmp(p, "content-length", 14) == 0) {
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
                if (h->value_length == 7 && strncasecmp(value, "chunked", 7) == 0) {
                    chunked = true;
                } else {
                    simple_response(c, 501, "unsupported transfer-encoding", true);
                    goto done;
                }
            } else if (name_length == 10 && memcmp(p, "connection", 10) == 0) {
                if (memmem(value, h->value_length, "close", 5) != NULL || memmem(value, h->value_length, "Close", 5) != NULL) {
                    keep_alive = false;
                } else if (h->value_length >= 10 && strncasecmp(value, "keep-alive", 10) == 0) {
                    keep_alive = true;
                }
            } else if (name_length == 6 && memcmp(p, "expect", 6) == 0) {
                expect = h->value_length == 12 && strncasecmp(value, "100-continue", 12) == 0;
            }
            p = end + 2;
        }
        if (bad || (chunked && has_length)) {
            simple_response(c, 400, "malformed request headers", true);
            break;
        }
        if (minor == 0 && chunked) {
            simple_response(c, 400, "chunked requests need HTTP/1.1", true);
            break;
        }
        {
            /* multipart uploads stream to temporary files (upload.c), bounded by post_max_size */
            pamc_request_input head = {.method = start, .method_length = method_length, .target = target,
                                       .target_length = (size_t) (space2 - target), .headers = c->headers,
                                       .header_count = header_count, .protocol_version = minor == 0 ? "1.0" : "1.1",
                                       .scheme = c->scheme, .remote_address = c->remote, .remote_port = c->remote_port};
            if (pamc_upload_applies(&head)) {
                c->upload = pamc_upload_begin(&head, has_length, content_length, chunked);
                if (c->upload == NULL) {
                    simple_response(c, 503, "server is out of memory", true);
                    break;
                }
                c->keep_alive = keep_alive;
                c->head_only = false;
                c->in_offset += head_length;
                if (expect && available == head_length) {
                    send_continue(c);
                }
                continue;
            }
        }
        if (content_length > cfg.max_body_bytes) {
            simple_response(c, 413, "request body exceeds the configured limit", true);
            break;
        }
        const char *body = head_end + 4;
        size_t body_available = available - head_length;
        size_t body_length = 0, consumed = 0;
        char *body_copy = NULL;
        if (chunked) {
            int state = decode_chunked(body, body_available, cfg.max_body_bytes, &body_copy, &body_length, &consumed,
                                       &c->chunk_scan_at, &c->chunk_scan_total);
            if (state < 0) {
                simple_response(c, body_available > cfg.max_body_bytes ? 413 : 400, "invalid chunked body", true);
                break;
            }
            if (state == 0) {
                if (expect && body_available == 0) {
                    send_continue(c);
                }
                size_t wanted = available + READ_BUFFER_SIZE;
                if (wanted > head_length + cfg.max_body_bytes * 2 + 65536) {
                    simple_response(c, 413, "request body exceeds the configured limit", true);
                    break;
                }
                memmove(c->in, start, available);
                c->in_offset = 0;
                c->in_length = available;
                if (c->in_length == c->in_capacity && !grow_input(c, wanted)) {
                    simple_response(c, 503, "server is out of memory", true);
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
            if (body_available < content_length) {
                if (expect && body_available == 0) {
                    send_continue(c);
                }
                memmove(c->in, start, available);
                c->in_offset = 0;
                c->in_length = available;
                if (!grow_input(c, head_length + content_length)) {
                    simple_response(c, 503, "server is out of memory", true);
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
        c->header_deadline = 0;
        c->body_deadline = 0;
        c->chunk_scan_at = 0;
        c->chunk_scan_total = 0;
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
            if (c->headers[i].name_length == 7 && memcmp(c->headers[i].name, "upgrade", 7) == 0) {
                for (size_t j = 0; j < header_count; j++) {
                    if (c->headers[j].name_length == 10 && memcmp(c->headers[j].name, "connection", 10) == 0
                        && (memmem(c->headers[j].value, c->headers[j].value_length, "pgrade", 6) != NULL)) {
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
            .headers = c->headers,
            .header_count = header_count,
            .body = body,
            .body_length = body_length,
            .protocol_version = minor == 0 ? "1.0" : "1.1",
            .scheme = c->scheme,
            .remote_address = c->remote,
            .remote_port = c->remote_port,
        };
        c->input = input;
        c->started_us = monotonic_us();
        if (upgrade && !chunked && content_length == 0) {
            pamc_upgrade up = {
                .fd = c->fd,
                .io = c->io,
                .io_ctx = c->io_ctx,
                .request = &c->input,
                .leftover = c->in + c->in_offset + consumed,
                .leftover_length = c->in_length - c->in_offset - consumed,
            };
            if (pamc_hook_upgrade(&up)) {
                connection_detach(c);
                break;
            }
        }
        if (pamc_hook_before_dispatch(&c->input, &responder, c)) {
            continue; /* answered without PHP */
        }
        /* c->active is set before PHP runs; a callback that ends the request clears it */
        pamc_request_dispatch(&c->input, &responder, c, &c->active);
        if (c->active == NULL && c->active_consumed > 0) {
            request_ended(c); /* allocation failure before any callback */
        }
        if (pamc_request_engine_failed()) {
            c->close_after_write = true;
        }
    }
done:
    c->parsing = false;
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
    memset(c, 0, offsetof(connection, head));
    memset(&c->out_count, 0, sizeof *c - offsetof(connection, out_count));
    c->fd = fd;
    c->io = io != NULL ? io : &plain_io;
    c->io_ctx = io_ctx;
    c->scheme = scheme != NULL ? scheme : "http";
    c->in = buffer_take();
    c->in_capacity = READ_BUFFER_SIZE;
    if (c->in == NULL) {
        release_connection(c);
        return false;
    }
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
