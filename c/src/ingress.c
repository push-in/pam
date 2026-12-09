/*
 * `--ingress-address`: the HTTP/1.1 reverse proxy of the pools (src/ingress.rs).
 *
 * One epoll thread in the master (control_plane.c), like Rust's
 * current-thread runtime there. For each request: longest matching prefix
 * ('*' is the fallback, a prefix matches at a '/' boundary), the request goes
 * to that pool's private loopback address with x-pam-worker-pool,
 * x-forwarded-for (the peer IP) and x-forwarded-proto: http set; the
 * response comes back unchanged except for lowercase header names (hyper
 * re-serializes them that way). Bodies stream in both directions without
 * being buffered whole (Content-Length, chunked, or close-delimited
 * responses); a 101 response turns the pair into a raw tunnel (WebSocket).
 * Backend connections are kept alive: attached to the client connection
 * while its requests go to the same pool, otherwise parked per pool (90 s,
 * hyper's pool idle timeout).
 *
 * No route: 503 {"error":"no PAM worker pool matches this route"}.
 * Backend unreachable or reset before the response: 503
 * {"error":"PAM worker pool unavailable"}.
 *
 * Like Rust (axum::serve + hyper-util's legacy client): no idle timeout on
 * client connections, a close-delimited response goes to an HTTP/1.1 client
 * chunked (the connection stays open), and a request the pool closed on after
 * it was sent is answered 503, not retried. Pool errors are logged with
 * hyper-util's texts ("client error (Connect)", "client error
 * (SendRequest)"). `Upgrade: h2c` is not taken (hyper's server ignores it):
 * such a request is proxied as HTTP/1.1.
 *
 * Cleartext HTTP/2 with prior knowledge (h2c) on the same port is proxied:
 * every stream becomes an HTTP/1.1 request to its pool, through the same
 * routing, header rewriting, keep-alive pool and limits as an HTTP/1.1
 * client (see the HTTP/2 section). Rust 2.2.27 accepted the connection but
 * answered every routed h2c request 503 (its HTTP/1-only client refused
 * HTTP/2 requests: "client error (UserUnsupportedVersion)").
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/epoll.h>
#include <sys/socket.h>
#include <sys/uio.h>
#include <time.h>
#include <unistd.h>

#include <malloc.h>
#include <nghttp2/nghttp2.h>
#include <poll.h>

#include "control.h"

#define BUFFER_SIZE (16 * 1024)
#define MAX_HEAD (64 * 1024)
#define MAX_HEADERS 100
#define POOL_IDLE_MS 90000
/* hyper-util's legacy client errors, as Rust logs them ("client error ({kind:?})") */
#define ERROR_CONNECT "client error (Connect)"
#define ERROR_SEND "client error (SendRequest)"
#define POOL_IDLE_MAX 1024

enum { K_LISTENER = CP_KIND_INGRESS, K_CLIENT, K_BACKEND, K_STREAM_BACKEND };
enum { F_NONE, F_LENGTH, F_CHUNKED, F_CLOSE, F_TUNNEL };
enum { CS_SIZE, CS_EXT, CS_SIZE_LF, CS_DATA, CS_DATA_CR, CS_DATA_LF, CS_TRAILER_START, CS_TRAILER, CS_END_LF };
enum { P_HEAD, P_PROXY, P_TUNNEL, P_LOCAL, P_CLOSING, P_H2 };

typedef struct flow {
    char *buf;
    size_t start, end, cap;
    char *out; /* rewritten head (or a local response) */
    size_t out_length, out_sent, out_cap;
    size_t forward; /* body bytes classified at buf + start */
    int mode;
    uint64_t remaining;
    uint64_t chunk_size;
    int chunk_state;
    bool head_done;
    bool body_done;
    bool eof;
    bool error;
} flow;

typedef struct peer {
    cp_handle handle;
    int fd;
    uint32_t interest; /* registered epoll events, 0 = not registered */
} peer;

typedef struct exchange {
    peer client;
    peer backend;
    struct exchange *next, *prev;
    int phase;
    flow rq, rs;
    int route;            /* pool index of the attached backend, -1 none */
    bool backend_connecting;
    bool backend_reused;
    bool backend_reusable;
    bool client_keep_alive;
    bool close_after;     /* close the client once the output is flushed */
    bool head_request;
    bool upgrade_requested;
    bool response_started; /* bytes of the backend response went to the client */
    bool rs_close_backend; /* backend said connection: close */
    bool client_http10;
    bool expect_continue;  /* hyper writes 100 Continue when the body is first read */
    bool served;           /* a request was read: no HTTP/2 preface any more */
    nghttp2_session *h2;   /* P_H2: cleartext HTTP/2 with prior knowledge */
    bool h2_window_sent;
    bool h2_goaway;
    bool h2_wake;          /* P_H2: a stream has work (see stream.wake) */
    bool h2_dirty;         /* P_H2: frames to send once the epoll batch is over */
    bool h2_pumping;
    struct exchange *streams;    /* P_H2: the proxied streams */
    struct exchange *spares;     /* P_H2: finished streams kept with their idle pool connection */
    uint32_t spare_count;
    struct exchange *dirty_next; /* P_H2: the list of dirty connections */
    /* An HTTP/2 stream is an exchange too, without a client socket: its
     * request goes through begin_request, its rq.out holds the bytes for the
     * pool and its rs.out the request fields until begin_request, then the
     * response payload for DATA frames. */
    struct exchange *parent;     /* the h2c connection, NULL for a client connection */
    struct exchange *sibling;
    int32_t stream_id;
    uint32_t field_count;        /* request header fields received so far */
    size_t unconsumed;           /* DATA bytes not yet returned to the flow-control windows */
    bool fields_too_large;
    bool rq_chunked_out;         /* the body goes to the pool chunked (no content-length) */
    bool body_eof;               /* the response payload in rs.out is complete */
    bool deferred;               /* the DATA provider waits for payload */
    bool wake;
    bool rechunk;          /* a close-delimited response goes out chunked (hyper) */
    bool dead;             /* freed after the current epoll batch */
    uint64_t idle_since;
    char peer_ip[INET6_ADDRSTRLEN];
} exchange;

typedef struct idle_conn {
    int fd;
    uint64_t since;
} idle_conn;

typedef struct route_pool {
    const pamc_pool *pool;
    idle_conn *idle;
    size_t idle_count;
} route_pool;

static int epoll_fd = -1;
static peer listener = {{K_LISTENER}, -1, 0};
static exchange *exchanges;
static exchange *graveyard; /* closed exchanges: later events of the same batch still point at them */
static size_t exchange_count;
static bool trim_pending; /* connections were freed since the last malloc_trim */
static route_pool *routes;
static size_t route_count;
static bool draining;
static bool accept_paused;
static uint64_t last_second;
static char date_header[64];

static uint64_t now_ms(void)
{
    return pamc_cluster_monotonic_ms();
}

static void update_date(void)
{
    time_t now = time(NULL);
    struct tm tm;
    gmtime_r(&now, &tm);
    strftime(date_header, sizeof date_header, "%a, %d %b %Y %H:%M:%S GMT", &tm);
}

/* ---- epoll ---- */

static void watch(peer *p, uint32_t events)
{
    if (p->fd < 0 || p->interest == events) {
        return;
    }
    struct epoll_event event = {.events = events, .data.ptr = p};
    if (p->interest == 0) {
        epoll_ctl(epoll_fd, EPOLL_CTL_ADD, p->fd, &event);
    } else if (events == 0) {
        epoll_ctl(epoll_fd, EPOLL_CTL_DEL, p->fd, NULL);
    } else {
        epoll_ctl(epoll_fd, EPOLL_CTL_MOD, p->fd, &event);
    }
    p->interest = events;
}

static void forget(peer *p)
{
    if (p->fd >= 0 && p->interest != 0) {
        epoll_ctl(epoll_fd, EPOLL_CTL_DEL, p->fd, NULL);
    }
    p->interest = 0;
}

/* ---- flows ---- */

static bool flow_reserve(flow *f)
{
    if (f->buf == NULL) {
        f->buf = malloc(BUFFER_SIZE);
        if (f->buf == NULL) {
            return false;
        }
        f->cap = BUFFER_SIZE;
        f->start = f->end = 0;
    }
    if (f->start == f->end) {
        f->start = f->end = 0;
    }
    if (f->end == f->cap && f->start > 0) {
        memmove(f->buf, f->buf + f->start, f->end - f->start);
        f->end -= f->start;
        f->start = 0;
    }
    if (f->end == f->cap && !f->head_done && f->cap < MAX_HEAD) {
        char *grown = realloc(f->buf, MAX_HEAD);
        if (grown == NULL) {
            return false;
        }
        f->buf = grown;
        f->cap = MAX_HEAD;
    }
    return f->end < f->cap;
}

static void flow_release(flow *f)
{
    free(f->buf);
    free(f->out);
    memset(f, 0, sizeof *f);
}

/* Next message on the same connection: keeps the bytes already read. */
static void flow_next(flow *f)
{
    f->out_length = f->out_sent = 0;
    f->forward = 0;
    f->mode = F_NONE;
    f->remaining = f->chunk_size = 0;
    f->chunk_state = CS_SIZE;
    f->head_done = f->body_done = false;
    if (f->buf != NULL && f->start == f->end) {
        free(f->buf); /* idle keep-alive connections hold no buffers */
        f->buf = NULL;
        f->cap = 0;
        f->start = f->end = 0;
    }
}

static bool out_add(flow *f, const char *text, size_t length)
{
    if (f->out_length + length > f->out_cap) {
        size_t next = f->out_cap == 0 ? 1024 : f->out_cap;
        while (next < f->out_length + length) {
            next *= 2;
        }
        char *grown = realloc(f->out, next);
        if (grown == NULL) {
            return false;
        }
        f->out = grown;
        f->out_cap = next;
    }
    memcpy(f->out + f->out_length, text, length);
    f->out_length += length;
    return true;
}

static bool out_str(flow *f, const char *text)
{
    return out_add(f, text, strlen(text));
}

struct exchange;
/* Takes the payload of a classified span (an HTTP/2 stream's response). */
typedef bool (*payload_sink)(struct exchange *x, const char *data, size_t length);

/* Classifies newly read bytes as body of the current message. With a sink,
 * the payload (without chunk framing) is also handed to it. */
