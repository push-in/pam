/*
 * TLS on helper threads: lets one worker use more than one core for TLS.
 *
 * A worker is one thread running PHP, so with TLS done inline (tls.c) the
 * handshakes and record crypto share that core with PHP. With offload, the
 * worker hands every accepted TLS connection to a small pool of helper
 * threads (PAM_TLS_THREADS; tls.c picks the default), which own the TCP
 * socket and its SSL object for the whole connection:
 *
 *   client <-TLS/TCP-> helper thread <-plaintext socketpair-> worker loop
 *
 * - The helper runs the handshake. Once it completed, it creates an
 *   AF_UNIX socketpair, keeps one end and posts the other one to the worker
 *   loop (pamc_loop_post), which serves it like a cleartext connection
 *   (HTTP/1.1 or HTTP/2, from ALPN; scheme https, the client's address).
 * - Then the helper relays: TLS records from the client are decrypted into
 *   the socketpair, plaintext from the worker is encrypted to the client.
 *   Each direction stops reading when the other side does not drain
 *   (bounded buffers: about one TLS record in, RELAY_LIMIT out).
 * - Close: the worker closing its end sends close_notify once the queued
 *   ciphertext is out; a close_notify or EOF from the client is an EOF on
 *   the worker's end. Pending ciphertext of a closed connection is still
 *   flushed, for at most LINGER_MS.
 *
 * Sessions, tickets, ALPN and every setting come from the worker's SSL_CTX
 * (tls.c), whose ticket keys every worker shares. The helpers never call
 * into PHP or the worker loop (only pamc_loop_post).
 */
#define _GNU_SOURCE
#include <errno.h>
#include <pthread.h>
#include <signal.h>
#include <stdatomic.h>
#include <stdlib.h>
#include <string.h>
#include <sys/epoll.h>
#include <sys/eventfd.h>
#include <sys/socket.h>
#include <time.h>
#include <unistd.h>

#include <openssl/bio.h>
#include <openssl/err.h>
#include <openssl/ssl.h>

#include "http1.h"
#include "loop.h"
#include "tls.h"

#define RECORD_SIZE 16384
/* ciphertext queued for the client before the worker's end stops being read */
#define RELAY_LIMIT (4 * RECORD_SIZE)
#define STOP_GRACE_MS 2000 /* worker stopping: time left to flush relays */
#define LINGER_MS 10000
#define MAX_EVENTS 256

typedef struct tls_thread tls_thread;
typedef struct relay relay;

/* epoll data: which socket of which relay */
typedef struct endpoint {
    relay *owner;
    bool app; /* the worker's socketpair end (false: the client's TCP socket) */
} endpoint;

struct relay {
    endpoint tcp_end, app_end;
    int tcp;         /* client socket */
    int app;         /* our end of the socketpair, -1 until the handshake completed */
    SSL *ssl;
    tls_thread *thread;
    /* ciphertext for the client */
    char *out;
    size_t out_length, out_offset, out_capacity;
    /* decrypted plaintext the worker's end did not take yet */
    char in[RECORD_SIZE];
    size_t in_length, in_offset;
    uint32_t tcp_interest, app_interest;
    uint64_t deadline_ms; /* handshake, then linger after close */
    bool handshaking;
    bool client_eof;      /* close_notify or EOF from the client: worker's end shut for writing */
    bool app_eof;         /* the worker closed (or shut down) its end */
    bool shutdown_sent;
    bool failed;
    bool forwarded;       /* plaintext went to the worker during this pump */
    bool app_registered;  /* the worker's end is in the epoll set */
    bool dead;            /* closed; freed after the current epoll batch */
    bool tcp_drained;     /* the last read of the client socket came back short */
    struct sockaddr_storage address;
    socklen_t address_length;
    relay *next; /* thread's list of relays (timeouts, stop) */
    relay *prev;
};

struct tls_thread {
    pthread_t thread;
    int epoll_fd;
    int wake_fd;
    pthread_mutex_t lock;
    relay *incoming; /* accepted by the worker, not started yet */
    relay *backlog, *backlog_tail; /* taken by this thread, not started yet (FIFO) */
    relay *relays;   /* every live relay of this thread */
    relay *graveyard; /* closed during the current epoll batch */
    bool stop;
    bool started;
};

