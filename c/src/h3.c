/*
 * HTTP/3 over QUIC (RFC 9114 / RFC 9000) for TLS servers: ngtcp2 + nghttp3 on
 * the OpenSSL 3.5 QUIC TLS API (ngtcp2_crypto_ossl).
 *
 * Contract of the Rust server (src/server.rs build_http3_endpoint, run_http3,
 * handle_http3_request, advertised_http3):
 *
 * - with `http3` (default true) and tlsCert/tlsKey, every worker binds a UDP
 *   socket on the server's host:port (SO_REUSEADDR; SO_REUSEPORT in cluster
 *   workers) and serves HTTP/3 with ALPN "h3"; nothing when
 *   PAM_INTERNAL_LISTEN_ADDRESS is set (pool workers behind the ingress);
 * - TCP responses advertise it: `alt-svc: h3=":PORT"; ma=86400`;
 * - a request's body is read completely before PHP runs; more than
 *   maxBodyBytes answers 413, a body slower than bodyReadTimeoutMs 408, more
 *   than maxHeaders headers or maxHeaderBytes header bytes (name + value + 4
 *   each) 431, all with the Rust JSON error body;
 * - the worker's request hooks (metrics endpoint, rate limit, CORS, page
 *   cache, telemetry) run exactly as for HTTP/1.1 and HTTP/2; PHP sees
 *   SERVER_PROTOCOL HTTP/3 ("3");
 * - shutdown: GOAWAY, in-flight requests finish, then the connections close.
 *
 * Process model: one UDP socket per worker on the worker's event loop. QUIC
 * connections live in a CID hash table; every connection has one loop timer
 * (ngtcp2 expiry). Received packets are processed in batches (recvmmsg on Linux), then
 * every touched connection dispatches its complete requests and writes its
 * packets once, aggregated with UDP GSO.
 *
 * Built only against OpenSSL >= 3.5 (static and PGO builds); see mk/h3.mk.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <netdb.h>
#include <netinet/in.h>
#include <netinet/udp.h>
#include <arpa/inet.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/socket.h>
#include <time.h>
#include <unistd.h>

#include <ngtcp2/ngtcp2.h>
#include <ngtcp2/ngtcp2_crypto.h>
#include <ngtcp2/ngtcp2_crypto_ossl.h>
#include <nghttp3/nghttp3.h>
#include <openssl/err.h>
#include <openssl/rand.h>
#include <openssl/ssl.h>

#include "hooks.h"
#include "jsondom.h"
#include "loop.h"
#include "pamc.h"
#include "request.h"

/*
 * Linux: UDP GSO (UDP_SEGMENT), recvmmsg and IP(V6)_PKTINFO for wildcard
 * binds. Elsewhere (macOS): one sendmsg per packet, a recvmsg loop, and
 * replies leave from the kernel's choice of source address.
 */
#ifdef __linux__
#define H3_LINUX 1
#ifndef UDP_SEGMENT
#define UDP_SEGMENT 103
#endif
#else
#define H3_LINUX 0
#define mmsghdr h3_mmsghdr
struct h3_mmsghdr {
    struct msghdr msg_hdr;
    unsigned int msg_len;
};

static int h3_recvmmsg(int fd, struct mmsghdr *messages, unsigned int count, int flags, void *timeout)
{
    (void) timeout;
    unsigned int received = 0;
    while (received < count) {
        ssize_t n = recvmsg(fd, &messages[received].msg_hdr, flags);
        if (n < 0) {
            break;
        }
        messages[received++].msg_len = (unsigned int) n;
    }
    return received > 0 ? (int) received : -1;
}
#define recvmmsg h3_recvmmsg
#endif

#define SCID_LEN 18
#define RECV_BATCH 32
#define RECV_ROUNDS 8
#define RECV_SIZE 2048
#define SEND_PACKETS 16 /* packets per GSO send */
#define WRITE_ROUNDS 4  /* GSO sends per connection per round-robin pass */
#define WRITE_PASSES 64 /* passes over the connections with more to send per loop turn */
#define TX_SIZE (SEND_PACKETS * NGTCP2_MAX_UDP_PAYLOAD_SIZE)
#define MAX_CIDS 10
#define INLINE_PARTS 4
#define STREAM_BUFFER_LIMIT (1024u * 1024u) /* unacknowledged streamed bytes before PHP waits */
#define IDLE_TIMEOUT_MS 30000               /* quinn's default max_idle_timeout */

typedef struct h3_conn h3_conn;

/* A body buffer handed to nghttp3: kept until the peer acknowledged it. */
typedef struct h3_buffer {
    struct h3_buffer *next;
    char *data;
    size_t length;
    size_t offered; /* bytes given to nghttp3 */
    size_t acked;   /* bytes the peer acknowledged (<= offered) */
} h3_buffer;

typedef struct h3_stream {
    h3_conn *conn;
    int64_t id;
    struct h3_stream *prev, *next; /* conn->streams */
    struct h3_stream *next_ready;
    pamc_request *active;
    /* request head: records {u32 name length, u32 value length, name, value} */
    char *head;
    size_t head_length, head_capacity;
    size_t header_count, header_bytes;
    size_t method_at, method_length, path_at, path_length, authority_at, authority_length;
    bool has_method, has_path, has_authority, has_host;
    size_t cookie_count;
    char *cookie;
    pamc_header_view *views;
    char *body;
    size_t body_length, body_capacity;
    pamc_request_input input;
    uint64_t started_us;
    uint64_t body_deadline_ms;
    int reject; /* answer this status with the Rust JSON error instead of running PHP */
    bool head_only, headers_done, remote_done, queued, dispatched, closed, submitted, streaming, discard, eof,
        waiting_drain, has_parts;
    /* response body: full (parts into `owned`) or streamed chunks */
    char *owned;
    struct iovec inline_parts[INLINE_PARTS];
    struct iovec *parts;
    int part_count, part_index;
    size_t part_offset;
    size_t full_length, full_acked;
    h3_buffer *queue_head, *queue_tail; /* streamed chunks, oldest first (offered or not) */
    uint64_t unacked;                   /* streamed bytes not acknowledged yet */
} h3_stream;

struct h3_conn {
    ngtcp2_conn *quic;
    nghttp3_conn *http;
    ngtcp2_crypto_ossl_ctx *ossl;
    SSL *ssl;
    ngtcp2_crypto_conn_ref ref;
    ngtcp2_ccerr last_error;
    pamc_timer timer;
    struct sockaddr_storage local, remote;
    socklen_t local_length, remote_length;
    ngtcp2_cid cids[MAX_CIDS];
    size_t cid_count;
    h3_stream *streams;
    size_t stream_count;
    h3_stream *ready_head, *ready_tail;
    h3_conn *prev, *next;          /* all connections */
    h3_conn *next_touched;         /* this batch */
    h3_conn *next_dirty;           /* deferred flush */
    char *close_packet;            /* CONNECTION_CLOSE kept for the closing period */
    size_t close_length;
    uint64_t close_received, close_next;
    uint64_t close_until_ms;
    bool touched, dirty, closing, draining_period, dead, goaway;
    char remote_text[64];
    uint16_t remote_port;
};

/* ---- configuration ---- */

static bool enabled;          /* tlsCert + tlsKey + http3 (and not a pool worker) */
static bool tls_configured;
static bool stats_enabled;    /* PAM_H3_STATS=1: per-connection transport counters on close */
static bool advertise;        /* Alt-Svc on TCP responses */
static bool bind_in_worker;   /* single-process cluster: each forked worker binds */
static pamc_server_config cfg;
static uint64_t body_timeout_ms = 30000;
static SSL_CTX *ssl_ctx;
static char alt_svc_value[48];
static size_t alt_svc_length;
static uint8_t static_secret[32];

/* ---- worker state ---- */

static int udp_fd = -1;
static pamc_watch udp_watch;
static bool wildcard_v4, wildcard_v6;
static struct sockaddr_storage bound_address;
static socklen_t bound_length;
static h3_conn *connections;
static size_t connection_count, busy_connections;
static bool draining;
static h3_conn *dirty_head;
static bool flush_scheduled;
static pamc_timer body_timer;
static size_t body_waiters;
static uint8_t tx_buffer[TX_SIZE];
static char date_value[40];
static time_t date_second;

/* ---- clock ---- */

static uint64_t now_ns(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000000000ull + (uint64_t) ts.tv_nsec;
}

static uint64_t monotonic_us(void)
{
    return now_ns() / 1000u;
}

static const char *http_date(void)
{
    time_t now = time(NULL);
    if (now != date_second) {
        struct tm tm;
        gmtime_r(&now, &tm);
        strftime(date_value, sizeof date_value, "%a, %d %b %Y %H:%M:%S GMT", &tm);
        date_second = now;
    }
    return date_value;
}

/* ---- connection ID table (open addressing, CIDs are random) ---- */

typedef struct cid_slot {
    uint8_t length; /* 0: empty, 0xff: deleted */
    uint8_t data[NGTCP2_MAX_CIDLEN];
    h3_conn *conn;
} cid_slot;

static cid_slot *cid_table;
static size_t cid_capacity, cid_used, cid_deleted;

static size_t cid_hash(const uint8_t *data, size_t length)
{
    uint64_t h = 1469598103934665603ull;
    for (size_t i = 0; i < length; i++) {
        h = (h ^ data[i]) * 1099511628211ull;
    }
    return (size_t) h;
}

static bool cid_grow(void)
{
    size_t capacity = cid_capacity == 0 ? 256 : cid_capacity * 2;
    if (cid_used * 2 < cid_capacity) {
        capacity = cid_capacity; /* only tombstones: rehash in place size */
    }
    cid_slot *table = calloc(capacity, sizeof *table);
    if (table == NULL) {
        return false;
    }
    for (size_t i = 0; i < cid_capacity; i++) {
        cid_slot *s = &cid_table[i];
        if (s->length == 0 || s->length == 0xff) {
            continue;
        }
        size_t j = cid_hash(s->data, s->length) & (capacity - 1);
        while (table[j].length != 0) {
            j = (j + 1) & (capacity - 1);
        }
        table[j] = *s;
    }
    free(cid_table);
    cid_table = table;
    cid_capacity = capacity;
    cid_deleted = 0;
    return true;
}

static h3_conn *cid_find(const uint8_t *data, size_t length)
{
    if (cid_capacity == 0 || length == 0 || length > NGTCP2_MAX_CIDLEN) {
        return NULL;
    }
    size_t i = cid_hash(data, length) & (cid_capacity - 1);
    for (;;) {
        cid_slot *s = &cid_table[i];
        if (s->length == 0) {
            return NULL;
        }
        if (s->length == length && memcmp(s->data, data, length) == 0) {
            return s->conn;
        }
        i = (i + 1) & (cid_capacity - 1);
    }
}

static bool cid_insert(const ngtcp2_cid *cid, h3_conn *c)
{
    if (cid->datalen == 0 || cid->datalen > NGTCP2_MAX_CIDLEN) {
        return false;
    }
    if ((cid_used + cid_deleted + 1) * 4 >= cid_capacity * 3 && !cid_grow()) {
        return false;
    }
    size_t i = cid_hash(cid->data, cid->datalen) & (cid_capacity - 1);
    while (cid_table[i].length != 0 && cid_table[i].length != 0xff) {
        if (cid_table[i].length == cid->datalen && memcmp(cid_table[i].data, cid->data, cid->datalen) == 0) {
            cid_table[i].conn = c;
            return true;
        }
        i = (i + 1) & (cid_capacity - 1);
    }
    if (cid_table[i].length == 0xff) {
        cid_deleted--;
    }
    cid_table[i].length = (uint8_t) cid->datalen;
    memcpy(cid_table[i].data, cid->data, cid->datalen);
    cid_table[i].conn = c;
    cid_used++;
    return true;
}