static void classify(flow *f, payload_sink sink, struct exchange *x)
{
    if (!f->head_done || f->body_done) {
        return;
    }
    size_t available = f->end - f->start - f->forward;
    switch (f->mode) {
    case F_NONE:
        f->body_done = true;
        return;
    case F_LENGTH: {
        uint64_t take = available < f->remaining ? available : f->remaining;
        if (sink != NULL && take > 0 && !sink(x, f->buf + f->start + f->forward, (size_t) take)) {
            f->error = true;
            return;
        }
        f->forward += (size_t) take;
        f->remaining -= take;
        f->body_done = f->remaining == 0;
        return;
    }
    case F_CLOSE:
    case F_TUNNEL:
        if (sink != NULL && available > 0 && !sink(x, f->buf + f->start + f->forward, available)) {
            f->error = true;
            return;
        }
        f->forward += available;
        f->body_done = f->eof;
        return;
    default:
        break;
    }
    const char *p = f->buf + f->start + f->forward;
    size_t i = 0;
    while (i < available && !f->body_done) {
        char c = p[i];
        switch (f->chunk_state) {
        case CS_SIZE: {
            int digit = c >= '0' && c <= '9' ? c - '0' : c >= 'a' && c <= 'f' ? c - 'a' + 10 : c >= 'A' && c <= 'F' ? c - 'A' + 10 : -1;
            if (digit >= 0) {
                if (f->chunk_size >> 59) {
                    f->error = true;
                    return;
                }
                f->chunk_size = f->chunk_size * 16 + (uint64_t) digit;
            } else if (c == ';' || c == ' ' || c == '\t') {
                f->chunk_state = CS_EXT;
            } else if (c == '\r') {
                f->chunk_state = CS_SIZE_LF;
            } else if (c == '\n') {
                f->chunk_state = f->chunk_size == 0 ? CS_TRAILER_START : CS_DATA;
                f->remaining = f->chunk_size;
            } else {
                f->error = true;
                return;
            }
            i++;
            break;
        }
        case CS_EXT:
            if (c == '\r') {
                f->chunk_state = CS_SIZE_LF;
            } else if (c == '\n') {
                f->chunk_state = f->chunk_size == 0 ? CS_TRAILER_START : CS_DATA;
                f->remaining = f->chunk_size;
            }
            i++;
            break;
        case CS_SIZE_LF:
            if (c != '\n') {
                f->error = true;
                return;
            }
            f->chunk_state = f->chunk_size == 0 ? CS_TRAILER_START : CS_DATA;
            f->remaining = f->chunk_size;
            i++;
            break;
        case CS_DATA: {
            uint64_t take = available - i < f->remaining ? available - i : f->remaining;
            if (sink != NULL && !sink(x, p + i, (size_t) take)) {
                f->error = true;
                return;
            }
            i += (size_t) take;
            f->remaining -= take;
            if (f->remaining == 0) {
                f->chunk_state = CS_DATA_CR;
            }
            break;
        }
        case CS_DATA_CR:
            if (c == '\r') {
                f->chunk_state = CS_DATA_LF;
            } else if (c == '\n') {
                f->chunk_state = CS_SIZE;
                f->chunk_size = 0;
            } else {
                f->error = true;
                return;
            }
            i++;
            break;
        case CS_DATA_LF:
            if (c != '\n') {
                f->error = true;
                return;
            }
            f->chunk_state = CS_SIZE;
            f->chunk_size = 0;
            i++;
            break;
        case CS_TRAILER_START:
            if (c == '\r') {
                f->chunk_state = CS_END_LF;
            } else if (c == '\n') {
                f->body_done = true;
            } else {
                f->chunk_state = CS_TRAILER;
            }
            i++;
            break;
        case CS_TRAILER:
            if (c == '\n') {
                f->chunk_state = CS_TRAILER_START;
            }
            i++;
            break;
        case CS_END_LF:
            if (c != '\n') {
                f->error = true;
                return;
            }
            f->body_done = true;
            i++;
            break;
        }
    }
    f->forward += i;
}

/* Writes the pending head, then the classified body bytes. */
static int flush(flow *f, int fd)
{
    int moved = 0;
    while (f->out_sent < f->out_length || f->forward > 0) {
        struct iovec iov[2];
        int count = 0;
        if (f->out_sent < f->out_length) {
            iov[count].iov_base = f->out + f->out_sent;
            iov[count++].iov_len = f->out_length - f->out_sent;
        }
        if (f->forward > 0) {
            iov[count].iov_base = f->buf + f->start;
            iov[count++].iov_len = f->forward;
        }
        struct msghdr message = {.msg_iov = iov, .msg_iovlen = (size_t) count};
        ssize_t written = sendmsg(fd, &message, MSG_NOSIGNAL | MSG_DONTWAIT);
        if (written < 0 && errno == EINTR) {
            continue;
        }
        if (written < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return moved;
        }
        if (written <= 0) {
            return -1;
        }
        size_t n = (size_t) written;
        size_t head = f->out_length - f->out_sent;
        if (n <= head) {
            f->out_sent += n;
        } else {
            f->out_sent = f->out_length;
            n -= head;
            f->start += n;
            f->forward -= n;
            if (f->start == f->end) {
                f->start = f->end = 0;
            }
        }
        moved = 1;
    }
    return moved;
}

/* Reads what the socket has (up to the buffer). -1: error, 0: EOF seen, 1: ok. */
static int fill(flow *f, int fd)
{
    for (;;) {
        if (!flow_reserve(f)) {
            return 1; /* full: back-pressure */
        }
        ssize_t got = recv(fd, f->buf + f->end, f->cap - f->end, MSG_DONTWAIT);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return 1;
        }
        if (got < 0) {
            return -1;
        }
        if (got == 0) {
            f->eof = true;
            return 0;
        }
        f->end += (size_t) got;
        if ((size_t) got < 4096) {
            return 1; /* drained the socket, most likely */
        }
    }
}

/* ---- message heads ---- */

typedef struct header {
    const char *name, *value;
    size_t name_length, value_length;
} header;

typedef struct head {
    const char *first;
    size_t first_length;
    header headers[MAX_HEADERS];
    size_t count;
    size_t length; /* bytes including the blank line */
} head;

/* RFC 9110 tchar: the bytes of a field name. */
#define TC(c) [c] = true
static const bool TCHAR[256] = {
    TC('!'), TC('#'), TC('$'), TC('%'), TC('&'), TC('\''), TC('*'), TC('+'), TC('-'), TC('.'), TC('^'), TC('_'), TC('`'), TC('|'),
    TC('~'), TC('0'), TC('1'), TC('2'), TC('3'), TC('4'), TC('5'), TC('6'), TC('7'), TC('8'), TC('9'), TC('A'), TC('B'), TC('C'),
    TC('D'), TC('E'), TC('F'), TC('G'), TC('H'), TC('I'), TC('J'), TC('K'), TC('L'), TC('M'), TC('N'), TC('O'), TC('P'), TC('Q'),
    TC('R'), TC('S'), TC('T'), TC('U'), TC('V'), TC('W'), TC('X'), TC('Y'), TC('Z'), TC('a'), TC('b'), TC('c'), TC('d'), TC('e'),
    TC('f'), TC('g'), TC('h'), TC('i'), TC('j'), TC('k'), TC('l'), TC('m'), TC('n'), TC('o'), TC('p'), TC('q'), TC('r'), TC('s'),
    TC('t'), TC('u'), TC('v'), TC('w'), TC('x'), TC('y'), TC('z'),
};
#undef TC

/* 1: parsed, 0: incomplete, -1: malformed, -2: too many headers / too large. */
static int parse_head(const char *data, size_t length, head *h)
{
    size_t i = 0;
    while (i < length && (data[i] == '\r' || data[i] == '\n')) {
        i++; /* leading empty lines before a request line are ignored */
    }
    const char *end = NULL;
    const char *limit = length > 0 ? data + length - 1 : data; /* a blank line needs one more byte */
    for (const char *scan = data + i; scan < limit;) {
        const char *nl = memchr(scan, '\n', (size_t) (limit - scan));
        if (nl == NULL) {
            break;
        }
        if (nl[1] == '\n' || (nl[1] == '\r' && nl + 2 < data + length && nl[2] == '\n')) {
            end = nl;
            break;
        }
        scan = nl + 1;
    }
    if (end == NULL) {
        return length >= MAX_HEAD ? -2 : 0;
    }
    size_t total = (size_t) (end - data) + (end[1] == '\n' ? 2 : 3);
    const char *p = data + i;
    const char *stop = end + 1;
    h->count = 0;
    h->length = total;
    bool first = true;
    while (p < stop) {
        const char *nl = memchr(p, '\n', (size_t) (stop - p));
        size_t line = (size_t) (nl - p);
        if (line > 0 && p[line - 1] == '\r') {
            line--;
        }
        if (first) {
            h->first = p;
            h->first_length = line;
            first = false;
        } else {
            if (line == 0 || p[0] == ' ' || p[0] == '\t') {
                return -1;
            }
            const char *colon = memchr(p, ':', line);
            if (colon == NULL || colon == p) {
                return -1;
            }
            for (const char *q = p; q < colon; q++) {
                if (!TCHAR[(unsigned char) *q]) {
                    return -1;
                }
            }
            if (h->count == MAX_HEADERS) {
                return -2;
            }
            const char *value = colon + 1;
            const char *value_end = p + line;
            while (value < value_end && (*value == ' ' || *value == '\t')) {
                value++;
            }
            while (value_end > value && (value_end[-1] == ' ' || value_end[-1] == '\t')) {
                value_end--;
            }
            h->headers[h->count++] = (header){p, value, (size_t) (colon - p), (size_t) (value_end - value)};
        }
        p = nl + 1;
    }
    return 1;
}

static bool name_is(const header *x, const char *name)
{
    size_t length = strlen(name);
    return x->name_length == length && strncasecmp(x->name, name, length) == 0;
}

/* Comma-separated token search (Connection, Transfer-Encoding). */
static bool has_token(const header *x, const char *token)
{
    size_t length = strlen(token);
    const char *p = x->value, *end = x->value + x->value_length;
    while (p < end) {
        while (p < end && (*p == ' ' || *p == '\t' || *p == ',')) {
            p++;
        }
        const char *start = p;
        while (p < end && *p != ',') {
            p++;
        }
        const char *stop = p;
        while (stop > start && (stop[-1] == ' ' || stop[-1] == '\t')) {
            stop--;
        }
        if ((size_t) (stop - start) == length && strncasecmp(start, token, length) == 0) {
            return true;
        }
    }
    return false;
}

static bool last_token_is(const header *x, const char *token)
{
    const char *end = x->value + x->value_length;
    const char *comma = end;
    while (comma > x->value && comma[-1] != ',') {
        comma--;
    }
    while (comma < end && (*comma == ' ' || *comma == '\t')) {
        comma++;
    }
    size_t length = strlen(token);
    return (size_t) (end - comma) == length && strncasecmp(comma, token, length) == 0;
}

static bool parse_length(const header *x, uint64_t *out)
{
    if (x->value_length == 0 || x->value_length > 19) {
        return false;
    }
    uint64_t value = 0;
    for (size_t i = 0; i < x->value_length; i++) {
        if (x->value[i] < '0' || x->value[i] > '9') {
            return false;
        }
        value = value * 10 + (uint64_t) (x->value[i] - '0');
    }
    *out = value;
    return true;
}