/* handed to the worker loop once a handshake completed */
typedef struct handoff {
    int fd;
    bool h2;
    struct sockaddr_storage address;
    socklen_t address_length;
} handoff;

static SSL_CTX *offload_ctx;
static BIO_METHOD *relay_bio;
static tls_thread *threads;
static unsigned thread_count;
static unsigned next_thread;
static uint64_t handshake_timeout_ms;
/* handshakes only: the worker loop takes the socket and its SSL after the handshake */
static bool handshakes_only;
/* in handshake, or handed off and not taken by the loop yet */
static atomic_size_t pending_connections;

static uint64_t now_ms(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000u + (uint64_t) ts.tv_nsec / 1000000u;
}

/* ---- BIO: reads from the client socket, writes into relay->out ---- */

static bool out_append(relay *r, const char *data, size_t length)
{
    if (r->out_offset > 0 && r->out_offset == r->out_length) {
        r->out_offset = r->out_length = 0;
    }
    if (r->out_length + length > r->out_capacity) {
        if (r->out_offset > 0) {
            memmove(r->out, r->out + r->out_offset, r->out_length - r->out_offset);
            r->out_length -= r->out_offset;
            r->out_offset = 0;
        }
        size_t needed = r->out_length + length;
        if (needed > r->out_capacity) {
            size_t next = needed < 32768 ? 32768 : needed + needed / 2;
            char *grown = realloc(r->out, next);
            if (grown == NULL) {
                return false;
            }
            r->out = grown;
            r->out_capacity = next;
        }
    }
    memcpy(r->out + r->out_length, data, length);
    r->out_length += length;
    return true;
}

static int relay_bio_write(BIO *bio, const char *data, int length)
{
    relay *r = BIO_get_data(bio);
    BIO_clear_retry_flags(bio);
    if (length <= 0) {
        return 0;
    }
    if (!out_append(r, data, (size_t) length)) {
        r->failed = true;
        return -1;
    }
    return length;
}

static int relay_bio_read(BIO *bio, char *buffer, int length)
{
    relay *r = BIO_get_data(bio);
    BIO_clear_retry_flags(bio);
    if (length <= 0) {
        return 0;
    }
    for (;;) {
        ssize_t got = recv(r->tcp, buffer, (size_t) length, 0);
        if (got >= 0) {
            r->tcp_drained = (size_t) got < (size_t) length;
            return (int) got;
        }
        if (errno == EINTR) {
            continue;
        }
        if (errno == EAGAIN || errno == EWOULDBLOCK) {
            BIO_set_retry_read(bio);
        }
        return -1;
    }
}

static long relay_bio_ctrl(BIO *bio, int command, long number, void *pointer)
{
    (void) bio;
    (void) number;
    (void) pointer;
    return command == BIO_CTRL_FLUSH ? 1 : 0;
}

static int relay_bio_create(BIO *bio)
{
    BIO_set_init(bio, 1);
    return 1;
}

/* ---- relay lifecycle (helper thread) ---- */

static void set_interest(relay *r, bool app, uint32_t interest)
{
    uint32_t *current = app ? &r->app_interest : &r->tcp_interest;
    int fd = app ? r->app : r->tcp;
    if (fd < 0 || (app && !r->app_registered) || *current == interest) {
        return;
    }
    struct epoll_event event = {.events = interest, .data.ptr = app ? &r->app_end : &r->tcp_end};
    if (epoll_ctl(r->thread->epoll_fd, EPOLL_CTL_MOD, fd, &event) != 0) {
        r->failed = true;
        return;
    }
    *current = interest;
}

/* Closes both sockets now; the memory goes at the end of the epoll batch,
 * which may still hold events for this relay. */
static void relay_free(relay *r)
{
    if (r->dead) {
        return;
    }
    r->dead = true;
    tls_thread *t = r->thread;
    if (r->prev != NULL) {
        r->prev->next = r->next;
    } else {
        t->relays = r->next;
    }
    if (r->next != NULL) {
        r->next->prev = r->prev;
    }
    if (r->handshaking) {
        atomic_fetch_sub(&pending_connections, 1);
    }
    /* closing removes the fds from the epoll set */
    if (r->app >= 0) {
        close(r->app);
        r->app = -1;
    }
    if (r->tcp >= 0) {
        close(r->tcp); /* -1: handed over to the worker loop with its SSL */
        r->tcp = -1;
    }
    r->next = t->graveyard;
    t->graveyard = r;
}

