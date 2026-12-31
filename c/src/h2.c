/*
 * HTTP/2 transport (nghttp2), over TLS (ALPN h2) or cleartext (h2c with
 * prior knowledge). One pamc_request per stream.
 *
 * Rules that keep it safe:
 *  - PHP never runs inside an nghttp2 callback. Callbacks only record state
 *    (headers, body bytes, "stream ready", "stream closed"); streams are
 *    dispatched and freed after nghttp2_session_mem_recv()/send() returned.
 *  - A closed stream is freed later (after the read pass, or from a deferred
 *    task when the close happened while writing), never under a responder
 *    callback that may still be on the stack. A stream whose request is
 *    still running when it closes (RST_STREAM, connection loss) abandons it.
 *  - Output: nghttp2 serializes frames into one bounded buffer (OUT_SIZE) that
 *    is written with the connection's pamc_io; nghttp2 is asked for more only
 *    once the buffer was written, so a slow reader stalls its own connection.
 *  - Streamed responses use deferred data providers: PHP gets
 *    pamc_request_drained() once its chunk was framed, so the stream's
 *    flow-control window and the socket are the backpressure.
 *  - Request memory per stream is bounded by maxHeaderBytes, maxHeaders and
 *    maxBodyBytes; streams per connection by http2MaxConcurrentStreams.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <netinet/in.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/socket.h>
#include <time.h>
#include <unistd.h>

#include <nghttp2/nghttp2.h>

#include "hooks.h"
#include "loop.h"
#include "request.h"
#include "tls.h"

#define OUT_SIZE (32 * 1024)
#define READ_SIZE (32 * 1024)
#define IDLE_MS 75000
#define MAX_CHUNKS 8
#define INLINE_PARTS 4
#define MAX_CONTINUATIONS 64
#define RESET_LIMIT_PER_SECOND 1000
/* reads per readiness event: a client that keeps the socket full must not
 * starve other connections or hold back the end-of-batch releases */
#define MAX_READS_PER_EVENT 8

typedef struct h2_conn h2_conn;

typedef struct h2_chunk {
    char *data;
    size_t length, offset;
} h2_chunk;

enum { MODE_NONE, MODE_FULL, MODE_STREAM };

typedef struct h2_stream {
    h2_conn *conn;
    int32_t id;
    struct h2_stream *prev, *next; /* conn->streams */
    struct h2_stream *next_ready;
    struct h2_stream *next_closed;
    pamc_request *active;
    /* request: pseudo headers and headers as records in `arena` (offsets: it may move while growing) */
    char *arena;
    size_t arena_length, arena_capacity;
    size_t header_count, header_list_bytes;
    size_t method_at, method_length, path_at, path_length, authority_at, authority_length;
    bool has_method, has_path, has_authority, has_host, expect_continue;
    size_t cookie_count;
    char *cookie; /* cookies joined with "; " (RFC 9113 8.2.3) */
    pamc_header_view *views;
    char *body;
    size_t body_length, body_capacity;
    pamc_request_input input;
    int reject; /* answer this status instead of running PHP */
    size_t rust_header_bytes; /* what maxHeaderBytes limits (src/server.rs header_bytes) */
    uint64_t body_deadline;   /* the request body must end by then (bodyReadTimeoutMs), 0: none */
    bool head_only;
    bool ready, remote_done, closed, response_started, discard, eof, waiting_drain, reset_after_response;
    uint64_t started_us;
    /* response */
    int mode;
    char *owned;
    struct iovec inline_parts[INLINE_PARTS];
    struct iovec *parts;
    int part_count, part_index;
    size_t part_offset;
    h2_chunk chunks[MAX_CHUNKS];
    unsigned chunk_head, chunk_count;
} h2_stream;

struct h2_conn {
    pamc_watch watch;
    pamc_timer timer;
    int fd;
    const pamc_io *io;
    void *io_ctx;
    const char *scheme;
    nghttp2_session *session;
    h2_stream *streams;
    size_t stream_count;
    bool served; /* at least one stream: idle limit is IDLE_MS, not the header read timeout */
    h2_stream *ready_head, *ready_tail;
    h2_stream *closed_head;
    char *out;
    size_t out_length, out_offset;
    unsigned refs;
    int depth; /* inside an nghttp2 call */
    bool closed, goaway_sent, reap_scheduled, read_scheduled;
    uint64_t last_activity, last_write;
    unsigned continuations;
    unsigned resets;
    uint64_t reset_window;
    char remote[64];
    uint16_t remote_port;
    h2_conn *prev_conn, *next_conn;
};

typedef struct sniff {
    pamc_watch watch;
    pamc_timer timer;
    struct sockaddr_storage address;
    socklen_t address_length;
    bool started; /* the client sent its first bytes */
} sniff;

static pamc_server_config cfg;
static pamc_h2_settings settings = {256, 1024 * 1024, 4 * 1024 * 1024};
static nghttp2_session_callbacks *callbacks;
static nghttp2_option *options;
static h2_conn *connections;
static size_t connection_count, sniffing;
static bool draining;
static char read_buffer[READ_SIZE];
static char date_value[40];
static time_t date_second;

/* pools */
static h2_stream *free_streams;
static size_t free_stream_count;
static h2_conn *free_conns;
static size_t free_conn_count;
static char *free_outs[64];
static size_t free_out_count;
/* after pamc_h2_release_pools(): late releases (loop teardown) free directly */
static bool pools_closed;

static const char preface[] = "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n";
#define PREFACE_LENGTH (sizeof preface - 1)

static bool conn_flush(h2_conn *c);
static void conn_close(h2_conn *c);
static void schedule_timer(h2_conn *c);

/* ---- helpers ---- */

static uint64_t monotonic_us(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000000u + (uint64_t) ts.tv_nsec / 1000u;
}

static const char *http_date(void)
{
    time_t now = time(NULL);
    if (now != date_second) {
        date_second = now;
        struct tm tm;
        gmtime_r(&now, &tm);
        strftime(date_value, sizeof date_value, "%a, %d %b %Y %H:%M:%S GMT", &tm);
    }
    return date_value;
}

static bool name_is(const char *name, size_t length, const char *literal)
{
    size_t literal_length = strlen(literal);
    return length == literal_length && strncasecmp(name, literal, length) == 0;
}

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

static h2_stream *stream_take(void)
{
    h2_stream *s = free_streams;
    if (s != NULL) {
        free_streams = s->next;
        free_stream_count--;
    } else {
        s = malloc(sizeof *s);
        if (s == NULL) {
            return NULL;
        }
    }
    memset(s, 0, sizeof *s);
    return s;
}

static void stream_give(h2_stream *s)
{
    if (pools_closed || free_stream_count >= 256) {
        free(s);
        return;
    }
    s->next = free_streams;
    free_streams = s;
    free_stream_count++;
}

static char *out_take(void)
{
    return free_out_count > 0 ? free_outs[--free_out_count] : malloc(OUT_SIZE);
}

