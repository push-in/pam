/*
 * WebSocket transport of the C core (RFC 6455, permessage-deflate RFC 7692).
 *
 * Parity with the Rust server (src/server.rs + yawc):
 * - `/ws` is the only upgrade path. Rejections: 400 (no key, version != 13,
 *   not an upgrade), 403 (origin), 503 (connection limit), 401 (resume).
 * - Each session gets an unguessable `socket-<32 hex>` id (or the resumed
 *   id; the Rust server numbered them `socket-N`), a Connection event with
 *   the request context, Message/Binary events per message, a Tick event and
 *   a ping (8-byte big-endian epoch ms) every websocketHeartbeatMs, a close
 *   1001 "heartbeat timeout" when nothing was received for websocketTimeoutMs,
 *   and a Disconnect event when it ends.
 * - PHP returns commands (event, ack, binary, close) with explicit socket ids;
 *   rooms and broadcasts are resolved by PHP. Every recipient has a send queue
 *   of websocketQueueCapacity messages; a full queue drops the message.
 * - Commands that PHP queued during an HTTP request (a controller emitting to
 *   a room) are handed over when its PHP call returns (pamc_ws_after_php); the
 *   Rust server dropped them.
 * - A resumed session replaces a live one with the same id (close 1000
 *   "session replaced").
 * - With an adapter (Redis Streams, NATS), a worker that holds a session
 *   drains it every websocketAdapterPollMs through a socket-less Tick, so what
 *   other workers and nodes publish arrives without waiting for an event of
 *   this worker's sockets or for a heartbeat (the Rust server's only drains).
 *
 * Design:
 * - Single threaded on the worker loop: one level-triggered watch and one
 *   timer per connection; the timer carries every deadline (start, deferred
 *   teardown, heartbeat, close grace).
 * - Idle connections hold no buffers: frames are parsed straight from a
 *   shared read buffer and only an incomplete frame is copied aside.
 * - Outgoing frames are refcounted buffers shared by every recipient of a
 *   broadcast; compressed frames are shared too, because the server never
 *   uses context takeover for what it sends (RFC 7692 allows that).
 * - Teardown never happens inside a send (flush errors are deferred through
 *   the timer), so PHP is never re-entered while commands are applied.
 */
#define _GNU_SOURCE
#include "ws.h"
#include "control.h"

#include <errno.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/socket.h>
#include <sys/uio.h>
#include <time.h>
#include <unistd.h>
#include <zlib.h>

#include "jsondom.h"
#include "loop.h"
#include "ws_util.h"

enum { OP_CONT = 0x0, OP_TEXT = 0x1, OP_BINARY = 0x2, OP_CLOSE = 0x8, OP_PING = 0x9, OP_PONG = 0xA };
enum { EV_CONNECTION = 1, EV_MESSAGE = 2, EV_DISCONNECT = 3, EV_BINARY = 4, EV_TICK = 5 };
enum { TARGET_SOCKET = 1, TARGET_BROADCAST = 2, TARGET_ROOM = 3 };
enum { KIND_EVENT = 1, KIND_ACK = 2, KIND_BINARY = 3, KIND_CLOSE = 4 };

#define READ_CHUNK 65536
#define READ_BUDGET 4          /* reads per readiness event (fairness) */
#define CLOSE_GRACE_MS 5000    /* wait for the peer's close after ours */
#define LINGER_MS 2000         /* drain input after a final close before the fd closes */
#define ENTRY_CACHE 4096
#define SCRATCH_KEEP (256u * 1024u)

/* ---- configuration ---- */

static struct {
    char **origins;
    size_t origin_count;
    size_t max_connections; /* this worker's share */
    size_t max_message;
    size_t queue_capacity;
    uint64_t heartbeat_ms;
    uint64_t timeout_ms;
    bool compression;
    char *resume_secret;
    size_t resume_secret_length;
    uint64_t resume_ttl;
    unsigned workers;
    bool adapter;             /* the application registered a WebSocket adapter */
    uint64_t adapter_poll_ms; /* websocketAdapterPollMs; 0: drain only on events */
} cfg = {
    .max_connections = 10000,
    .max_message = 1024 * 1024,
    .queue_capacity = 256,
    .heartbeat_ms = 15000,
    .timeout_ms = 45000,
    .compression = true,
    .resume_ttl = 86400,
    .adapter_poll_ms = 100,
};

/* ---- buffers and queues ---- */

typedef struct ws_buf {
    uint32_t refs;
    uint32_t start;  /* first byte of the frame in data[] */
    size_t length;   /* frame length (head + payload) */
    unsigned char data[];
} ws_buf;

enum { OUT_DATA, OUT_CONTROL, OUT_PING, OUT_PONG, OUT_RAW };

/* Unsent pongs kept for a client that pings without reading (RFC 6455 5.5.3 lets us skip). */
#define MAX_PENDING_PONGS 16

typedef struct ws_out {
    struct ws_out *next;
    ws_buf *buf;
    size_t offset;
    int kind;
} ws_out;

typedef enum { WS_STARTING, WS_OPEN, WS_CLOSE_SENT, WS_LINGER, WS_DEAD } ws_state;

typedef struct ws_conn {
    int fd;
    const pamc_io *io;
    void *io_ctx;
    pamc_watch watch;
    pamc_timer timer;
    ws_state state;
    bool session_open; /* Connection dispatched, Disconnect still owed */
    bool in_map;
    bool replaced;
    bool doomed;       /* teardown requested from a context that cannot do it */
    bool dirty;
    bool shut_write;
    bool slot_released; /* left connection_count when the close handshake ended */
    bool ping_pending;
    uint8_t pongs_pending;
    bool deflate;
    bool client_no_context;
    bool watching_write;
    uint64_t last_seen;
    uint64_t last_progress;
    uint64_t next_heartbeat;
    uint64_t close_deadline;
    /* input: only an incomplete frame is kept here */
    unsigned char *in;
    size_t in_length, in_capacity, in_needed;
    /* fragmented message */
    unsigned char *message;
    size_t message_length, message_capacity;
    int message_opcode;
    bool message_active, message_compressed;
    z_stream *inflater; /* client context takeover */
    /* output */
    ws_out *out_head, *out_tail;
    size_t out_data;
    /* handshake leftovers until the session starts */
    char *context;
    size_t context_length;
    /* links */
    struct ws_conn *map_next;
    struct ws_conn *prev, *next;
    struct ws_conn *dirty_next;
    size_t id_length;
    char id[136];
} ws_conn;

static ws_conn *connections;  /* every connection of this worker */
static size_t connection_count;
static size_t session_count;
static uint64_t message_total, backpressure_total;
static ws_conn *dirty_head;
static ws_out *free_entries;
static size_t free_entry_count;
static unsigned char scratch[READ_CHUNK];
static ws_sb text_sb, inflate_sb, base64_sb;
static z_stream deflater, shared_inflater;
static bool deflater_ready, shared_inflater_ready;

static void on_io(pamc_watch *watch, uint32_t events);
static void on_timer(pamc_timer *timer);
static void conn_destroy(ws_conn *c);
static void flush_dirty(void);
static size_t process(ws_conn *c, unsigned char *data, size_t length);

/* ---- time ---- */

static uint64_t epoch_ms(void)
{
    struct timespec now;
    clock_gettime(CLOCK_REALTIME, &now);
    return (uint64_t) now.tv_sec * 1000u + (uint64_t) now.tv_nsec / 1000000u;
}

static void date_line(char out[64])
{
    static const char days[7][4] = {"Sun", "Mon", "Tue", "Wed", "Thu", "Fri", "Sat"};
    static const char months[12][4] = {"Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"};
    time_t now = time(NULL);
    struct tm tm;
    gmtime_r(&now, &tm);
    snprintf(out, 64, "date: %s, %02d %s %d %02d:%02d:%02d GMT\r\n", days[tm.tm_wday], tm.tm_mday, months[tm.tm_mon],
             tm.tm_year + 1900, tm.tm_hour, tm.tm_min, tm.tm_sec);
}

/* ---- id map ---- */

static ws_conn **buckets;
static size_t bucket_count;
static size_t mapped;

static uint64_t hash_id(const char *s, size_t length)
{
    uint64_t h = 1469598103934665603ull;
    for (size_t i = 0; i < length; i++) {
        h = (h ^ (unsigned char) s[i]) * 1099511628211ull;
    }
    return h;
}

static ws_conn *map_find(const char *id, size_t length)
{
    if (bucket_count == 0) {
        return NULL;
    }
    for (ws_conn *c = buckets[hash_id(id, length) & (bucket_count - 1)]; c != NULL; c = c->map_next) {
        if (c->id_length == length && memcmp(c->id, id, length) == 0) {
            return c;
        }
    }
    return NULL;
}