/* Body framing of a message head: F_NONE/F_LENGTH/F_CHUNKED; false: invalid. */
static bool framing(const head *h, bool request, int *mode, uint64_t *length)
{
    bool chunked = false, has_te = false, has_length = false;
    uint64_t content_length = 0;
    for (size_t i = 0; i < h->count; i++) {
        const header *x = &h->headers[i];
        if (name_is(x, "transfer-encoding")) {
            has_te = true;
            chunked = last_token_is(x, "chunked");
        } else if (name_is(x, "content-length")) {
            uint64_t value;
            if (!parse_length(x, &value) || (has_length && value != content_length)) {
                return false;
            }
            has_length = true;
            content_length = value;
        }
    }
    if (has_te) {
        if (!chunked) {
            if (request) {
                return false;
            }
            *mode = F_CLOSE;
            return true;
        }
        *mode = F_CHUNKED;
        return true;
    }
    if (has_length) {
        *mode = content_length > 0 ? F_LENGTH : F_NONE;
        *length = content_length;
        return true;
    }
    *mode = request ? F_NONE : F_CLOSE;
    return true;
}

/* ---- routes ---- */

static int match_route(const char *path, size_t path_length)
{
    int best = -1;
    size_t best_key = 0;
    for (size_t r = 0; r < route_count; r++) {
        const pamc_pool *pool = routes[r].pool;
        for (size_t k = 0; k < pool->prefix_count; k++) {
            const char *prefix = pool->prefixes[k];
            size_t length = strlen(prefix);
            bool wildcard = strcmp(prefix, "*") == 0;
            bool matches = wildcard || (path_length == length && memcmp(path, prefix, length) == 0)
                           || (path_length > length && memcmp(path, prefix, length) == 0
                               && (prefix[length - 1] == '/' || path[length] == '/'));
            if (!matches) {
                continue;
            }
            size_t key = wildcard ? 0 : length;
            if (best < 0 || key >= best_key) { /* max_by_key keeps the last maximum */
                best = (int) r;
                best_key = key;
            }
        }
    }
    return best;
}

/* ---- exchanges ---- */

static void close_backend(exchange *x)
{
    if (x->backend.fd >= 0) {
        forget(&x->backend);
        close(x->backend.fd);
        x->backend.fd = -1;
    }
    x->route = -1;
    x->backend_connecting = false;
    x->backend_reused = false;
    x->rs.start = x->rs.end = 0; /* whatever that connection sent is void */
    x->rs.eof = false;
    x->rs.error = false;
}

static void park_backend(exchange *x)
{
    if (x->backend.fd < 0) {
        return;
    }
    route_pool *rp = x->route >= 0 ? &routes[x->route] : NULL;
    if (rp == NULL || !x->backend_reusable || x->rs.start != x->rs.end || rp->idle_count == POOL_IDLE_MAX || draining) {
        close_backend(x);
        return;
    }
    forget(&x->backend);
    rp->idle[rp->idle_count++] = (idle_conn){x->backend.fd, now_ms()};
    x->backend.fd = -1;
    x->route = -1;
    x->backend_reused = false;
}

static void stream_free(exchange *s);

static void exchange_free(exchange *x)
{
    x->dead = true;
    while (x->streams != NULL) {
        stream_free(x->streams); /* the client is gone: in-flight requests are cancelled */
    }
    while (x->spares != NULL) {
        exchange *spare = x->spares;
        x->spares = spare->sibling;
        stream_free(spare); /* its idle pool connection goes back to the pool */
    }
    if (x->h2 != NULL) {
        nghttp2_session_del(x->h2);
        x->h2 = NULL;
    }
    park_backend(x);
    if (x->client.fd >= 0) {
        forget(&x->client);
        close(x->client.fd);
    }
    flow_release(&x->rq);
    flow_release(&x->rs);
    if (x->prev != NULL) {
        x->prev->next = x->next;
    } else {
        exchanges = x->next;
    }
    if (x->next != NULL) {
        x->next->prev = x->prev;
    }
    exchange_count--;
    trim_pending = true;
    x->client.fd = x->backend.fd = -1;
    x->dead = true;
    x->next = graveyard;
    graveyard = x;
}

static void exchange_abort(exchange *x)
{
    x->backend_reusable = false;
    close_backend(x);
    exchange_free(x);
}

static bool connect_backend(exchange *x, int route)
{
    route_pool *rp = &routes[route];
    while (rp->idle_count > 0) {
        idle_conn idle = rp->idle[--rp->idle_count];
        char probe;
        ssize_t peeked = recv(idle.fd, &probe, 1, MSG_PEEK | MSG_DONTWAIT);
        if (peeked < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            x->backend.fd = idle.fd;
            x->backend.interest = 0;
            x->route = route;
            x->backend_reused = true;
            x->backend_connecting = false;
            return true;
        }
        close(idle.fd); /* closed by the worker (restart, recycle) or unexpected bytes */
    }
    int fd = socket(AF_INET, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return false;
    }
    int one = 1;
    setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    int rc = connect(fd, (const struct sockaddr *) &rp->pool->address, sizeof rp->pool->address);
    if (rc != 0 && errno != EINPROGRESS) {
        int code = errno;
        close(fd);
        errno = code;
        return false;
    }
    x->backend.fd = fd;
    x->backend.interest = 0;
    x->route = route;
    x->backend_reused = false;
    x->backend_connecting = rc != 0;
    return true;
}

static void stream_local(exchange *s, int status, const char *body);

/* A response the ingress writes itself (503, 400, 431). */
static void local_response(exchange *x, int status, const char *reason, const char *body, bool close_connection)
{
    if (x->parent != NULL) {
        stream_local(x, status, body);
        return;
    }
    flow *f = &x->rs;
    flow_next(f);
    char head[256];
    size_t length = strlen(body);
    int n;
    if (length > 0) {
        n = snprintf(head, sizeof head, "HTTP/1.1 %d %s\r\ncontent-type: application/json\r\ncontent-length: %zu\r\ndate: %s\r\n%s\r\n",
                     status, reason, length, date_header, close_connection ? "connection: close\r\n" : "");
    } else {
        n = snprintf(head, sizeof head, "HTTP/1.1 %d %s\r\ncontent-length: 0\r\ndate: %s\r\n%s\r\n", status, reason, date_header,
                     close_connection ? "connection: close\r\n" : "");
    }
    if (!out_add(f, head, (size_t) n) || !out_add(f, body, length)) {
        x->close_after = true;
    }
    f->head_done = f->body_done = true;
    x->phase = P_LOCAL;
    if (close_connection) {
        x->close_after = true;
    }
}

static void unavailable(exchange *x, const char *why)
{
    const char *name = x->route >= 0 ? routes[x->route].pool->name : "?";
    fprintf(stderr, "pam: pool %s unavailable: %s\n", name, why);
    x->backend_reusable = false;
    close_backend(x);
    /* the rest of the request body can no longer be forwarded */
    bool consumed = x->rq.body_done && x->rq.forward == 0;
    local_response(x, 503, "Service Unavailable", "{\"error\":\"PAM worker pool unavailable\"}", false);
    if (!consumed) {
        x->close_after = true;
    }
}

/* The request head is complete: route it and build the upstream head. */
static void begin_request(exchange *x, const head *h)
{
    flow *rq = &x->rq;
    x->close_after = false;
    /* request line: METHOD SP target SP HTTP/1.x */
    const char *line = h->first, *line_end = h->first + h->first_length;
    const char *sp1 = memchr(line, ' ', h->first_length);
    const char *sp2 = sp1 != NULL ? memchr(sp1 + 1, ' ', (size_t) (line_end - sp1 - 1)) : NULL;
    if (sp1 == NULL || sp2 == NULL || sp1 == line || sp2 == sp1 + 1 || line_end - sp2 != 9 || memcmp(sp2 + 1, "HTTP/1.", 7) != 0
        || (sp2[8] != '0' && sp2[8] != '1')) {
        local_response(x, 400, "Bad Request", "", true);
        return;
    }
    bool http10 = sp2[8] == '0';
    x->client_http10 = http10;
    const char *target = sp1 + 1;
    size_t target_length = (size_t) (sp2 - target);
    /* absolute-form: forward origin-form, like hyper's client */
    if (target_length > 7 && (strncasecmp(target, "http://", 7) == 0 || strncasecmp(target, "https://", 8) == 0)) {
        const char *authority = memchr(target, '/', target_length);
        authority = authority != NULL ? authority + 2 : target;
        const char *path = memchr(authority, '/', (size_t) (target + target_length - authority));
        const char *query = memchr(authority, '?', (size_t) (target + target_length - authority));
        if (path == NULL || (query != NULL && query < path)) {
            path = query;
        }
        if (path == NULL) {
            target = "/";
            target_length = 1;
        } else {
            target_length -= (size_t) (path - target);
            target = path;
        }
    }
    const char *query = memchr(target, '?', target_length);
    size_t path_length = query != NULL ? (size_t) (query - target) : target_length;
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, true, &mode, &length)) {
        local_response(x, 400, "Bad Request", "", true);
        return;
    }
    bool close_requested = false, keep_alive_requested = false, has_host = false, expect = false;
    x->upgrade_requested = false;
    for (size_t i = 0; i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "connection")) {
            close_requested |= has_token(y, "close");
            keep_alive_requested |= has_token(y, "keep-alive");
        } else if (name_is(y, "host")) {
            has_host = true;
        } else if (name_is(y, "upgrade")) {
            x->upgrade_requested = true;
        } else if (name_is(y, "expect")) {
            expect = y->value_length == 12 && strncasecmp(y->value, "100-continue", 12) == 0;
        }
    }
    x->client_keep_alive = !close_requested && (!http10 || keep_alive_requested);
    x->head_request = (size_t) (sp1 - line) == 4 && memcmp(line, "HEAD", 4) == 0;
    rq->mode = mode;
    rq->remaining = length;
    rq->head_done = true;
    rq->body_done = mode == F_NONE;

    int route = match_route(target, path_length);
    if (route < 0) {
        local_response(x, 503, "Service Unavailable", "{\"error\":\"no PAM worker pool matches this route\"}", mode != F_NONE);
        return;
    }
    flow_next(&x->rs);
    rq->out_length = rq->out_sent = 0;
    bool ok = out_add(rq, line, (size_t) (sp1 - line + 1)) && out_add(rq, target, target_length)
              && out_add(rq, sp2, (size_t) (line_end - sp2)) && out_str(rq, "\r\n");
    for (size_t i = 0; ok && i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "x-pam-worker-pool") || name_is(y, "x-forwarded-for") || name_is(y, "x-forwarded-proto")) {
            continue;
        }
        ok = out_add(rq, y->name, y->name_length) && out_add(rq, ": ", 2) && out_add(rq, y->value, y->value_length)
             && out_add(rq, "\r\n", 2);
    }
    if (ok && !has_host) {
        ok = out_str(rq, "host: ") && out_str(rq, routes[route].pool->address_text) && out_str(rq, "\r\n");
    }
    ok = ok && out_str(rq, "x-pam-worker-pool: ") && out_str(rq, routes[route].pool->name) && out_str(rq, "\r\nx-forwarded-for: ")
         && out_str(rq, x->peer_ip) && out_str(rq, "\r\nx-forwarded-proto: http\r\n\r\n");
    if (!ok) {
        local_response(x, 503, "Service Unavailable", "{\"error\":\"PAM worker pool unavailable\"}", true);
        return;
    }
    if (x->backend.fd >= 0 && x->route != route) {
        park_backend(x); /* still reusable from its last exchange */
    }
    x->response_started = false;
    x->expect_continue = expect && !http10 && !(mode == F_NONE || (mode == F_LENGTH && length == 0));
    x->rechunk = false;
    x->rs_close_backend = false;
    x->backend_reusable = false;
    if (x->backend.fd < 0) {
        if (!connect_backend(x, route)) {
            x->route = route;
            unavailable(x, ERROR_CONNECT);
            return;
        }
    } else {
        x->backend_reused = true;
    }
    x->phase = P_PROXY;
}