static void out_give(char *buffer)
{
    if (buffer == NULL) {
        return;
    }
    if (!pools_closed && free_out_count < sizeof free_outs / sizeof free_outs[0]) {
        free_outs[free_out_count++] = buffer;
    } else {
        free(buffer);
    }
}

static void conn_unref(void *data)
{
    h2_conn *c = data;
    if (--c->refs > 0) {
        return;
    }
    if (pools_closed || free_conn_count >= 64) {
        free(c);
        return;
    }
    c->next_conn = free_conns;
    free_conns = c;
    free_conn_count++;
}

void pamc_h2_release_pools(void)
{
    pools_closed = true;
    while (free_streams != NULL) {
        h2_stream *next = free_streams->next;
        free(free_streams);
        free_streams = next;
    }
    free_stream_count = 0;
    while (free_conns != NULL) {
        h2_conn *next = free_conns->next_conn;
        free(free_conns);
        free_conns = next;
    }
    free_conn_count = 0;
    while (free_out_count > 0) {
        free(free_outs[--free_out_count]);
    }
    if (callbacks != NULL) {
        nghttp2_session_callbacks_del(callbacks);
        callbacks = NULL;
    }
    if (options != NULL) {
        nghttp2_option_del(options);
        options = NULL;
    }
}

/* ---- stream memory ---- */

static void stream_free_request(h2_stream *s)
{
    free(s->arena);
    s->arena = NULL;
    s->arena_length = s->arena_capacity = 0;
    free(s->views);
    s->views = NULL;
    free(s->cookie);
    s->cookie = NULL;
    free(s->body);
    s->body = NULL;
    s->body_length = s->body_capacity = 0;
}

static void stream_free_response(h2_stream *s)
{
    pamc_body_free(s->owned);
    s->owned = NULL;
    if (s->parts != s->inline_parts) {
        free(s->parts);
    }
    s->parts = NULL;
    s->part_count = 0;
    while (s->chunk_count > 0) {
        free(s->chunks[s->chunk_head].data);
        s->chunk_head = (s->chunk_head + 1) % MAX_CHUNKS;
        s->chunk_count--;
    }
}

/* Frees a stream; a request still running is abandoned first. */
static void stream_destroy(h2_stream *s)
{
    h2_conn *c = s->conn;
    if (s->active != NULL) {
        pamc_request *r = s->active;
        s->active = NULL;
        pamc_request_abandon(r);
    }
    stream_free_request(s);
    stream_free_response(s);
    if (s->prev != NULL) {
        s->prev->next = s->next;
    } else {
        c->streams = s->next;
    }
    if (s->next != NULL) {
        s->next->prev = s->prev;
    }
    c->stream_count--;
    if (c->stream_count == 0) {
        c->last_activity = pamc_now_ms();
    }
    stream_give(s);
}

static void reap(h2_conn *c)
{
    while (!c->closed && c->closed_head != NULL) {
        h2_stream *s = c->closed_head;
        c->closed_head = s->next_closed;
        stream_destroy(s);
    }
}

static void reap_task(void *data)
{
    h2_conn *c = data;
    c->reap_scheduled = false;
    reap(c);
    if (!c->closed) {
        schedule_timer(c);
    }
    conn_unref(c);
}

static void schedule_reap(h2_conn *c)
{
    if (c->closed || c->closed_head == NULL || c->reap_scheduled) {
        return;
    }
    c->refs++;
    c->reap_scheduled = true;
    if (!pamc_defer(reap_task, c)) {
        c->refs--;
        c->reap_scheduled = false;
    }
}

static bool arena_append(h2_stream *s, const void *data, size_t length)
{
    if (s->arena_length + length > s->arena_capacity) {
        size_t next = s->arena_capacity == 0 ? 512 : s->arena_capacity * 2;
        while (next < s->arena_length + length) {
            next *= 2;
        }
        char *grown = realloc(s->arena, next);
        if (grown == NULL) {
            return false;
        }
        s->arena = grown;
        s->arena_capacity = next;
    }
    memcpy(s->arena + s->arena_length, data, length);
    s->arena_length += length;
    return true;
}

static void mark_ready(h2_conn *c, h2_stream *s)
{
    if (s->ready) {
        return;
    }
    s->ready = true;
    s->next_ready = NULL;
    if (c->ready_tail != NULL) {
        c->ready_tail->next_ready = s;
    } else {
        c->ready_head = s;
    }
    c->ready_tail = s;
}

/* ---- nghttp2 callbacks (record state only) ---- */

static ssize_t on_send(nghttp2_session *session, const uint8_t *data, size_t length, int flags, void *user_data)
{
    (void) session;
    (void) flags;
    h2_conn *c = user_data;
    size_t room = OUT_SIZE - c->out_length;
    if (room == 0) {
        return NGHTTP2_ERR_WOULDBLOCK;
    }
    if (length > room) {
        length = room;
    }
    memcpy(c->out + c->out_length, data, length);
    c->out_length += length;
    return (ssize_t) length;
}

static int on_begin_frame(nghttp2_session *session, const nghttp2_frame_hd *hd, void *user_data)
{
    (void) session;
    h2_conn *c = user_data;
    if (hd->type == NGHTTP2_HEADERS) {
        c->continuations = 0;
    } else if (hd->type == NGHTTP2_CONTINUATION && ++c->continuations > MAX_CONTINUATIONS) {
        return NGHTTP2_ERR_CALLBACK_FAILURE; /* CONTINUATION flood */
    }
    return 0;
}

static int on_begin_headers(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    h2_conn *c = user_data;
    if (frame->hd.type != NGHTTP2_HEADERS || frame->headers.cat != NGHTTP2_HCAT_REQUEST) {
        return 0;
    }
    h2_stream *s = stream_take();
    if (s == NULL) {
        return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE; /* RST_STREAM */
    }
    s->conn = c;
    s->id = frame->hd.stream_id;
    s->next = c->streams;
    if (c->streams != NULL) {
        c->streams->prev = s;
    }
    c->streams = s;
    c->stream_count++;
    c->served = true;
    nghttp2_session_set_stream_user_data(session, s->id, s);
    return 0;
}