static void map_remove(ws_conn *c)
{
    if (!c->in_map) {
        return;
    }
    ws_conn **link = &buckets[hash_id(c->id, c->id_length) & (bucket_count - 1)];
    while (*link != NULL && *link != c) {
        link = &(*link)->map_next;
    }
    if (*link == c) {
        *link = c->map_next;
    }
    c->map_next = NULL;
    c->in_map = false;
    mapped--;
}

static void map_grow(void)
{
    size_t next = bucket_count == 0 ? 64 : bucket_count * 2;
    ws_conn **grown = calloc(next, sizeof *grown);
    if (grown == NULL) {
        return; /* longer chains, still correct */
    }
    for (size_t i = 0; i < bucket_count; i++) {
        ws_conn *c = buckets[i];
        while (c != NULL) {
            ws_conn *following = c->map_next;
            size_t slot = hash_id(c->id, c->id_length) & (next - 1);
            c->map_next = grown[slot];
            grown[slot] = c;
            c = following;
        }
    }
    free(buckets);
    buckets = grown;
    bucket_count = next;
}

/* Inserts c; returns the connection it replaced (already unmapped) or NULL. */
static ws_conn *map_insert(ws_conn *c)
{
    ws_conn *previous = map_find(c->id, c->id_length);
    if (previous != NULL) {
        map_remove(previous);
    }
    if (mapped + 1 > bucket_count) {
        map_grow();
    }
    if (bucket_count == 0) {
        return previous;
    }
    size_t slot = hash_id(c->id, c->id_length) & (bucket_count - 1);
    c->map_next = buckets[slot];
    buckets[slot] = c;
    c->in_map = true;
    mapped++;
    return previous;
}

/* ---- frame buffers ---- */

static ws_buf *buf_alloc(size_t payload_capacity)
{
    ws_buf *buf = malloc(sizeof *buf + 10 + payload_capacity);
    if (buf != NULL) {
        buf->refs = 0;
        buf->start = 10;
        buf->length = 0;
    }
    return buf;
}

/* Writes the head right before the payload stored at data + 10. */
static void buf_seal(ws_buf *buf, unsigned opcode, bool rsv1, size_t payload_length)
{
    unsigned char head[10];
    size_t head_length = ws_frame_head(head, opcode, rsv1, payload_length);
    buf->start = (uint32_t) (10 - head_length);
    memcpy(buf->data + buf->start, head, head_length);
    buf->length = head_length + payload_length;
}

static ws_buf *frame_new(unsigned opcode, const void *payload, size_t length)
{
    ws_buf *buf = buf_alloc(length);
    if (buf != NULL) {
        if (length > 0) {
            memcpy(buf->data + 10, payload, length);
        }
        buf_seal(buf, opcode, false, length);
    }
    return buf;
}

static ws_buf *close_frame(unsigned code, const char *reason, size_t reason_length)
{
    unsigned char payload[125];
    if (reason_length > 123) {
        reason_length = 123;
    }
    payload[0] = (unsigned char) (code >> 8);
    payload[1] = (unsigned char) code;
    memcpy(payload + 2, reason, reason_length);
    return frame_new(OP_CLOSE, payload, 2 + reason_length);
}

static void buf_unref(ws_buf *buf)
{
    if (buf != NULL && --buf->refs == 0) {
        free(buf);
    }
}

/* Compresses a message without context takeover (one shared stream). */
static ws_buf *deflate_frame(unsigned opcode, const void *payload, size_t length)
{
    if (!deflater_ready) {
        if (deflateInit2(&deflater, Z_BEST_SPEED, Z_DEFLATED, -15, 8, Z_DEFAULT_STRATEGY) != Z_OK) {
            return NULL;
        }
        deflater_ready = true;
    } else if (deflateReset(&deflater) != Z_OK) {
        return NULL;
    }
    size_t capacity = deflateBound(&deflater, (uLong) length) + 16;
    ws_buf *buf = buf_alloc(capacity);
    if (buf == NULL) {
        return NULL;
    }
    deflater.next_in = (Bytef *) payload;
    deflater.avail_in = (uInt) length;
    size_t produced = 0;
    for (;;) {
        deflater.next_out = buf->data + 10 + produced;
        deflater.avail_out = (uInt) (capacity - produced);
        int rc = deflate(&deflater, Z_SYNC_FLUSH);
        produced = capacity - deflater.avail_out;
        if (rc != Z_OK && rc != Z_BUF_ERROR) {
            free(buf);
            return NULL;
        }
        if (deflater.avail_out > 0) {
            break;
        }
        capacity *= 2;
        ws_buf *grown = realloc(buf, sizeof *buf + 10 + capacity);
        if (grown == NULL) {
            free(buf);
            return NULL;
        }
        buf = grown;
    }
    if (produced >= 4 && memcmp(buf->data + 10 + produced - 4, "\x00\x00\xff\xff", 4) == 0) {
        produced -= 4;
    }
    buf_seal(buf, opcode, true, produced);
    return buf;
}

/* ---- output ---- */

static ws_out *entry_take(void)
{
    if (free_entries != NULL) {
        ws_out *e = free_entries;
        free_entries = e->next;
        free_entry_count--;
        return e;
    }
    return malloc(sizeof(ws_out));
}

static void entry_give(ws_out *e)
{
    buf_unref(e->buf);
    if (free_entry_count < ENTRY_CACHE) {
        e->next = free_entries;
        free_entries = e;
        free_entry_count++;
    } else {
        free(e);
    }
}

static void mark_dirty(ws_conn *c)
{
    if (!c->dirty) {
        c->dirty = true;
        c->dirty_next = dirty_head;
        dirty_head = c;
    }
}

static void arm(ws_conn *c)
{
    uint64_t at;
    if (c->state == WS_DEAD) {
        return;
    }
    if (c->doomed || c->state == WS_STARTING) {
        at = pamc_now_ms();
    } else if (c->state == WS_OPEN) {
        at = c->next_heartbeat;
    } else {
        at = c->close_deadline;
    }
    pamc_timer_start(&c->timer, at);
}

/* Teardown from a context that must not run PHP (sending, applying commands). */
static void doom(ws_conn *c)
{
    if (c->state != WS_DEAD && !c->doomed) {
        c->doomed = true;
        arm(c);
    }
}

static bool push(ws_conn *c, ws_buf *buf, int kind)
{
    ws_out *e = entry_take();
    if (e == NULL) {
        doom(c);
        return false;
    }
    buf->refs++;
    e->buf = buf;
    e->offset = 0;
    e->kind = kind;
    e->next = NULL;
    if (c->out_head == NULL) {
        c->out_head = e;
        c->last_progress = pamc_now_ms();
    } else {
        c->out_tail->next = e;
    }
    c->out_tail = e;
    if (kind == OUT_DATA) {
        c->out_data++;
    } else if (kind == OUT_PING) {
        c->ping_pending = true;
    } else if (kind == OUT_PONG) {
        c->pongs_pending++;
    }
    mark_dirty(c);
    return true;
}

/* Data message for one recipient, bounded by websocketQueueCapacity. */
static void send_data(ws_conn *c, ws_buf *buf)
{
    if (c->state != WS_OPEN) {
        return;
    }
    if (c->out_data >= cfg.queue_capacity) {
        backpressure_total++;
        fputs("pam: WebSocket backpressure limit reached; dropping client message\n", stderr);
        return;
    }
    push(c, buf, OUT_DATA);
}

static void send_control(ws_conn *c, ws_buf *buf, int kind)
{
    if (buf == NULL) {
        doom(c);
        return;
    }
    buf->refs++;
    push(c, buf, kind);
    buf_unref(buf);
}

static void update_interest(ws_conn *c)
{
    bool want_write = c->out_head != NULL || (c->io->wants_write != NULL && c->io->wants_write(c->io_ctx));
    if (want_write != c->watching_write || !c->watch.registered) {
        if (pamc_watch_set(&c->watch, PAMC_READ | (want_write ? PAMC_WRITE : 0u)) != 0) {
            doom(c);
            return;
        }
        c->watching_write = want_write;
    }
}