static void bury(tls_thread *t)
{
    while (t->graveyard != NULL) {
        relay *r = t->graveyard;
        t->graveyard = r->next;
        SSL_free(r->ssl);
        free(r->out);
        free(r);
    }
}

/* Sends queued ciphertext. false when the client socket failed. */
static bool flush_out(relay *r)
{
    while (r->out_offset < r->out_length) {
        ssize_t sent = send(r->tcp, r->out + r->out_offset, r->out_length - r->out_offset, MSG_NOSIGNAL);
        if (sent < 0) {
            if (errno == EINTR) {
                continue;
            }
            return errno == EAGAIN || errno == EWOULDBLOCK;
        }
        r->out_offset += (size_t) sent;
    }
    r->out_offset = r->out_length = 0;
    if (r->out_capacity > 4 * RELAY_LIMIT) {
        /* a large response went out: give the buffer back */
        free(r->out);
        r->out = NULL;
        r->out_capacity = 0;
    }
    return true;
}

static void post_handoff(void *data)
{
    handoff *h = data;
    atomic_fetch_sub(&pending_connections, 1);
    bool taken = h->h2 ? pamc_h2_accept(h->fd, (struct sockaddr *) &h->address, h->address_length, NULL, NULL, "https")
                       : pamc_http1_accept(h->fd, (struct sockaddr *) &h->address, h->address_length, NULL, NULL, "https");
    if (!taken) {
        close(h->fd);
    }
    free(h);
}

static void handshake_finished(relay *r)
{
    int pair[2];
    handoff *h = malloc(sizeof *h);
    if (h == NULL || socketpair(AF_UNIX, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0, pair) != 0) {
        free(h);
        r->failed = true;
        return;
    }
    struct epoll_event event = {.events = EPOLLIN | EPOLLRDHUP, .data.ptr = &r->app_end};
    if (epoll_ctl(r->thread->epoll_fd, EPOLL_CTL_ADD, pair[0], &event) != 0) {
        close(pair[0]);
        close(pair[1]);
        free(h);
        r->failed = true;
        return;
    }
    r->app = pair[0];
    r->app_interest = EPOLLIN | EPOLLRDHUP;
    r->app_registered = true;
    const unsigned char *protocol = NULL;
    unsigned int protocol_length = 0;
    SSL_get0_alpn_selected(r->ssl, &protocol, &protocol_length);
    h->fd = pair[1];
    h->h2 = protocol_length == 2 && memcmp(protocol, "h2", 2) == 0;
    memcpy(&h->address, &r->address, r->address_length);
    h->address_length = r->address_length;
    r->handshaking = false; /* the count moves to the handoff */
    r->deadline_ms = 0;
    if (!pamc_loop_post(post_handoff, h)) {
        atomic_fetch_sub(&pending_connections, 1);
        close(h->fd);
        free(h);
        r->failed = true;
    }
}

/* handed to the worker loop once a handshake completed, in handshakes-only mode */
typedef struct adoption {
    int fd;
    SSL *ssl;
    char *queued; /* ciphertext the client socket did not take yet (session tickets) */
    size_t queued_length;
    struct sockaddr_storage address;
    socklen_t address_length;
} adoption;

static void post_adoption(void *data)
{
    adoption *a = data;
    atomic_fetch_sub(&pending_connections, 1);
    pamc_tls_adopt(a->fd, a->ssl, a->queued, a->queued_length, (struct sockaddr *) &a->address, a->address_length);
    free(a->queued);
    free(a);
}

/* Handshakes-only mode: the worker loop takes the client socket and its SSL
 * and runs the record layer itself (tls.c), with no socketpair in between.
 * Records read ahead with the client's Finished (often its first request)
 * stay in the SSL and move with it: the transports read them as soon as they
 * take the connection, as after a handshake on the worker. false leaves the
 * connection to the relay (no memory), which serves it as in the default mode. */