static int on_header(nghttp2_session *session, const nghttp2_frame *frame, const uint8_t *name, size_t name_length,
                     const uint8_t *value, size_t value_length, uint8_t flags, void *user_data)
{
    (void) flags;
    (void) user_data;
    if (frame->hd.type != NGHTTP2_HEADERS || frame->headers.cat != NGHTTP2_HCAT_REQUEST) {
        return 0; /* trailers are ignored */
    }
    h2_stream *s = nghttp2_session_get_stream_user_data(session, frame->hd.stream_id);
    if (s == NULL) {
        return 0;
    }
    s->header_list_bytes += name_length + value_length + 32;
    if (s->header_list_bytes > cfg.max_header_bytes * 4 + 65536) {
        return NGHTTP2_ERR_CALLBACK_FAILURE; /* abusive header block: drop the connection */
    }
    if (s->reject != 0) {
        return 0;
    }
    if (name_length > 0 && name[0] != ':') {
        s->rust_header_bytes += name_length + value_length + 4;
        if (s->rust_header_bytes > cfg.max_header_bytes) {
            s->reject = 431;
            return 0;
        }
    }
    if (name_length > 0 && name[0] == ':') {
        /* :method, :path and :authority values are kept inline (no record header); :scheme is not needed */
        size_t at = s->arena_length;
        size_t *at_slot = NULL, *length_slot = NULL;
        bool *flag = NULL;
        if (name_length == 7 && memcmp(name, ":method", 7) == 0) {
            at_slot = &s->method_at, length_slot = &s->method_length, flag = &s->has_method;
        } else if (name_length == 5 && memcmp(name, ":path", 5) == 0) {
            at_slot = &s->path_at, length_slot = &s->path_length, flag = &s->has_path;
        } else if (name_length == 10 && memcmp(name, ":authority", 10) == 0) {
            at_slot = &s->authority_at, length_slot = &s->authority_length, flag = &s->has_authority;
        }
        if (flag == NULL || *flag) {
            return 0; /* nghttp2 already rejects duplicates */
        }
        if (flag == &s->has_authority && !pamc_host_valid((const char *) value, value_length)) {
            s->reject = 400; /* nghttp2 accepts userinfo ("app.test@evil.example") */
            return 0;
        }
        if (!arena_append(s, value, value_length)) {
            s->reject = 503;
            return 0;
        }
        *at_slot = at, *length_slot = value_length, *flag = true;
        return 0;
    }
    if (name_length == 4 && memcmp(name, "host", 4) == 0
        && (s->has_host || !pamc_host_valid((const char *) value, value_length))) {
        s->reject = 400; /* one valid Host, as over HTTP/1.1 */
        return 0;
    }
    if (s->header_count >= cfg.max_headers) {
        s->reject = 431;
        return 0;
    }
    uint32_t lengths[2] = {(uint32_t) name_length, (uint32_t) value_length};
    if (!arena_append(s, lengths, sizeof lengths) || !arena_append(s, name, name_length)
        || !arena_append(s, value, value_length)) {
        s->reject = 503;
        return 0;
    }
    s->header_count++;
    if (name_length == 4 && memcmp(name, "host", 4) == 0) {
        s->has_host = true;
    } else if (name_length == 6 && memcmp(name, "cookie", 6) == 0) {
        s->cookie_count++;
    } else if (name_length == 6 && memcmp(name, "expect", 6) == 0) {
        s->expect_continue = value_length == 12 && strncasecmp((const char *) value, "100-continue", 12) == 0;
    } else if (name_length == 14 && memcmp(name, "content-length", 14) == 0) {
        unsigned long long declared = 0;
        for (size_t i = 0; i < value_length && i < 20; i++) {
            if (value[i] < '0' || value[i] > '9') {
                break;
            }
            declared = declared * 10 + (unsigned long long) (value[i] - '0');
        }
        (void) declared; /* like src/server.rs, only the bytes that arrive count against maxBodyBytes */
    }
    return 0;
}

static int on_data_chunk(nghttp2_session *session, uint8_t flags, int32_t stream_id, const uint8_t *data,
                         size_t length, void *user_data)
{
    (void) flags;
    h2_conn *c = user_data;
    h2_stream *s = nghttp2_session_get_stream_user_data(session, stream_id);
    if (s == NULL || s->reject != 0 || s->ready) {
        return 0;
    }
    if (s->body_length + length > cfg.max_body_bytes) {
        s->reject = 413;
        free(s->body);
        s->body = NULL;
        s->body_length = s->body_capacity = 0;
        mark_ready(c, s); /* answer now; the rest of the body is discarded */
        return 0;
    }
    if (s->body_length + length > s->body_capacity) {
        size_t next = s->body_capacity == 0 ? 16384 : s->body_capacity * 2;
        while (next < s->body_length + length) {
            next *= 2;
        }
        if (next > cfg.max_body_bytes) {
            next = cfg.max_body_bytes;
        }
        char *grown = realloc(s->body, next);
        if (grown == NULL) {
            s->reject = 503;
            mark_ready(c, s);
            return 0;
        }
        s->body = grown;
        s->body_capacity = next;
    }
    memcpy(s->body + s->body_length, data, length);
    s->body_length += length;
    return 0;
}

static int on_frame_recv(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    h2_conn *c = user_data;
    switch (frame->hd.type) {
    case NGHTTP2_HEADERS:
    case NGHTTP2_DATA: {
        h2_stream *s = nghttp2_session_get_stream_user_data(session, frame->hd.stream_id);
        if (s == NULL) {
            return 0;
        }
        bool end = (frame->hd.flags & NGHTTP2_FLAG_END_STREAM) != 0;
        if (end) {
            s->remote_done = true;
        }
        if (end) {
            s->body_deadline = 0;
        } else if (frame->hd.type == NGHTTP2_HEADERS && frame->headers.cat == NGHTTP2_HCAT_REQUEST && s->reject == 0) {
            s->body_deadline = pamc_now_ms() + cfg.body_read_timeout_ms;
            schedule_timer(c);
        }
        if (frame->hd.type == NGHTTP2_HEADERS && frame->headers.cat == NGHTTP2_HCAT_REQUEST && !end
            && s->reject == 0 && s->expect_continue) {
            const nghttp2_nv nv = {(uint8_t *) ":status", (uint8_t *) "100", 7, 3, NGHTTP2_NV_FLAG_NONE};
            nghttp2_submit_headers(session, NGHTTP2_FLAG_NONE, s->id, NULL, &nv, 1, NULL);
        }
        if (end || s->reject != 0) {
            mark_ready(c, s);
        }
        break;
    }
    case NGHTTP2_RST_STREAM: {
        /* rapid reset (CVE-2023-44487): bound resets per second */
        uint64_t now = pamc_now_ms();
        if (now - c->reset_window >= 1000) {
            c->reset_window = now;
            c->resets = 0;
        }
        if (++c->resets > RESET_LIMIT_PER_SECOND) {
            nghttp2_session_terminate_session(session, NGHTTP2_ENHANCE_YOUR_CALM);
        }
        break;
    }
    default:
        break;
    }
    return 0;
}

static int on_frame_send(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    (void) user_data;
    if ((frame->hd.type == NGHTTP2_HEADERS || frame->hd.type == NGHTTP2_DATA)
        && (frame->hd.flags & NGHTTP2_FLAG_END_STREAM)) {
        h2_stream *s = nghttp2_session_get_stream_user_data(session, frame->hd.stream_id);
        if (s != NULL && s->reset_after_response && nghttp2_session_get_stream_remote_close(session, s->id) == 0) {
            /* answered early (413, 431): stop the upload */
            nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, s->id, NGHTTP2_NO_ERROR);
        }
    }
    return 0;
}