static void flush(ws_conn *c)
{
    if (c->state == WS_DEAD || c->state == WS_STARTING || c->doomed) {
        return;
    }
    while (c->out_head != NULL) {
        struct iovec iov[64];
        int count = 0;
        for (ws_out *e = c->out_head; e != NULL && count < 64; e = e->next) {
            iov[count].iov_base = e->buf->data + e->buf->start + e->offset;
            iov[count].iov_len = e->buf->length - e->offset;
            count++;
        }
        ssize_t written = c->io->writev(c->io_ctx, c->fd, iov, count);
        if (written < 0) {
            if (errno == EINTR) {
                continue;
            }
            if (errno == EAGAIN || errno == EWOULDBLOCK) {
                break;
            }
            doom(c);
            return;
        }
        c->last_progress = pamc_now_ms();
        size_t left = (size_t) written;
        while (c->out_head != NULL && left > 0) {
            ws_out *e = c->out_head;
            size_t remaining = e->buf->length - e->offset;
            if (left < remaining) {
                e->offset += left;
                break;
            }
            left -= remaining;
            c->out_head = e->next;
            if (e->kind == OUT_DATA) {
                c->out_data--;
            } else if (e->kind == OUT_PING) {
                c->ping_pending = false;
            } else if (e->kind == OUT_PONG) {
                c->pongs_pending--;
            }
            entry_give(e);
        }
        if (c->out_head == NULL) {
            c->out_tail = NULL;
        }
    }
    if (c->out_head == NULL && c->state == WS_LINGER && !c->shut_write) {
        shutdown(c->fd, SHUT_WR);
        c->shut_write = true;
    }
    update_interest(c);
}

static void flush_dirty(void)
{
    while (dirty_head != NULL) {
        ws_conn *c = dirty_head;
        dirty_head = c->dirty_next;
        c->dirty = false;
        c->dirty_next = NULL;
        flush(c);
    }
}

/* ---- PHP ---- */

static void apply(const char *json, size_t length);

/* An event waiting for a request slot: PHP sees it by socket id, so the
 * connection may be gone (its disconnect event follows in order). */
typedef struct ws_waiting_event {
    pamc_slot_waiter waiter; /* first member */
    int kind;
    size_t id_length;
    char id[sizeof ((ws_conn *) 0)->id];
    size_t length;
    char payload[];
} ws_waiting_event;

static void dispatch_now(const char *id, size_t id_length, int kind, const char *payload, size_t length);
static void server_close(ws_conn *c, unsigned code, const char *reason);

static void run_waiting_event(pamc_slot_waiter *waiter)
{
    ws_waiting_event *event = (ws_waiting_event *) waiter;
    dispatch_now(event->id, event->id_length, event->kind, event->payload, event->length);
    free(event);
    pamc_request_slot_release();
    flush_dirty();
}

/*
 * Like an HTTP request, an event runs PHP only while it holds one of the
 * worker's request slots (maxConcurrentRequests, src/server.rs
 * dispatch_websocket_event): with Laravel's single slot it never runs in
 * the middle of a suspended request. Busy slots queue it in FIFO order.
 */
static void dispatch(ws_conn *c, int kind, const char *payload, size_t length)
{
    if (pamc_request_slot_try()) {
        dispatch_now(c->id, c->id_length, kind, payload, length);
        pamc_request_slot_release();
        return;
    }
    ws_waiting_event *event = malloc(sizeof *event + length + 1);
    if (event == NULL) {
        fputs("pam: WebSocket event dropped: out of memory\n", stderr);
        return;
    }
    event->waiter.run = run_waiting_event;
    event->kind = kind;
    event->id_length = c->id_length;
    memcpy(event->id, c->id, c->id_length);
    event->length = length;
    memcpy(event->payload, payload, length);
    event->payload[length] = '\0';
    pamc_request_slot_wait(&event->waiter);
}

static void dispatch_now(const char *socket_id, size_t id_length, int kind, const char *payload, size_t length)
{
    if (pamc_request_engine_failed()) {
        return; /* the engine is unusable (push-in/pam-team#361, #338): the drain closes the socket */
    }
    if (pamc_request_retiring()) {
        /* PHP retired this worker: the state an unhandled exception left
         * (a half-read protocol client) must not answer this event. The
         * socket of the event is told to reconnect, to a sibling or to the
         * replacement; a Disconnect (its session already ended) is dropped. */
        ws_conn *c = id_length > 0 ? map_find(socket_id, id_length) : NULL;
        if (c != NULL) {
            server_close(c, 1012, "service restart");
        }
        return;
    }
    /* PHP runs: an idle worker's tick and heartbeat come back, so the master's
     * watchdog sees a handler that keeps the thread */
    pamc_server_activity();
    char id[sizeof ((ws_conn *) 0)->id];
    memcpy(id, socket_id, id_length);
    char *output = NULL;
    size_t output_length = 0;
    uint64_t execution = pamc_control_execution_begin(); /* PhpExecutionGuard for the event */
    int rc = pam_php_dispatch_ws(kind, id, id_length, payload, length, &output, &output_length);
    pamc_control_execution_end(execution);
    pamc_clock_update();
    if (rc != 0 || output == NULL) {
        fputs("pam: WebSocket PHP dispatch failed: the PHP runtime reported an error\n", stderr);
    } else {
        apply(output, output_length);
    }
    if (output != NULL) {
        pam_php_string_free(output);
    }
    if (pam_php_engine_bailed_out()) {
        pamc_server_request_drain(); /* the engine is unusable: drain and let the cluster replace us */
    }
}

void pamc_ws_after_php(void)
{
    char *commands = NULL;
    size_t length = 0;
    bool applied = false;
    while (pam_php_take_ws_outbound(&commands, &length)) {
        if (connections != NULL) {
            apply(commands, length);
            applied = true;
        }
        pam_php_string_free(commands);
    }
    if (applied) {
        flush_dirty();
    }
}

/*
 * PHP reads the adapter at the start of every event. A worker whose sockets
 * are idle used to see its next event only at a heartbeat: while it holds a
 * session, a timer runs a socket-less Tick, which holds a request slot like
 * any event (a busy slot queues it once).
 */
static pamc_timer adapter_timer;
static bool adapter_timer_ready, adapter_timer_armed, adapter_drain_queued;
static pamc_slot_waiter adapter_waiter;

static void drain_adapter_now(void)
{
    dispatch_now("", 0, EV_TICK, "", 0);
    pamc_request_slot_release();
    flush_dirty();
}

static void run_adapter_drain(pamc_slot_waiter *waiter)
{
    (void) waiter;
    adapter_drain_queued = false;
    drain_adapter_now();
}

static void on_adapter_timer(pamc_timer *timer);

static void arm_adapter_timer(void)
{
    if (!cfg.adapter || cfg.adapter_poll_ms == 0 || session_count == 0 || adapter_timer_armed) {
        return;
    }
    if (!adapter_timer_ready) {
        pamc_timer_init(&adapter_timer, on_adapter_timer, NULL);
        adapter_timer_ready = true;
    }
    adapter_timer_armed = pamc_timer_start(&adapter_timer, pamc_now_ms() + cfg.adapter_poll_ms);
}

static void on_adapter_timer(pamc_timer *timer)
{
    (void) timer;
    adapter_timer_armed = false;
    if (session_count == 0) {
        return; /* the next session arms it again */
    }
    if (!adapter_drain_queued) {
        if (pamc_request_slot_try()) {
            drain_adapter_now();
        } else {
            adapter_drain_queued = true;
            adapter_waiter.run = run_adapter_drain;
            pamc_request_slot_wait(&adapter_waiter);
        }
    }
    arm_adapter_timer();
}

static const jnode *member(const jnode *object, const char *key)
{
    return object != NULL && object->type == J_OBJECT ? jobj_get(object, key) : NULL;
}

static bool small_integer(const jnode *node, int low, int high, int *out)
{
    if (node == NULL || node->type != J_NUMBER || !node->is_integer || node->integer < low || node->integer > high) {
        return false;
    }
    *out = (int) node->integer;
    return true;
}

static const char *validate_command(const jnode *command)
{
    int value;
    if (command->type != J_OBJECT) {
        return "a command is not an object";
    }
    if (!small_integer(member(command, "target"), TARGET_SOCKET, TARGET_ROOM, &value)) {
        return "unknown outbound target";
    }
    if (!small_integer(member(command, "kind"), KIND_EVENT, KIND_CLOSE, &value)) {
        return "unknown outbound message kind";
    }
    const jnode *ids = member(command, "socketIds");
    if (ids == NULL || ids->type != J_ARRAY) {
        return "socketIds must be an array";
    }
    for (const jnode *id = ids->first; id != NULL; id = id->next) {
        if (id->type != J_STRING) {
            return "socketIds must contain strings";
        }
    }
    const jnode *event = member(command, "event");
    if (event == NULL || event->type != J_STRING) {
        return "event must be a string";
    }
    if (member(command, "data") == NULL) {
        return "missing field `data`";
    }
    return NULL;
}