/* The response head from the pool is complete. */
static bool begin_response(exchange *x, const head *h)
{
    flow *rs = &x->rs;
    const char *line = h->first;
    if (h->first_length < 12 || memcmp(line, "HTTP/1.", 7) != 0 || line[8] != ' ') {
        return false;
    }
    int status = (line[9] - '0') * 100 + (line[10] - '0') * 10 + (line[11] - '0');
    if (status < 100 || status > 999) {
        return false;
    }
    bool backend_http10 = line[7] == '0';
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, false, &mode, &length)) {
        return false;
    }
    bool informational = status >= 100 && status < 200 && status != 101;
    if (informational) {
        /* hyper's client skips interim responses (100 Continue & co.) */
        rs->mode = F_NONE;
        rs->head_done = true;
        rs->body_done = true;
        rs->chunk_state = -1; /* marks an interim head */
        return true;
    }
    if (x->head_request || status == 204 || status == 304 || status == 101) {
        mode = status == 101 ? F_TUNNEL : F_NONE;
    }
    /* hyper's server (Conn::enforce_version): an HTTP/1.0 client gets an
     * HTTP/1.0 head, with `connection: keep-alive` added when it asked for it
     * and the pool answered HTTP/1.1; an HTTP/1.1 client whose connection
     * will close gets `connection: close` (inserted: it replaces the pool's
     * value in place or comes last). A chunked answer to an HTTP/1.0 client
     * (hyper would de-chunk it) keeps its HTTP/1.1 head. */
    bool version10 = backend_http10 || (x->client_http10 && mode != F_CHUNKED);
    const char *insert = NULL;
    bool response_keep_alive = false;
    for (size_t i = 0; i < h->count; i++) {
        if (name_is(&h->headers[i], "connection") && has_token(&h->headers[i], "keep-alive")) {
            response_keep_alive = true;
        }
    }
    if (x->client_http10) {
        if (!response_keep_alive) {
            if (backend_http10) {
                x->client_keep_alive = false;
            } else if (x->client_keep_alive) {
                insert = "keep-alive";
            }
        }
    } else if (!x->client_keep_alive) {
        insert = "close";
    }
    bool backend_close = backend_http10;
    bool says_close = false;
    bool has_date = false;
    if (rs->out_sent == rs->out_length) {
        rs->out_length = rs->out_sent = 0;
    }
    bool ok = out_str(rs, version10 ? "HTTP/1.0" : "HTTP/1.1") && out_add(rs, line + 8, h->first_length - 8) && out_str(rs, "\r\n");
    bool inserted = false;
    for (size_t i = 0; ok && i < h->count; i++) {
        const header *y = &h->headers[i];
        bool seen = false; /* HeaderMap order: a name's values are written together */
        for (size_t j = 0; j < i && !seen; j++) {
            seen = h->headers[j].name_length == y->name_length && strncasecmp(h->headers[j].name, y->name, y->name_length) == 0;
        }
        if (seen) {
            continue;
        }
        for (size_t k = i; ok && k < h->count; k++) {
            const header *z = &h->headers[k];
            if (z->name_length != y->name_length || strncasecmp(z->name, y->name, y->name_length) != 0) {
                continue;
            }
            const char *value = z->value;
            size_t value_length = z->value_length;
            if (name_is(z, "connection")) {
                says_close |= has_token(z, "close");
                backend_close |= has_token(z, "close");
                if (backend_http10 && has_token(z, "keep-alive")) {
                    backend_close = false;
                }
                if (insert != NULL) {
                    if (inserted) {
                        continue; /* HeaderMap::insert drops the other values */
                    }
                    inserted = true;
                    value = insert;
                    value_length = strlen(insert);
                }
            } else if (name_is(z, "date")) {
                has_date = true;
            }
            char name[256];
            size_t n = z->name_length < sizeof name ? z->name_length : sizeof name;
            for (size_t c = 0; c < n; c++) {
                char ch = z->name[c];
                name[c] = ch >= 'A' && ch <= 'Z' ? (char) (ch + 32) : ch;
            }
            ok = out_add(rs, name, n) && out_add(rs, ": ", 2) && out_add(rs, value, value_length) && out_add(rs, "\r\n", 2);
        }
    }
    if (insert != NULL && !inserted) {
        ok = ok && out_str(rs, "connection: ") && out_str(rs, insert) && out_str(rs, "\r\n");
    }
    if (insert != NULL) {
        says_close = strcmp(insert, "close") == 0; /* the value hyper writes decides */
    }
    /* unknown length: hyper answers HTTP/1.1 chunked and keeps the connection */
    x->rechunk = mode == F_CLOSE && !version10;
    if (ok && x->rechunk) {
        ok = out_str(rs, "transfer-encoding: chunked\r\n");
    }
    if (ok && !has_date && status != 101) {
        ok = out_str(rs, "date: ") && out_str(rs, date_header) && out_str(rs, "\r\n");
    }
    ok = ok && out_str(rs, "\r\n");
    if (!ok) {
        return false;
    }
    x->response_started = true;
    rs->mode = mode;
    rs->remaining = length;
    rs->head_done = true;
    rs->body_done = mode == F_NONE;
    x->rs_close_backend = backend_close;
    if (mode == F_CLOSE && !x->rechunk) {
        x->close_after = true; /* close-delimited to an HTTP/1.0 client: the end is the close */
    }
    if (says_close) {
        x->close_after = true; /* hyper closes after a response carrying `connection: close` */
    }
    if (status == 101) {
        x->phase = P_TUNNEL;
        x->rq.mode = F_TUNNEL;
        x->rq.head_done = true;
        x->rq.body_done = false;
        x->rq.remaining = 0;
    }
    return true;
}

static void update_interest(exchange *x)
{
    uint32_t client = 0, backend = 0;
    flow *rq = &x->rq, *rs = &x->rs;
    bool client_pending = rs->out_sent < rs->out_length || rs->forward > 0;
    bool backend_pending = rq->out_sent < rq->out_length || rq->forward > 0;
    switch (x->phase) {
    case P_HEAD:
        client = EPOLLIN;
        backend = EPOLLRDHUP; /* an attached idle backend that closes is dropped */
        break;
    case P_PROXY:
        if (!rq->body_done && !rq->eof) {
            client = EPOLLIN;
        } else {
            client = EPOLLRDHUP;
        }
        if (x->backend_connecting) {
            backend = EPOLLOUT;
        } else if (!rs->eof) {
            backend = EPOLLIN | EPOLLRDHUP;
        }
        break;
    case P_TUNNEL:
        if (!rq->eof && (rq->buf == NULL || rq->end < rq->cap)) {
            client = EPOLLIN;
        }
        if (!rs->eof) {
            backend = EPOLLIN;
        }
        break;
    case P_H2:
        if (!rq->eof) {
            client = EPOLLIN;
        }
        break;
    case P_LOCAL:
    case P_CLOSING:
        break;
    }
    if (client_pending) {
        client |= EPOLLOUT;
        client &= ~(uint32_t) EPOLLIN; /* back-pressure while the client is slow */
        if (x->phase == P_TUNNEL && !rq->eof) {
            client |= EPOLLIN;
        }
    }
    if (backend_pending && !x->backend_connecting && x->backend.fd >= 0) {
        backend |= EPOLLOUT;
    }
    /* no more room for client bytes: wait until the backend took some */
    if (rq->buf != NULL && rq->end == rq->cap && rq->start == 0 && x->phase != P_HEAD) {
        client &= ~(uint32_t) EPOLLIN;
    }
    if (rs->buf != NULL && rs->end == rs->cap && rs->start == 0) {
        backend &= ~(uint32_t) (EPOLLIN | EPOLLRDHUP);
    }
    watch(&x->client, client);
    if (x->backend.fd >= 0) {
        watch(&x->backend, backend);
    }
}


/* ---- cleartext HTTP/2 (prior knowledge) ----
 *
 * hyper's auto server takes the HTTP/2 preface on the same port, and the
 * connection behaves like hyper's (h2 crate) server: same SETTINGS (without
 * RFC 8441's extended CONNECT: the pools speak HTTP/1.1), windows and
 * replies. Every stream is proxied as one HTTP/1.1 request:
 *
 *  - Its head (:method, :path, the fields, :authority as host when the client
 *    sent no host, cookie fields joined with "; ") becomes an HTTP/1.1 head
 *    that goes through begin_request like an HTTP/1.1 client's: same routes,
 *    x-pam-worker-pool / x-forwarded-* rewriting, local 503s, 431 past
 *    MAX_HEADERS fields or MAX_HEAD bytes, and the same backend keep-alive
 *    pool (a stream takes a pool connection for its exchange only).
 *  - A body without content-length goes to the pool chunked. Received DATA
 *    goes back to the flow-control windows once the pool took it (at most
 *    H2_LOW_WATER still pending), so a slow pool stalls the client's stream.
 *  - The response head becomes HEADERS (lowercase names, connection-specific
 *    fields dropped, date added when missing); the payload (de-chunked) goes
 *    out as DATA as it arrives, the pool is not read while H2_HIGH_WATER
 *    bytes wait for the client.
 *  - A stream the client resets, or a connection it closes, closes the pool
 *    connections of its unfinished exchanges (hyper drops the request
 *    future, the worker sees the disconnect). A pool that fails before the
 *    response head: 503 as for HTTP/1.1; after it: RST_STREAM INTERNAL_ERROR.
 *  - nghttp2 callbacks record state and mark streams; streams move after
 *    nghttp2_session_mem_recv() returned. A pool event moves its stream and
 *    marks the connection, whose frames are written once per epoll batch
 *    (pamc_ingress_reap).
 */

#define H2_PREFACE "PRI * HTTP/2.0\r\n\r\nSM\r\n\r\n"
#define H2_PREFACE_LENGTH 24
#define H2_WINDOW 1048576 /* hyper's default stream and connection windows */
#define H2_LOW_WATER (16 * 1024)
#define H2_HIGH_WATER (64 * 1024)
#define H2_SPARES 32 /* finished streams a connection keeps for the next ones */