static int on_stream_close(nghttp2_session *session, int32_t stream_id, uint32_t error_code, void *user_data)
{
    (void) error_code;
    h2_conn *c = user_data;
    h2_stream *s = nghttp2_session_get_stream_user_data(session, stream_id);
    if (s == NULL || s->closed) {
        return 0;
    }
    s->closed = true;
    s->next_closed = c->closed_head;
    c->closed_head = s;
    nghttp2_session_set_stream_user_data(session, stream_id, NULL);
    return 0;
}

/* Data provider: a complete body (parts) or queued streamed chunks. */
static ssize_t read_body(nghttp2_session *session, int32_t stream_id, uint8_t *buffer, size_t length,
                         uint32_t *data_flags, nghttp2_data_source *source, void *user_data)
{
    (void) session;
    (void) stream_id;
    (void) user_data;
    h2_stream *s = source->ptr;
    size_t copied = 0;
    if (s->mode == MODE_FULL) {
        while (copied < length && s->part_index < s->part_count) {
            struct iovec *part = &s->parts[s->part_index];
            size_t take = part->iov_len - s->part_offset;
            if (take > length - copied) {
                take = length - copied;
            }
            memcpy(buffer + copied, (char *) part->iov_base + s->part_offset, take);
            copied += take;
            s->part_offset += take;
            if (s->part_offset == part->iov_len) {
                s->part_index++;
                s->part_offset = 0;
            }
        }
        if (s->part_index == s->part_count) {
            *data_flags |= NGHTTP2_DATA_FLAG_EOF;
        }
        return (ssize_t) copied;
    }
    while (copied < length && s->chunk_count > 0) {
        h2_chunk *chunk = &s->chunks[s->chunk_head];
        size_t take = chunk->length - chunk->offset;
        if (take > length - copied) {
            take = length - copied;
        }
        memcpy(buffer + copied, chunk->data + chunk->offset, take);
        copied += take;
        chunk->offset += take;
        if (chunk->offset == chunk->length) {
            free(chunk->data);
            chunk->data = NULL;
            s->chunk_head = (s->chunk_head + 1) % MAX_CHUNKS;
            s->chunk_count--;
        }
    }
    if (s->chunk_count == 0) {
        if (s->waiting_drain && s->active != NULL) {
            s->waiting_drain = false;
            pamc_request_drained(s->active); /* deferred by the request layer */
        }
        if (s->eof) {
            *data_flags |= NGHTTP2_DATA_FLAG_EOF;
        } else if (copied == 0) {
            return NGHTTP2_ERR_DEFERRED;
        }
    }
    return (ssize_t) copied;
}

/* ---- responses ---- */

static bool submit_head(h2_stream *s, int status, const pamc_header_view *headers, size_t header_count,
                        bool keep_content_length, const char *content_length, const char *content_type, bool with_data)
{
    h2_conn *c = s->conn;
    nghttp2_nv stack_nv[48];
    char stack_names[2048];
    size_t capacity = header_count + 4;
    size_t names_needed = 0;
    for (size_t i = 0; i < header_count; i++) {
        names_needed += headers[i].name_length;
    }
    nghttp2_nv *nva = capacity <= sizeof stack_nv / sizeof stack_nv[0] ? stack_nv : malloc(capacity * sizeof *nva);
    char *names = names_needed <= sizeof stack_names ? stack_names : malloc(names_needed);
    if (nva == NULL || names == NULL) {
        if (nva != stack_nv) {
            free(nva);
        }
        if (names != stack_names) {
            free(names);
        }
        return false;
    }
    char status_text[4];
    snprintf(status_text, sizeof status_text, "%03d", status >= 100 && status <= 999 ? status : 500);
    size_t n = 0, names_used = 0;
    nva[n++] = (nghttp2_nv) {(uint8_t *) ":status", (uint8_t *) status_text, 7, 3, NGHTTP2_NV_FLAG_NONE};
    for (size_t i = 0; i < header_count; i++) {
        const pamc_header_view *h = &headers[i];
        if (h->name_length == 0 || h->name[0] == ':' || name_is(h->name, h->name_length, "connection")
            || name_is(h->name, h->name_length, "keep-alive") || name_is(h->name, h->name_length, "proxy-connection")
            || name_is(h->name, h->name_length, "transfer-encoding") || name_is(h->name, h->name_length, "upgrade")
            || name_is(h->name, h->name_length, "te") || name_is(h->name, h->name_length, "date")
            || (!keep_content_length && name_is(h->name, h->name_length, "content-length"))
            || !pamc_header_line_safe(h)) {
            continue;
        }
        char *lower = names + names_used;
        for (size_t j = 0; j < h->name_length; j++) {
            char ch = h->name[j];
            lower[j] = ch >= 'A' && ch <= 'Z' ? (char) (ch + 32) : ch;
        }
        names_used += h->name_length;
        nva[n++] = (nghttp2_nv) {(uint8_t *) lower, (uint8_t *) h->value, h->name_length, h->value_length,
                                 NGHTTP2_NV_FLAG_NONE};
    }
    if (content_type != NULL) {
        nva[n++] = (nghttp2_nv) {(uint8_t *) "content-type", (uint8_t *) content_type, 12, strlen(content_type),
                                 NGHTTP2_NV_FLAG_NONE};
    }
    if (content_length != NULL) {
        nva[n++] = (nghttp2_nv) {(uint8_t *) "content-length", (uint8_t *) content_length, 14, strlen(content_length),
                                 NGHTTP2_NV_FLAG_NONE};
    }
    const char *date = http_date();
    nva[n++] = (nghttp2_nv) {(uint8_t *) "date", (uint8_t *) date, 4, strlen(date), NGHTTP2_NV_FLAG_NONE};
    nghttp2_data_provider provider = {.source.ptr = s, .read_callback = read_body};
    int rc = nghttp2_submit_response(c->session, s->id, nva, n, with_data ? &provider : NULL);
    if (nva != stack_nv) {
        free(nva);
    }
    if (names != stack_names) {
        free(names);
    }
    s->response_started = true;
    return rc == 0;
}

static bool no_body_status(int status)
{
    return status == 204 || status == 304 || (status >= 100 && status < 200);
}

static void simple_response(h2_stream *s, int status, const char *message)
{
    size_t length = strlen(message);
    char *body = malloc(length + 1);
    if (body == NULL) {
        nghttp2_submit_rst_stream(s->conn->session, NGHTTP2_FLAG_NONE, s->id, NGHTTP2_INTERNAL_ERROR);
        return;
    }
    memcpy(body, message, length);
    body[length] = '\n';
    char content_length[24];
    snprintf(content_length, sizeof content_length, "%zu", length + 1);
    s->mode = MODE_FULL;
    s->owned = body;
    s->parts = s->inline_parts;
    s->parts[0] = (struct iovec) {body, length + 1};
    s->part_count = s->head_only ? 0 : 1;
    if (!submit_head(s, status, NULL, 0, false, content_length, "text/plain; charset=utf-8", !s->head_only)) {
        nghttp2_submit_rst_stream(s->conn->session, NGHTTP2_FLAG_NONE, s->id, NGHTTP2_INTERNAL_ERROR);
    }
}