static void apply_command(const jnode *command)
{
    int target = 0, kind = 0;
    small_integer(member(command, "target"), TARGET_SOCKET, TARGET_ROOM, &target);
    small_integer(member(command, "kind"), KIND_EVENT, KIND_CLOSE, &kind);
    const jnode *ids = member(command, "socketIds");
    if (target == TARGET_SOCKET && ids->length != 1) {
        fputs("pam: ignored an invalid Socket WebSocket command\n", stderr);
        return;
    }
    const jnode *event = member(command, "event");
    const jnode *data = member(command, "data");
    unsigned opcode = OP_TEXT;
    const char *payload = NULL;
    size_t payload_length = 0;
    unsigned char *binary = NULL;
    if (kind == KIND_EVENT || kind == KIND_ACK) {
        ws_sb_reset(&text_sb, SCRATCH_KEEP);
        ws_sb_str(&text_sb, kind == KIND_EVENT ? "{\"event\":" : "{\"ack\":");
        ws_json_string(&text_sb, event->string, event->length);
        ws_sb_str(&text_sb, ",\"data\":");
        bool ok = ws_json_value(&text_sb, data);
        ws_sb_byte(&text_sb, '}');
        if (!ok || text_sb.failed) {
            fputs("pam: cannot serialize WebSocket event: the data cannot be encoded\n", stderr);
            return;
        }
        payload = text_sb.data;
        payload_length = text_sb.length;
    } else if (kind == KIND_BINARY) {
        if (data->type != J_STRING) {
            fputs("pam: cannot serialize WebSocket event: binary payload is not a string\n", stderr);
            return;
        }
        binary = malloc(data->length / 4 * 3 + 3);
        if (binary == NULL || !base64_decode(data->string, data->length, binary, &payload_length)) {
            free(binary);
            fputs("pam: cannot serialize WebSocket event: invalid base64 payload\n", stderr);
            return;
        }
        opcode = OP_BINARY;
        payload = (const char *) binary;
    }
    /* A close is 1000 "application close", unless the runtime names another
     * code (1008 for a client that sends too many invalid messages) and its
     * reason, cut to what a close frame holds on a character boundary. */
    unsigned close_code = 1000;
    char close_reason[124] = "application close";
    if (kind == KIND_CLOSE) {
        int code = 0;
        const jnode *reason = member(data, "reason");
        if (small_integer(member(data, "code"), 1000, 4999, &code) && ws_close_code_allowed((unsigned) code)
            && code != 1000 && reason != NULL && reason->type == J_STRING
            && ws_utf8_valid((const unsigned char *) reason->string, reason->length)) {
            size_t length = reason->length < sizeof close_reason - 1 ? reason->length : sizeof close_reason - 1;
            while (length > 0 && length < reason->length && ((unsigned char) reason->string[length] & 0xC0) == 0x80) {
                length--; /* never split a character */
            }
            close_code = (unsigned) code;
            memcpy(close_reason, reason->string, length);
            close_reason[length] = '\0';
        }
    }
    ws_buf *plain = NULL, *compressed = NULL;
    for (const jnode *id = ids->first; id != NULL; id = id->next) {
        ws_conn *c = map_find(id->string, id->length);
        if (c == NULL) {
            continue;
        }
        if (kind == KIND_CLOSE) {
            server_close(c, close_code, close_reason);
            continue;
        }
        ws_buf **slot = c->deflate ? &compressed : &plain;
        if (*slot == NULL) {
            *slot = c->deflate ? deflate_frame(opcode, payload, payload_length) : frame_new(opcode, payload, payload_length);
            if (*slot == NULL) {
                fputs("pam: cannot serialize WebSocket event: out of memory\n", stderr);
                break;
            }
            (*slot)->refs = 1; /* held by this loop */
        }
        send_data(c, *slot);
    }
    buf_unref(plain);
    buf_unref(compressed);
    free(binary);
}

static void apply(const char *json, size_t length)
{
    jdoc doc;
    if (!jdoc_parse(&doc, json, length)) {
        fputs("pam: invalid WebSocket command from PHP: malformed JSON\n", stderr);
        return;
    }
    const char *problem = NULL;
    if (doc.root == NULL || doc.root->type != J_ARRAY) {
        problem = "expected an array of commands";
    } else {
        for (const jnode *command = doc.root->first; command != NULL && problem == NULL; command = command->next) {
            problem = validate_command(command);
        }
    }
    if (problem != NULL) {
        fprintf(stderr, "pam: invalid WebSocket command from PHP: %s\n", problem);
    } else {
        for (const jnode *command = doc.root->first; command != NULL; command = command->next) {
            apply_command(command);
        }
    }
    jdoc_free(&doc);
}

/* ---- session lifecycle ---- */

static void session_end(ws_conn *c)
{
    if (!c->session_open) {
        return;
    }
    c->session_open = false;
    map_remove(c);
    session_count--;
    if (!c->replaced) {
        dispatch(c, EV_DISCONNECT, "", 0);
    }
}

static void release_message(ws_conn *c)
{
    free(c->message);
    c->message = NULL;
    c->message_length = c->message_capacity = 0;
    c->message_active = false;
}

static void release_conn(void *data)
{
    free(data);
}

/* The connection slot frees when the close handshake ends (src/server.rs
 * drops the socket then), not when the lingering TCP finally closes. */
static void release_slot(ws_conn *c)
{
    if (!c->slot_released) {
        c->slot_released = true;
        connection_count--;
    }
}

static void conn_destroy(ws_conn *c)
{
    if (c->state == WS_DEAD) {
        return;
    }
    session_end(c);
    c->state = WS_DEAD;
    pamc_timer_stop(&c->timer);
    pamc_watch_stop(&c->watch);
    if (c->io->destroy != NULL) {
        c->io->destroy(c->io_ctx);
    }
    close(c->fd);
    while (c->out_head != NULL) {
        ws_out *e = c->out_head;
        c->out_head = e->next;
        entry_give(e);
    }
    c->out_tail = NULL;
    free(c->in);
    c->in = NULL;
    release_message(c);
    if (c->inflater != NULL) {
        inflateEnd(c->inflater);
        free(c->inflater);
        c->inflater = NULL;
    }
    free(c->context);
    c->context = NULL;
    if (c->prev != NULL) {
        c->prev->next = c->next;
    } else {
        connections = c->next;
    }
    if (c->next != NULL) {
        c->next->prev = c->prev;
    }
    release_slot(c);
    pamc_release_later(release_conn, c);
}

/* Server initiated close: wait for the peer's close (bounded). */
static void server_close(ws_conn *c, unsigned code, const char *reason)
{
    if (c->state != WS_OPEN) {
        return;
    }
    send_control(c, close_frame(code, reason, strlen(reason)), OUT_CONTROL);
    c->state = WS_CLOSE_SENT;
    c->close_deadline = pamc_now_ms() + CLOSE_GRACE_MS;
    release_message(c);
    arm(c);
}

/* Fails the connection: final close frame, then drain input until EOF. */
static void fail(ws_conn *c, unsigned code, const char *reason)
{
    if (c->state != WS_OPEN && c->state != WS_CLOSE_SENT) {
        return;
    }
    if (c->state == WS_OPEN) {
        send_control(c, close_frame(code, reason, strlen(reason)), OUT_CONTROL);
    }
    c->state = WS_LINGER;
    c->close_deadline = pamc_now_ms() + LINGER_MS;
    release_message(c);
    arm(c);
    session_end(c);
    release_slot(c);
}

/* ---- inbound messages ---- */