static exchange *dirty_list; /* h2c connections with frames to write after the batch */

static void mark_dirty(exchange *x)
{
    if (!x->h2_dirty && !x->h2_pumping && !x->dead) {
        x->h2_dirty = true;
        x->dirty_next = dirty_list;
        dirty_list = x;
    }
}

static void stream_wake(exchange *s)
{
    s->wake = true;
    s->parent->h2_wake = true;
}

/* Appends to an out buffer whose sent prefix may be dropped first. */
static bool out_append(flow *f, const char *data, size_t length)
{
    if (f->out_sent > 0 && f->out_length + length > f->out_cap) {
        memmove(f->out, f->out + f->out_sent, f->out_length - f->out_sent);
        f->out_length -= f->out_sent;
        f->out_sent = 0;
    }
    return out_add(f, data, length);
}

/* Gives the DATA the stream received back to the flow-control windows. */
static void stream_consume(exchange *s)
{
    exchange *x = s->parent;
    if (s->unconsumed > 0 && x != NULL && x->h2 != NULL && !x->dead) {
        nghttp2_session_consume(x->h2, s->stream_id, s->unconsumed);
        mark_dirty(x);
    }
    s->unconsumed = 0;
}

/* The rest of the request body will not reach the pool. */
static void stream_drop_request(exchange *s)
{
    s->rq.out_length = s->rq.out_sent = 0;
    stream_consume(s);
}

static void stream_free(exchange *s)
{
    exchange *x = s->parent;
    if (x != NULL) {
        for (exchange **link = &x->streams; *link != NULL; link = &(*link)->sibling) {
            if (*link == s) {
                *link = s->sibling;
                break;
            }
        }
        if (x->h2 != NULL) {
            nghttp2_session_set_stream_user_data(x->h2, s->stream_id, NULL);
        }
        stream_consume(s);
    }
    if (s->backend_reusable) {
        park_backend(s); /* a finished exchange: idle and clean */
    } else {
        close_backend(s); /* unfinished: its pool connection is void (the worker sees the client leave) */
    }
    flow_release(&s->rq);
    flow_release(&s->rs);
    s->parent = NULL;
    s->dead = true;
    s->next = graveyard;
    graveyard = s;
}

/* nghttp2 closed the stream: keep it as a spare when its exchange finished
 * cleanly, otherwise free it (a reset by the client cancels the exchange). */
static void stream_close(exchange *s)
{
    exchange *x = s->parent;
    if (s->phase != P_CLOSING || s->backend.fd < 0 || !s->backend_reusable || draining || x->spare_count >= H2_SPARES) {
        stream_free(s);
        return;
    }
    for (exchange **link = &x->streams; *link != NULL; link = &(*link)->sibling) {
        if (*link == s) {
            *link = s->sibling;
            break;
        }
    }
    nghttp2_session_set_stream_user_data(x->h2, s->stream_id, NULL);
    stream_consume(s);
    flow_next(&s->rq);
    flow_next(&s->rs);
    s->rq.out_length = s->rq.out_sent = 0;
    s->rs.out_length = s->rs.out_sent = 0;
    s->rq.body_done = s->rs.eof = s->rs.error = s->rq.error = false;
    s->stream_id = 0;
    s->field_count = 0;
    s->fields_too_large = s->rq_chunked_out = s->body_eof = s->deferred = s->wake = false;
    s->phase = P_HEAD;
    s->sibling = x->spares;
    x->spares = s;
    x->spare_count++;
}

static void stream_interest(exchange *s)
{
    if (s->backend.fd < 0) {
        return;
    }
    flow *rq = &s->rq, *rs = &s->rs;
    uint32_t events = 0;
    if (s->phase != P_PROXY) {
        events = EPOLLIN | EPOLLRDHUP; /* idle: anything the pool sends or a close drops it */
    } else if (s->backend_connecting) {
        events = EPOLLOUT;
    } else {
        if (rq->out_sent < rq->out_length) {
            events |= EPOLLOUT;
        }
        if (!rs->eof && rs->out_length - rs->out_sent < H2_HIGH_WATER && !(rs->buf != NULL && rs->end == rs->cap && rs->start == 0)) {
            events |= EPOLLIN | EPOLLRDHUP;
        }
    }
    watch(&s->backend, events);
}

/* DATA frames from the payload waiting in rs.out. */
static ssize_t stream_read_body(nghttp2_session *session, int32_t stream_id, uint8_t *buf, size_t length, uint32_t *flags,
                                nghttp2_data_source *source, void *user_data)
{
    (void) session;
    (void) stream_id;
    (void) user_data;
    exchange *s = source->ptr;
    flow *rs = &s->rs;
    size_t available = rs->out_length - rs->out_sent;
    if (available == 0 && !s->body_eof) {
        s->deferred = true;
        return NGHTTP2_ERR_DEFERRED;
    }
    size_t n = available < length ? available : length;
    memcpy(buf, rs->out + rs->out_sent, n);
    rs->out_sent += n;
    if (rs->out_sent == rs->out_length) {
        rs->out_sent = rs->out_length = 0;
    }
    if (s->body_eof && rs->out_length == 0) {
        *flags |= NGHTTP2_DATA_FLAG_EOF;
    }
    if (available >= H2_HIGH_WATER && available - n < H2_HIGH_WATER && s->backend.fd >= 0) {
        stream_wake(s); /* room again: read the pool */
    }
    return (ssize_t) n;
}

static bool stream_payload(exchange *s, const char *data, size_t length)
{
    return out_append(&s->rs, data, length);
}

#define NV(n, v, l) {(uint8_t *) (n), (uint8_t *) (v), sizeof(n) - 1, (l), NGHTTP2_NV_FLAG_NONE}

/* local_response for a stream (400, 431, 503). */
static void stream_local(exchange *s, int status, const char *body)
{
    exchange *x = s->parent;
    s->phase = P_LOCAL;
    s->backend_reusable = false;
    close_backend(s);
    stream_drop_request(s);
    flow *rs = &s->rs;
    rs->out_length = rs->out_sent = 0;
    rs->head_done = rs->body_done = true;
    s->body_eof = true;
    size_t length = strlen(body);
    if (!out_add(rs, body, length)) {
        nghttp2_submit_rst_stream(x->h2, NGHTTP2_FLAG_NONE, s->stream_id, NGHTTP2_INTERNAL_ERROR);
        s->phase = P_CLOSING;
        return;
    }
    char status_text[8], length_text[24];
    snprintf(status_text, sizeof status_text, "%d", status);
    snprintf(length_text, sizeof length_text, "%zu", length);
    nghttp2_nv headers[4];
    size_t count = 0;
    headers[count++] = (nghttp2_nv) NV(":status", status_text, strlen(status_text));
    if (length > 0) {
        headers[count++] = (nghttp2_nv) NV("content-type", "application/json", 16);
    }
    headers[count++] = (nghttp2_nv) NV("content-length", length_text, strlen(length_text));
    headers[count++] = (nghttp2_nv) NV("date", date_header, strlen(date_header));
    nghttp2_data_provider provider = {.source.ptr = s, .read_callback = stream_read_body};
    nghttp2_submit_response(x->h2, s->stream_id, headers, count, length > 0 ? &provider : NULL);
    mark_dirty(x);
}

/* The pool's response head: 1 submitted, 0 interim (skipped), -1 unusable. */
static int stream_begin_response(exchange *s, const head *h)
{
    flow *rs = &s->rs;
    const char *line = h->first;
    if (h->first_length < 12 || memcmp(line, "HTTP/1.", 7) != 0 || line[8] != ' ') {
        return -1;
    }
    int status = (line[9] - '0') * 100 + (line[10] - '0') * 10 + (line[11] - '0');
    if (status < 100 || status > 999) {
        return -1;
    }
    int mode = F_NONE;
    uint64_t length = 0;
    if (!framing(h, false, &mode, &length)) {
        return -1;
    }
    if (status < 200) {
        return status == 101 ? -1 : 0; /* no upgrade on a stream; interim heads are skipped (hyper's client) */
    }
    if (s->head_request || status == 204 || status == 304) {
        mode = F_NONE;
    }
    bool backend_http10 = line[7] == '0';
    bool backend_close = backend_http10;
    bool has_date = false;
    char status_text[4] = {line[9], line[10], line[11], '\0'};
    nghttp2_nv nva[MAX_HEADERS + 2];
    size_t count = 0;
    nva[count++] = (nghttp2_nv) NV(":status", status_text, 3);
    for (size_t i = 0; i < h->count; i++) {
        const header *y = &h->headers[i];
        if (name_is(y, "connection")) {
            backend_close |= has_token(y, "close");
            if (backend_http10 && has_token(y, "keep-alive")) {
                backend_close = false;
            }
            continue;
        }
        if (name_is(y, "keep-alive") || name_is(y, "proxy-connection") || name_is(y, "transfer-encoding") || name_is(y, "upgrade")
            || (name_is(y, "te") && !(y->value_length == 8 && strncasecmp(y->value, "trailers", 8) == 0))) {
            continue; /* connection-specific: not valid in HTTP/2 */
        }
        has_date |= name_is(y, "date");
        /* the head is in rs.buf, consumed right after: lowercase in place */
        char *name = (char *) y->name;
        for (size_t c = 0; c < y->name_length; c++) {
            if (name[c] >= 'A' && name[c] <= 'Z') {
                name[c] = (char) (name[c] + 32);
            }
        }
        nva[count++] = (nghttp2_nv){(uint8_t *) name, (uint8_t *) y->value, y->name_length, y->value_length, NGHTTP2_NV_FLAG_NONE};
    }
    if (!has_date) {
        nva[count++] = (nghttp2_nv) NV("date", date_header, strlen(date_header));
    }
    rs->mode = mode;
    rs->remaining = length;
    rs->head_done = true;
    rs->body_done = mode == F_NONE;
    s->body_eof = rs->body_done;
    s->rs_close_backend = backend_close;
    s->response_started = true;
    nghttp2_data_provider provider = {.source.ptr = s, .read_callback = stream_read_body};
    return nghttp2_submit_response(s->parent->h2, s->stream_id, nva, count, mode == F_NONE ? NULL : &provider) == 0 ? 1 : -1;
}

#undef NV

/* Moves one stream's exchange with its pool forward. Never frees it: only
 * nghttp2's stream close (or the connection's end) does. */