static void cid_remove(const uint8_t *data, size_t length)
{
    if (cid_capacity == 0 || length == 0 || length > NGTCP2_MAX_CIDLEN) {
        return;
    }
    size_t i = cid_hash(data, length) & (cid_capacity - 1);
    for (;;) {
        cid_slot *s = &cid_table[i];
        if (s->length == 0) {
            return;
        }
        if (s->length == length && memcmp(s->data, data, length) == 0) {
            s->length = 0xff;
            s->conn = NULL;
            cid_used--;
            cid_deleted++;
            return;
        }
        i = (i + 1) & (cid_capacity - 1);
    }
}

static void conn_map_cid(h3_conn *c, const ngtcp2_cid *cid)
{
    if (!cid_insert(cid, c)) {
        return;
    }
    for (size_t i = 0; i < c->cid_count; i++) {
        if (ngtcp2_cid_eq(&c->cids[i], cid)) {
            return;
        }
    }
    if (c->cid_count < MAX_CIDS) {
        c->cids[c->cid_count++] = *cid;
    }
}

static void conn_unmap_cid(h3_conn *c, const ngtcp2_cid *cid)
{
    for (size_t i = 0; i < c->cid_count; i++) {
        if (ngtcp2_cid_eq(&c->cids[i], cid)) {
            cid_remove(cid->data, cid->datalen);
            c->cids[i] = c->cids[--c->cid_count];
            return;
        }
    }
}

/* ---- UDP output ---- */

static void sockaddr_text(const struct sockaddr *address, char *out, size_t size, uint16_t *port)
{
    out[0] = '\0';
    *port = 0;
    if (address->sa_family == AF_INET) {
        const struct sockaddr_in *v4 = (const struct sockaddr_in *) address;
        inet_ntop(AF_INET, &v4->sin_addr, out, (socklen_t) size);
        *port = ntohs(v4->sin_port);
    } else if (address->sa_family == AF_INET6) {
        const struct sockaddr_in6 *v6 = (const struct sockaddr_in6 *) address;
        if (IN6_IS_ADDR_V4MAPPED(&v6->sin6_addr)) {
            inet_ntop(AF_INET, &v6->sin6_addr.s6_addr[12], out, (socklen_t) size);
        } else {
            inet_ntop(AF_INET6, &v6->sin6_addr, out, (socklen_t) size);
        }
        *port = ntohs(v6->sin6_port);
    }
}

/* Sends `length` bytes (packets of gso_size) from `local` to `remote`. */
static void udp_send(const struct sockaddr *local, const struct sockaddr *remote, socklen_t remote_length,
                     const uint8_t *data, size_t length, size_t gso_size)
{
    struct iovec iov = {(void *) data, length};
    if (!H3_LINUX && gso_size > 0 && length > gso_size) {
        for (size_t at = 0; at < length; at += gso_size) {
            size_t take = length - at < gso_size ? length - at : gso_size;
            udp_send(local, remote, remote_length, data + at, take, 0);
        }
        return;
    }
    union {
        char buffer[128];
        struct cmsghdr align;
    } control;
    memset(&control, 0, sizeof control);
    struct msghdr msg = {
        .msg_name = (void *) remote,
        .msg_namelen = remote_length,
        .msg_iov = &iov,
        .msg_iovlen = 1,
        .msg_control = control.buffer,
        .msg_controllen = 0,
    };
    size_t used = 0;
#if H3_LINUX
    struct cmsghdr *cm = (struct cmsghdr *) control.buffer;
    if (gso_size > 0 && length > gso_size) {
        cm->cmsg_level = SOL_UDP;
        cm->cmsg_type = UDP_SEGMENT;
        cm->cmsg_len = CMSG_LEN(sizeof(uint16_t));
        uint16_t segment = (uint16_t) gso_size;
        memcpy(CMSG_DATA(cm), &segment, sizeof segment);
        used += CMSG_SPACE(sizeof(uint16_t));
        cm = (struct cmsghdr *) (control.buffer + used);
    }
    if (local != NULL && local->sa_family == AF_INET && wildcard_v4) {
        cm->cmsg_level = IPPROTO_IP;
        cm->cmsg_type = IP_PKTINFO;
        cm->cmsg_len = CMSG_LEN(sizeof(struct in_pktinfo));
        struct in_pktinfo info = {.ipi_spec_dst = ((const struct sockaddr_in *) local)->sin_addr};
        memcpy(CMSG_DATA(cm), &info, sizeof info);
        used += CMSG_SPACE(sizeof(struct in_pktinfo));
    } else if (local != NULL && local->sa_family == AF_INET6 && wildcard_v6) {
        cm->cmsg_level = IPPROTO_IPV6;
        cm->cmsg_type = IPV6_PKTINFO;
        cm->cmsg_len = CMSG_LEN(sizeof(struct in6_pktinfo));
        struct in6_pktinfo info = {.ipi6_addr = ((const struct sockaddr_in6 *) local)->sin6_addr};
        memcpy(CMSG_DATA(cm), &info, sizeof info);
        used += CMSG_SPACE(sizeof(struct in6_pktinfo));
    }
#else
    (void) local;
#endif
    msg.msg_controllen = used;
    if (used == 0) {
        msg.msg_control = NULL;
    }
    for (int attempt = 0; attempt < 2; attempt++) {
        ssize_t n = sendmsg(udp_fd, &msg, MSG_DONTWAIT);
        if (n >= 0 || errno != EINTR) {
            if (n < 0 && errno == EIO && gso_size > 0 && length > gso_size) {
                /* no GSO on this path: send the packets one by one */
                for (size_t at = 0; at < length; at += gso_size) {
                    size_t take = length - at < gso_size ? length - at : gso_size;
                    udp_send(local, remote, remote_length, data + at, take, 0);
                }
            }
            /* EAGAIN/ENOBUFS: the datagrams are lost; QUIC recovers them */
            return;
        }
    }
}

/* ---- streams ---- */

static void stream_free_request(h3_stream *s)
{
    free(s->head);
    s->head = NULL;
    s->head_length = s->head_capacity = 0;
    free(s->views);
    s->views = NULL;
    free(s->cookie);
    s->cookie = NULL;
    free(s->body);
    s->body = NULL;
    s->body_length = s->body_capacity = 0;
}

static void stream_free_response(h3_stream *s)
{
    pamc_owned_free(s->owned);
    s->owned = NULL;
    if (s->parts != NULL && s->parts != s->inline_parts) {
        free(s->parts);
    }
    s->parts = NULL;
    while (s->queue_head != NULL) {
        h3_buffer *b = s->queue_head;
        s->queue_head = b->next;
        free(b->data);
        free(b);
    }
    s->queue_tail = NULL;
}

static void body_wait_end(h3_stream *s)
{
    if (s->body_deadline_ms != 0) {
        s->body_deadline_ms = 0;
        body_waiters--;
        if (body_waiters == 0) {
            pamc_timer_stop(&body_timer);
        }
    }
}

static void stream_destroy(h3_stream *s)
{
    h3_conn *c = s->conn;
    if (s->active != NULL) {
        pamc_request *r = s->active;
        s->active = NULL;
        pamc_request_abandon(r);
    }
    body_wait_end(s);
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
    if (c->stream_count == 0 && !c->dead) {
        busy_connections--;
    }
    free(s);
}

/* ---- connection lifecycle ---- */

static void schedule_flush(h3_conn *c);

static void conn_free(h3_conn *c)
{
    pamc_timer_stop(&c->timer);
    if (stats_enabled && c->quic != NULL) {
        ngtcp2_conn_info info;
        ngtcp2_conn_get_conn_info(c->quic, &info);
        fprintf(stderr,
                "pam: h3 stats %s:%u sent=%llu lost=%llu recv=%llu cwnd=%llu srtt_us=%llu\n",
                c->remote_text, c->remote_port, (unsigned long long) info.pkt_sent, (unsigned long long) info.pkt_lost,
                (unsigned long long) info.pkt_recv, (unsigned long long) info.cwnd,
                (unsigned long long) (info.smoothed_rtt / 1000u));
    }
    while (c->streams != NULL) {
        h3_stream *s = c->streams;
        if (s->active != NULL) {
            pamc_request *r = s->active;
            s->active = NULL;
            pamc_request_abandon(r);
        }
        stream_destroy(s);
    }
    for (size_t i = 0; i < c->cid_count; i++) {
        cid_remove(c->cids[i].data, c->cids[i].datalen);
    }
    if (c->http != NULL) {
        nghttp3_conn_del(c->http);
    }
    if (c->quic != NULL) {
        ngtcp2_conn_del(c->quic);
    }
    if (c->ossl != NULL) {
        ngtcp2_crypto_ossl_ctx_del(c->ossl);
    }
    if (c->ssl != NULL) {
        SSL_set_app_data(c->ssl, NULL);
        SSL_free(c->ssl);
    }
    free(c->close_packet);
    if (c->prev != NULL) {
        c->prev->next = c->next;
    } else {
        connections = c->next;
    }
    if (c->next != NULL) {
        c->next->prev = c->prev;
    }
    if (c->dirty) {
        for (h3_conn **p = &dirty_head; *p != NULL; p = &(*p)->next_dirty) {
            if (*p == c) {
                *p = c->next_dirty;
                break;
            }
        }
    }
    connection_count--;
    free(c);
}

/* Marks the connection for release at the end of the current batch. */
static void conn_kill(h3_conn *c)
{
    if (!c->dead) {
        c->dead = true;
        if (c->stream_count > 0) {
            busy_connections--;
        }
        schedule_flush(c); /* the flush pass releases dead connections */
    }
}

static void schedule_flush(h3_conn *c);

/*
 * The loop's timers have millisecond resolution; ngtcp2's pacing and loss
 * timers are sub-millisecond on fast paths. An expiry less than 1 ms away is
 * served from the next loop iteration (deferred flush) instead of a timer, so
 * a paced burst never waits a whole millisecond.
 */
static void conn_arm_timer(h3_conn *c)
{
    if (c->dead) {
        return;
    }
    uint64_t at_ms;
    if (c->closing || c->draining_period) {
        at_ms = c->close_until_ms;
    } else {
        ngtcp2_tstamp expiry = ngtcp2_conn_get_expiry2(c->quic);
        if (expiry == UINT64_MAX) {
            pamc_timer_stop(&c->timer);
            return;
        }
        uint64_t now = now_ns();
        if (expiry < now + 1000000u) {
            pamc_timer_stop(&c->timer);
            schedule_flush(c);
            return;
        }
        at_ms = pamc_now_ms() + (expiry - now) / 1000000u;
    }
    pamc_timer_start(&c->timer, at_ms);
}