static bool hand_over(relay *r)
{
    if (!flush_out(r)) {
        relay_free(r);
        return true;
    }
    adoption *a = malloc(sizeof *a);
    if (a == NULL) {
        return false;
    }
    if (epoll_ctl(r->thread->epoll_fd, EPOLL_CTL_DEL, r->tcp, NULL) != 0) {
        free(a);
        return false;
    }
    a->fd = r->tcp;
    a->ssl = r->ssl;
    a->queued = NULL;
    a->queued_length = r->out_length - r->out_offset;
    if (a->queued_length > 0) {
        memmove(r->out, r->out + r->out_offset, a->queued_length);
        a->queued = r->out;
        r->out = NULL;
        r->out_length = r->out_offset = r->out_capacity = 0;
    }
    memcpy(&a->address, &r->address, r->address_length);
    a->address_length = r->address_length;
    r->tcp = -1;
    r->ssl = NULL;
    r->handshaking = false; /* the count moves to the adoption */
    if (!pamc_loop_post(post_adoption, a)) {
        atomic_fetch_sub(&pending_connections, 1);
        SSL_free(a->ssl);
        close(a->fd);
        free(a->queued);
        free(a);
    }
    relay_free(r);
    return true;
}

/* Decrypted data -> worker. false when the worker's end cannot take more now. */
static bool drain_in(relay *r)
{
    while (r->in_offset < r->in_length) {
        ssize_t sent = send(r->app, r->in + r->in_offset, r->in_length - r->in_offset, MSG_NOSIGNAL);
        if (sent < 0) {
            if (errno == EINTR) {
                continue;
            }
            if (errno != EAGAIN && errno != EWOULDBLOCK) {
                /* the worker closed its end: nothing will read this */
                r->app_eof = true;
                r->in_offset = r->in_length = 0;
                return true;
            }
            return false;
        }
        r->in_offset += (size_t) sent;
    }
    r->in_offset = r->in_length = 0;
    return true;
}

/*
 * The helpers' epoll is level-triggered: a socket read that came back short
 * took everything there was, and epoll reports the socket again when more
 * arrives. So a direction stops after a short read instead of reading again
 * only to get EAGAIN (one system call less per request on each side).
 */
static void client_to_app(relay *r)
{
    bool drained = false;
    while (!r->client_eof && !r->failed) {
        if (!drain_in(r) || drained) {
            return;
        }
        size_t got = 0;
        ERR_clear_error();
        int rc = SSL_read_ex(r->ssl, r->in, sizeof r->in, &got);
        if (rc == 1) {
            if (r->app_eof) {
                continue; /* discard */
            }
            r->in_offset = 0;
            r->in_length = got;
            r->forwarded = true;
            drained = r->tcp_drained && !SSL_has_pending(r->ssl);
            continue;
        }
        int error = SSL_get_error(r->ssl, rc);
        if (error == SSL_ERROR_WANT_READ || error == SSL_ERROR_WANT_WRITE) {
            return;
        }
        if (error == SSL_ERROR_ZERO_RETURN || error == SSL_ERROR_SYSCALL) {
            /* close_notify, or EOF / reset of the TCP connection */
            r->client_eof = true;
            if (r->app >= 0) {
                shutdown(r->app, SHUT_WR);
            }
            return;
        }
        r->failed = true;
        return;
    }
}

/* Worker data -> TLS records in relay->out. true when it took any. */
static bool app_to_client(relay *r)
{
    char plain[RECORD_SIZE];
    bool took = false;
    while (!r->app_eof && !r->failed && r->out_length - r->out_offset < RELAY_LIMIT) {
        ssize_t got = recv(r->app, plain, sizeof plain, 0);
        if (got < 0) {
            if (errno == EINTR) {
                continue;
            }
            if (errno == EAGAIN || errno == EWOULDBLOCK) {
                return took;
            }
            r->app_eof = true;
            break;
        }
        if (got == 0) {
            r->app_eof = true;
            break;
        }
        size_t written = 0;
        ERR_clear_error();
        if (SSL_write_ex(r->ssl, plain, (size_t) got, &written) != 1 || written != (size_t) got) {
            r->failed = true; /* the BIO never blocks: a short write is fatal */
            return took;
        }
        took = true;
        if ((size_t) got < sizeof plain && r->app_registered) {
            break; /* short read: epoll reports the rest (relay_pump reads an unregistered end to the end) */
        }
    }
    if (r->app_eof && !r->shutdown_sent && !r->failed) {
        r->shutdown_sent = true;
        ERR_clear_error();
        SSL_shutdown(r->ssl); /* close_notify; never waits for the client's */
        r->deadline_ms = now_ms() + LINGER_MS;
    }
    return took;
}