static void stream_step(exchange *s)
{
    exchange *x = s->parent;
    flow *rq = &s->rq, *rs = &s->rs;
    if (s->phase == P_PROXY && s->backend.fd >= 0 && !s->backend_connecting) {
        if (rq->out_sent < rq->out_length && flush(rq, s->backend.fd) < 0) {
            rs->eof = true; /* the pool closed: whatever it answered decides below */
            stream_drop_request(s);
        }
        if (rq->out_sent == rq->out_length) {
            rq->out_sent = rq->out_length = 0;
        }
        if (s->unconsumed > 0 && rq->out_length - rq->out_sent <= H2_LOW_WATER) {
            stream_consume(s);
        }
    }
    if (s->phase == P_PROXY && !rs->head_done) {
        while (rs->start < rs->end) {
            head h;
            int parsed = parse_head(rs->buf + rs->start, rs->end - rs->start, &h);
            if (parsed == 0) {
                break;
            }
            int begun = parsed < 0 ? -1 : stream_begin_response(s, &h);
            if (begun < 0) {
                unavailable(s, ERROR_SEND);
                goto done;
            }
            rs->start += h.length;
            if (begun == 1) {
                break;
            }
        }
        if (!rs->head_done && rs->eof) {
            /* closed before a response (hyper: IncompleteMessage; not retried once sent) */
            unavailable(s, ERROR_SEND);
            goto done;
        }
    }
    if (s->phase == P_PROXY && rs->head_done) {
        if (!rs->body_done && rs->out_length - rs->out_sent < H2_HIGH_WATER) {
            classify(rs, stream_payload, s);
            rs->start += rs->forward;
            rs->forward = 0;
            if (rs->start == rs->end) {
                rs->start = rs->end = 0;
            }
            if (rs->error || (!rs->body_done && rs->eof && rs->start == rs->end)) {
                /* malformed or truncated: the client must not take it as complete */
                s->backend_reusable = false;
                close_backend(s);
                stream_drop_request(s);
                nghttp2_submit_rst_stream(x->h2, NGHTTP2_FLAG_NONE, s->stream_id, NGHTTP2_INTERNAL_ERROR);
                s->phase = P_CLOSING;
                goto done;
            }
        }
        if (rs->body_done) {
            s->body_eof = true;
            bool request_done = rq->body_done && rq->out_sent == rq->out_length;
            s->backend_reusable = request_done && !s->rs_close_backend && rs->mode != F_CLOSE && !rs->eof && rs->start == rs->end;
            if (!s->backend_reusable) {
                close_backend(s);
            } /* else it stays attached for the next stream (stream_close) */
            if (!request_done) {
                stream_drop_request(s);
            }
            s->phase = P_CLOSING; /* the payload left in rs.out still goes out */
        }
        if (s->deferred && (rs->out_length > rs->out_sent || s->body_eof)) {
            s->deferred = false;
            nghttp2_session_resume_data(x->h2, s->stream_id);
        }
    }
done:
    stream_interest(s);
    mark_dirty(x);
}

static void on_stream_backend(exchange *s, uint32_t events)
{
    if (s->phase != P_PROXY) {
        /* an idle attached pool connection closed or sent bytes out of turn */
        s->backend_reusable = false;
        close_backend(s);
        return;
    }
    if (s->backend_connecting) {
        if (!(events & (EPOLLOUT | EPOLLERR | EPOLLHUP))) {
            return;
        }
        int error = 0;
        socklen_t length = sizeof error;
        getsockopt(s->backend.fd, SOL_SOCKET, SO_ERROR, &error, &length);
        if (error != 0) {
            unavailable(s, ERROR_CONNECT);
            return;
        }
        s->backend_connecting = false;
    }
    if ((events & (EPOLLIN | EPOLLRDHUP | EPOLLHUP | EPOLLERR)) && s->phase == P_PROXY && fill(&s->rs, s->backend.fd) < 0) {
        s->rs.eof = true;
    }
    stream_step(s);
}

/* The request head is in: turn it into an HTTP/1.1 head for begin_request. */
static void stream_begin(exchange *s, bool end_stream)
{
    if (s->fields_too_large) {
        local_response(s, 431, "Request Header Fields Too Large", "", true);
        return;
    }
    /* rs.out holds the fields as name\0value\0 pairs (h2_on_header). The
     * head built here points into it: begin_request only resets rs.out's
     * length (flow_next) and writes the upstream head to rq.out, and every
     * local response it gives ends it. */
    flow *rs = &s->rs;
    size_t method = 0, method_length = 0, path = 0, path_length = 0, authority = 0, authority_length = 0;
    bool has_method = false, has_path = false, has_authority = false, has_host = false, has_length = false;
    size_t cookies = 0, regular = 0;
    for (size_t p = 0; p < rs->out_length;) {
        const char *name = rs->out + p;
        size_t name_length = strlen(name);
        size_t value = p + name_length + 1;
        size_t value_length = strlen(rs->out + value);
        p = value + value_length + 1;
        if (name[0] == ':') {
            if (name_length == 7 && memcmp(name, ":method", 7) == 0) {
                method = value, method_length = value_length, has_method = true;
            } else if (name_length == 5 && memcmp(name, ":path", 5) == 0) {
                path = value, path_length = value_length, has_path = true;
            } else if (name_length == 10 && memcmp(name, ":authority", 10) == 0) {
                authority = value, authority_length = value_length, has_authority = true;
            }
            continue;
        }
        regular++;
        has_host |= name_length == 4 && memcmp(name, "host", 4) == 0;
        has_length |= name_length == 14 && memcmp(name, "content-length", 14) == 0;
        cookies += name_length == 6 && memcmp(name, "cookie", 6) == 0;
    }
    if (!has_method || !has_path) {
        local_response(s, 400, "Bad Request", "", true); /* CONNECT: no tunnels through the pools */
        return;
    }
    size_t fields_end = rs->out_length;
    /* the request line, then the cookie fields joined (RFC 9113 8.2.3) */
    size_t line = rs->out_length;
    bool ok = out_add(rs, rs->out + method, method_length) && out_add(rs, " ", 1) && out_add(rs, rs->out + path, path_length)
              && out_add(rs, " HTTP/1.1", 9);
    size_t line_length = rs->out_length - line;
    size_t cookie = rs->out_length;
    if (ok && cookies > 1) {
        bool first = true;
        for (size_t p = 0; ok && p < fields_end;) {
            const char *name = rs->out + p;
            size_t name_length = strlen(name);
            size_t value = p + name_length + 1;
            size_t value_length = strlen(rs->out + value);
            p = value + value_length + 1;
            if (name_length == 6 && memcmp(name, "cookie", 6) == 0) {
                ok = (first || out_add(rs, "; ", 2)) && out_add(rs, rs->out + value, value_length);
                first = false;
            }
        }
    }
    size_t cookie_length = rs->out_length - cookie;
    if (!ok) {
        local_response(s, 503, "Service Unavailable", "{\"error\":\"PAM worker pool unavailable\"}", true);
        return;
    }
    s->rq_chunked_out = !end_stream && !has_length;
    size_t extra = (cookies > 1) + (!has_host && has_authority) + s->rq_chunked_out;
    if (regular - (cookies > 1 ? cookies : 0) + extra > MAX_HEADERS) {
        local_response(s, 431, "Request Header Fields Too Large", "", true);
        return;
    }
    /* rs.out is final: point into it */
    const char *base = rs->out;
    head h;
    h.first = base + line;
    h.first_length = line_length;
    h.count = 0;
    h.length = 0;
    for (size_t p = 0; p < fields_end;) {
        const char *name = base + p;
        size_t name_length = strlen(name);
        const char *value = name + name_length + 1;
        size_t value_length = strlen(value);
        p = (size_t) (value + value_length + 1 - base);
        if (name[0] == ':' || (cookies > 1 && name_length == 6 && memcmp(name, "cookie", 6) == 0)) {
            continue;
        }
        h.headers[h.count++] = (header){name, value, name_length, value_length};
    }
    if (cookies > 1) {
        h.headers[h.count++] = (header){"cookie", base + cookie, 6, cookie_length};
    }
    if (!has_host && has_authority) {
        h.headers[h.count++] = (header){"host", base + authority, 4, authority_length};
    }
    if (s->rq_chunked_out) {
        h.headers[h.count++] = (header){"transfer-encoding", "chunked", 17, 7};
    }
    begin_request(s, &h);
    s->expect_continue = false;
    if (s->phase == P_PROXY) {
        stream_wake(s);
    }
}

static int h2_on_begin_headers(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    exchange *x = user_data;
    if (frame->hd.type != NGHTTP2_HEADERS || frame->headers.cat != NGHTTP2_HCAT_REQUEST) {
        return 0;
    }
    exchange *s = x->spares;
    if (s != NULL) {
        /* a finished stream, with its pool connection still attached (begin_request reuses it) */
        x->spares = s->sibling;
        x->spare_count--;
    } else {
        s = calloc(1, sizeof *s);
        if (s == NULL) {
            return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
        }
        s->client = (peer){{K_CLIENT}, -1, 0};
        s->backend = (peer){{K_STREAM_BACKEND}, -1, 0};
        s->route = -1;
    }
    s->phase = P_HEAD;
    s->parent = x;
    s->stream_id = frame->hd.stream_id;
    memcpy(s->peer_ip, x->peer_ip, sizeof s->peer_ip);
    s->sibling = x->streams;
    x->streams = s;
    nghttp2_session_set_stream_user_data(session, frame->hd.stream_id, s);
    return 0;
}

static int h2_on_header(nghttp2_session *session, const nghttp2_frame *frame, const uint8_t *name, size_t name_length,
                        const uint8_t *value, size_t value_length, uint8_t flags, void *user_data)
{
    (void) flags;
    (void) user_data;
    if (frame->hd.type != NGHTTP2_HEADERS) {
        return 0;
    }
    exchange *s = nghttp2_session_get_stream_user_data(session, frame->hd.stream_id);
    if (s == NULL || s->phase != P_HEAD || s->fields_too_large) {
        return 0; /* trailers are not forwarded (hyper's HTTP/1 client drops them) */
    }
    if (s->field_count >= MAX_HEADERS + 8 || s->rs.out_length + name_length + value_length + 2 > MAX_HEAD) {
        s->fields_too_large = true;
        return 0;
    }
    /* collected in rs.out, unused until the response (see stream_begin) */
    if (!out_add(&s->rs, (const char *) name, name_length) || !out_add(&s->rs, "", 1)
        || !out_add(&s->rs, (const char *) value, value_length) || !out_add(&s->rs, "", 1)) {
        return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
    }
    s->field_count++;
    return 0;
}

static int h2_on_frame_recv(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    (void) user_data;
    if (frame->hd.type != NGHTTP2_HEADERS && frame->hd.type != NGHTTP2_DATA) {
        return 0;
    }
    exchange *s = nghttp2_session_get_stream_user_data(session, frame->hd.stream_id);
    if (s == NULL) {
        return 0;
    }
    bool end_stream = (frame->hd.flags & NGHTTP2_FLAG_END_STREAM) != 0;
    if (frame->hd.type == NGHTTP2_HEADERS && frame->headers.cat == NGHTTP2_HCAT_REQUEST) {
        stream_begin(s, end_stream);
        return 0;
    }
    if (end_stream && s->phase == P_PROXY && !s->rq.body_done) {
        if (s->rq_chunked_out && !out_append(&s->rq, "0\r\n\r\n", 5)) {
            return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
        }
        s->rq.body_done = true;
        stream_wake(s);
    }
    return 0;
}