static void request_ended(h2_stream *s)
{
    s->active = NULL;
    stream_free_request(s);
}

static void responder_respond(void *transport, const pamc_response_head *head, const struct iovec *parts, int part_count,
                              size_t body_length, char *owned)
{
    h2_stream *s = transport;
    h2_conn *c = s->conn;
    uint64_t duration_us = monotonic_us() - s->started_us;
    pamc_hook_after_response(&s->input, head, parts, part_count, body_length, duration_us);
    /* telemetry, CORS, cache status, Alt-Svc and access log like any response (views of the request
     * stay valid until the head is submitted: nghttp2 copies it) */
    head = pamc_hook_response_head(&s->input, head, false, duration_us);
    if (s->closed || c->closed) {
        request_ended(s);
        pamc_body_free(owned);
        return;
    }
    bool no_body = no_body_status(head->status);
    bool with_data = !no_body && !s->head_only && body_length > 0 && part_count > 0;
    s->mode = MODE_FULL;
    s->owned = owned;
    if (with_data) {
        s->parts = part_count <= INLINE_PARTS ? s->inline_parts : malloc((size_t) part_count * sizeof *s->parts);
        if (s->parts == NULL) {
            request_ended(s);
            nghttp2_submit_rst_stream(c->session, NGHTTP2_FLAG_NONE, s->id, NGHTTP2_INTERNAL_ERROR);
            conn_flush(c);
            return;
        }
        memcpy(s->parts, parts, (size_t) part_count * sizeof *parts);
        s->part_count = part_count;
    }
    char content_length[24];
    snprintf(content_length, sizeof content_length, "%zu", body_length);
    /* HEAD: keep the length PHP declared for the GET body it dropped, as hyper did;
     * without one, no content-length (0 is not the GET body's size, RFC 9110 8.6) */
    bool emptied = s->head_only && body_length == 0;
    bool declared = emptied && head->has_content_length;
    if (!submit_head(s, head->status, head->headers, head->header_count, declared,
                     no_body || emptied ? NULL : content_length, NULL, with_data)) {
        nghttp2_submit_rst_stream(c->session, NGHTTP2_FLAG_NONE, s->id, NGHTTP2_INTERNAL_ERROR);
    }
    request_ended(s);
    if (!with_data) {
        pamc_body_free(s->owned);
        s->owned = NULL;
    }
    conn_flush(c); /* may free nothing of `s` (closes are reaped later), but `s` is not touched after */
}

static bool responder_stream_start(void *transport, const pamc_response_head *head)
{
    h2_stream *s = transport;
    h2_conn *c = s->conn;
    if (s->closed || c->closed) {
        return false;
    }
    head = pamc_hook_response_head(&s->input, head, true, monotonic_us() - s->started_us);
    s->mode = MODE_STREAM;
    s->discard = s->head_only || no_body_status(head->status);
    if (!submit_head(s, head->status, head->headers, head->header_count, true, NULL, NULL, !s->discard)) {
        return false;
    }
    return conn_flush(c);
}

static bool responder_stream_data(void *transport, char *owned, size_t length)
{
    h2_stream *s = transport;
    h2_conn *c = s->conn;
    if (s->closed || c->closed || s->chunk_count == MAX_CHUNKS) {
        pamc_body_free(owned);
        return false;
    }
    if (s->discard || length == 0) {
        pamc_body_free(owned);
        pamc_request_drained(s->active);
        return true;
    }
    unsigned tail = (s->chunk_head + s->chunk_count) % MAX_CHUNKS;
    s->chunks[tail] = (h2_chunk) {owned, length, 0};
    s->chunk_count++;
    s->waiting_drain = true;
    nghttp2_session_resume_data(c->session, s->id);
    /* the chunk is ours now: report success even if the write closes the
     * connection (the request was then abandoned and nothing frees it twice) */
    conn_flush(c);
    return true;
}

static void responder_stream_end(void *transport)
{
    h2_stream *s = transport;
    h2_conn *c = s->conn;
    request_ended(s);
    s->eof = true;
    s->waiting_drain = false;
    if (s->closed || c->closed || s->discard) {
        return;
    }
    nghttp2_session_resume_data(c->session, s->id);
    conn_flush(c);
}

/* An error src/server.rs answers itself (413, 408, 431, PHP failures): its
 * JSON body through the response hooks, like any response. */