/* Enters the closing period with a CONNECTION_CLOSE (last_error), or drops the connection silently. */
static void conn_close(h3_conn *c)
{
    if (c->dead || c->closing || c->draining_period) {
        return;
    }
    if (c->last_error.type == NGTCP2_CCERR_TYPE_IDLE_CLOSE || ngtcp2_conn_in_draining_period2(c->quic)) {
        if (ngtcp2_conn_in_draining_period2(c->quic)) {
            c->draining_period = true;
            c->close_until_ms = pamc_now_ms() + 3 * ngtcp2_conn_get_pto2(c->quic) / 1000000u + 1;
            conn_arm_timer(c);
            return;
        }
        conn_kill(c);
        return;
    }
    if (!ngtcp2_conn_get_handshake_completed2(c->quic) && c->http == NULL && c->last_error.type == 0) {
        conn_kill(c);
        return;
    }
    c->close_packet = malloc(NGTCP2_MAX_UDP_PAYLOAD_SIZE);
    if (c->close_packet == NULL) {
        conn_kill(c);
        return;
    }
    ngtcp2_path_storage ps;
    ngtcp2_path_storage_zero(&ps);
    ngtcp2_pkt_info pi;
    ngtcp2_ssize n = ngtcp2_conn_write_connection_close(c->quic, &ps.path, &pi, (uint8_t *) c->close_packet,
                                                        NGTCP2_MAX_UDP_PAYLOAD_SIZE, &c->last_error, now_ns());
    if (n <= 0) {
        conn_kill(c);
        return;
    }
    c->close_length = (size_t) n;
    c->closing = true;
    c->close_next = 1;
    c->close_until_ms = pamc_now_ms() + 3 * ngtcp2_conn_get_pto2(c->quic) / 1000000u + 1;
    udp_send((const struct sockaddr *) &c->local, (const struct sockaddr *) &c->remote, c->remote_length,
             (const uint8_t *) c->close_packet, c->close_length, 0);
    conn_arm_timer(c);
}

/* ---- HTTP/3 request handling ---- */

static bool head_append(h3_stream *s, const void *data, size_t length)
{
    if (s->head_length + length > s->head_capacity) {
        size_t capacity = s->head_capacity == 0 ? 512 : s->head_capacity;
        while (capacity < s->head_length + length) {
            capacity *= 2;
        }
        char *grown = realloc(s->head, capacity);
        if (grown == NULL) {
            return false;
        }
        s->head = grown;
        s->head_capacity = capacity;
    }
    memcpy(s->head + s->head_length, data, length);
    s->head_length += length;
    return true;
}

static h3_stream *stream_new(h3_conn *c, int64_t id)
{
    h3_stream *s = calloc(1, sizeof *s);
    if (s == NULL) {
        return NULL;
    }
    s->conn = c;
    s->id = id;
    s->next = c->streams;
    if (c->streams != NULL) {
        c->streams->prev = s;
    }
    c->streams = s;
    if (c->stream_count++ == 0 && !c->dead) {
        busy_connections++;
    }
    return s;
}

static int on_begin_headers(nghttp3_conn *conn, int64_t stream_id, void *user_data, void *stream_user_data)
{
    (void) stream_user_data;
    h3_conn *c = user_data;
    h3_stream *s = stream_new(c, stream_id);
    if (s == NULL) {
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    }
    nghttp3_conn_set_stream_user_data(conn, stream_id, s);
    s->body_deadline_ms = 0;
    return 0;
}

static int on_recv_header(nghttp3_conn *conn, int64_t stream_id, int32_t token, nghttp3_rcbuf *name,
                          nghttp3_rcbuf *value, uint8_t flags, void *user_data, void *stream_user_data)
{
    (void) conn;
    (void) stream_id;
    (void) flags;
    (void) user_data;
    h3_stream *s = stream_user_data;
    if (s == NULL || s->reject != 0) {
        return 0;
    }
    nghttp3_vec n = nghttp3_rcbuf_get_buf(name);
    nghttp3_vec v = nghttp3_rcbuf_get_buf(value);
    switch (token) {
    case NGHTTP3_QPACK_TOKEN__METHOD:
        s->method_at = s->head_length;
        s->method_length = v.len;
        s->has_method = true;
        return head_append(s, v.base, v.len) ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
    case NGHTTP3_QPACK_TOKEN__PATH:
        s->path_at = s->head_length;
        s->path_length = v.len;
        s->has_path = true;
        return head_append(s, v.base, v.len) ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
    case NGHTTP3_QPACK_TOKEN__AUTHORITY:
        if (!pamc_host_valid((const char *) v.base, v.len)) {
            s->reject = 400; /* nghttp3 accepts userinfo ("app.test@evil.example") */
            return 0;
        }
        s->authority_at = s->head_length;
        s->authority_length = v.len;
        s->has_authority = true;
        return head_append(s, v.base, v.len) ? 0 : NGHTTP3_ERR_CALLBACK_FAILURE;
    case NGHTTP3_QPACK_TOKEN__SCHEME:
    case NGHTTP3_QPACK_TOKEN__PROTOCOL:
        return 0;
    default:
        break;
    }
    if (n.len > 0 && n.base[0] == ':') {
        return 0;
    }
    if (token == NGHTTP3_QPACK_TOKEN_HOST) {
        if (s->has_host || !pamc_host_valid((const char *) v.base, v.len)) {
            s->reject = 400; /* one valid Host, as over HTTP/1.1 */
            return 0;
        }
        s->has_host = true;
    }
    if (token == NGHTTP3_QPACK_TOKEN_COOKIE) {
        s->cookie_count++;
    }
    s->header_count++;
    s->header_bytes += n.len + v.len + 4;
    uint32_t lengths[2] = {(uint32_t) n.len, (uint32_t) v.len};
    if (!head_append(s, lengths, sizeof lengths) || !head_append(s, n.base, n.len) || !head_append(s, v.base, v.len)) {
        return NGHTTP3_ERR_CALLBACK_FAILURE;
    }
    return 0;
}

static void queue_ready(h3_stream *s)
{
    h3_conn *c = s->conn;
    if (s->queued || s->dispatched) {
        return;
    }
    s->queued = true;
    if (c->ready_tail != NULL) {
        c->ready_tail->next_ready = s;
    } else {
        c->ready_head = s;
    }
    c->ready_tail = s;
}

static void body_wait_start(h3_stream *s)
{
    if (s->body_deadline_ms == 0) {
        s->body_deadline_ms = pamc_now_ms() + body_timeout_ms;
        if (body_waiters++ == 0) {
            pamc_timer_start(&body_timer, pamc_now_ms() + 250);
        }
    }
}

static int on_end_headers(nghttp3_conn *conn, int64_t stream_id, int fin, void *user_data, void *stream_user_data)
{
    (void) conn;
    (void) stream_id;
    (void) user_data;
    h3_stream *s = stream_user_data;
    if (s == NULL) {
        return 0;
    }
    s->headers_done = true;
    if (s->header_count > cfg.max_headers || s->header_bytes > cfg.max_header_bytes) {
        s->reject = 431;
        queue_ready(s); /* answered at once, as Rust does before reading the body */
        return 0;
    }
    if (!fin) {
        body_wait_start(s);
    }
    return 0;
}

static int on_recv_data(nghttp3_conn *conn, int64_t stream_id, const uint8_t *data, size_t length, void *user_data,
                        void *stream_user_data)
{
    (void) conn;
    h3_conn *c = user_data;
    h3_stream *s = stream_user_data;
    /* the bytes are copied (or dropped): give the flow control credit back */
    ngtcp2_conn_extend_max_stream_offset(c->quic, stream_id, length);
    ngtcp2_conn_extend_max_offset(c->quic, length);
    if (s == NULL || s->reject != 0 || s->dispatched) {
        return 0;
    }
    if (s->body_length + length > cfg.max_body_bytes) {
        s->reject = 413;
        body_wait_end(s);
        queue_ready(s);
        return 0;
    }
    if (s->body_length + length > s->body_capacity) {
        size_t capacity = s->body_capacity == 0 ? 4096 : s->body_capacity;
        while (capacity < s->body_length + length) {
            capacity *= 2;
        }
        if (capacity > cfg.max_body_bytes && s->body_length + length <= cfg.max_body_bytes) {
            capacity = cfg.max_body_bytes;
        }
        char *grown = realloc(s->body, capacity);
        if (grown == NULL) {
            return NGHTTP3_ERR_CALLBACK_FAILURE;
        }
        s->body = grown;
        s->body_capacity = capacity;
    }
    memcpy(s->body + s->body_length, data, length);
    s->body_length += length;
    return 0;
}

static int on_deferred_consume(nghttp3_conn *conn, int64_t stream_id, size_t consumed, void *user_data,
                               void *stream_user_data)
{
    (void) conn;
    (void) stream_user_data;
    h3_conn *c = user_data;
    ngtcp2_conn_extend_max_stream_offset(c->quic, stream_id, consumed);
    ngtcp2_conn_extend_max_offset(c->quic, consumed);
    return 0;
}

static int on_end_stream(nghttp3_conn *conn, int64_t stream_id, void *user_data, void *stream_user_data)
{
    (void) conn;
    (void) stream_id;
    (void) user_data;
    h3_stream *s = stream_user_data;
    if (s == NULL) {
        return 0;
    }
    s->remote_done = true;
    body_wait_end(s);
    queue_ready(s);
    return 0;
}

static int on_stop_sending(nghttp3_conn *conn, int64_t stream_id, uint64_t app_error_code, void *user_data,
                           void *stream_user_data)
{
    (void) conn;
    (void) stream_user_data;
    h3_conn *c = user_data;
    ngtcp2_conn_shutdown_stream_read(c->quic, 0, stream_id, app_error_code);
    return 0;
}

static int on_reset_stream(nghttp3_conn *conn, int64_t stream_id, uint64_t app_error_code, void *user_data,
                           void *stream_user_data)
{
    (void) conn;
    (void) stream_user_data;
    h3_conn *c = user_data;
    ngtcp2_conn_shutdown_stream_write(c->quic, 0, stream_id, app_error_code);
    return 0;
}

static int on_stream_close(nghttp3_conn *conn, int64_t stream_id, uint64_t app_error_code, void *user_data,
                           void *stream_user_data)
{
    (void) conn;
    (void) stream_id;
    (void) app_error_code;
    (void) user_data;
    h3_stream *s = stream_user_data;
    if (s == NULL) {
        return 0;
    }
    s->closed = true;
    if (s->queued) {
        return 0; /* still in the ready list: dispatch_ready frees it */
    }
    stream_destroy(s);
    return 0;
}

static void release_acked(h3_stream *s, uint64_t length)
{
    if (s->has_parts) {
        s->full_acked += length;
        if (s->full_acked >= s->full_length) {
            pamc_owned_free(s->owned);
            s->owned = NULL;
        }
        return;
    }
    s->unacked = s->unacked > length ? s->unacked - length : 0;
    /* acknowledgements arrive in stream order and only for offered bytes */
    while (length > 0 && s->queue_head != NULL) {
        h3_buffer *b = s->queue_head;
        size_t open = b->offered - b->acked;
        size_t take = length < open ? (size_t) length : open;
        b->acked += take;
        length -= take;
        if (b->acked < b->length) {
            break;
        }
        s->queue_head = b->next;
        if (s->queue_head == NULL) {
            s->queue_tail = NULL;
        }
        free(b->data);
        free(b);
    }
    if (s->waiting_drain && s->unacked < STREAM_BUFFER_LIMIT && s->active != NULL) {
        s->waiting_drain = false;
        pamc_request_drained(s->active);
    }
}

static int on_acked_stream_data(nghttp3_conn *conn, int64_t stream_id, uint64_t length, void *user_data,
                                void *stream_user_data)
{
    (void) conn;
    (void) stream_id;
    (void) user_data;
    h3_stream *s = stream_user_data;
    if (s != NULL) {
        release_acked(s, length);
    }
    return 0;
}