/* Inflates a whole message into inflate_sb. 0 ok, -1 bad data, -2 too large. */
static int inflate_message(ws_conn *c, const unsigned char *data, size_t length, size_t limit)
{
    static const unsigned char tail[4] = {0x00, 0x00, 0xff, 0xff};
    z_stream *z;
    if (c->client_no_context) {
        if (!shared_inflater_ready) {
            if (inflateInit2(&shared_inflater, -15) != Z_OK) {
                return -1;
            }
            shared_inflater_ready = true;
        } else if (inflateReset(&shared_inflater) != Z_OK) {
            return -1;
        }
        z = &shared_inflater;
    } else {
        if (c->inflater == NULL) {
            c->inflater = calloc(1, sizeof *c->inflater);
            if (c->inflater == NULL || inflateInit2(c->inflater, -15) != Z_OK) {
                free(c->inflater);
                c->inflater = NULL;
                return -1;
            }
        }
        z = c->inflater;
    }
    ws_sb_reset(&inflate_sb, SCRATCH_KEEP);
    for (int phase = 0; phase < 2; phase++) {
        z->next_in = (Bytef *) (phase == 0 ? data : tail);
        z->avail_in = (uInt) (phase == 0 ? length : sizeof tail);
        do {
            if (!ws_sb_reserve(&inflate_sb, 16384)) {
                return -2;
            }
            size_t room = inflate_sb.capacity - inflate_sb.length;
            z->next_out = (Bytef *) inflate_sb.data + inflate_sb.length;
            z->avail_out = (uInt) room;
            int rc = inflate(z, Z_SYNC_FLUSH);
            inflate_sb.length += room - z->avail_out;
            if (inflate_sb.length >= limit) {
                return -2;
            }
            if (rc == Z_STREAM_END) {
                inflateReset(z);
                if (z->avail_in > 0 && phase == 0) {
                    return -1;
                }
                break;
            }
            if (rc == Z_BUF_ERROR) {
                break;
            }
            if (rc != Z_OK) {
                return -1;
            }
        } while (z->avail_in > 0 || z->avail_out == 0);
    }
    return 0;
}

static void deliver(ws_conn *c, int opcode, bool compressed, const unsigned char *data, size_t length)
{
    if (c->state != WS_OPEN && c->state != WS_CLOSE_SENT) {
        return;
    }
    if (compressed) {
        int rc = inflate_message(c, data, length, cfg.max_message * 2);
        if (rc != 0) {
            fail(c, rc == -2 ? 1009 : 1007, rc == -2 ? "Frame too large" : "Invalid compressed data");
            return;
        }
        data = (const unsigned char *) inflate_sb.data;
        length = inflate_sb.length;
    }
    message_total++;
    if (opcode == OP_TEXT) {
        if (!ws_utf8_valid(data, length)) {
            fail(c, 1007, "Invalid UTF-8");
            return;
        }
        dispatch(c, EV_MESSAGE, (const char *) data, length);
    } else {
        ws_sb_reset(&base64_sb, SCRATCH_KEEP);
        if (!ws_sb_reserve(&base64_sb, (length + 2) / 3 * 4 + 1)) {
            fail(c, 1011, "out of memory");
            return;
        }
        size_t encoded = ws_base64_encode(data, length, base64_sb.data);
        dispatch(c, EV_BINARY, base64_sb.data, encoded);
    }
}

static bool message_append(ws_conn *c, const unsigned char *data, size_t length)
{
    if (c->message_capacity - c->message_length < length) {
        size_t capacity = c->message_capacity == 0 ? 4096 : c->message_capacity;
        while (capacity - c->message_length < length) {
            capacity *= 2;
        }
        unsigned char *grown = realloc(c->message, capacity);
        if (grown == NULL) {
            return false;
        }
        c->message = grown;
        c->message_capacity = capacity;
    }
    memcpy(c->message + c->message_length, data, length);
    c->message_length += length;
    return true;
}

static void handle_close(ws_conn *c, const unsigned char *payload, size_t length)
{
    if (length == 1) {
        fail(c, 1002, "Invalid close frame");
        return;
    }
    if (length >= 2) {
        unsigned code = (unsigned) ((payload[0] << 8) | payload[1]);
        if (!ws_utf8_valid(payload + 2, length - 2)) {
            fail(c, 1007, "Invalid close frame");
            return;
        }
        if (!ws_close_code_allowed(code)) {
            fail(c, 1002, "Invalid close code");
            return;
        }
    }
    if (c->state == WS_CLOSE_SENT) {
        conn_destroy(c); /* close handshake complete */
        return;
    }
    /* echo the peer's close, then end like the reference: Disconnect now */
    send_control(c, frame_new(OP_CLOSE, payload, length), OUT_CONTROL);
    c->state = WS_LINGER;
    c->close_deadline = pamc_now_ms() + LINGER_MS;
    release_message(c);
    arm(c);
    session_end(c);
    release_slot(c);
}

static void handle_frame(ws_conn *c, bool fin, bool rsv1, int opcode, const unsigned char *payload, size_t length)
{
    c->last_seen = pamc_now_ms();
    switch (opcode) {
    case OP_PING:
    case OP_PONG:
    case OP_CLOSE:
        if (rsv1) {
            fail(c, 1002, "Reserved bits are not zero");
            return;
        }
        if (opcode == OP_PING && c->pongs_pending < MAX_PENDING_PONGS) {
            send_control(c, frame_new(OP_PONG, payload, length), OUT_PONG);
        } else if (opcode == OP_CLOSE) {
            handle_close(c, payload, length);
        }
        return;
    case OP_TEXT:
    case OP_BINARY:
        if (c->message_active) {
            fail(c, 1002, "Invalid fragment");
            return;
        }
        if (rsv1 && !c->deflate) {
            fail(c, 1002, "Received compressed frame on stream that doesn't support compression");
            return;
        }
        if (fin) {
            deliver(c, opcode, rsv1, payload, length);
            return;
        }
        if (!message_append(c, payload, length)) {
            fail(c, 1011, "out of memory");
            return;
        }
        c->message_active = true;
        c->message_opcode = opcode;
        c->message_compressed = rsv1;
        return;
    case OP_CONT:
        if (!c->message_active) {
            fail(c, 1002, "Invalid fragment");
            return;
        }
        if (rsv1) {
            fail(c, 1002, "Reserved bits are not zero");
            return;
        }
        if (c->message_length + length >= cfg.max_message * 2) {
            fail(c, 1009, "Frame too large");
            return;
        }
        if (!message_append(c, payload, length)) {
            fail(c, 1011, "out of memory");
            return;
        }
        if (fin) {
            unsigned char *message = c->message;
            size_t message_length = c->message_length;
            int message_opcode = c->message_opcode;
            bool compressed = c->message_compressed;
            c->message = NULL;
            c->message_length = c->message_capacity = 0;
            c->message_active = false;
            deliver(c, message_opcode, compressed, message, message_length);
            free(message);
        }
        return;
    }
}

/* Parses complete frames; returns the bytes consumed. */
static size_t process(ws_conn *c, unsigned char *data, size_t length)
{
    size_t offset = 0;
    c->in_needed = 0;
    while (c->state == WS_OPEN || c->state == WS_CLOSE_SENT) {
        unsigned char *p = data + offset;
        size_t available = length - offset;
        if (available < 2) {
            break;
        }
        bool fin = (p[0] & 0x80) != 0, rsv1 = (p[0] & 0x40) != 0;
        int opcode = p[0] & 0x0F;
        if (p[0] & 0x30) {
            fail(c, 1002, "Reserved bits are not zero");
            break;
        }
        if (!(opcode <= 2 || (opcode >= 8 && opcode <= 10))) {
            char reason[40];
            snprintf(reason, sizeof reason, "Invalid opcode (byte=%d)", opcode);
            fail(c, 1003, reason);
            break;
        }
        bool masked = (p[1] & 0x80) != 0;
        unsigned length_code = p[1] & 0x7Fu;
        size_t extra = length_code == 126 ? 2 : length_code == 127 ? 8 : 0;
        size_t head = 2 + extra + (masked ? 4 : 0);
        if (available < head) {
            c->in_needed = head;
            break;
        }
        uint64_t payload_length = length_code;
        if (extra == 2) {
            payload_length = ((uint64_t) p[2] << 8) | p[3];
        } else if (extra == 8) {
            payload_length = 0;
            for (int i = 0; i < 8; i++) {
                payload_length = (payload_length << 8) | p[2 + i];
            }
        }
        bool control = opcode >= 8;
        if (control && !fin) {
            fail(c, 1002, "Control frame must not be fragmented");
            break;
        }
        if (control && payload_length > 125) {
            fail(c, 1002, opcode == OP_PING ? "Ping frame too large" : "Control frame too large");
            break;
        }
        if (payload_length >= cfg.max_message) {
            fail(c, 1009, "Frame too large");
            break;
        }
        if (!masked) {
            fail(c, 1002, "Invalid fragment");
            break;
        }
        if (available - head < payload_length) {
            c->in_needed = head + (size_t) payload_length;
            break;
        }
        unsigned char *payload = p + head;
        ws_unmask(payload, (size_t) payload_length, p + head - 4);
        offset += head + (size_t) payload_length;
        handle_frame(c, fin, rsv1, opcode, payload, (size_t) payload_length);
    }
    if (c->state != WS_OPEN && c->state != WS_CLOSE_SENT) {
        return length; /* the rest is discarded */
    }
    return offset;
}