static int h2_on_data_chunk_recv(nghttp2_session *session, uint8_t flags, int32_t stream_id, const uint8_t *data, size_t length,
                                 void *user_data)
{
    (void) flags;
    (void) user_data;
    exchange *s = nghttp2_session_get_stream_user_data(session, stream_id);
    if (s == NULL || s->phase != P_PROXY || s->rq.body_done) {
        nghttp2_session_consume(session, stream_id, length); /* answered already: discarded */
        return 0;
    }
    flow *rq = &s->rq;
    bool ok;
    if (s->rq_chunked_out) {
        char size[24];
        int n = snprintf(size, sizeof size, "%zx\r\n", length);
        ok = out_append(rq, size, (size_t) n) && out_add(rq, (const char *) data, length) && out_add(rq, "\r\n", 2);
    } else {
        ok = out_append(rq, (const char *) data, length);
    }
    if (!ok) {
        nghttp2_session_consume(session, stream_id, length);
        return NGHTTP2_ERR_TEMPORAL_CALLBACK_FAILURE;
    }
    s->unconsumed += length;
    stream_wake(s);
    return 0;
}

static int h2_on_frame_send(nghttp2_session *session, const nghttp2_frame *frame, void *user_data)
{
    (void) user_data;
    /* answered while the request body is still open: hyper's h2 resets the
     * stream with NO_ERROR (RFC 9113 8.1) once the response ended */
    if ((frame->hd.type == NGHTTP2_DATA || frame->hd.type == NGHTTP2_HEADERS) && (frame->hd.flags & NGHTTP2_FLAG_END_STREAM)) {
        int state = nghttp2_session_get_stream_remote_close(session, frame->hd.stream_id);
        if (state == 0) {
            nghttp2_submit_rst_stream(session, NGHTTP2_FLAG_NONE, frame->hd.stream_id, NGHTTP2_NO_ERROR);
        }
    }
    return 0;
}

static int h2_on_stream_close(nghttp2_session *session, int32_t stream_id, uint32_t error_code, void *user_data)
{
    (void) error_code;
    (void) user_data;
    exchange *s = nghttp2_session_get_stream_user_data(session, stream_id);
    if (s != NULL) {
        stream_close(s);
    }
    return 0;
}

static nghttp2_session_callbacks *h2_callbacks;

static bool h2_start(exchange *x)
{
    if (h2_callbacks == NULL) {
        if (nghttp2_session_callbacks_new(&h2_callbacks) != 0) {
            return false;
        }
        nghttp2_session_callbacks_set_on_begin_headers_callback(h2_callbacks, h2_on_begin_headers);
        nghttp2_session_callbacks_set_on_header_callback(h2_callbacks, h2_on_header);
        nghttp2_session_callbacks_set_on_frame_recv_callback(h2_callbacks, h2_on_frame_recv);
        nghttp2_session_callbacks_set_on_data_chunk_recv_callback(h2_callbacks, h2_on_data_chunk_recv);
        nghttp2_session_callbacks_set_on_frame_send_callback(h2_callbacks, h2_on_frame_send);
        nghttp2_session_callbacks_set_on_stream_close_callback(h2_callbacks, h2_on_stream_close);
    }
    nghttp2_option *option = NULL;
    if (nghttp2_option_new(&option) != 0) {
        return false;
    }
    nghttp2_option_set_max_reserved_remote_streams(option, 0);
    nghttp2_option_set_no_auto_window_update(option, 1); /* see stream_consume */
    int rc = nghttp2_session_server_new2(&x->h2, h2_callbacks, x, option);
    nghttp2_option_del(option);
    if (rc != 0) {
        x->h2 = NULL;
        return false;
    }
    /* hyper 1.x server defaults, in the order the h2 crate writes them */
    nghttp2_settings_entry settings[] = {
        {NGHTTP2_SETTINGS_MAX_CONCURRENT_STREAMS, 200},
        {NGHTTP2_SETTINGS_INITIAL_WINDOW_SIZE, H2_WINDOW},
        {NGHTTP2_SETTINGS_MAX_FRAME_SIZE, 16384},
        {NGHTTP2_SETTINGS_MAX_HEADER_LIST_SIZE, 16384},
    };
    nghttp2_submit_settings(x->h2, NGHTTP2_FLAG_NONE, settings, sizeof settings / sizeof settings[0]);
    x->phase = P_H2;
    x->served = true;
    return true;
}

/* Feeds the client's bytes, moves the marked streams, queues nghttp2's
 * output. False: x was freed. */
static bool h2_pump(exchange *x)
{
    flow *rq = &x->rq, *rs = &x->rs;
    x->h2_pumping = true;
    if (rq->start < rq->end) {
        ssize_t used = nghttp2_session_mem_recv(x->h2, (const uint8_t *) rq->buf + rq->start, rq->end - rq->start);
        if (used < 0) {
            exchange_abort(x);
            return false;
        }
        rq->start += (size_t) used;
        if (rq->start == rq->end) {
            rq->start = rq->end = 0;
        }
        if (!x->h2_window_sent) {
            /* the connection window grows to 1 MiB after the client's preface (h2 crate) */
            x->h2_window_sent = true;
            nghttp2_session_set_local_window_size(x->h2, NGHTTP2_FLAG_NONE, 0, H2_WINDOW);
        }
    }
    if (draining && !x->h2_goaway) {
        x->h2_goaway = true;
        nghttp2_submit_goaway(x->h2, NGHTTP2_FLAG_NONE, nghttp2_session_get_last_proc_stream_id(x->h2), NGHTTP2_NO_ERROR,
                              NULL, 0);
    }
    for (int round = 0; round < 64; round++) {
        if (x->h2_wake) {
            x->h2_wake = false;
            for (exchange *s = x->streams; s != NULL; s = s->sibling) {
                if (s->wake) {
                    s->wake = false;
                    stream_step(s);
                }
            }
        }
        if (rs->out_sent == rs->out_length) {
            rs->out_sent = rs->out_length = 0;
        }
        while (rs->out_length - rs->out_sent < 64 * 1024) {
            const uint8_t *data = NULL;
            ssize_t n = nghttp2_session_mem_send(x->h2, &data);
            if (n < 0) {
                exchange_abort(x);
                return false;
            }
            if (n == 0) {
                break;
            }
            if (!out_add(rs, (const char *) data, (size_t) n)) {
                exchange_abort(x);
                return false;
            }
        }
        int moved = flush(rs, x->client.fd);
        if (moved < 0) {
            exchange_abort(x);
            return false;
        }
        if (rs->out_sent < rs->out_length || (!x->h2_wake && (moved == 0 || !nghttp2_session_want_write(x->h2)))) {
            break;
        }
    }
    x->h2_pumping = false;
    bool output_left = rs->out_sent < rs->out_length;
    if (!output_left && (rq->eof || (!nghttp2_session_want_read(x->h2) && !nghttp2_session_want_write(x->h2)))) {
        exchange_free(x);
        return false;
    }
    if (x->h2_wake) {
        mark_dirty(x);
    }
    update_interest(x);
    return true;
}

/* Moves bytes until nothing more can move. Returns false when x was freed. */
static bool pump(exchange *x)
{
    if (x->phase == P_H2) {
        return h2_pump(x);
    }
    for (int round = 0; round < 64; round++) {
        flow *rq = &x->rq, *rs = &x->rs;
        bool progress = false;
        if (x->phase == P_HEAD) {
            if (rq->start == rq->end) {
                if (rq->eof) {
                    exchange_free(x);
                    return false;
                }
                break;
            }
            if (!x->served) {
                /* hyper's auto server: the HTTP/2 preface selects h2c */
                size_t have = rq->end - rq->start;
                size_t compare = have < H2_PREFACE_LENGTH ? have : H2_PREFACE_LENGTH;
                if (memcmp(rq->buf + rq->start, H2_PREFACE, compare) == 0) {
                    if (have < H2_PREFACE_LENGTH) {
                        if (rq->eof) {
                            exchange_free(x);
                            return false;
                        }
                        break;
                    }
                    if (!h2_start(x)) {
                        exchange_abort(x);
                        return false;
                    }
                    return h2_pump(x);
                }
            }
            head h;
            int parsed = parse_head(rq->buf + rq->start, rq->end - rq->start, &h);
            if (parsed == 0) {
                if (rq->eof) {
                    exchange_free(x);
                    return false;
                }
                break;
            }
            x->idle_since = 0;
            x->served = true;
            if (parsed < 0) {
                local_response(x, parsed == -2 ? 431 : 400, parsed == -2 ? "Request Header Fields Too Large" : "Bad Request", "",
                               true);
                rq->start = rq->end;
            } else {
                rq->start += h.length;
                begin_request(x, &h);
            }
            progress = true;
        }
        if (x->phase == P_PROXY && rq->eof && !rq->body_done && rq->forward == 0) {
            exchange_abort(x); /* the client closed in the middle of its body */
            return false;
        }
        if (x->phase == P_PROXY || x->phase == P_TUNNEL) {
            classify(rq, NULL, NULL);
            if (rq->error) {
                x->close_after = true;
                if (!x->response_started) {
                    local_response(x, 400, "Bad Request", "", true);
                    close_backend(x);
                } else {
                    exchange_abort(x);
                    return false;
                }
                continue;
            }
            if (x->backend.fd >= 0 && !x->backend_connecting) {
                if (x->expect_continue) {
                    x->expect_continue = false;
                    if (!x->response_started && !out_str(rs, "HTTP/1.1 100 Continue\r\n\r\n")) {
                        exchange_abort(x);
                        return false;
                    }
                }
                int moved = flush(rq, x->backend.fd);
                if (moved < 0) {
                    if (x->phase == P_TUNNEL) {
                        exchange_abort(x);
                        return false;
                    }
                    rs->eof = true; /* handled below as an early close */
                }
                progress |= moved > 0;
            }
            if (x->phase == P_TUNNEL && rq->eof && rq->forward == 0 && x->backend.fd >= 0) {
                shutdown(x->backend.fd, SHUT_WR);
            }
        }
        if (x->phase == P_PROXY || x->phase == P_TUNNEL) {
            if (x->phase == P_PROXY && !rs->head_done && rs->start < rs->end) {
                head h;
                int parsed = parse_head(rs->buf + rs->start, rs->end - rs->start, &h);
                if (parsed < 0 || (parsed == 1 && !begin_response(x, &h))) {
                    unavailable(x, ERROR_SEND);
                    continue;
                }
                if (parsed == 1) {
                    rs->start += h.length;
                    progress = true;
                }
            }
            if (x->phase == P_PROXY && !rs->head_done && rs->eof) {
                /* closed before a response (hyper: IncompleteMessage; not retried once sent) */
                unavailable(x, ERROR_SEND);
                continue;
            }
            if (x->rechunk && rs->head_done && !rs->body_done) {
                /* the previous chunk is out: frame what came since */
                if (rs->out_sent == rs->out_length) {
                    size_t available = rs->end - rs->start;
                    rs->out_length = rs->out_sent = 0;
                    if (available > 0) {
                        char size[24];
                        int n = snprintf(size, sizeof size, "%zx\r\n", available);
                        if (!out_add(rs, size, (size_t) n) || !out_add(rs, rs->buf + rs->start, available)
                            || !out_add(rs, "\r\n", 2)) {
                            exchange_abort(x);
                            return false;
                        }
                        rs->start = rs->end = 0;
                        progress = true;
                    } else if (rs->eof) {
                        if (!out_add(rs, "0\r\n\r\n", 5)) {
                            exchange_abort(x);
                            return false;
                        }
                        rs->body_done = true;
                        progress = true;
                    }
                }
            } else {
                classify(rs, NULL, NULL);
            }
            if (rs->error) {
                exchange_abort(x);
                return false;
            }
            int moved = flush(rs, x->client.fd);
            if (moved < 0) {
                exchange_abort(x);
                return false;
            }
            progress |= moved > 0;
            if (x->phase == P_TUNNEL) {
                if (rs->eof && rs->forward == 0) {
                    shutdown(x->client.fd, SHUT_WR);
                }
                if (rq->eof && rs->eof && rq->forward == 0 && rs->forward == 0) {
                    exchange_abort(x);
                    return false;
                }
            } else if (rs->head_done && rs->out_sent == rs->out_length && rs->chunk_state == -1) {
                /* interim response forwarded: wait for the final head */
                rs->head_done = false;
                rs->body_done = false;
                rs->chunk_state = CS_SIZE;
                rs->out_length = rs->out_sent = 0;
                progress = true;
            } else if (rs->head_done && rs->body_done && rs->forward == 0 && rs->out_sent == rs->out_length) {
                /* response complete */
                bool request_done = rq->body_done && rq->forward == 0 && rq->out_sent == rq->out_length;
                x->backend_reusable = request_done && !x->rs_close_backend && rs->mode != F_CLOSE && !rs->eof;
                if (!x->backend_reusable) {
                    close_backend(x);
                }
                if (!request_done || !x->client_keep_alive || x->close_after) {
                    exchange_free(x);
                    return false;
                }
                flow_next(rq);
                flow_next(rs);
                x->phase = P_HEAD;
                x->idle_since = now_ms();
                progress = true;
            } else if (rs->eof && !rs->body_done && !x->rechunk) {
                exchange_abort(x); /* truncated response */
                return false;
            }
        }
        if (x->phase == P_LOCAL) {
            int moved = flush(rs, x->client.fd);
            if (moved < 0) {
                exchange_free(x);
                return false;
            }
            if (rs->out_sent == rs->out_length) {
                /* a local answer to a request whose body is still coming closes */
                bool consumed = rq->body_done && rq->forward == 0;
                if (x->close_after || !x->client_keep_alive || !consumed) {
                    exchange_free(x);
                    return false;
                }
                flow_next(rq);
                flow_next(rs);
                x->phase = P_HEAD;
                x->idle_since = now_ms();
                progress = true;
            } else {
                progress |= moved > 0;
            }
            /* discard a body we will not forward */
        }
        if (!progress) {
            break;
        }
    }
    update_interest(x);
    return true;
}