static void h3_rand(uint8_t *dest, size_t length)
{
    if (RAND_bytes(dest, (int) length) != 1) {
        abort();
    }
}

static nghttp3_ssize read_body(nghttp3_conn *conn, int64_t stream_id, nghttp3_vec *vec, size_t veccnt,
                               uint32_t *pflags, void *user_data, void *stream_user_data)
{
    (void) conn;
    (void) stream_id;
    (void) user_data;
    h3_stream *s = stream_user_data;
    if (s == NULL) {
        *pflags |= NGHTTP3_DATA_FLAG_EOF;
        return 0;
    }
    size_t n = 0;
    if (s->has_parts) {
        while (n < veccnt && s->part_index < s->part_count) {
            struct iovec *part = &s->parts[s->part_index++];
            if (part->iov_len == 0) {
                continue;
            }
            vec[n].base = (uint8_t *) part->iov_base;
            vec[n].len = part->iov_len;
            n++;
        }
        if (s->part_index == s->part_count) {
            *pflags |= NGHTTP3_DATA_FLAG_EOF;
        }
        return (nghttp3_ssize) n;
    }
    for (h3_buffer *b = s->queue_head; b != NULL && n < veccnt; b = b->next) {
        if (b->offered < b->length) {
            vec[n].base = (uint8_t *) b->data + b->offered;
            vec[n].len = b->length - b->offered;
            b->offered = b->length;
            n++;
        }
    }
    if (n == 0) {
        if (s->eof) {
            *pflags |= NGHTTP3_DATA_FLAG_EOF;
            return 0;
        }
        return NGHTTP3_ERR_WOULDBLOCK;
    }
    if (s->eof) {
        bool all = true;
        for (h3_buffer *b = s->queue_head; b != NULL; b = b->next) {
            if (b->offered < b->length) {
                all = false;
                break;
            }
        }
        if (all) {
            *pflags |= NGHTTP3_DATA_FLAG_EOF;
        }
    }
    return (nghttp3_ssize) n;
}

/* ---- responses ---- */

static bool name_is(const char *name, size_t length, const char *literal)
{
    return strlen(literal) == length && strncasecmp(name, literal, length) == 0;
}

static bool no_body_status(int status)
{
    return status == 204 || status == 304 || (status >= 100 && status < 200);
}

static bool submit_head(h3_stream *s, int status, const pamc_header_view *headers, size_t header_count,
                        bool keep_content_length, const char *content_length, const char *content_type, bool with_data)
{
    h3_conn *c = s->conn;
    nghttp3_nv stack_nv[48];
    char stack_names[2048];
    size_t capacity = header_count + 4;
    size_t names_needed = 0;
    for (size_t i = 0; i < header_count; i++) {
        names_needed += headers[i].name_length;
    }
    nghttp3_nv *nva = capacity <= sizeof stack_nv / sizeof stack_nv[0] ? stack_nv : malloc(capacity * sizeof *nva);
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
    nva[n++] = (nghttp3_nv) {(uint8_t *) ":status", (uint8_t *) status_text, 7, 3, NGHTTP3_NV_FLAG_NONE};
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
        nva[n++] = (nghttp3_nv) {(uint8_t *) lower, (uint8_t *) h->value, h->name_length, h->value_length,
                                 NGHTTP3_NV_FLAG_NONE};
    }
    if (content_type != NULL) {
        nva[n++] = (nghttp3_nv) {(uint8_t *) "content-type", (uint8_t *) content_type, 12, strlen(content_type),
                                 NGHTTP3_NV_FLAG_NONE};
    }
    if (content_length != NULL) {
        nva[n++] = (nghttp3_nv) {(uint8_t *) "content-length", (uint8_t *) content_length, 14, strlen(content_length),
                                 NGHTTP3_NV_FLAG_NONE};
    }
    /* content-length and date as on HTTP/1.1 and HTTP/2 (RFC 9110 8.6, 6.6.1; RFC 9114 4.1);
     * the Rust server sent neither over HTTP/3, clients accept both */
    const char *date = http_date();
    nva[n++] = (nghttp3_nv) {(uint8_t *) "date", (uint8_t *) date, 4, strlen(date), NGHTTP3_NV_FLAG_NONE};
    nghttp3_data_reader reader = {.read_data = read_body};
    int rc = nghttp3_conn_submit_response(c->http, s->id, nva, n, with_data ? &reader : NULL);
    if (nva != stack_nv) {
        free(nva);
    }
    if (names != stack_names) {
        free(names);
    }
    s->submitted = true;
    return rc == 0;
}

static void stream_abort(h3_stream *s)
{
    h3_conn *c = s->conn;
    ngtcp2_conn_shutdown_stream(c->quic, 0, s->id, NGHTTP3_H3_INTERNAL_ERROR);
    schedule_flush(c);
}

/* A complete response whose body is `body` (taken). */
static void full_response(h3_stream *s, int status, const pamc_header_view *headers, size_t header_count, char *body,
                          size_t length, const char *content_type)
{
    bool no_body = no_body_status(status);
    bool with_data = !no_body && !s->head_only && length > 0;
    s->owned = body;
    s->has_parts = true;
    s->parts = s->inline_parts;
    s->parts[0] = (struct iovec) {body, length};
    s->part_count = with_data ? 1 : 0;
    s->full_length = with_data ? length : 0;
    char content_length[24];
    snprintf(content_length, sizeof content_length, "%zu", length);
    if (!submit_head(s, status, headers, header_count, false, no_body ? NULL : content_length, content_type, with_data)) {
        stream_abort(s);
    }
    if (!with_data) {
        pamc_owned_free(s->owned);
        s->owned = NULL;
    }
    if (!s->remote_done) {
        /* answered before the body ended (413, 431): stop reading it */
        ngtcp2_conn_shutdown_stream_read(s->conn->quic, 0, s->id, NGHTTP3_H3_NO_ERROR);
    }
    schedule_flush(s->conn);
}

static const char *reason(int status)
{
    switch (status) {
    case 408: return "Request Timeout";
    case 413: return "Payload Too Large";
    case 431: return "Request Header Fields Too Large";
    default: return "Request rejected";
    }
}

static const char *reject_message(int status)
{
    switch (status) {
    case 408: return "request body was not received before its timeout";
    case 413: return "request body exceeds the configured limit";
    case 431: return "request headers exceed the configured limit";
    default: return "request rejected";
    }
}

/* Rust error_response: {"error": canonical reason, "message": ...} as application/json. */
static void reject_response(h3_stream *s, int status)
{
    char text[256];
    int length = snprintf(text, sizeof text, "{\"error\":\"%s\",\"message\":\"%s\"}", reason(status), reject_message(status));
    char *body = malloc((size_t) length);
    if (body == NULL) {
        stream_abort(s);
        return;
    }
    memcpy(body, text, (size_t) length);
    pamc_response_head head = {.status = status};
    const pamc_response_head *out = pamc_hook_response_head(&s->input, &head, false, monotonic_us() - s->started_us);
    full_response(s, out->status, out->headers, out->header_count, body, (size_t) length,
                  "application/json; charset=utf-8");
}

/* Transport error text (PHP failure, timeout): the same body as HTTP/1.1 and HTTP/2. */
static void simple_response(h3_stream *s, int status, const char *message)
{
    size_t length = strlen(message);
    char *body = malloc(length + 1);
    if (body == NULL) {
        stream_abort(s);
        return;
    }
    memcpy(body, message, length);
    body[length] = '\n';
    full_response(s, status, NULL, 0, body, length + 1, "text/plain; charset=utf-8");
}

static void request_ended(h3_stream *s)
{
    s->active = NULL;
    stream_free_request(s);
}

static void responder_respond(void *transport, const pamc_response_head *head, const struct iovec *parts, int part_count,
                              size_t body_length, char *owned)
{
    h3_stream *s = transport;
    h3_conn *c = s->conn;
    uint64_t duration_us = monotonic_us() - s->started_us;
    pamc_hook_after_response(&s->input, head, parts, part_count, body_length, duration_us);
    head = pamc_hook_response_head(&s->input, head, false, duration_us);
    if (s->closed || c->dead || c->closing || c->draining_period) {
        request_ended(s);
        pamc_owned_free(owned);
        return;
    }
    bool no_body = no_body_status(head->status);
    bool with_data = !no_body && !s->head_only && body_length > 0 && part_count > 0;
    s->owned = owned;
    s->has_parts = true;
    if (with_data) {
        s->parts = part_count <= INLINE_PARTS ? s->inline_parts : malloc((size_t) part_count * sizeof *s->parts);
        if (s->parts == NULL) {
            request_ended(s);
            stream_abort(s);
            return;
        }
        memcpy(s->parts, parts, (size_t) part_count * sizeof *parts);
        s->part_count = part_count;
        s->full_length = body_length;
    }
    char content_length[24];
    snprintf(content_length, sizeof content_length, "%zu", body_length);
    /* HEAD as on HTTP/1.1 and HTTP/2: the length PHP declared for the GET body it
     * dropped, or no content-length (0 is not the GET body's size, RFC 9110 8.6) */
    bool emptied = s->head_only && body_length == 0;
    bool declared = emptied && head->has_content_length;
    bool ok = submit_head(s, head->status, head->headers, head->header_count, declared,
                          no_body || emptied ? NULL : content_length, NULL, with_data);
    request_ended(s); /* the head views are no longer needed */
    if (!ok) {
        stream_abort(s);
    }
    if (!with_data) {
        pamc_owned_free(s->owned);
        s->owned = NULL;
    }
    schedule_flush(c);
}

static bool responder_stream_start(void *transport, const pamc_response_head *head)
{
    h3_stream *s = transport;
    h3_conn *c = s->conn;
    if (s->closed || c->dead || c->closing || c->draining_period) {
        return false;
    }
    head = pamc_hook_response_head(&s->input, head, true, monotonic_us() - s->started_us);
    s->streaming = true;
    s->discard = s->head_only || no_body_status(head->status);
    if (!submit_head(s, head->status, head->headers, head->header_count, true, NULL, NULL, !s->discard)) {
        return false;
    }
    schedule_flush(c);
    return true;
}

static bool responder_stream_data(void *transport, char *owned, size_t length)
{
    h3_stream *s = transport;
    h3_conn *c = s->conn;
    if (s->closed || c->dead || c->closing || c->draining_period) {
        free(owned);
        return false;
    }
    if (s->discard || length == 0) {
        free(owned);
        pamc_request_drained(s->active);
        return true;
    }
    h3_buffer *b = malloc(sizeof *b);
    if (b == NULL) {
        free(owned);
        return false;
    }
    *b = (h3_buffer) {NULL, owned, length, 0, 0};
    if (s->queue_tail != NULL) {
        s->queue_tail->next = b;
    } else {
        s->queue_head = b;
    }
    s->queue_tail = b;
    s->unacked += length;
    nghttp3_conn_resume_stream(c->http, s->id);
    schedule_flush(c);
    if (s->unacked < STREAM_BUFFER_LIMIT) {
        pamc_request_drained(s->active); /* deferred by the request layer */
    } else {
        s->waiting_drain = true;
    }
    return true;
}

static void responder_stream_end(void *transport)
{
    h3_stream *s = transport;
    h3_conn *c = s->conn;
    request_ended(s);
    s->eof = true;
    s->waiting_drain = false;
    if (s->closed || c->dead || c->closing || c->draining_period || s->discard) {
        return;
    }
    nghttp3_conn_resume_stream(c->http, s->id);
    schedule_flush(c);
}