static bool reserve_input(ws_conn *c, size_t wanted)
{
    if (c->in_capacity >= wanted) {
        return true;
    }
    unsigned char *grown = realloc(c->in, wanted);
    if (grown == NULL) {
        return false;
    }
    c->in = grown;
    c->in_capacity = wanted;
    return true;
}

/* Keeps the unparsed tail of c->in (an incomplete frame); frees the buffer when empty. */
static void keep_partial(ws_conn *c, size_t used)
{
    size_t rest = c->in_length - used;
    if (rest == 0) {
        free(c->in);
        c->in = NULL;
        c->in_length = c->in_capacity = 0;
        return;
    }
    if (used > 0) {
        memmove(c->in, c->in + used, rest);
    }
    c->in_length = rest;
    size_t wanted = rest > c->in_needed ? rest : c->in_needed;
    if (c->in_capacity > 65536 && c->in_capacity / 4 > wanted) {
        unsigned char *shrunk = realloc(c->in, wanted);
        if (shrunk != NULL) {
            c->in = shrunk;
            c->in_capacity = wanted;
        }
    }
}

static void conn_read(ws_conn *c)
{
    for (int round = 0;; round++) {
        if (c->state == WS_DEAD || c->doomed) {
            return;
        }
        size_t pending = c->io->pending != NULL ? c->io->pending(c->io_ctx) : 0;
        if (round >= READ_BUDGET && pending == 0) {
            return; /* level triggered: the loop calls again */
        }
        bool partial = c->in_length > 0;
        unsigned char *target = scratch;
        size_t room = sizeof scratch;
        if (partial) {
            size_t wanted = c->in_length + READ_CHUNK;
            if (c->in_needed > wanted) {
                wanted = c->in_needed;
            }
            if (!reserve_input(c, wanted)) {
                fail(c, 1011, "out of memory");
                return;
            }
            target = c->in + c->in_length;
            room = c->in_capacity - c->in_length;
        }
        ssize_t got = c->io->recv(c->io_ctx, c->fd, target, room);
        if (got == 0) {
            conn_destroy(c);
            return;
        }
        if (got < 0) {
            if (errno == EINTR) {
                continue;
            }
            if (errno != EAGAIN && errno != EWOULDBLOCK) {
                conn_destroy(c);
            }
            return;
        }
        if (c->state == WS_LINGER) {
            free(c->in);
            c->in = NULL;
            c->in_length = c->in_capacity = 0;
            continue; /* discard until EOF */
        }
        if (partial) {
            c->in_length += (size_t) got;
            size_t used = process(c, c->in, c->in_length);
            if (c->state == WS_DEAD) {
                return;
            }
            keep_partial(c, (c->state == WS_OPEN || c->state == WS_CLOSE_SENT) ? used : c->in_length);
        } else {
            size_t used = process(c, scratch, (size_t) got);
            if (c->state == WS_DEAD) {
                return;
            }
            if ((c->state == WS_OPEN || c->state == WS_CLOSE_SENT) && used < (size_t) got) {
                size_t rest = (size_t) got - used;
                size_t wanted = rest > c->in_needed ? rest : c->in_needed;
                if (!reserve_input(c, wanted)) {
                    fail(c, 1011, "out of memory");
                    return;
                }
                memcpy(c->in, scratch + used, rest);
                c->in_length = rest;
            }
        }
        if ((size_t) got < room && (c->io->pending == NULL || c->io->pending(c->io_ctx) == 0)) {
            return;
        }
    }
}

static void heartbeat(ws_conn *c)
{
    uint64_t now = pamc_now_ms();
    if (c->out_head != NULL && now - c->last_progress > cfg.timeout_ms) {
        /* the client stopped reading: nothing more can be delivered */
        conn_destroy(c);
        return;
    }
    if (now - c->last_seen > cfg.timeout_ms) {
        server_close(c, 1001, "heartbeat timeout");
        return;
    }
    c->next_heartbeat = now + cfg.heartbeat_ms;
    dispatch(c, EV_TICK, "", 0);
    if (c->state == WS_OPEN && !c->ping_pending) {
        uint64_t stamp = epoch_ms();
        unsigned char payload[8];
        for (int i = 0; i < 8; i++) {
            payload[i] = (unsigned char) (stamp >> (56 - 8 * i));
        }
        send_control(c, frame_new(OP_PING, payload, sizeof payload), OUT_PING);
    }
}

static void conn_start(ws_conn *c)
{
    pamc_watch_init(&c->watch, c->fd, on_io, c);
    if (pamc_watch_set(&c->watch, PAMC_READ) != 0) {
        conn_destroy(c);
        return;
    }
    uint64_t now = pamc_now_ms();
    c->state = WS_OPEN;
    c->last_seen = now;
    c->next_heartbeat = now + cfg.heartbeat_ms;
    ws_conn *previous = map_insert(c);
    if (previous != NULL) {
        previous->replaced = true;
        server_close(previous, 1000, "session replaced");
    }
    c->session_open = true;
    session_count++;
    arm(c);
    arm_adapter_timer();
    char *context = c->context;
    size_t context_length = c->context_length;
    c->context = NULL;
    dispatch(c, EV_CONNECTION, context, context_length);
    free(context);
    if (c->in_length > 0 && (c->state == WS_OPEN || c->state == WS_CLOSE_SENT)) {
        size_t used = process(c, c->in, c->in_length);
        if (c->state == WS_OPEN || c->state == WS_CLOSE_SENT) {
            keep_partial(c, used);
        }
    }
    mark_dirty(c);
}

static void on_timer(pamc_timer *timer)
{
    ws_conn *c = timer->data;
    if (c->doomed) {
        conn_destroy(c);
    } else if (c->state == WS_STARTING) {
        conn_start(c);
    } else if (c->state == WS_OPEN) {
        if (pamc_now_ms() >= c->next_heartbeat) {
            heartbeat(c);
        }
        arm(c);
    } else if (c->state == WS_CLOSE_SENT || c->state == WS_LINGER) {
        if (pamc_now_ms() >= c->close_deadline) {
            conn_destroy(c);
        } else {
            arm(c);
        }
    }
    flush_dirty();
}

static void on_io(pamc_watch *watch, uint32_t events)
{
    ws_conn *c = watch->data;
    if (c->state == WS_DEAD || c->doomed) {
        return;
    }
    if (events & PAMC_WRITE) {
        flush(c);
    }
    if (events & (PAMC_READ | PAMC_HANGUP | PAMC_ERROR)) {
        conn_read(c);
    }
    flush_dirty();
}

/* ---- handshake ---- */

static const pamc_header_view *find_header(const pamc_request_input *input, const char *name)
{
    size_t length = strlen(name);
    for (size_t i = 0; i < input->header_count; i++) {
        const pamc_header_view *h = &input->headers[i];
        if (h->name_length == length && memcmp(h->name, name, length) == 0) {
            return h;
        }
    }
    return NULL;
}

/* Path and query of the request target (origin or absolute form). */
static void split_target(const pamc_request_input *input, const char **path, size_t *path_length, const char **query,
                         size_t *query_length)
{
    const char *target = input->target, *end = input->target + input->target_length;
    if (input->target_length > 7 && (strncasecmp(target, "http://", 7) == 0 || strncasecmp(target, "https://", 8) == 0)) {
        const char *authority = memchr(target, ':', (size_t) (end - target)) + 3;
        const char *slash = memchr(authority, '/', (size_t) (end - authority));
        const char *question = memchr(authority, '?', (size_t) (end - authority));
        if (slash == NULL || (question != NULL && question < slash)) {
            *path = "/";
            *path_length = 1;
            *query = question != NULL ? question + 1 : end;
            *query_length = question != NULL ? (size_t) (end - question - 1) : 0;
            return;
        }
        target = slash;
    }
    const char *question = memchr(target, '?', (size_t) (end - target));
    *path = target;
    *path_length = (size_t) ((question != NULL ? question : end) - target);
    *query = question != NULL ? question + 1 : end;
    *query_length = question != NULL ? (size_t) (end - question - 1) : 0;
}

static bool is_ws_path(const pamc_request_input *input)
{
    const char *path, *query;
    size_t path_length, query_length;
    split_target(input, &path, &path_length, &query, &query_length);
    return path_length == 3 && memcmp(path, "/ws", 3) == 0;
}

static bool ascii_equal_ci(const char *a, size_t a_length, const char *b, size_t b_length)
{
    return a_length == b_length && strncasecmp(a, b, a_length) == 0;
}

static bool header_value_visible(const pamc_header_view *h)
{
    for (size_t i = 0; i < h->value_length; i++) {
        unsigned char c = (unsigned char) h->value[i];
        if (!((c >= 32 && c != 127) || c == '\t')) {
            return false;
        }
    }
    return true;
}