static void answer_error(h2_stream *s, int status, const char *message, unsigned flags)
{
    pamc_error_reply reply;
    pamc_error_reply_build(status, message, &reply);
    if (reply.body == NULL) {
        request_ended(s);
        if (!s->closed && !s->conn->closed) {
            nghttp2_submit_rst_stream(s->conn->session, NGHTTP2_FLAG_NONE, s->id, NGHTTP2_INTERNAL_ERROR);
            conn_flush(s->conn);
        }
        return;
    }
    s->input.answer_flags |= flags;
    if (s->input.request_id[0] == '\0') {
        pamc_request_identify(&s->input);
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
    responder_respond(s, &head, &part, 1, reply.body_length, reply.body);
}

static void responder_fail(void *transport, int status, const char *message)
{
    h2_stream *s = transport;
    h2_conn *c = s->conn;
    if (status != 0 && !s->response_started) {
        answer_error(s, status, message, 0);
        return;
    }
    request_ended(s);
    if (s->closed || c->closed) {
        return;
    }
    nghttp2_submit_rst_stream(c->session, NGHTTP2_FLAG_NONE, s->id, NGHTTP2_INTERNAL_ERROR);
    conn_flush(c);
}

static const pamc_responder responder = {
    .respond = responder_respond,
    .stream_start = responder_stream_start,
    .stream_data = responder_stream_data,
    .stream_end = responder_stream_end,
    .fail = responder_fail,
};

/* ---- dispatch ---- */

static const char *reject_message(int status)
{
    switch (status) {
    case 400: return "malformed request headers";
    case 408: return "request body was not received before its timeout";
    case 413: return "request body exceeds the configured limit";
    case 431: return "request headers exceed the configured limit";
    default: return "server is out of memory";
    }
}

/* Builds the request views; false when out of memory. */
static bool build_input(h2_conn *c, h2_stream *s)
{
    size_t view_count = s->header_count + (s->has_host || !s->has_authority ? 0 : 1);
    s->views = malloc((view_count > 0 ? view_count : 1) * sizeof *s->views);
    if (s->views == NULL) {
        return false;
    }
    size_t n = 0, at = 0;
    /* pseudo header values are interleaved with records: walk records by tracking the pseudo spans */
    size_t pseudo_spans[3][2] = {
        {s->has_method ? s->method_at : SIZE_MAX, s->method_length},
        {s->has_path ? s->path_at : SIZE_MAX, s->path_length},
        {s->has_authority ? s->authority_at : SIZE_MAX, s->authority_length},
    };
    char *cookie_out = NULL;
    size_t cookie_used = 0;
    pamc_header_view *cookie_view = NULL;
    while (at < s->arena_length) {
        bool skipped = false;
        for (int k = 0; k < 3; k++) {
            if (pseudo_spans[k][0] == at) {
                at += pseudo_spans[k][1];
                pseudo_spans[k][0] = SIZE_MAX; /* an empty value must not match twice */
                skipped = true;
                break;
            }
        }
        if (skipped) {
            continue;
        }
        uint32_t lengths[2];
        memcpy(lengths, s->arena + at, sizeof lengths);
        at += sizeof lengths;
        const char *name = s->arena + at;
        const char *value = name + lengths[0];
        at += (size_t) lengths[0] + lengths[1];
        if (s->cookie_count > 1 && lengths[0] == 6 && memcmp(name, "cookie", 6) == 0) {
            if (cookie_out == NULL) {
                cookie_out = malloc(s->arena_length + 2 * s->cookie_count);
                if (cookie_out == NULL) {
                    return false;
                }
                s->cookie = cookie_out;
                cookie_view = &s->views[n++];
                *cookie_view = (pamc_header_view) {name, 6, cookie_out, 0};
            } else {
                cookie_out[cookie_used++] = ';';
                cookie_out[cookie_used++] = ' ';
            }
            memcpy(cookie_out + cookie_used, value, lengths[1]);
            cookie_used += lengths[1];
            cookie_view->value_length = cookie_used;
            continue;
        }
        s->views[n++] = (pamc_header_view) {name, lengths[0], value, lengths[1]};
    }
    if (!s->has_host && s->has_authority) {
        s->views[n++] = (pamc_header_view) {"host", 4, s->arena + s->authority_at, s->authority_length};
    }
    s->head_only = s->method_length == 4 && memcmp(s->arena + s->method_at, "HEAD", 4) == 0;
    s->input = (pamc_request_input) {
        .method = s->arena + s->method_at,
        .method_length = s->method_length,
        .target = s->arena + s->path_at,
        .target_length = s->path_length,
        .headers = s->views,
        .header_count = n,
        .body = s->body != NULL ? s->body : "",
        .body_length = s->body_length,
        .protocol_version = "2",
        .scheme = c->scheme,
        .remote_address = c->remote,
        .remote_port = c->remote_port,
    };
    return true;
}

static void start_goaway(h2_conn *c)
{
    if (c->goaway_sent || c->closed) {
        return;
    }
    c->goaway_sent = true;
    nghttp2_submit_goaway(c->session, NGHTTP2_FLAG_NONE, nghttp2_session_get_last_proc_stream_id(c->session),
                          NGHTTP2_NO_ERROR, NULL, 0);
}

static void dispatch_ready(h2_conn *c)
{
    while (!c->closed && c->ready_head != NULL) {
        h2_stream *s = c->ready_head;
        c->ready_head = s->next_ready;
        if (c->ready_head == NULL) {
            c->ready_tail = NULL;
        }
        s->next_ready = NULL;
        if (s->closed) {
            continue; /* reset by the client before it ran */
        }
        if (s->reject == 0 && (!s->has_method || !s->has_path)) {
            s->reject = 400; /* CONNECT and other requests without :path */
        }
        if (s->reject == 0 && !build_input(c, s)) {
            s->reject = 503;
        }
        if (s->reject != 0) {
            s->head_only = s->has_method && s->method_length == 4 && memcmp(s->arena + s->method_at, "HEAD", 4) == 0;
            s->reset_after_response = !s->remote_done;
            s->started_us = monotonic_us();
            if (s->reject != 400 && s->has_method && s->has_path && build_input(c, s)) {
                /* answered like src/server.rs, with the request's telemetry */
                s->input.body = "";
                s->input.body_length = 0;
                answer_error(s, s->reject, reject_message(s->reject), s->reject == 431 ? PAMC_ANSWER_NO_CORS : 0);
                continue;
            }
            stream_free_request(s);
            simple_response(s, s->reject, reject_message(s->reject));
            continue;
        }
        s->started_us = monotonic_us();
        if (pamc_hook_before_dispatch(&s->input, &responder, s)) {
            continue;
        }
        /* s->active is set before PHP runs; a callback that ends the request clears it */
        pamc_request_dispatch(&s->input, &responder, s, &s->active);
        if (pamc_request_engine_failed()) {
            start_goaway(c);
        }
    }
}

/* ---- connection I/O ---- */

static void update_interest(h2_conn *c)
{
    if (c->closed) {
        return;
    }
    uint32_t interest = PAMC_READ;
    if (c->out_offset < c->out_length || (c->io->wants_write != NULL && c->io->wants_write(c->io_ctx))) {
        interest |= PAMC_WRITE;
    }
    if (pamc_watch_set(&c->watch, interest) != 0) {
        conn_close(c);
    }
}

/* Writes pending frames. Returns false when the connection is closed. */
static bool conn_flush(h2_conn *c)
{
    if (c->closed) {
        return false;
    }
    if (c->out_offset == c->out_length && c->io->wants_write != NULL && c->io->wants_write(c->io_ctx)) {
        /* only the TLS layer has bytes queued */
        if (c->io->writev(c->io_ctx, c->fd, NULL, 0) < 0 && errno != EAGAIN && errno != EWOULDBLOCK) {
            conn_close(c);
            return false;
        }
    }
    for (;;) {
        while (c->out_offset < c->out_length) {
            struct iovec iov = {c->out + c->out_offset, c->out_length - c->out_offset};
            ssize_t written = c->io->writev(c->io_ctx, c->fd, &iov, 1);
            if (written < 0) {
                if (errno == EINTR) {
                    continue;
                }
                if (errno == EAGAIN || errno == EWOULDBLOCK) {
                    goto blocked;
                }
                conn_close(c);
                return false;
            }
            c->out_offset += (size_t) written;
            c->last_write = pamc_now_ms();
        }
        c->out_offset = c->out_length = 0;
        if (!nghttp2_session_want_write(c->session)) {
            break;
        }
        if (c->out == NULL && (c->out = out_take()) == NULL) {
            conn_close(c);
            return false;
        }
        c->depth++;
        int rc = nghttp2_session_send(c->session);
        c->depth--;
        if (rc != 0) {
            conn_close(c);
            return false;
        }
        if (c->out_length == 0) {
            break;
        }
    }
    out_give(c->out);
    c->out = NULL;
    c->last_write = pamc_now_ms();
    if (!nghttp2_session_want_read(c->session) && !nghttp2_session_want_write(c->session)
        && !(c->io->wants_write != NULL && c->io->wants_write(c->io_ctx))) {
        conn_close(c); /* GOAWAY exchanged and every stream finished */
        return false;
    }
blocked:
    update_interest(c);
    schedule_reap(c);
    return !c->closed;
}

static void conn_readable(h2_conn *c);

static void read_task(void *data)
{
    h2_conn *c = data;
    c->read_scheduled = false;
    if (!c->closed) {
        conn_readable(c);
    }
    conn_unref(c);
}

/* Continue reading at the next loop iteration (edge-triggered: no new event will come). */
static void schedule_read(h2_conn *c)
{
    if (c->read_scheduled) {
        return;
    }
    c->refs++;
    c->read_scheduled = true;
    if (!pamc_defer(read_task, c)) {
        c->refs--;
        c->read_scheduled = false;
    }
}

static void conn_readable(h2_conn *c)
{
    for (int reads = 0;; reads++) {
        if (c->closed) {
            return;
        }
        if (reads == MAX_READS_PER_EVENT) {
            schedule_read(c);
            break;
        }
        ssize_t got = c->io->recv(c->io_ctx, c->fd, read_buffer, sizeof read_buffer);
        if (got > 0) {
            c->last_activity = pamc_now_ms();
            c->depth++;
            ssize_t used = nghttp2_session_mem_recv(c->session, (const uint8_t *) read_buffer, (size_t) got);
            c->depth--;
            if (used < 0) {
                conn_flush(c); /* nghttp2 queued a GOAWAY for protocol errors */
                conn_close(c);
                return;
            }
            dispatch_ready(c);
            reap(c);
            if (draining && !c->closed) {
                start_goaway(c);
            }
            continue;
        }
        if (got == 0) {
            conn_close(c);
            return;
        }
        if (errno == EINTR) {
            continue;
        }
        if (errno == EAGAIN || errno == EWOULDBLOCK) {
            break;
        }
        conn_close(c);
        return;
    }
    if (conn_flush(c)) {
        schedule_timer(c);
    }
}

static void on_io(pamc_watch *watch, uint32_t events)
{
    h2_conn *c = watch->data;
    if (events & PAMC_ERROR) {
        conn_close(c);
        return;
    }
    if ((events & PAMC_WRITE) && !conn_flush(c)) {
        return;
    }
    if (events & (PAMC_READ | PAMC_HANGUP)) {
        conn_readable(c);
    }
}

static void on_timer(pamc_timer *timer)
{
    h2_conn *c = timer->data;
    if (c->closed) {
        return;
    }
    uint64_t now = pamc_now_ms();
    bool writing = c->out_offset < c->out_length || (c->io->wants_write != NULL && c->io->wants_write(c->io_ctx));
    if (writing && now - c->last_write >= (cfg.request_timeout_ms > 0 ? cfg.request_timeout_ms : 30000)) {
        conn_close(c); /* the client stopped reading */
        return;
    }
    uint64_t idle = c->served ? IDLE_MS : (cfg.header_read_timeout_ms > 0 ? cfg.header_read_timeout_ms : 10000);
    if (c->stream_count == 0 && now - c->last_activity >= idle) {
        start_goaway(c);
        conn_flush(c);
        conn_close(c);
        return;
    }
    bool expired = false;
    for (h2_stream *s = c->streams; s != NULL; s = s->next) {
        if (!s->ready && s->body_deadline != 0 && now >= s->body_deadline) {
            /* 408 like src/server.rs when the body stops arriving */
            s->body_deadline = 0;
            s->reject = 408;
            mark_ready(c, s);
            expired = true;
        }
    }
    if (expired) {
        c->refs++;
        dispatch_ready(c);
        conn_flush(c);
        c->refs--;
        if (c->closed) {
            return;
        }
    }
    schedule_timer(c);
}

static void schedule_timer(h2_conn *c)
{
    uint64_t now = pamc_now_ms();
    uint64_t idle = c->served ? IDLE_MS : (cfg.header_read_timeout_ms > 0 ? cfg.header_read_timeout_ms : 10000);
    uint64_t next = c->stream_count == 0 ? c->last_activity + idle : now + idle;
    for (h2_stream *s = c->streams; s != NULL; s = s->next) {
        if (!s->ready && s->body_deadline != 0 && s->body_deadline < next) {
            next = s->body_deadline;
        }
    }
    if (c->out_offset < c->out_length || (c->io->wants_write != NULL && c->io->wants_write(c->io_ctx))) {
        uint64_t stall = c->last_write + (cfg.request_timeout_ms > 0 ? cfg.request_timeout_ms : 30000);
        if (stall < next) {
            next = stall;
        }
    }
    if (next <= now) {
        next = now + 1;
    }
    /* only move the timer earlier; a late fire recomputes */
    if (!pamc_timer_armed(&c->timer) || c->timer.at > next) {
        pamc_timer_start(&c->timer, next);
    }
}

static void conn_close(h2_conn *c)
{
    if (c->closed) {
        return;
    }
    c->closed = true;
    pamc_timer_stop(&c->timer);
    pamc_watch_stop(&c->watch);
    c->ready_head = c->ready_tail = NULL;
    c->closed_head = NULL;
    while (c->streams != NULL) {
        stream_destroy(c->streams); /* abandons requests still running */
    }
    /* never called from inside an nghttp2 callback (callbacks only record state) */
    nghttp2_session_del(c->session);
    c->session = NULL;
    if (c->io->destroy != NULL) {
        c->io->destroy(c->io_ctx);
    }
    close(c->fd);
    out_give(c->out);
    c->out = NULL;
    if (c->prev_conn != NULL) {
        c->prev_conn->next_conn = c->next_conn;
    } else {
        connections = c->next_conn;
    }
    if (c->next_conn != NULL) {
        c->next_conn->prev_conn = c->prev_conn;
    }
    connection_count--;
    pamc_release_later(conn_unref, c);
}

/* ---- public API ---- */

static bool setup_callbacks(void)
{
    if (callbacks != NULL) {
        return true;
    }
    if (nghttp2_session_callbacks_new(&callbacks) != 0) {
        return false;
    }
    nghttp2_session_callbacks_set_send_callback(callbacks, on_send);
    nghttp2_session_callbacks_set_on_begin_frame_callback(callbacks, on_begin_frame);
    nghttp2_session_callbacks_set_on_begin_headers_callback(callbacks, on_begin_headers);
    nghttp2_session_callbacks_set_on_header_callback(callbacks, on_header);
    nghttp2_session_callbacks_set_on_data_chunk_recv_callback(callbacks, on_data_chunk);
    nghttp2_session_callbacks_set_on_frame_recv_callback(callbacks, on_frame_recv);
    nghttp2_session_callbacks_set_on_frame_send_callback(callbacks, on_frame_send);
    nghttp2_session_callbacks_set_on_stream_close_callback(callbacks, on_stream_close);
    if (nghttp2_option_new(&options) != 0) {
        nghttp2_session_callbacks_del(callbacks);
        callbacks = NULL;
        return false;
    }
    /* closed streams are not kept for the priority tree */
    nghttp2_option_set_no_closed_streams(options, 1);
    return true;
}

void pamc_h2_configure(const pamc_server_config *config, const pamc_h2_settings *values)
{
    cfg = *config;
    settings = *values;
}

size_t pamc_h2_connections(void)
{
    return connection_count + sniffing;
}

bool pamc_h2_accept(int fd, const struct sockaddr *address, socklen_t address_length, const pamc_io *io, void *io_ctx,
                    const char *scheme)
{
    (void) address_length;
    if (!setup_callbacks()) {
        return false;
    }
    h2_conn *c = free_conns;
    if (c != NULL) {
        free_conns = c->next_conn;
        free_conn_count--;
    } else if ((c = malloc(sizeof *c)) == NULL) {
        return false;
    }
    memset(c, 0, sizeof *c);
    if (nghttp2_session_server_new2(&c->session, callbacks, c, options) != 0) {
        free(c);
        return false;
    }
    nghttp2_settings_entry entries[] = {
        {NGHTTP2_SETTINGS_MAX_CONCURRENT_STREAMS, settings.max_concurrent_streams},
        {NGHTTP2_SETTINGS_INITIAL_WINDOW_SIZE, settings.stream_window},
        {NGHTTP2_SETTINGS_MAX_HEADER_LIST_SIZE,
         (uint32_t) (cfg.max_header_bytes > 0x7fffffff ? 0x7fffffff : cfg.max_header_bytes)},
    };
    if (nghttp2_submit_settings(c->session, NGHTTP2_FLAG_NONE, entries, sizeof entries / sizeof entries[0]) != 0
        || nghttp2_session_set_local_window_size(c->session, NGHTTP2_FLAG_NONE, 0, (int32_t) settings.connection_window)
               != 0) {
        nghttp2_session_del(c->session);
        free(c);
        return false;
    }
    c->fd = fd;
    c->io = io != NULL ? io : &plain_io;
    c->io_ctx = io_ctx;
    c->scheme = scheme != NULL ? scheme : "http";
    c->refs = 1;
    c->last_activity = c->last_write = pamc_now_ms();
    if (address->sa_family == AF_INET) {
        const struct sockaddr_in *in = (const struct sockaddr_in *) address;
        inet_ntop(AF_INET, &in->sin_addr, c->remote, sizeof c->remote);
        c->remote_port = ntohs(in->sin_port);
    } else if (address->sa_family == AF_INET6) {
        const struct sockaddr_in6 *in6 = (const struct sockaddr_in6 *) address;
        inet_ntop(AF_INET6, &in6->sin6_addr, c->remote, sizeof c->remote);
        c->remote_port = ntohs(in6->sin6_port);
    }
    c->next_conn = connections;
    if (connections != NULL) {
        connections->prev_conn = c;
    }
    connections = c;
    connection_count++;
    pamc_watch_init(&c->watch, fd, on_io, c);
    c->watch.edge = true;
    pamc_timer_init(&c->timer, on_timer, c);
    if (pamc_watch_set(&c->watch, PAMC_READ) != 0) {
        conn_close(c);
        return true;
    }
    schedule_timer(c);
    conn_readable(c); /* the client preface may already be buffered (TLS read-ahead) */
    return true;
}

void pamc_h2_drain(void)
{
    draining = true;
    for (h2_conn *c = connections, *next; c != NULL; c = next) {
        next = c->next_conn;
        start_goaway(c);
        conn_flush(c);
    }
}

/* ---- cleartext: HTTP/2 prior knowledge ---- */

/* 1: HTTP/2 preface, 0: something else, -1: not enough bytes yet */
static int sniff_check(int fd)
{
    char peek[PREFACE_LENGTH];
    ssize_t got = recv(fd, peek, sizeof peek, MSG_PEEK);
    if (got < 0) {
        return errno == EAGAIN || errno == EWOULDBLOCK || errno == EINTR ? -2 : 0; /* -2: nothing sent yet */
    }
    if (got == 0 || memcmp(peek, preface, (size_t) got) != 0) {
        return 0;
    }
    return (size_t) got == PREFACE_LENGTH ? 1 : -1;
}

static void sniff_release(void *data)
{
    free(data);
}

static void sniff_finish(sniff *w, int verdict)
{
    int fd = w->watch.fd;
    pamc_watch_stop(&w->watch);
    pamc_timer_stop(&w->timer);
    sniffing--;
    bool taken = false;
    if (verdict == 1) {
        taken = pamc_h2_accept(fd, (struct sockaddr *) &w->address, w->address_length, NULL, NULL, "http");
    } else if (verdict == 0) {
        taken = pamc_http1_accept(fd, (struct sockaddr *) &w->address, w->address_length, NULL, NULL, "http");
    }
    if (!taken) {
        close(fd);
    }
    pamc_release_later(sniff_release, w);
}

static void on_sniff_io(pamc_watch *watch, uint32_t events)
{
    sniff *w = watch->data;
    int verdict = sniff_check(watch->fd);
    if (verdict < 0 && !(events & (PAMC_ERROR | PAMC_HANGUP))) {
        if (verdict == -1 && !w->started) {
            /* the request started: the header read timeout runs from here */
            w->started = true;
            pamc_timer_start(&w->timer, pamc_now_ms() + (cfg.header_read_timeout_ms > 0 ? cfg.header_read_timeout_ms : 10000));
        }
        return;
    }
    sniff_finish(w, verdict < 0 ? 0 : verdict);
}

static void on_sniff_timeout(pamc_timer *timer)
{
    sniff_finish(timer->data, -1);
}

bool pamc_h2c_sniff(int fd, const struct sockaddr *address, socklen_t address_length)
{
    int verdict = sniff_check(fd);
    if (verdict == 0) {
        return false;
    }
    if (verdict == 1) {
        if (!pamc_h2_accept(fd, address, address_length, NULL, NULL, "http")) {
            close(fd);
        }
        return true;
    }
    sniff *w = calloc(1, sizeof *w);
    if (w == NULL) {
        return false; /* let HTTP/1.1 have it */
    }
    if (address_length > sizeof w->address) {
        address_length = sizeof w->address;
    }
    memcpy(&w->address, address, address_length);
    w->address_length = address_length;
    pamc_watch_init(&w->watch, fd, on_sniff_io, w);
    w->watch.edge = true;
    pamc_timer_init(&w->timer, on_sniff_timeout, w);
    if (pamc_watch_set(&w->watch, PAMC_READ) != 0) {
        free(w);
        return false;
    }
    sniffing++;
    /* A connection that has not sent a byte yet is idle, like a keep-alive
     * one between requests (Rust's protocol detection waited for its first
     * bytes): the header read timeout starts with them. */
    w->started = verdict == -1;
    pamc_timer_start(&w->timer, pamc_now_ms() + (w->started ? (cfg.header_read_timeout_ms > 0 ? cfg.header_read_timeout_ms : 10000) : IDLE_MS));
    return true;
}