/*
 * Runs every step that can make progress, then sets the epoll interest.
 * Ciphertext goes out once per pump, so a response and its close_notify
 * share one send. The session tickets written at the end of the handshake
 * wait for the response when the request came with the client's Finished
 * (rustls does the same): the client then gets one segment less to read.
 * They wait only for the worker's first bytes: once any arrived they all go
 * out, since the worker may need more from the client before it answers (an
 * HTTP/2 upload past the initial window waits for SETTINGS/WINDOW_UPDATE).
 */
static void relay_pump(relay *r)
{
    bool hold = false;
    if (r->handshaking) {
        ERR_clear_error();
        int rc = SSL_do_handshake(r->ssl);
        int error = rc == 1 ? SSL_ERROR_NONE : SSL_get_error(r->ssl, rc);
        if (error != SSL_ERROR_NONE && error != SSL_ERROR_WANT_READ && error != SSL_ERROR_WANT_WRITE) {
            relay_free(r); /* bad client hello, no shared cipher, plain HTTP on the TLS port... */
            return;
        }
        if (error != SSL_ERROR_NONE) {
            if (!flush_out(r)) {
                relay_free(r);
                return;
            }
            set_interest(r, false, EPOLLIN | (r->out_offset < r->out_length ? EPOLLOUT : 0u));
            if (r->failed) {
                relay_free(r);
            }
            return;
        }
        if (handshakes_only && hand_over(r)) {
            return;
        }
        handshake_finished(r);
        if (r->failed) {
            relay_free(r);
            return;
        }
        hold = true;
    }
    r->forwarded = false;
    client_to_app(r);
    bool replied = app_to_client(r);
    hold = hold && r->forwarded && !replied && !r->app_eof && !r->client_eof && !r->failed;
    if (!hold && !r->failed && !flush_out(r)) {
        r->failed = true;
    }
    /* the worker hung up: no epoll event will announce the rest it wrote,
     * so keep moving it while the client socket takes everything */
    while (!r->app_registered && r->app >= 0 && !r->app_eof && !r->failed && r->out_offset == r->out_length) {
        app_to_client(r);
        if (!flush_out(r)) {
            r->failed = true;
        }
    }
    bool out_pending = !hold && r->out_offset < r->out_length;
    bool in_pending = r->in_offset < r->in_length;
    if (r->failed || (r->shutdown_sent && !out_pending) || (r->client_eof && r->app_eof && !out_pending)) {
        relay_free(r);
        return;
    }
    set_interest(r, false,
                 (r->client_eof || in_pending ? 0u : (uint32_t) EPOLLIN) | (out_pending ? (uint32_t) EPOLLOUT : 0u));
    set_interest(r, true,
                 (r->app_eof || out_pending ? 0u : (uint32_t) (EPOLLIN | EPOLLRDHUP))
                     | (in_pending ? (uint32_t) EPOLLOUT : 0u));
    if (r->failed) {
        relay_free(r);
    }
}

static void relay_start(tls_thread *t, relay *r)
{
    r->thread = t;
    r->ssl = SSL_new(offload_ctx);
    BIO *bio = r->ssl != NULL ? BIO_new(relay_bio) : NULL;
    if (bio == NULL) {
        SSL_free(r->ssl);
        close(r->tcp);
        free(r);
        atomic_fetch_sub(&pending_connections, 1);
        return;
    }
    BIO_set_data(bio, r);
    SSL_set_bio(r->ssl, bio, bio); /* one reference, owned by the SSL */
    SSL_set_accept_state(r->ssl);
    r->next = t->relays;
    r->prev = NULL;
    if (t->relays != NULL) {
        t->relays->prev = r;
    }
    t->relays = r;
    r->tcp_end = (endpoint) {r, false};
    r->app_end = (endpoint) {r, true};
    r->tcp_interest = EPOLLIN;
    struct epoll_event event = {.events = EPOLLIN, .data.ptr = &r->tcp_end};
    if (epoll_ctl(t->epoll_fd, EPOLL_CTL_ADD, r->tcp, &event) != 0) {
        relay_free(r);
        return;
    }
    relay_pump(r);
}