/* Cross-Site WebSocket Hijacking guard, exactly like websocket_origin_allowed(). */
static bool origin_allowed(const pamc_request_input *input)
{
    const pamc_header_view *origin = find_header(input, "origin");
    if (origin == NULL) {
        return true;
    }
    if (!header_value_visible(origin)) {
        return false;
    }
    for (size_t i = 0; i < cfg.origin_count; i++) {
        if (strcmp(cfg.origins[i], "*") == 0
            || ascii_equal_ci(cfg.origins[i], strlen(cfg.origins[i]), origin->value, origin->value_length)) {
            return true;
        }
    }
    const pamc_header_view *host = find_header(input, "host");
    if (host == NULL || !header_value_visible(host)) {
        return false;
    }
    const char *separator = memmem(origin->value, origin->value_length, "://", 3);
    if (separator == NULL) {
        return false;
    }
    size_t scheme_length = (size_t) (separator - origin->value);
    const char *authority = separator + 3;
    size_t authority_length = origin->value_length - scheme_length - 3;
    return (ascii_equal_ci(origin->value, scheme_length, "http", 4) || ascii_equal_ci(origin->value, scheme_length, "https", 5))
        && ascii_equal_ci(authority, authority_length, host->value, host->value_length);
}

typedef struct ws_handshake {
    const pamc_header_view *key;
    bool resumed;
    const char *session;
    size_t session_length;
} ws_handshake;

/* 0 when the upgrade may proceed, otherwise the HTTP status of the rejection. */
static int check_upgrade(const pamc_request_input *input, ws_handshake *out)
{
    const pamc_header_view *key = find_header(input, "sec-websocket-key");
    const pamc_header_view *version = find_header(input, "sec-websocket-version");
    if (key == NULL || version == NULL || version->value_length != 2 || memcmp(version->value, "13", 2) != 0) {
        return 400;
    }
    if (!origin_allowed(input)) {
        return 403;
    }
    if (connection_count >= cfg.max_connections) {
        return 503;
    }
    const char *path, *query;
    size_t path_length, query_length;
    split_target(input, &path, &path_length, &query, &query_length);
    const char *session = NULL, *token = NULL;
    size_t session_length = 0, token_length = 0;
    bool has_session = ws_query_param(query, query_length, "sessionId", &session, &session_length);
    bool has_token = ws_query_param(query, query_length, "resumeToken", &token, &token_length);
    out->key = key;
    out->resumed = false;
    if (has_session || has_token) {
        uint64_t now_seconds = epoch_ms() / 1000u;
        if (!has_session || !has_token || !ws_safe_session_id(session, session_length) || cfg.resume_secret == NULL
            || !ws_resume_verify(cfg.resume_secret, cfg.resume_secret_length, session, session_length, token, token_length,
                                 now_seconds)) {
            return 401;
        }
        out->resumed = true;
        out->session = session;
        out->session_length = session_length;
    }
    return 0;
}

typedef struct header_ref {
    const pamc_header_view *header;
    size_t index;
} header_ref;

static int compare_headers(const void *left, const void *right)
{
    const header_ref *a = left, *b = right;
    size_t common = a->header->name_length < b->header->name_length ? a->header->name_length : b->header->name_length;
    int c = memcmp(a->header->name, b->header->name, common);
    if (c != 0) {
        return c;
    }
    if (a->header->name_length != b->header->name_length) {
        return a->header->name_length < b->header->name_length ? -1 : 1;
    }
    return a->index < b->index ? -1 : 1;
}

/* {"headers":{...},"path":..,"query":..,["resumeToken":..,]"sessionId":..} with serde's sorted keys. */
static bool build_context(ws_sb *b, const pamc_request_input *input, const char *id, size_t id_length)
{
    header_ref *refs = malloc((input->header_count + 1) * sizeof *refs);
    if (refs == NULL) {
        return false;
    }
    size_t count = 0;
    for (size_t i = 0; i < input->header_count; i++) {
        if (header_value_visible(&input->headers[i])) {
            refs[count] = (header_ref) {&input->headers[i], i};
            count++;
        }
    }
    qsort(refs, count, sizeof *refs, compare_headers);
    ws_sb_str(b, "{\"headers\":{");
    bool first = true;
    for (size_t i = 0; i < count; i++) {
        const pamc_header_view *h = refs[i].header;
        if (i + 1 < count && refs[i + 1].header->name_length == h->name_length
            && memcmp(refs[i + 1].header->name, h->name, h->name_length) == 0) {
            continue; /* the last value of a repeated header wins (HashMap collect) */
        }
        if (!first) {
            ws_sb_byte(b, ',');
        }
        first = false;
        ws_json_string(b, h->name, h->name_length);
        ws_sb_byte(b, ':');
        ws_json_string(b, h->value, h->value_length);
    }
    free(refs);
    const char *path, *query;
    size_t path_length, query_length;
    split_target(input, &path, &path_length, &query, &query_length);
    ws_sb_str(b, "},\"path\":");
    ws_json_string(b, path, path_length);
    ws_sb_str(b, ",\"query\":");
    ws_json_string(b, query, query_length);
    if (cfg.resume_secret != NULL) {
        char token[128];
        size_t token_length = ws_resume_token(cfg.resume_secret, cfg.resume_secret_length, id, id_length,
                                              epoch_ms() / 1000u + cfg.resume_ttl, token, sizeof token);
        ws_sb_str(b, ",\"resumeToken\":");
        ws_json_string(b, token, token_length);
    }
    ws_sb_str(b, ",\"sessionId\":");
    ws_json_string(b, id, id_length);
    ws_sb_byte(b, '}');
    return !b->failed;
}

bool pamc_ws_upgrade(const pamc_upgrade *upgrade)
{
    const pamc_request_input *input = upgrade->request;
    if (!is_ws_path(input)) {
        return false;
    }
    ws_handshake handshake;
    if (check_upgrade(input, &handshake) != 0) {
        return false; /* pamc_ws_before_dispatch answers with the rejection */
    }
    ws_conn *c = calloc(1, sizeof *c);
    if (c == NULL) {
        return false;
    }
    if (handshake.resumed) {
        memcpy(c->id, handshake.session, handshake.session_length);
        c->id_length = handshake.session_length;
    } else {
        _Static_assert(sizeof c->id >= WS_SOCKET_ID_SIZE, "socket id buffer");
        c->id_length = ws_new_socket_id(c->id);
        if (c->id_length == 0) {
            fputs("pam: WebSocket upgrade refused: no random bytes for the socket id\n", stderr);
            free(c);
            return false;
        }
    }
    /* permessage-deflate, negotiated like yawc without window bits */
    bool server_no_context = false, client_no_context = false;
    const pamc_header_view *extensions = find_header(input, "sec-websocket-extensions");
    if (cfg.compression && extensions != NULL
        && ws_parse_deflate_offer(extensions->value, extensions->value_length, &server_no_context, &client_no_context)) {
        c->deflate = true;
        c->client_no_context = client_no_context;
    }
    char accept[29];
    ws_accept_key(handshake.key->value, handshake.key->value_length, accept);
    char date[64];
    date_line(date);
    char response[512];
    int n = snprintf(response, sizeof response,
                     "HTTP/1.1 101 Switching Protocols\r\nconnection: upgrade\r\nupgrade: websocket\r\n"
                     "sec-websocket-accept: %s\r\n%s%s%s%s%s\r\n",
                     accept, c->deflate ? "sec-websocket-extensions: permessage-deflate" : "",
                     c->deflate && server_no_context ? "; server_no_context_takeover" : "",
                     c->deflate && client_no_context ? "; client_no_context_takeover" : "", c->deflate ? "\r\n" : "", date);
    ws_buf *raw = buf_alloc((size_t) n);
    ws_sb context = {0};
    if (raw == NULL || !build_context(&context, input, c->id, c->id_length)
        || (upgrade->leftover_length > 0 && !reserve_input(c, upgrade->leftover_length))) {
        free(raw);
        free(context.data);
        free(c->in);
        free(c);
        return false;
    }
    memcpy(raw->data, response, (size_t) n);
    raw->start = 0;
    raw->length = (size_t) n;
    c->context = context.data;
    c->context_length = context.length;
    if (upgrade->leftover_length > 0) {
        memcpy(c->in, upgrade->leftover, upgrade->leftover_length);
        c->in_length = upgrade->leftover_length;
    }
    c->fd = upgrade->fd;
    c->io = upgrade->io;
    c->io_ctx = upgrade->io_ctx;
    c->state = WS_STARTING;
    pamc_watch_init(&c->watch, -1, on_io, c);
    pamc_timer_init(&c->timer, on_timer, c);
    c->next = connections;
    if (connections != NULL) {
        connections->prev = c;
    }
    connections = c;
    connection_count++;
    raw->refs = 1;
    push(c, raw, OUT_RAW);
    buf_unref(raw); /* flush() writes nothing before the session starts */
    /* the transport detaches the fd after we return: register on the next timer pass */
    arm(c);
    return true;
}