static void responder_fail(void *transport, int status, const char *message)
{
    h3_stream *s = transport;
    h3_conn *c = s->conn;
    if (status != 0 && !s->submitted) {
        pamc_hook_response_failed(&s->input, status, monotonic_us() - s->started_us);
    }
    request_ended(s);
    if (s->closed || c->dead || c->closing || c->draining_period) {
        return;
    }
    if (status == 0 || s->submitted) {
        stream_abort(s);
    } else {
        simple_response(s, status, message);
    }
}

/*
 * fastcgi_finish_request(): PHP keeps the loop thread once this returns, so
 * the packets that pacing holds back for less than 1 ms (conn_arm_timer()
 * leaves those to the next loop turn) are written now, for at most 2 ms.
 * Longer waits (congestion window, acknowledgements) stay with the loop.
 */
static bool conn_write(h3_conn *c);
static bool conn_expire(h3_conn *c);

static void responder_flush(void *transport)
{
    h3_stream *s = transport;
    h3_conn *c = s->conn;
    uint64_t until = now_ns() + 2000000u;
    while (!c->dead && !c->closing && !c->draining_period) {
        conn_write(c);
        if (c->dead || c->closing || c->draining_period) {
            break;
        }
        ngtcp2_tstamp expiry = ngtcp2_conn_get_expiry2(c->quic);
        uint64_t now = now_ns();
        if (expiry == UINT64_MAX || expiry >= now + 1000000u || expiry >= until) {
            break;
        }
        if (expiry > now) {
            struct timespec pause = {0, (long) (expiry - now)};
            nanosleep(&pause, NULL);
        }
        if (!conn_expire(c)) {
            break;
        }
    }
}

static const pamc_responder responder = {
    .respond = responder_respond,
    .stream_start = responder_stream_start,
    .stream_data = responder_stream_data,
    .stream_end = responder_stream_end,
    .fail = responder_fail,
    .flush = responder_flush,
};

/* ---- dispatch ---- */