static void take_incoming(tls_thread *t)
{
    uint64_t value;
    while (read(t->wake_fd, &value, sizeof value) > 0) {
    }
    pthread_mutex_lock(&t->lock);
    relay *pushed = t->incoming;
    t->incoming = NULL;
    pthread_mutex_unlock(&t->lock);
    /* the worker pushes on the head: queue them in arrival order, so a burst
     * of handshakes does not keep the oldest ones waiting the longest */
    relay *list = NULL, *last = pushed;
    while (pushed != NULL) {
        relay *r = pushed;
        pushed = r->next;
        r->next = list;
        list = r;
    }
    if (list == NULL) {
        return;
    }
    if (t->backlog_tail != NULL) {
        t->backlog_tail->next = list;
    } else {
        t->backlog = list;
    }
    t->backlog_tail = last;
}

/* A connection's first handshake step (key exchange and signature) is the
 * expensive one: start a few per loop turn, so the connections already past
 * it (their Finished and first request) never wait behind a whole burst. */
#define STARTS_PER_TURN 4

static void start_backlog(tls_thread *t)
{
    for (int started = 0; started < STARTS_PER_TURN && t->backlog != NULL; started++) {
        relay *r = t->backlog;
        t->backlog = r->next;
        if (t->backlog == NULL) {
            t->backlog_tail = NULL;
        }
        relay_start(t, r);
    }
}

static void drop_backlog(tls_thread *t)
{
    while (t->backlog != NULL) {
        relay *r = t->backlog;
        t->backlog = r->next;
        close(r->tcp);
        free(r);
        atomic_fetch_sub(&pending_connections, 1);
    }
    t->backlog_tail = NULL;
}

static void expire(tls_thread *t, uint64_t now)
{
    relay *r = t->relays;
    while (r != NULL) {
        relay *next = r->next;
        if (r->deadline_ms != 0 && now >= r->deadline_ms) {
            relay_free(r);
        }
        r = next;
    }
}

static void *thread_main(void *data)
{
    tls_thread *t = data;
    struct epoll_event events[MAX_EVENTS];
    uint64_t next_scan = now_ms() + 1000;
    uint64_t stop_deadline = 0;
    for (;;) {
        int timeout = t->backlog != NULL ? 0 : stop_deadline != 0 ? 50 : t->relays != NULL ? 1000 : -1;
        int count = epoll_wait(t->epoll_fd, events, MAX_EVENTS, timeout);
        bool incoming = false;
        for (int i = 0; i < count; i++) {
            if (events[i].data.ptr == NULL) {
                incoming = true;
                continue;
            }
            endpoint *end = events[i].data.ptr;
            relay *r = end->owner;
            if (r->dead) {
                continue;
            }
            if (!end->app && (events[i].events & EPOLLERR)) {
                relay_free(r); /* reset by the client */
                continue;
            }
            if (end->app && (events[i].events & (EPOLLHUP | EPOLLERR)) && r->app_registered) {
                /* the worker closed its end: what it wrote is still read
                 * (driven by the client socket from now on), but a hung-up
                 * socket would report EPOLLHUP on every wait */
                epoll_ctl(t->epoll_fd, EPOLL_CTL_DEL, r->app, NULL);
                r->app_registered = false;
            }
            relay_pump(r);
        }
        /* new connections after the ready ones: their first handshake step
         * is the expensive one, and running a burst of them first held the
         * responses of connections already past their handshake (p99) */
        if (incoming) {
            take_incoming(t);
        }
        start_backlog(t);
        pthread_mutex_lock(&t->lock);
        bool stop = t->stop;
        pthread_mutex_unlock(&t->lock);
        uint64_t now = now_ms();
        if (stop && stop_deadline == 0) {
            /* the worker drained: let the last responses (and close_notify)
             * reach their clients, for STOP_GRACE_MS at most */
            stop_deadline = now + STOP_GRACE_MS;
        }
        if (stop) {
            /* nothing takes a new connection any more */
            drop_backlog(t);
            for (relay *r = t->relays, *next; r != NULL; r = next) {
                next = r->next;
                if (r->handshaking) {
                    relay_free(r);
                }
            }
            bury(t);
        }
        if (stop && (t->relays == NULL || now >= stop_deadline)) {
            break;
        }
        if (now >= next_scan) {
            expire(t, now);
            next_scan = now + 1000;
        }
        bury(t);
    }
    drop_backlog(t);
    while (t->relays != NULL) {
        relay_free(t->relays);
    }
    bury(t);
    return NULL;
}

/* ---- worker side ---- */