bool pamc_ws_before_dispatch(const pamc_request_input *input, const pamc_responder *responder, void *transport)
{
    if (!is_ws_path(input)) {
        return false;
    }
    ws_handshake handshake;
    int status = check_upgrade(input, &handshake);
    const char *body = "";
    /* the handshake rejection carries no telemetry headers in src/server.rs */
    ((pamc_request_input *) input)->answer_flags |= PAMC_ANSWER_PLAIN;
    switch (status) {
    case 403:
        body = "{\"error\":\"Forbidden\",\"message\":\"WebSocket origin is not allowed\"}";
        break;
    case 503:
        body = "{\"error\":\"Service Unavailable\",\"message\":\"WebSocket connection limit reached\"}";
        break;
    case 401:
        body = "{\"error\":\"Unauthorized\",\"message\":\"WebSocket reconnection requires a valid server-issued resume token\"}";
        break;
    default:
        status = 400; /* not an upgrade, a bad key/version, or an upgrade we could not take */
        break;
    }
    size_t length = strlen(body);
    char *owned = malloc(length + 1);
    if (owned == NULL) {
        responder->fail(transport, 503, "server is out of memory");
        return true;
    }
    memcpy(owned, body, length + 1);
    static const pamc_header_view json_type = {"content-type", 12, "application/json; charset=utf-8", 31};
    pamc_response_head head = {.status = status, .headers = &json_type, .header_count = length > 0 ? 1 : 0};
    struct iovec part = {owned, length};
    responder->respond(transport, &head, &part, length > 0 ? 1 : 0, length, owned);
    return true;
}

/* ---- configuration ---- */

static void free_origins(void)
{
    for (size_t i = 0; i < cfg.origin_count; i++) {
        free(cfg.origins[i]);
    }
    free(cfg.origins);
    cfg.origins = NULL;
    cfg.origin_count = 0;
}

static bool add_origin(const char *origin, size_t length)
{
    char **grown = realloc(cfg.origins, (cfg.origin_count + 1) * sizeof *grown);
    if (grown == NULL) {
        return false;
    }
    cfg.origins = grown;
    cfg.origins[cfg.origin_count] = strndup(origin, length);
    if (cfg.origins[cfg.origin_count] == NULL) {
        return false;
    }
    cfg.origin_count++;
    return true;
}

static void origins_from_list(const jnode *list)
{
    if (list == NULL || list->type != J_ARRAY) {
        return;
    }
    for (const jnode *item = list->first; item != NULL; item = item->next) {
        if (item->type == J_STRING) {
            add_origin(item->string, item->length);
        }
    }
}

static uint64_t option_u64(const jnode *root, const char *key, uint64_t fallback)
{
    const jnode *node = member(root, key);
    if (node == NULL || node->type != J_NUMBER || node->number < 0) {
        return fallback;
    }
    return node->is_integer ? (uint64_t) node->integer : (uint64_t) node->number;
}

void pamc_ws_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    jdoc doc;
    if (!jdoc_parse(&doc, config_json, length)) {
        return;
    }
    const jnode *root = doc.root;
    cfg.max_connections = (size_t) option_u64(root, "websocketMaxConnections", 10000);
    cfg.max_message = (size_t) option_u64(root, "websocketMaxMessageBytes", 1024 * 1024);
    cfg.queue_capacity = (size_t) option_u64(root, "websocketQueueCapacity", 256);
    cfg.heartbeat_ms = option_u64(root, "websocketHeartbeatMs", 15000);
    cfg.timeout_ms = option_u64(root, "websocketTimeoutMs", 45000);
    cfg.resume_ttl = option_u64(root, "websocketResumeTtlSeconds", 86400);
    const jnode *compression = member(root, "websocketCompression");
    cfg.compression = compression == NULL || compression->type != J_FALSE;
    const jnode *adapter = member(root, "websocketAdapter");
    cfg.adapter = adapter != NULL && adapter->type == J_TRUE;
    cfg.adapter_poll_ms = option_u64(root, "websocketAdapterPollMs", 100);
    if (cfg.adapter_poll_ms != 0 && cfg.adapter_poll_ms < 10) {
        cfg.adapter_poll_ms = 10;
    }
    if (cfg.queue_capacity == 0) {
        cfg.queue_capacity = 1;
    }
    if (cfg.heartbeat_ms == 0) {
        cfg.heartbeat_ms = 1;
    }
    cfg.workers = config->workers;
    if (cfg.workers > 1) {
        /* websocketMaxConnections is a server-wide limit: each worker gets its share */
        cfg.max_connections = (cfg.max_connections + cfg.workers - 1) / cfg.workers;
    }
    free(cfg.resume_secret);
    cfg.resume_secret = NULL;
    const jnode *secret = member(root, "websocketResumeSecret");
    if (secret != NULL && secret->type == J_STRING) {
        if (secret->length < 32) {
            jdoc_free(&doc);
            int code = pamc_fail(PAMC_E_SERVER,
                                 "invalid server configuration: websocketResumeSecret must contain at least 32 bytes");
            pamc_runtime_stop();
            exit(code);
        }
        cfg.resume_secret = malloc(secret->length + 1);
        if (cfg.resume_secret != NULL) {
            memcpy(cfg.resume_secret, secret->string, secret->length + 1);
            cfg.resume_secret_length = secret->length;
        }
    }
    /* PAM_WEBSOCKET_ORIGINS, websocketOrigins, then corsOrigins */
    free_origins();
    const char *environment = getenv("PAM_WEBSOCKET_ORIGINS");
    if (environment != NULL) {
        const char *p = environment;
        while (*p != '\0') {
            const char *comma = strchr(p, ',');
            const char *end = comma != NULL ? comma : p + strlen(p);
            const char *start = p;
            while (start < end && (*start == ' ' || *start == '\t' || *start == '\n' || *start == '\r')) {
                start++;
            }
            const char *stop = end;
            while (stop > start && (stop[-1] == ' ' || stop[-1] == '\t' || stop[-1] == '\n' || stop[-1] == '\r')) {
                stop--;
            }
            if (stop > start) {
                add_origin(start, (size_t) (stop - start));
            }
            p = comma != NULL ? comma + 1 : end;
        }
    }
    if (cfg.origin_count == 0) {
        origins_from_list(member(root, "websocketOrigins"));
    }
    if (cfg.origin_count == 0) {
        origins_from_list(member(root, "corsOrigins"));
    }
    jdoc_free(&doc);
}

/* ---- shutdown and stats ---- */

void pamc_ws_worker_stopping(void)
{
    if (adapter_timer_armed) {
        pamc_timer_stop(&adapter_timer);
        adapter_timer_armed = false;
    }
    while (connections != NULL) {
        ws_conn *c = connections;
        if (c->state == WS_OPEN || c->state == WS_CLOSE_SENT) {
            /* best effort "going away" without waiting; PHP is not called at exit */
            if (c->state == WS_OPEN) {
                send_control(c, close_frame(1001, "server shutting down", 20), OUT_CONTROL);
            }
            c->doomed = false;
            flush(c);
        }
        c->session_open = false;
        c->replaced = true;
        conn_destroy(c);
    }
    dirty_head = NULL;
    while (free_entries != NULL) {
        ws_out *e = free_entries;
        free_entries = e->next;
        free(e);
    }
    free_entry_count = 0;
    free(buckets);
    buckets = NULL;
    bucket_count = mapped = 0;
    ws_sb_reset(&text_sb, 0);
    ws_sb_reset(&inflate_sb, 0);
    ws_sb_reset(&base64_sb, 0);
    if (deflater_ready) {
        deflateEnd(&deflater);
        deflater_ready = false;
    }
    if (shared_inflater_ready) {
        inflateEnd(&shared_inflater);
        shared_inflater_ready = false;
    }
    free_origins();
    free(cfg.resume_secret);
    cfg.resume_secret = NULL;
}

size_t pamc_ws_connections(void)
{
    return connection_count;
}

pamc_ws_stats pamc_ws_get_stats(void)
{
    return (pamc_ws_stats) {.connections = session_count, .messages = message_total, .backpressure = backpressure_total};
}