static bool build_input(h3_conn *c, h3_stream *s)
{
    size_t view_count = s->header_count + (s->has_host || !s->has_authority ? 0 : 1);
    s->views = malloc((view_count > 0 ? view_count : 1) * sizeof *s->views);
    if (s->views == NULL) {
        return false;
    }
    size_t n = 0, at = 0;
    size_t pseudo[3][2] = {
        {s->has_method ? s->method_at : SIZE_MAX, s->method_length},
        {s->has_path ? s->path_at : SIZE_MAX, s->path_length},
        {s->has_authority ? s->authority_at : SIZE_MAX, s->authority_length},
    };
    char *cookie_out = NULL;
    size_t cookie_used = 0;
    pamc_header_view *cookie_view = NULL;
    while (at < s->head_length) {
        bool skipped = false;
        for (int k = 0; k < 3; k++) {
            if (pseudo[k][0] == at) {
                at += pseudo[k][1];
                pseudo[k][0] = SIZE_MAX;
                skipped = true;
                break;
            }
        }
        if (skipped) {
            continue;
        }
        uint32_t lengths[2];
        memcpy(lengths, s->head + at, sizeof lengths);
        at += sizeof lengths;
        const char *name = s->head + at;
        const char *value = name + lengths[0];
        at += (size_t) lengths[0] + lengths[1];
        if (s->cookie_count > 1 && lengths[0] == 6 && memcmp(name, "cookie", 6) == 0) {
            if (cookie_out == NULL) {
                cookie_out = malloc(s->head_length + 2 * s->cookie_count);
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
        s->views[n++] = (pamc_header_view) {"host", 4, s->head + s->authority_at, s->authority_length};
    }
    s->input = (pamc_request_input) {
        .method = s->head + s->method_at,
        .method_length = s->method_length,
        .target = s->head + s->path_at,
        .target_length = s->path_length,
        .headers = s->views,
        .header_count = n,
        .body = s->body != NULL ? s->body : "",
        .body_length = s->body_length,
        .protocol_version = "3",
        .scheme = "https",
        .remote_address = c->remote_text,
        .remote_port = c->remote_port,
    };
    return true;
}

static void dispatch_ready(h3_conn *c)
{
    while (!c->dead && c->ready_head != NULL) {
        h3_stream *s = c->ready_head;
        c->ready_head = s->next_ready;
        if (c->ready_head == NULL) {
            c->ready_tail = NULL;
        }
        s->next_ready = NULL;
        s->queued = false;
        if (s->closed) {
            stream_destroy(s); /* reset by the client before it ran */
            continue;
        }
        if (s->dispatched) {
            continue;
        }
        s->dispatched = true;
        body_wait_end(s);
        s->started_us = monotonic_us();
        s->head_only = s->has_method && s->method_length == 4 && memcmp(s->head + s->method_at, "HEAD", 4) == 0;
        if (s->reject == 0 && (!s->has_method || !s->has_path)) {
            s->reject = 400;
        }
        if (s->reject == 0 && !build_input(c, s)) {
            s->reject = 503;
        }
        if (s->reject != 0) {
            if (s->reject == 400 || s->reject == 503) {
                stream_free_request(s);
                simple_response(s, s->reject, s->reject == 400 ? "malformed request headers" : "server is out of memory");
            } else {
                if (s->views == NULL && s->has_method && s->has_path) {
                    build_input(c, s); /* for the hooks of the error (CORS, telemetry) */
                }
                reject_response(s, s->reject);
                stream_free_request(s);
            }
            continue;
        }
        if (pamc_hook_before_dispatch(&s->input, &responder, s)) {
            continue;
        }
        pamc_request_dispatch(&s->input, &responder, s, &s->active);
        if (pamc_request_engine_failed() && c->http != NULL && !c->goaway) {
            c->goaway = true;
            nghttp3_conn_shutdown(c->http);
        }
    }
}

/* ---- QUIC callbacks ---- */

static ngtcp2_conn *get_conn(ngtcp2_crypto_conn_ref *ref)
{
    h3_conn *c = ref->user_data;
    return c->quic;
}

static int setup_http(h3_conn *c)
{
    if (c->http != NULL) {
        return 0;
    }
    if (ngtcp2_conn_get_streams_uni_left(c->quic) < 3) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    static const nghttp3_callbacks callbacks = {
        .acked_stream_data = on_acked_stream_data,
        .stream_close = on_stream_close,
        .recv_data = on_recv_data,
        .deferred_consume = on_deferred_consume,
        .begin_headers = on_begin_headers,
        .recv_header = on_recv_header,
        .end_headers = on_end_headers,
        .stop_sending = on_stop_sending,
        .end_stream = on_end_stream,
        .reset_stream = on_reset_stream,
        .rand = h3_rand,
    };
    nghttp3_settings settings;
    nghttp3_settings_default(&settings);
    settings.max_field_section_size = cfg.max_header_bytes;
    settings.qpack_max_dtable_capacity = 4096;
    settings.qpack_blocked_streams = 100;
    if (nghttp3_conn_server_new(&c->http, &callbacks, &settings, nghttp3_mem_default(), c) != 0) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    const ngtcp2_transport_params *params = ngtcp2_conn_get_local_transport_params(c->quic);
    nghttp3_conn_set_max_client_streams_bidi(c->http, params->initial_max_streams_bidi);
    int64_t control, encoder, decoder;
    if (ngtcp2_conn_open_uni_stream(c->quic, &control, NULL) != 0
        || nghttp3_conn_bind_control_stream(c->http, control) != 0
        || ngtcp2_conn_open_uni_stream(c->quic, &encoder, NULL) != 0
        || ngtcp2_conn_open_uni_stream(c->quic, &decoder, NULL) != 0
        || nghttp3_conn_bind_qpack_streams(c->http, encoder, decoder) != 0) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    if (draining) {
        c->goaway = true;
        nghttp3_conn_shutdown(c->http);
    }
    return 0;
}

static int cb_recv_tx_key(ngtcp2_conn *conn, ngtcp2_encryption_level level, void *user_data)
{
    (void) conn;
    if (level != NGTCP2_ENCRYPTION_LEVEL_1RTT) {
        return 0;
    }
    return setup_http(user_data);
}

static int cb_recv_stream_data(ngtcp2_conn *conn, uint32_t flags, int64_t stream_id, uint64_t offset,
                               const uint8_t *data, size_t length, void *user_data, void *stream_user_data)
{
    (void) offset;
    (void) stream_user_data;
    h3_conn *c = user_data;
    if (c->http == NULL) {
        return 0;
    }
    nghttp3_ssize consumed = nghttp3_conn_read_stream2(c->http, stream_id, data, length,
                                                       (flags & NGTCP2_STREAM_DATA_FLAG_FIN) != 0,
                                                       ngtcp2_conn_get_timestamp(conn));
    if (consumed < 0) {
        ngtcp2_ccerr_set_application_error(&c->last_error, nghttp3_err_infer_quic_app_error_code((int) consumed), NULL, 0);
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    ngtcp2_conn_extend_max_stream_offset(conn, stream_id, (uint64_t) consumed);
    ngtcp2_conn_extend_max_offset(conn, (uint64_t) consumed);
    return 0;
}

static int cb_acked_stream_data_offset(ngtcp2_conn *conn, int64_t stream_id, uint64_t offset, uint64_t length,
                                       void *user_data, void *stream_user_data)
{
    (void) conn;
    (void) offset;
    (void) stream_user_data;
    h3_conn *c = user_data;
    if (c->http != NULL && nghttp3_conn_add_ack_offset(c->http, stream_id, length) != 0) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    return 0;
}

static int cb_stream_close(ngtcp2_conn *conn, uint32_t flags, int64_t stream_id, uint64_t rx_code, uint64_t tx_code,
                           void *user_data, void *stream_user_data)
{
    (void) stream_user_data;
    h3_conn *c = user_data;
    if (c->http != NULL) {
        uint32_t h3_flags = NGHTTP3_STREAM_CLOSE_FLAG_NONE;
        if (flags & NGTCP2_STREAM_CLOSE2_FLAG_RX_APP_ERROR_CODE_SET) {
            h3_flags |= NGHTTP3_STREAM_CLOSE_FLAG_RX_APP_ERROR_CODE_SET;
        }
        if (flags & NGTCP2_STREAM_CLOSE2_FLAG_TX_APP_ERROR_CODE_SET) {
            h3_flags |= NGHTTP3_STREAM_CLOSE_FLAG_TX_APP_ERROR_CODE_SET;
        }
        int rv = nghttp3_conn_close_stream2(c->http, h3_flags, stream_id, rx_code, tx_code);
        if (rv != 0 && rv != NGHTTP3_ERR_STREAM_NOT_FOUND) {
            ngtcp2_ccerr_set_application_error(&c->last_error, nghttp3_err_infer_quic_app_error_code(rv), NULL, 0);
            return NGTCP2_ERR_CALLBACK_FAILURE;
        }
    }
    if (!ngtcp2_conn_is_local_stream(conn, stream_id) && ngtcp2_is_bidi_stream(stream_id)) {
        ngtcp2_conn_extend_max_streams_bidi(conn, 1);
    }
    return 0;
}

static int cb_stream_reset(ngtcp2_conn *conn, int64_t stream_id, uint64_t final_size, uint64_t app_error_code,
                           void *user_data, void *stream_user_data)
{
    (void) conn;
    (void) final_size;
    (void) app_error_code;
    (void) stream_user_data;
    h3_conn *c = user_data;
    if (c->http != NULL && nghttp3_conn_shutdown_stream_read(c->http, stream_id) != 0) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    return 0;
}

static int cb_stream_stop_sending(ngtcp2_conn *conn, int64_t stream_id, uint64_t app_error_code, void *user_data,
                                  void *stream_user_data)
{
    return cb_stream_reset(conn, stream_id, 0, app_error_code, user_data, stream_user_data);
}

static int cb_extend_max_remote_streams_bidi(ngtcp2_conn *conn, uint64_t max_streams, void *user_data)
{
    (void) conn;
    h3_conn *c = user_data;
    if (c->http != NULL) {
        nghttp3_conn_set_max_client_streams_bidi(c->http, max_streams);
    }
    return 0;
}

static int cb_extend_max_stream_data(ngtcp2_conn *conn, int64_t stream_id, uint64_t max_data, void *user_data,
                                     void *stream_user_data)
{
    (void) conn;
    (void) max_data;
    (void) stream_user_data;
    h3_conn *c = user_data;
    if (c->http != NULL && nghttp3_conn_unblock_stream(c->http, stream_id) != 0) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    return 0;
}

static void cb_rand(uint8_t *dest, size_t length, const ngtcp2_rand_ctx *rand_ctx)
{
    (void) rand_ctx;
    h3_rand(dest, length);
}

static int cb_get_new_connection_id(ngtcp2_conn *conn, ngtcp2_cid *cid, ngtcp2_stateless_reset_token *token,
                                    size_t length, void *user_data)
{
    (void) conn;
    if (RAND_bytes(cid->data, (int) length) != 1) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    cid->datalen = length;
    if (ngtcp2_crypto_generate_stateless_reset_token(token->data, static_secret, sizeof static_secret, cid) != 0) {
        return NGTCP2_ERR_CALLBACK_FAILURE;
    }
    conn_map_cid(user_data, cid);
    return 0;
}

static int cb_remove_connection_id(ngtcp2_conn *conn, const ngtcp2_cid *cid, void *user_data)
{
    (void) conn;
    conn_unmap_cid(user_data, cid);
    return 0;
}

static const ngtcp2_callbacks quic_callbacks = {
    .recv_client_initial = ngtcp2_crypto_recv_client_initial_cb,
    .recv_crypto_data = ngtcp2_crypto_recv_crypto_data_cb,
    .encrypt = ngtcp2_crypto_encrypt_cb,
    .decrypt = ngtcp2_crypto_decrypt_cb,
    .hp_mask = ngtcp2_crypto_hp_mask_cb,
    .recv_stream_data = cb_recv_stream_data,
    .acked_stream_data_offset = cb_acked_stream_data_offset,
    .rand = cb_rand,
    .remove_connection_id = cb_remove_connection_id,
    .update_key = ngtcp2_crypto_update_key_cb,
    .stream_reset = cb_stream_reset,
    .extend_max_remote_streams_bidi = cb_extend_max_remote_streams_bidi,
    .extend_max_stream_data = cb_extend_max_stream_data,
    .delete_crypto_aead_ctx = ngtcp2_crypto_delete_crypto_aead_ctx_cb,
    .delete_crypto_cipher_ctx = ngtcp2_crypto_delete_crypto_cipher_ctx_cb,
    .stream_stop_sending = cb_stream_stop_sending,
    .version_negotiation = ngtcp2_crypto_version_negotiation_cb,
    .recv_tx_key = cb_recv_tx_key,
    .get_new_connection_id2 = cb_get_new_connection_id,
    .get_path_challenge_data2 = ngtcp2_crypto_get_path_challenge_data2_cb,
    .stream_close2 = cb_stream_close,
};

/* ---- output ---- */

static ngtcp2_ssize write_packet(ngtcp2_conn *conn, ngtcp2_path *path, ngtcp2_pkt_info *pi, uint8_t *dest,
                                 size_t destlen, ngtcp2_tstamp ts, void *user_data)
{
    h3_conn *c = user_data;
    nghttp3_vec vec[16];
    for (;;) {
        int64_t stream_id = -1;
        int fin = 0;
        nghttp3_ssize count = 0;
        if (c->http != NULL && ngtcp2_conn_get_max_data_left(conn) > 0) {
            count = nghttp3_conn_writev_stream(c->http, &stream_id, &fin, vec, sizeof vec / sizeof vec[0]);
            if (count < 0) {
                ngtcp2_ccerr_set_application_error(&c->last_error, nghttp3_err_infer_quic_app_error_code((int) count),
                                                   NULL, 0);
                return NGTCP2_ERR_CALLBACK_FAILURE;
            }
        }
        ngtcp2_ssize accepted = -1;
        uint32_t flags = NGTCP2_WRITE_STREAM_FLAG_MORE;
        if (fin) {
            flags |= NGTCP2_WRITE_STREAM_FLAG_FIN;
        }
        ngtcp2_ssize n = ngtcp2_conn_writev_stream(conn, path, pi, dest, destlen, &accepted, flags, stream_id,
                                                   (const ngtcp2_vec *) vec, (size_t) count, ts);
        if (n < 0) {
            switch (n) {
            case NGTCP2_ERR_STREAM_DATA_BLOCKED:
                nghttp3_conn_block_stream(c->http, stream_id);
                continue;
            case NGTCP2_ERR_STREAM_SHUT_WR:
                nghttp3_conn_shutdown_stream_write(c->http, stream_id);
                continue;
            case NGTCP2_ERR_WRITE_MORE:
                if (nghttp3_conn_add_write_offset(c->http, stream_id, (uint64_t) accepted) != 0) {
                    return NGTCP2_ERR_CALLBACK_FAILURE;
                }
                continue;
            default:
                ngtcp2_ccerr_set_liberr(&c->last_error, (int) n, NULL, 0);
                return NGTCP2_ERR_CALLBACK_FAILURE;
            }
        }
        if (accepted >= 0 && nghttp3_conn_add_write_offset(c->http, stream_id, (uint64_t) accepted) != 0) {
            return NGTCP2_ERR_CALLBACK_FAILURE;
        }
        return n;
    }
}

/* Writes up to WRITE_ROUNDS GSO sends; true when the connection has more to send now. */
static bool conn_write(h3_conn *c)
{
    if (c->dead || c->closing || c->draining_period) {
        return false;
    }
    bool more = true;
    for (int rounds = 0; rounds < WRITE_ROUNDS; rounds++) {
        ngtcp2_path_storage ps;
        ngtcp2_path_storage_zero(&ps);
        ngtcp2_pkt_info pi;
        size_t gso_size = 0;
        uint64_t ts = now_ns();
        ngtcp2_ssize n = ngtcp2_conn_write_aggregate_pkt2(c->quic, &ps.path, &pi, tx_buffer, sizeof tx_buffer,
                                                         &gso_size, write_packet, SEND_PACKETS, ts);
        if (n < 0) {
            if (c->last_error.type == 0) {
                ngtcp2_ccerr_set_liberr(&c->last_error, (int) n, NULL, 0);
            }
            conn_close(c);
            return false;
        }
        ngtcp2_conn_update_pkt_tx_time(c->quic, ts);
        if (n == 0) {
            more = false;
            break;
        }
        udp_send((const struct sockaddr *) &c->local, (const struct sockaddr *) &c->remote, c->remote_length, tx_buffer,
                 (size_t) n, gso_size);
    }
    /* drain: a connection without requests closes once GOAWAY went out */
    if (draining && c->stream_count == 0 && c->http != NULL) {
        ngtcp2_ccerr_set_application_error(&c->last_error, NGHTTP3_H3_NO_ERROR, NULL, 0);
        conn_close(c);
        return false;
    }
    conn_arm_timer(c);
    return more;
}

/* Flushes connections whose state changed outside the read path (PHP responses, drain). */
/*
 * Round-robin output: every connection of `list` (count entries) that still
 * has packets to send after its first WRITE_ROUNDS sends gets further passes,
 * one WRITE_ROUNDS slice each, so one large response does not delay the
 * others. Leftovers after WRITE_PASSES continue on the next loop turn.
 */
static h3_conn **rr_list;
static size_t rr_capacity;

static void write_round_robin(size_t count)
{
    for (int pass = 0; pass < WRITE_PASSES && count > 0; pass++) {
        size_t kept = 0;
        for (size_t i = 0; i < count; i++) {
            h3_conn *c = rr_list[i];
            if (!c->dead && conn_write(c)) {
                rr_list[kept++] = c;
            }
        }
        count = kept;
    }
    for (size_t i = 0; i < count; i++) {
        schedule_flush(rr_list[i]);
    }
}

static bool rr_push(size_t *count, h3_conn *c)
{
    if (*count == rr_capacity) {
        size_t capacity = rr_capacity == 0 ? 64 : rr_capacity * 2;
        h3_conn **grown = realloc(rr_list, capacity * sizeof *grown);
        if (grown == NULL) {
            return false;
        }
        rr_list = grown;
        rr_capacity = capacity;
    }
    rr_list[(*count)++] = c;
    return true;
}

static bool conn_expire(h3_conn *c);

static void flush_dirty(void *data)
{
    (void) data;
    flush_scheduled = false;
    /* a connection dirtied again while flushing waits for the next iteration */
    h3_conn *list = dirty_head;
    dirty_head = NULL;
    size_t pending = 0;
    while (list != NULL) {
        h3_conn *c = list;
        list = c->next_dirty;
        c->next_dirty = NULL;
        c->dirty = false;
        if (!c->dead && !c->closing && !c->draining_period && ngtcp2_conn_get_expiry2(c->quic) <= now_ns()) {
            conn_expire(c);
        }
        if (!c->dead) {
            dispatch_ready(c);
            if (conn_write(c) && !rr_push(&pending, c)) {
                schedule_flush(c);
            }
        }
        if (c->dead && !c->dirty) {
            conn_free(c);
        }
    }
    write_round_robin(pending);
}

static void schedule_flush(h3_conn *c)
{
    if (!c->dirty) {
        c->dirty = true;
        c->next_dirty = dirty_head;
        dirty_head = c;
    }
    if (!flush_scheduled && pamc_defer(flush_dirty, NULL)) {
        flush_scheduled = true;
    }
}

/* ngtcp2 timers (loss detection, ACK delay, idle, pacing); false when the connection ends */
static bool conn_expire(h3_conn *c)
{
    int rv = ngtcp2_conn_handle_expiry(c->quic, now_ns());
    if (rv == 0) {
        return true;
    }
    ngtcp2_ccerr_set_liberr(&c->last_error, rv, NULL, 0);
    if (rv == NGTCP2_ERR_IDLE_CLOSE) {
        c->last_error.type = NGTCP2_CCERR_TYPE_IDLE_CLOSE;
        conn_kill(c);
    } else {
        conn_close(c);
    }
    return false;
}

static void on_conn_timer(pamc_timer *timer)
{
    h3_conn *c = timer->data;
    if (c->closing || c->draining_period) {
        conn_kill(c);
        return;
    }
    if (conn_expire(c)) {
        schedule_flush(c);
    }
}

/* ---- input ---- */

static h3_conn *conn_new(const ngtcp2_pkt_hd *hd, const struct sockaddr *local, socklen_t local_length,
                         const struct sockaddr *remote, socklen_t remote_length)
{
    h3_conn *c = calloc(1, sizeof *c);
    if (c == NULL) {
        return NULL;
    }
    memcpy(&c->local, local, local_length);
    c->local_length = local_length;
    memcpy(&c->remote, remote, remote_length);
    c->remote_length = remote_length;
    sockaddr_text(remote, c->remote_text, sizeof c->remote_text, &c->remote_port);
    ngtcp2_ccerr_default(&c->last_error);
    pamc_timer_init(&c->timer, on_conn_timer, c);
    c->ref.get_conn = get_conn;
    c->ref.user_data = c;

    ngtcp2_cid scid;
    scid.datalen = SCID_LEN;
    if (RAND_bytes(scid.data, SCID_LEN) != 1) {
        free(c);
        return NULL;
    }
    ngtcp2_path path = {
        .local = {(ngtcp2_sockaddr *) &c->local, c->local_length},
        .remote = {(ngtcp2_sockaddr *) &c->remote, c->remote_length},
    };
    ngtcp2_settings settings;
    ngtcp2_settings_default(&settings);
    settings.initial_ts = now_ns();
    settings.max_window = 24u * 1024u * 1024u;
    settings.max_stream_window = 16u * 1024u * 1024u;
    ngtcp2_transport_params params;
    ngtcp2_transport_params_default(&params);
    params.initial_max_stream_data_bidi_local = 1024u * 1024u;
    params.initial_max_stream_data_bidi_remote = 1024u * 1024u;
    params.initial_max_stream_data_uni = 1024u * 1024u;
    params.initial_max_data = 16u * 1024u * 1024u;
    params.initial_max_streams_bidi = 100;
    params.initial_max_streams_uni = 100;
    params.max_idle_timeout = (uint64_t) IDLE_TIMEOUT_MS * NGTCP2_MILLISECONDS;
    params.active_connection_id_limit = 7;
    params.original_dcid = hd->dcid;
    params.original_dcid_present = 1;
    params.stateless_reset_token_present = 1;
    if (ngtcp2_crypto_generate_stateless_reset_token(params.stateless_reset_token, static_secret, sizeof static_secret,
                                                     &scid) != 0
        || ngtcp2_conn_server_new(&c->quic, &hd->scid, &scid, &path, hd->version, &quic_callbacks, &settings, &params,
                                  NULL, c) != 0) {
        free(c);
        return NULL;
    }
    c->ssl = SSL_new(ssl_ctx);
    if (c->ssl == NULL || ngtcp2_crypto_ossl_ctx_new(&c->ossl, NULL) != 0) {
        if (c->ssl != NULL) {
            SSL_free(c->ssl);
        }
        ngtcp2_conn_del(c->quic);
        free(c);
        return NULL;
    }
    ngtcp2_crypto_ossl_ctx_set_ssl(c->ossl, c->ssl);
    if (ngtcp2_crypto_ossl_configure_server_session(c->ssl) != 0) {
        ngtcp2_crypto_ossl_ctx_del(c->ossl);
        SSL_free(c->ssl);
        ngtcp2_conn_del(c->quic);
        free(c);
        return NULL;
    }
    SSL_set_app_data(c->ssl, &c->ref);
    SSL_set_accept_state(c->ssl);
    ngtcp2_conn_set_tls_native_handle(c->quic, c->ossl);

    c->next = connections;
    if (connections != NULL) {
        connections->prev = c;
    }
    connections = c;
    connection_count++;
    conn_map_cid(c, &hd->dcid);
    conn_map_cid(c, &scid);
    return c;
}

static void touch(h3_conn *c, h3_conn **touched)
{
    if (!c->touched) {
        c->touched = true;
        c->next_touched = *touched;
        *touched = c;
    }
}

static void send_version_negotiation(const ngtcp2_version_cid *vc, const struct sockaddr *local,
                                     const struct sockaddr *remote, socklen_t remote_length)
{
    uint8_t packet[NGTCP2_MAX_UDP_PAYLOAD_SIZE];
    uint32_t versions[] = {NGTCP2_PROTO_VER_V1, NGTCP2_PROTO_VER_V2};
    uint8_t unused;
    h3_rand(&unused, 1);
    ngtcp2_ssize n = ngtcp2_pkt_write_version_negotiation(packet, sizeof packet, unused, vc->scid, vc->scidlen, vc->dcid,
                                                         vc->dcidlen, versions, 2);
    if (n > 0) {
        udp_send(local, remote, remote_length, packet, (size_t) n, 0);
    }
}

static void handle_packet(uint8_t *data, size_t length, const struct sockaddr *local, socklen_t local_length,
                          const struct sockaddr *remote, socklen_t remote_length, h3_conn **touched)
{
    ngtcp2_version_cid vc;
    int rv = ngtcp2_pkt_decode_version_cid(&vc, data, length, SCID_LEN);
    if (rv == NGTCP2_ERR_VERSION_NEGOTIATION) {
        if (!draining) {
            send_version_negotiation(&vc, local, remote, remote_length);
        }
        return;
    }
    if (rv != 0 || ((data[0] & 0x80) && vc.version == 0)) {
        return;
    }
    h3_conn *c = cid_find(vc.dcid, vc.dcidlen);
    if (c == NULL) {
        ngtcp2_pkt_hd hd;
        if (draining || ngtcp2_accept(&hd, data, length) != 0) {
            return;
        }
        c = conn_new(&hd, local, local_length, remote, remote_length);
        if (c == NULL) {
            return;
        }
    }
    if (c->dead || c->draining_period) {
        return;
    }
    if (c->closing) {
        /* answer the peer's packets with the CONNECTION_CLOSE, exponentially less often */
        if (++c->close_received >= c->close_next) {
            c->close_next *= 2;
            udp_send((const struct sockaddr *) &c->local, remote, remote_length, (const uint8_t *) c->close_packet,
                     c->close_length, 0);
        }
        return;
    }
    ngtcp2_path path = {
        .local = {(ngtcp2_sockaddr *) local, local_length},
        .remote = {(ngtcp2_sockaddr *) remote, remote_length},
    };
    ngtcp2_pkt_info pi = {0};
    rv = ngtcp2_conn_read_pkt(c->quic, &path, &pi, data, length, now_ns());
    if (rv != 0) {
        switch (rv) {
        case NGTCP2_ERR_DRAINING:
            conn_close(c);
            return;
        case NGTCP2_ERR_DROP_CONN:
        case NGTCP2_ERR_RETRY:
            conn_kill(c);
            return;
        case NGTCP2_ERR_CRYPTO:
            if (c->last_error.error_code == 0) {
                ngtcp2_ccerr_set_tls_alert(&c->last_error, ngtcp2_conn_get_tls_alert(c->quic), NULL, 0);
            }
            break;
        default:
            if (c->last_error.error_code == 0) {
                ngtcp2_ccerr_set_liberr(&c->last_error, rv, NULL, 0);
            }
        }
        conn_close(c);
        return;
    }
    if (remote_length != c->remote_length || memcmp(remote, &c->remote, remote_length) != 0) {
        /* path change (NAT rebinding, migration): answer on the new path */
        const ngtcp2_path *current = ngtcp2_conn_get_path(c->quic);
        if (current->remote.addrlen <= sizeof c->remote) {
            memcpy(&c->remote, current->remote.addr, current->remote.addrlen);
            c->remote_length = current->remote.addrlen;
            memcpy(&c->local, current->local.addr, current->local.addrlen);
            c->local_length = current->local.addrlen;
        }
    }
    touch(c, touched);
}

static bool local_from_control(struct msghdr *msg, struct sockaddr_storage *local, socklen_t *local_length)
{
    memcpy(local, &bound_address, bound_length);
    *local_length = bound_length;
#if H3_LINUX
    for (struct cmsghdr *cm = CMSG_FIRSTHDR(msg); cm != NULL; cm = CMSG_NXTHDR(msg, cm)) {
        if (cm->cmsg_level == IPPROTO_IP && cm->cmsg_type == IP_PKTINFO && local->ss_family == AF_INET) {
            struct in_pktinfo info;
            memcpy(&info, CMSG_DATA(cm), sizeof info);
            ((struct sockaddr_in *) local)->sin_addr = info.ipi_addr;
        } else if (cm->cmsg_level == IPPROTO_IPV6 && cm->cmsg_type == IPV6_PKTINFO && local->ss_family == AF_INET6) {
            struct in6_pktinfo info;
            memcpy(&info, CMSG_DATA(cm), sizeof info);
            ((struct sockaddr_in6 *) local)->sin6_addr = info.ipi6_addr;
        }
    }
#else
    (void) msg;
#endif
    return true;
}

static void on_udp(pamc_watch *watch, uint32_t events)
{
    (void) watch;
    (void) events;
    static uint8_t buffers[RECV_BATCH][RECV_SIZE];
    static struct mmsghdr messages[RECV_BATCH];
    static struct iovec iovs[RECV_BATCH];
    static struct sockaddr_storage peers[RECV_BATCH];
    static union {
        char buffer[64];
        struct cmsghdr align;
    } controls[RECV_BATCH];
    h3_conn *touched = NULL;
    bool use_control = wildcard_v4 || wildcard_v6;
    for (int round = 0; round < RECV_ROUNDS; round++) {
        for (int i = 0; i < RECV_BATCH; i++) {
            iovs[i] = (struct iovec) {buffers[i], RECV_SIZE};
            messages[i].msg_hdr = (struct msghdr) {
                .msg_name = &peers[i],
                .msg_namelen = sizeof peers[i],
                .msg_iov = &iovs[i],
                .msg_iovlen = 1,
                .msg_control = use_control ? controls[i].buffer : NULL,
                .msg_controllen = use_control ? sizeof controls[i].buffer : 0,
            };
        }
        int received = recvmmsg(udp_fd, messages, RECV_BATCH, MSG_DONTWAIT, NULL);
        if (received <= 0) {
            break;
        }
        for (int i = 0; i < received; i++) {
            size_t length = messages[i].msg_len;
            if (length < 21 || (messages[i].msg_hdr.msg_flags & MSG_TRUNC)) {
                continue; /* never a valid QUIC packet */
            }
            struct sockaddr_storage local;
            socklen_t local_length;
            local_from_control(&messages[i].msg_hdr, &local, &local_length);
            handle_packet(buffers[i], length, (struct sockaddr *) &local, local_length, (struct sockaddr *) &peers[i],
                          messages[i].msg_hdr.msg_namelen, &touched);
        }
        if (received < RECV_BATCH) {
            break;
        }
    }
    size_t pending = 0;
    while (touched != NULL) {
        h3_conn *c = touched;
        touched = c->next_touched;
        c->touched = false;
        c->next_touched = NULL;
        if (!c->dead) {
            dispatch_ready(c);
            if (conn_write(c) && !rr_push(&pending, c)) {
                schedule_flush(c);
            }
        }
        if (c->dead && !c->dirty) {
            conn_free(c);
        }
    }
    write_round_robin(pending);
}

static void on_body_timer(pamc_timer *timer)
{
    uint64_t now = pamc_now_ms();
    for (h3_conn *c = connections; c != NULL; c = c->next) {
        bool expired = false;
        for (h3_stream *s = c->streams; s != NULL; s = s->next) {
            if (s->body_deadline_ms != 0 && now >= s->body_deadline_ms && !s->dispatched && s->reject == 0) {
                s->reject = 408;
                body_wait_end(s);
                queue_ready(s);
                expired = true;
            }
        }
        if (expired) {
            schedule_flush(c);
        }
    }
    if (body_waiters > 0) {
        pamc_timer_start(timer, now + 250);
    }
}

/* ---- socket ---- */

static int open_socket(char *error, size_t size)
{
    struct addrinfo hints = {.ai_family = AF_UNSPEC, .ai_socktype = SOCK_DGRAM, .ai_flags = AI_PASSIVE | AI_NUMERICSERV};
    struct addrinfo *addresses = NULL;
    char port[8];
    snprintf(port, sizeof port, "%u", cfg.port);
    const char *host = strcmp(cfg.host, "localhost") == 0 ? "127.0.0.1" : cfg.host;
    int rc = getaddrinfo(host, port, &hints, &addresses);
    if (rc != 0 || addresses == NULL) {
        snprintf(error, size, "HTTP/3 address did not resolve");
        if (addresses != NULL) {
            freeaddrinfo(addresses);
        }
        return -1;
    }
    struct addrinfo *a = addresses;
    int fd = socket(a->ai_family, SOCK_DGRAM | SOCK_NONBLOCK | SOCK_CLOEXEC, IPPROTO_UDP);
    if (fd < 0) {
        snprintf(error, size, "%s (os error %d)", strerror(errno), errno);
        freeaddrinfo(addresses);
        return -1;
    }
    int one = 1;
    setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &one, sizeof one);
    if (getenv("PAM_WORKER_ID") != NULL || pamc_worker_count > 1) {
        setsockopt(fd, SOL_SOCKET, SO_REUSEPORT, &one, sizeof one);
    }
    int buffer = 4 * 1024 * 1024;
    setsockopt(fd, SOL_SOCKET, SO_RCVBUF, &buffer, sizeof buffer);
    setsockopt(fd, SOL_SOCKET, SO_SNDBUF, &buffer, sizeof buffer);
    if (bind(fd, a->ai_addr, a->ai_addrlen) != 0) {
        int saved = errno;
        snprintf(error, size, "cannot bind UDP %s:%u: %s (os error %d)", cfg.host, cfg.port, strerror(saved), saved);
        close(fd);
        freeaddrinfo(addresses);
        return -1;
    }
    memcpy(&bound_address, a->ai_addr, a->ai_addrlen);
    bound_length = a->ai_addrlen;
    wildcard_v4 = wildcard_v6 = false;
#if H3_LINUX
    if (a->ai_family == AF_INET && ((struct sockaddr_in *) a->ai_addr)->sin_addr.s_addr == htonl(INADDR_ANY)) {
        wildcard_v4 = true;
        setsockopt(fd, IPPROTO_IP, IP_PKTINFO, &one, sizeof one);
    } else if (a->ai_family == AF_INET6 && IN6_IS_ADDR_UNSPECIFIED(&((struct sockaddr_in6 *) a->ai_addr)->sin6_addr)) {
        wildcard_v6 = true;
        setsockopt(fd, IPPROTO_IPV6, IPV6_RECVPKTINFO, &one, sizeof one);
    }
#endif
    freeaddrinfo(addresses);
    return fd;
}

/* ---- TLS context ---- */

static int select_alpn(SSL *ssl, const unsigned char **out, unsigned char *outlen, const unsigned char *in,
                       unsigned int inlen, void *arg)
{
    (void) ssl;
    (void) arg;
    for (unsigned int i = 0; i < inlen;) {
        unsigned int length = in[i];
        if (i + 1 + length > inlen) {
            break;
        }
        if (length == 2 && memcmp(in + i + 1, "h3", 2) == 0) {
            *out = in + i + 1;
            *outlen = 2;
            return SSL_TLSEXT_ERR_OK;
        }
        i += 1 + length;
    }
    return SSL_TLSEXT_ERR_ALERT_FATAL;
}

static void tls_error_text(const char *what, char *out, size_t size)
{
    unsigned long code = ERR_get_error();
    char detail[256] = "";
    if (code != 0) {
        ERR_error_string_n(code, detail, sizeof detail);
    }
    ERR_clear_error();
    snprintf(out, size, "%s%s%s", what, detail[0] != '\0' ? ": " : "", detail);
}

static SSL_CTX *build_context(const char *certificate, const char *key, char *error, size_t size)
{
    if (ngtcp2_crypto_ossl_init() != 0) {
        snprintf(error, size, "the TLS library has no QUIC support");
        return NULL;
    }
    SSL_CTX *ctx = SSL_CTX_new(TLS_server_method());
    if (ctx == NULL) {
        tls_error_text("cannot create the TLS context", error, size);
        return NULL;
    }
    SSL_CTX_set_min_proto_version(ctx, TLS1_3_VERSION);
    SSL_CTX_set_max_proto_version(ctx, TLS1_3_VERSION);
    SSL_CTX_set_options(ctx, (SSL_OP_ALL & ~SSL_OP_DONT_INSERT_EMPTY_FRAGMENTS) | SSL_OP_SINGLE_ECDH_USE
                                 | SSL_OP_CIPHER_SERVER_PREFERENCE | SSL_OP_NO_ANTI_REPLAY);
    SSL_CTX_set_mode(ctx, SSL_MODE_RELEASE_BUFFERS);
    SSL_CTX_set_alpn_select_cb(ctx, select_alpn, NULL);
    if (SSL_CTX_use_certificate_chain_file(ctx, certificate) != 1) {
        tls_error_text("invalid certificate PEM", error, size);
        SSL_CTX_free(ctx);
        return NULL;
    }
    if (SSL_CTX_use_PrivateKey_file(ctx, key, SSL_FILETYPE_PEM) != 1 || SSL_CTX_check_private_key(ctx) != 1) {
        tls_error_text("invalid private key PEM", error, size);
        SSL_CTX_free(ctx);
        return NULL;
    }
    static const unsigned char sid[] = "pam-h3";
    SSL_CTX_set_session_id_context(ctx, sid, sizeof sid - 1);
    return ctx;
}

/* ---- module ---- */

static bool bind_now(void)
{
    char error[512];
    udp_fd = open_socket(error, sizeof error);
    if (udp_fd < 0) {
        exit(pamc_fail(PAMC_E_SERVER, "cannot configure HTTP/3: %s", error));
    }
    return true;
}

static void h3_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    cfg = *config;
    enabled = advertise = false;
    stats_enabled = getenv("PAM_H3_STATS") != NULL;
    jdoc doc;
    if (!jdoc_parse(&doc, config_json, length)) {
        return;
    }
    const jnode *root = doc.root;
    const jnode *http3 = jobj_get(root, "http3");
    bool wanted = http3 == NULL || http3->type != J_FALSE;
    const jnode *certificate = jobj_get(root, "tlsCert");
    const jnode *key = jobj_get(root, "tlsKey");
    const jnode *timeout = jobj_get(root, "bodyReadTimeoutMs");
    if (timeout != NULL && timeout->type == J_NUMBER && timeout->integer > 0) {
        body_timeout_ms = (uint64_t) timeout->integer;
    }
    bool tls = certificate != NULL && certificate->type == J_STRING && certificate->length > 0 && key != NULL
               && key->type == J_STRING && key->length > 0;
    /* pool workers behind the ingress: TLS and HTTP/3 terminate at the public edge */
    if (getenv("PAM_INTERNAL_LISTEN_ADDRESS") != NULL) {
        tls = false;
    }
    tls_configured = tls;
    if (wanted && tls) {
        char error[512];
        ssl_ctx = build_context(certificate->string, key->string, error, sizeof error);
        if (ssl_ctx == NULL) {
            jdoc_free(&doc);
            exit(pamc_fail(PAMC_E_SERVER, "cannot configure HTTP/3: %s", error));
        }
        enabled = advertise = true;
        alt_svc_length = (size_t) snprintf(alt_svc_value, sizeof alt_svc_value, "h3=\":%u\"; ma=86400", cfg.port);
        if (RAND_bytes(static_secret, sizeof static_secret) != 1) {
            jdoc_free(&doc);
            exit(pamc_fail(PAMC_E_SERVER, "cannot configure HTTP/3: no random source"));
        }
        /* single-process cluster (PAM_WORKERS > 1): every forked worker binds its own socket */
        bind_in_worker = config->workers > 1;
        if (!bind_in_worker) {
            bind_now();
        }
    }
    jdoc_free(&doc);
}

static void h3_worker_started(unsigned worker_index)
{
    (void) worker_index;
    if (!enabled) {
        return;
    }
    if (udp_fd < 0) {
        bind_now();
    }
    pamc_watch_init(&udp_watch, udp_fd, on_udp, NULL);
    pamc_watch_set(&udp_watch, PAMC_READ);
    pamc_timer_init(&body_timer, on_body_timer, NULL);
    draining = false;
}

static void h3_drain(void)
{
    if (!enabled || udp_fd < 0) {
        return;
    }
    draining = true;
    for (h3_conn *c = connections; c != NULL; c = c->next) {
        if (c->http != NULL && !c->goaway) {
            c->goaway = true;
            nghttp3_conn_shutdown(c->http);
        }
        schedule_flush(c);
    }
}

static size_t h3_connections(void)
{
    return busy_connections;
}

static void h3_worker_stopping(void)
{
    if (!enabled || udp_fd < 0) {
        return;
    }
    pamc_watch_stop(&udp_watch);
    pamc_timer_stop(&body_timer);
    /* Rust: endpoint.close(0, "Pam graceful shutdown") */
    while (connections != NULL) {
        h3_conn *c = connections;
        if (!c->dead && !c->closing && !c->draining_period && c->quic != NULL
            && ngtcp2_conn_get_handshake_completed2(c->quic)) {
            ngtcp2_ccerr_set_application_error(&c->last_error, NGHTTP3_H3_NO_ERROR, (const uint8_t *) "Pam graceful shutdown",
                                               21);
            conn_close(c);
        }
        c->dead = true;
        conn_free(c);
    }
    dirty_head = NULL;
    close(udp_fd);
    udp_fd = -1;
    free(cid_table);
    cid_table = NULL;
    cid_capacity = cid_used = cid_deleted = 0;
}

/* Alt-Svc on every TCP response of a TLS server with HTTP/3 (not on HTTP/3 itself). */
static const pamc_response_head *h3_response_head(const pamc_request_input *input, const pamc_response_head *head,
                                                  bool streamed, uint64_t duration_us)
{
    (void) streamed;
    (void) duration_us;
    if (!advertise || (input->protocol_version != NULL && strcmp(input->protocol_version, "3") == 0)) {
        return head;
    }
    static pamc_header_view *views;
    static size_t capacity;
    static pamc_response_head out;
    if (head->header_count + 1 > capacity) {
        size_t wanted = head->header_count + 16;
        pamc_header_view *grown = realloc(views, wanted * sizeof *views);
        if (grown == NULL) {
            return head;
        }
        views = grown;
        capacity = wanted;
    }
    size_t n = 0;
    for (size_t i = 0; i < head->header_count; i++) {
        if (name_is(head->headers[i].name, head->headers[i].name_length, "alt-svc")) {
            continue; /* Rust inserts (replaces) the header */
        }
        views[n++] = head->headers[i];
    }
    views[n++] = (pamc_header_view) {"alt-svc", 7, alt_svc_value, alt_svc_length};
    out = *head;
    out.headers = views;
    out.header_count = n;
    return &out;
}

/* " http3=true" for the READY line (Rust run_async). */
const char *pamc_h3_ready_label(void)
{
    return enabled ? " http3=true" : "";
}

const char *pamc_h3_ready_scheme(void)
{
    return tls_configured ? "https" : "http";
}

/* order 20: after the TLS transport, before the edge request hooks */
static const pamc_module h3_module = {
    .name = "h3",
    .order = 20,
    .configure = h3_configure,
    .worker_started = h3_worker_started,
    .worker_stopping = h3_worker_stopping,
    .connections = h3_connections,
    .drain = h3_drain,
    .response_head = h3_response_head,
};

PAMC_MODULE(h3_module)