static void stop_threads(unsigned count)
{
    for (unsigned i = 0; i < count; i++) {
        tls_thread *t = &threads[i];
        if (t->started) {
            pthread_mutex_lock(&t->lock);
            t->stop = true;
            pthread_mutex_unlock(&t->lock);
            uint64_t one = 1;
            ssize_t ignored = write(t->wake_fd, &one, sizeof one);
            (void) ignored;
            pthread_join(t->thread, NULL);
        }
        relay *r = t->incoming;
        while (r != NULL) {
            relay *next = r->next;
            close(r->tcp);
            free(r);
            atomic_fetch_sub(&pending_connections, 1);
            r = next;
        }
        if (t->epoll_fd >= 0) {
            close(t->epoll_fd);
        }
        if (t->wake_fd >= 0) {
            close(t->wake_fd);
        }
        pthread_mutex_destroy(&t->lock);
    }
    free(threads);
    threads = NULL;
    thread_count = 0;
}

bool pamc_tls_offload_start(struct ssl_ctx_st *ctx, unsigned count, uint64_t timeout_ms, bool handshakes)
{
    if (count == 0 || threads != NULL) {
        return threads != NULL;
    }
    if (relay_bio == NULL) {
        relay_bio = BIO_meth_new(BIO_get_new_index() | BIO_TYPE_SOURCE_SINK, "pam relay socket");
        if (relay_bio == NULL) {
            return false;
        }
        BIO_meth_set_write(relay_bio, relay_bio_write);
        BIO_meth_set_read(relay_bio, relay_bio_read);
        BIO_meth_set_ctrl(relay_bio, relay_bio_ctrl);
        BIO_meth_set_create(relay_bio, relay_bio_create);
    }
    threads = calloc(count, sizeof *threads);
    if (threads == NULL) {
        return false;
    }
    offload_ctx = ctx;
    handshake_timeout_ms = timeout_ms;
    handshakes_only = handshakes;
    for (unsigned i = 0; i < count; i++) {
        tls_thread *t = &threads[i];
        pthread_mutex_init(&t->lock, NULL);
        t->epoll_fd = epoll_create1(EPOLL_CLOEXEC);
        t->wake_fd = eventfd(0, EFD_NONBLOCK | EFD_CLOEXEC);
        struct epoll_event event = {.events = EPOLLIN, .data.ptr = NULL};
        bool ok = t->epoll_fd >= 0 && t->wake_fd >= 0 && epoll_ctl(t->epoll_fd, EPOLL_CTL_ADD, t->wake_fd, &event) == 0;
        if (ok) {
            /* the helpers take no signal: the worker loop handles them */
            sigset_t all, previous;
            sigfillset(&all);
            pthread_sigmask(SIG_SETMASK, &all, &previous);
            ok = pthread_create(&t->thread, NULL, thread_main, t) == 0;
            pthread_sigmask(SIG_SETMASK, &previous, NULL);
            t->started = ok;
        }
        if (!ok) {
            stop_threads(i + 1);
            return false;
        }
    }
    thread_count = count;
    return true;
}

bool pamc_tls_offload_accept(int fd, const struct sockaddr *address, socklen_t address_length)
{
    if (threads == NULL) {
        return false;
    }
    relay *r = calloc(1, sizeof *r);
    if (r == NULL) {
        return false;
    }
    r->tcp = fd;
    r->app = -1;
    r->handshaking = true;
    r->deadline_ms = now_ms() + handshake_timeout_ms;
    if (address_length > sizeof r->address) {
        address_length = sizeof r->address;
    }
    memcpy(&r->address, address, address_length);
    r->address_length = address_length;
    atomic_fetch_add(&pending_connections, 1);
    tls_thread *t = &threads[next_thread++ % thread_count];
    pthread_mutex_lock(&t->lock);
    bool was_empty = t->incoming == NULL;
    r->next = t->incoming;
    t->incoming = r;
    pthread_mutex_unlock(&t->lock);
    if (was_empty) {
        uint64_t one = 1;
        ssize_t ignored = write(t->wake_fd, &one, sizeof one);
        (void) ignored;
    }
    return true;
}

size_t pamc_tls_offload_connections(void)
{
    return atomic_load(&pending_connections);
}

void pamc_tls_offload_stop(void)
{
    if (threads != NULL) {
        stop_threads(thread_count);
    }
}