static void on_client(exchange *x, uint32_t events)
{
    if (events & (EPOLLIN | EPOLLRDHUP | EPOLLHUP | EPOLLERR)) {
        if (x->phase == P_PROXY && (x->rq.body_done || x->rq.eof)) {
            if (events & (EPOLLRDHUP | EPOLLHUP | EPOLLERR)) {
                /* the client left while its request runs: cancel it (hyper drops the future) */
                exchange_abort(x);
                return;
            }
        } else if (x->phase != P_LOCAL && x->phase != P_CLOSING) {
            if (fill(&x->rq, x->client.fd) < 0) {
                exchange_abort(x);
                return;
            }
        }
    }
    pump(x);
}

static void on_backend(exchange *x, uint32_t events)
{
    if (x->backend_connecting) {
        if (!(events & (EPOLLOUT | EPOLLERR | EPOLLHUP))) {
            return;
        }
        int error = 0;
        socklen_t length = sizeof error;
        getsockopt(x->backend.fd, SOL_SOCKET, SO_ERROR, &error, &length);
        if (error != 0) {
            unavailable(x, ERROR_CONNECT);
            pump(x);
            return;
        }
        x->backend_connecting = false;
    }
    if (events & (EPOLLIN | EPOLLRDHUP | EPOLLHUP | EPOLLERR)) {
        if (x->phase == P_HEAD) {
            /* the attached idle backend closed: forget it */
            close_backend(x);
            update_interest(x);
            return;
        }
        if (fill(&x->rs, x->backend.fd) < 0) {
            x->rs.eof = true;
        }
    }
    pump(x);
}

static void on_accept(void)
{
    for (int i = 0; i < 128; i++) {
        struct sockaddr_storage address;
        socklen_t length = sizeof address;
        int fd = accept4(listener.fd, (struct sockaddr *) &address, &length, SOCK_NONBLOCK | SOCK_CLOEXEC);
        if (fd < 0) {
            if (errno == EINTR || errno == ECONNABORTED) {
                continue;
            }
            if (errno == EMFILE || errno == ENFILE || errno == ENOBUFS || errno == ENOMEM) {
                watch(&listener, 0);
                accept_paused = true;
            }
            return;
        }
        exchange *x = calloc(1, sizeof *x);
        if (x == NULL) {
            close(fd);
            continue;
        }
        int one = 1;
        setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
        x->client = (peer){{K_CLIENT}, fd, 0};
        x->backend = (peer){{K_BACKEND}, -1, 0};
        x->route = -1;
        x->phase = P_HEAD;
        x->idle_since = now_ms();
        if (address.ss_family == AF_INET6) {
            inet_ntop(AF_INET6, &((struct sockaddr_in6 *) &address)->sin6_addr, x->peer_ip, sizeof x->peer_ip);
        } else {
            inet_ntop(AF_INET, &((struct sockaddr_in *) &address)->sin_addr, x->peer_ip, sizeof x->peer_ip);
        }
        x->next = exchanges;
        if (exchanges != NULL) {
            exchanges->prev = x;
        }
        exchanges = x;
        exchange_count++;
        update_interest(x);
    }
}

void pamc_ingress_reap(void)
{
    while (dirty_list != NULL) {
        exchange *x = dirty_list;
        dirty_list = x->dirty_next;
        x->dirty_next = NULL;
        x->h2_dirty = false;
        if (!x->dead && x->h2 != NULL) {
            h2_pump(x);
        }
    }
    while (graveyard != NULL) {
        exchange *x = graveyard;
        graveyard = x->next;
        free(x);
    }
}

void pamc_ingress_event(cp_handle *handle, uint32_t events)
{
    switch (handle->kind) {
    case K_LISTENER:
        on_accept();
        break;
    case K_CLIENT: {
        exchange *x = (exchange *) ((char *) handle - offsetof(exchange, client));
        if (!x->dead && x->client.fd >= 0) {
            on_client(x, events);
        }
        break;
    }
    case K_BACKEND: {
        exchange *x = (exchange *) ((char *) handle - offsetof(exchange, backend));
        if (!x->dead && x->backend.fd >= 0) {
            on_backend(x, events);
        }
        break;
    }
    case K_STREAM_BACKEND: {
        exchange *s = (exchange *) ((char *) handle - offsetof(exchange, backend));
        if (!s->dead && s->backend.fd >= 0) {
            on_stream_backend(s, events);
        }
        break;
    }
    default:
        break;
    }
}

int pamc_ingress_bind(const struct sockaddr *address, socklen_t length)
{
    int fd = socket(address->sa_family, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return -1;
    }
    int one = 1;
    setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &one, sizeof one);
    if (bind(fd, address, length) != 0 || listen(fd, 1024) != 0) {
        int code = errno;
        close(fd);
        errno = code;
        return -1;
    }
    return fd;
}

bool pamc_ingress_start(int epoll, int listen_fd)
{
    epoll_fd = epoll;
    route_count = pamc_pool_count();
    routes = calloc(route_count > 0 ? route_count : 1, sizeof *routes);
    if (routes == NULL) {
        return false;
    }
    for (size_t i = 0; i < route_count; i++) {
        routes[i].pool = pamc_pool_get(i);
        routes[i].idle = calloc(POOL_IDLE_MAX, sizeof(idle_conn));
        if (routes[i].idle == NULL) {
            return false;
        }
    }
    update_date();
    listener.fd = listen_fd;
    listener.interest = 0;
    watch(&listener, EPOLLIN);
    return true;
}

void pamc_ingress_tick(uint64_t now)
{
    if (now - last_second < 1000) {
        return;
    }
    last_second = now;
    update_date();
    if (trim_pending && exchange_count == 0) {
        /* a burst of connections is gone: give this thread's arena back */
        trim_pending = false;
        malloc_trim(0);
    }
    if (accept_paused && listener.fd >= 0 && !draining) {
        accept_paused = false;
        watch(&listener, EPOLLIN);
    }
    for (size_t r = 0; r < route_count; r++) {
        route_pool *rp = &routes[r];
        size_t kept = 0;
        for (size_t i = 0; i < rp->idle_count; i++) {
            if (now - rp->idle[i].since >= POOL_IDLE_MS) {
                close(rp->idle[i].fd);
            } else {
                rp->idle[kept++] = rp->idle[i];
            }
        }
        rp->idle_count = kept;
    }
}

bool pamc_ingress_drain(void)
{
    if (!draining) {
        draining = true;
        if (listener.fd >= 0) {
            forget(&listener);
            close(listener.fd);
            listener.fd = -1;
        }
    }
    bool active = false;
    exchange *x = exchanges;
    while (x != NULL) {
        exchange *next = x->next;
        if (x->phase == P_HEAD && x->rq.start == x->rq.end) {
            exchange_free(x); /* idle keep-alive: closed by the graceful shutdown */
        } else if (x->phase == P_H2 && !x->h2_goaway) {
            h2_pump(x); /* GOAWAY; closes once the streams are answered */
            active = true;
        } else if (x->phase != P_TUNNEL) {
            active = true;
        }
        x = next;
    }
    return !active;
}

void pamc_ingress_close_all(void)
{
    while (exchanges != NULL) {
        exchange_abort(exchanges);
    }
    pamc_ingress_reap();
    for (size_t r = 0; r < route_count; r++) {
        for (size_t i = 0; i < routes[r].idle_count; i++) {
            close(routes[r].idle[i].fd);
        }
        free(routes[r].idle);
    }
    free(routes);
    routes = NULL;
    route_count = 0;
    if (listener.fd >= 0) {
        forget(&listener);
        close(listener.fd);
        listener.fd = -1;
    }
}
