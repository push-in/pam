/*
 * TLS termination with OpenSSL 3, as a pamc_io layer under the HTTP/1.1 and
 * HTTP/2 transports.
 *
 * - Session ticket keys are drawn once per `pam` process, at startup, so
 *   every worker forked from it (cluster workers, `pam start` zygotes and
 *   their workers, across reloads) uses the same keys and a client resumes
 *   its session on any worker, as with nginx's inherited keys. The SSL_CTX
 *   itself may be built in each worker (pamc_hook_configure).
 * - Defaults follow rustls: TLS 1.2 and 1.3 only, AEAD ciphers with forward
 *   secrecy (AES-128-GCM preferred, as Mozilla recommends), X25519/P-256/P-384,
 *   no compression, no renegotiation.
 * - Where a worker has CPUs to spare, helper threads (tls_offload.c,
 *   PAM_TLS_THREADS) run the handshakes and the record crypto, and the
 *   worker reads plaintext from a socketpair.
 * - ALPN offers h2 then http/1.1; the handshake picks the transport.
 *
 * I/O model: a custom BIO reads straight from the socket (OpenSSL keeps one
 * record buffer, released when idle: SSL_MODE_RELEASE_BUFFERS) and never
 * blocks on writes. Records produced by an SSL call land in a per-worker
 * scratch buffer and go out with one send() when the call returns; whatever
 * the socket does not take is kept in a per-connection backlog. writev()
 * accepts new plaintext only when that backlog is empty and at most
 * WRITE_LIMIT bytes per call, so a connection never buffers more than about
 * one call worth of ciphertext (hard cap BACKLOG_LIMIT).
 */
#define _GNU_SOURCE
#include <errno.h>
#include <limits.h>
#include <sched.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/random.h>
#include <sys/socket.h>
#include <unistd.h>

#include <openssl/bio.h>
#include <openssl/err.h>
#include <openssl/ssl.h>

#include "hooks.h"
#include "http1.h"
#include "loop.h"
#include "tls.h"

#define RECORD_SIZE 16384
#define WRITE_LIMIT (4 * RECORD_SIZE)
/* WRITE_LIMIT of plaintext plus per-record overhead, with room for alerts and tickets */
#define SCRATCH_SIZE (WRITE_LIMIT + 8192)
#define BACKLOG_LIMIT (256 * 1024)

typedef struct tls_conn {
    pamc_watch watch; /* handshake only */
    pamc_timer timer; /* handshake only */
    int fd;
    SSL *ssl;
    char *out; /* ciphertext backlog */
    size_t out_length, out_offset, out_capacity;
    int read_errno;
    int write_errno;
    bool handshaking;
    bool fatal;
    struct sockaddr_storage address;
    socklen_t address_length;
} tls_conn;

static SSL_CTX *ssl_ctx;
static BIO_METHOD *bio_method;
static pamc_server_config cfg;
static size_t handshakes;
static unsigned offload_threads = UINT_MAX; /* UINT_MAX: auto_threads() */
static bool offload_handshakes_only; /* PAM_TLS_OFFLOAD=handshake */

/* records produced by the SSL call in progress (single-threaded worker) */
static char scratch[SCRATCH_SIZE];
static size_t scratch_length;
static char stage[RECORD_SIZE];

static const unsigned char alpn_protocols[] = "\x02h2\x08http/1.1";

/* name (16), HMAC secret (32), AES key (32): SSL_CTX_set_tlsext_ticket_keys */
static unsigned char ticket_keys[80];
static bool ticket_keys_ready;

__attribute__((constructor)) static void draw_ticket_keys(void)
{
    ticket_keys_ready = getrandom(ticket_keys, sizeof ticket_keys, GRND_NONBLOCK) == (ssize_t) sizeof ticket_keys;
}

/* ---- ciphertext output ---- */

static bool backlog_append(tls_conn *t, const char *data, size_t length)
{
    if (length == 0) {
        return true;
    }
    if (t->out_offset > 0 && t->out_offset == t->out_length) {
        t->out_offset = t->out_length = 0;
    }
    if (t->out_length + length > t->out_capacity) {
        if (t->out_offset > 0) {
            memmove(t->out, t->out + t->out_offset, t->out_length - t->out_offset);
            t->out_length -= t->out_offset;
            t->out_offset = 0;
        }
        size_t needed = t->out_length + length;
        if (needed > BACKLOG_LIMIT) {
            return false;
        }
        if (needed > t->out_capacity) {
            size_t next = needed < 32768 ? 32768 : needed + needed / 2;
            if (next > BACKLOG_LIMIT) {
                next = BACKLOG_LIMIT;
            }
            char *grown = realloc(t->out, next);
            if (grown == NULL) {
                return false;
            }
            t->out = grown;
            t->out_capacity = next;
        }
    }
    memcpy(t->out + t->out_length, data, length);
    t->out_length += length;
    return true;
}

/* Sends the backlog. false when bytes remain (errno EAGAIN) or the socket failed. */
static bool backlog_flush(tls_conn *t)
{
    if (t->write_errno != 0) {
        errno = t->write_errno;
        return false;
    }
    while (t->out_offset < t->out_length) {
        ssize_t sent = send(t->fd, t->out + t->out_offset, t->out_length - t->out_offset, MSG_NOSIGNAL);
        if (sent < 0) {
            if (errno == EINTR) {
                continue;
            }
            if (errno != EAGAIN && errno != EWOULDBLOCK) {
                t->write_errno = errno;
            }
            return false;
        }
        t->out_offset += (size_t) sent;
    }
    /* empty: give the memory back (it is only needed under backpressure) */
    free(t->out);
    t->out = NULL;
    t->out_length = t->out_offset = t->out_capacity = 0;
    return true;
}

/* Moves what the last SSL call produced to the socket (or the backlog). */
static void commit(tls_conn *t)
{
    if (scratch_length == 0) {
        return;
    }
    size_t length = scratch_length;
    scratch_length = 0;
    size_t sent_total = 0;
    if (t->out_offset == t->out_length && t->write_errno == 0) {
        while (sent_total < length) {
            ssize_t sent = send(t->fd, scratch + sent_total, length - sent_total, MSG_NOSIGNAL);
            if (sent < 0) {
                if (errno == EINTR) {
                    continue;
                }
                if (errno != EAGAIN && errno != EWOULDBLOCK) {
                    t->write_errno = errno;
                }
                break;
            }
            sent_total += (size_t) sent;
        }
    }
    if (t->write_errno != 0) {
        return;
    }
    if (sent_total < length && !backlog_append(t, scratch + sent_total, length - sent_total)) {
        t->write_errno = ENOBUFS;
    }
}

/* ---- BIO: reads from the socket, writes into the scratch buffer ---- */

static int bio_write(BIO *bio, const char *data, int length)
{
    tls_conn *t = BIO_get_data(bio);
    BIO_clear_retry_flags(bio);
    if (length <= 0) {
        return 0;
    }
    size_t size = (size_t) length;
    if (scratch_length + size > sizeof scratch) {
        /* larger than one call should produce: keep the order through the backlog */
        if (!backlog_append(t, scratch, scratch_length) || !backlog_append(t, data, size)) {
            scratch_length = 0;
            t->write_errno = ENOBUFS;
            return -1;
        }
        scratch_length = 0;
        return length;
    }
    memcpy(scratch + scratch_length, data, size);
    scratch_length += size;
    return length;
}

static int bio_read(BIO *bio, char *buffer, int length)
{
    tls_conn *t = BIO_get_data(bio);
    BIO_clear_retry_flags(bio);
    if (length <= 0) {
        return 0;
    }
    for (;;) {
        ssize_t got = recv(t->fd, buffer, (size_t) length, 0);
        if (got >= 0) {
            return (int) got;
        }
        if (errno == EINTR) {
            continue;
        }
        if (errno == EAGAIN || errno == EWOULDBLOCK) {
            BIO_set_retry_read(bio);
        } else {
            t->read_errno = errno;
        }
        return -1;
    }
}

static long bio_ctrl(BIO *bio, int command, long number, void *pointer)
{
    (void) bio;
    (void) number;
    (void) pointer;
    return command == BIO_CTRL_FLUSH ? 1 : 0;
}

static int bio_create(BIO *bio)
{
    BIO_set_init(bio, 1);
    return 1;
}

static bool bio_setup(void)
{
    if (bio_method != NULL) {
        return true;
    }
    bio_method = BIO_meth_new(BIO_get_new_index() | BIO_TYPE_SOURCE_SINK, "pam socket");
    if (bio_method == NULL) {
        return false;
    }
    BIO_meth_set_write(bio_method, bio_write);
    BIO_meth_set_read(bio_method, bio_read);
    BIO_meth_set_ctrl(bio_method, bio_ctrl);
    BIO_meth_set_create(bio_method, bio_create);
    return true;
}

/* ---- pamc_io ---- */

static ssize_t tls_recv(void *ctx, int fd, void *buffer, size_t length)
{
    (void) fd;
    tls_conn *t = ctx;
    if (t->fatal) {
        errno = EPROTO;
        return -1;
    }
    if (t->out_offset < t->out_length) {
        backlog_flush(t); /* tickets or alerts still queued */
    }
    if (t->write_errno != 0) {
        errno = t->write_errno;
        return -1;
    }
    ERR_clear_error();
    size_t got = 0;
    int rc = SSL_read_ex(t->ssl, buffer, length, &got);
    int error = rc == 1 ? SSL_ERROR_NONE : SSL_get_error(t->ssl, rc);
    commit(t); /* key updates, alerts */
    switch (error) {
    case SSL_ERROR_NONE:
        return (ssize_t) got;
    case SSL_ERROR_WANT_READ:
    case SSL_ERROR_WANT_WRITE:
        errno = EAGAIN;
        return -1;
    case SSL_ERROR_ZERO_RETURN:
        return 0;
    case SSL_ERROR_SYSCALL:
        t->fatal = true;
        if (t->read_errno != 0) {
            errno = t->read_errno;
            return -1;
        }
        return 0;
    default:
        t->fatal = true;
        errno = EPROTO;
        return -1;
    }
}

static bool ssl_write_all(tls_conn *t, const void *data, size_t length)
{
    ERR_clear_error();
    size_t written = 0;
    /* the BIO never blocks: a write either takes everything or failed for good */
    int rc = SSL_write_ex(t->ssl, data, length, &written);
    if (rc != 1 || written != length) {
        int error = SSL_get_error(t->ssl, rc);
        if (error != SSL_ERROR_WANT_WRITE && error != SSL_ERROR_WANT_READ) {
            t->fatal = true;
        }
        return false;
    }
    return true;
}

static ssize_t tls_writev(void *ctx, int fd, const struct iovec *iov, int count)
{
    (void) fd;
    tls_conn *t = ctx;
    if (t->fatal) {
        errno = EPIPE;
        return -1;
    }
    if (t->out_offset < t->out_length && !backlog_flush(t)) {
        return -1; /* EAGAIN (or the socket error) */
    }
    if (t->write_errno != 0) {
        errno = t->write_errno;
        return -1;
    }
    size_t accepted = 0, staged = 0;
    bool ok = true;
    for (int i = 0; i < count && accepted < WRITE_LIMIT && ok; i++) {
        const char *p = iov[i].iov_base;
        size_t n = iov[i].iov_len;
        while (n > 0 && accepted < WRITE_LIMIT) {
            size_t room = WRITE_LIMIT - accepted;
            if (staged == 0 && n >= RECORD_SIZE) {
                /* full records straight from the caller's memory */
                size_t take = n < room ? n : room;
                if (!(ok = ssl_write_all(t, p, take))) {
                    break;
                }
                p += take;
                n -= take;
                accepted += take;
                continue;
            }
            size_t take = RECORD_SIZE - staged;
            if (take > n) {
                take = n;
            }
            if (take > room) {
                take = room;
            }
            memcpy(stage + staged, p, take);
            staged += take;
            p += take;
            n -= take;
            accepted += take;
            if (staged == RECORD_SIZE) {
                if (!(ok = ssl_write_all(t, stage, staged))) {
                    break;
                }
                staged = 0;
            }
        }
    }
    if (ok && staged > 0) {
        ok = ssl_write_all(t, stage, staged);
    }
    commit(t);
    if (!ok || t->write_errno != 0) {
        t->fatal = true;
        errno = t->write_errno != 0 ? t->write_errno : EPROTO;
        return -1;
    }
    return (ssize_t) accepted;
}

static bool tls_wants_write(void *ctx)
{
    tls_conn *t = ctx;
    return t->out_offset < t->out_length;
}

static size_t tls_pending(void *ctx)
{
    tls_conn *t = ctx;
    size_t pending = (size_t) SSL_pending(t->ssl);
    return pending == 0 && SSL_has_pending(t->ssl) ? 1 : pending;
}

static void release_conn(void *data)
{
    free(data);
}

static void tls_destroy(void *ctx)
{
    tls_conn *t = ctx;
    if (!t->fatal && t->write_errno == 0 && !t->handshaking && t->out_offset == t->out_length) {
        /* best effort close_notify; never waits */
        ERR_clear_error();
        SSL_shutdown(t->ssl);
        commit(t);
    }
    scratch_length = 0;
    SSL_free(t->ssl);
    t->ssl = NULL;
    free(t->out);
    t->out = NULL;
    pamc_release_later(release_conn, t);
}

static const pamc_io tls_io = {
    .recv = tls_recv,
    .writev = tls_writev,
    .wants_write = tls_wants_write,
    .pending = tls_pending,
    .destroy = tls_destroy,
};

/* ---- handshake ---- */

size_t pamc_tls_handshakes(void)
{
    return handshakes;
}

static void handshake_end(tls_conn *t)
{
    pamc_timer_stop(&t->timer);
    pamc_watch_stop(&t->watch);
    t->handshaking = false;
    handshakes--;
}

static void handshake_fail(tls_conn *t)
{
    handshake_end(t);
    t->fatal = true;
    int fd = t->fd;
    tls_destroy(t);
    close(fd);
}

/* The handshake completed: the transport ALPN picked takes the connection. */
static void serve(tls_conn *t)
{
    const unsigned char *protocol = NULL;
    unsigned int protocol_length = 0;
    SSL_get0_alpn_selected(t->ssl, &protocol, &protocol_length);
    int fd = t->fd;
    bool taken;
    if (protocol_length == 2 && memcmp(protocol, "h2", 2) == 0) {
        taken = pamc_h2_accept(fd, (struct sockaddr *) &t->address, t->address_length, &tls_io, t, "https");
    } else {
        taken = pamc_http1_accept(fd, (struct sockaddr *) &t->address, t->address_length, &tls_io, t, "https");
    }
    if (!taken) {
        t->fatal = true;
        tls_destroy(t);
        close(fd);
    }
}

static void handshake_done(tls_conn *t)
{
    handshake_end(t);
    serve(t);
}

void pamc_tls_adopt(int fd, SSL *ssl, const char *queued, size_t queued_length, const struct sockaddr *address,
                    socklen_t address_length)
{
    tls_conn *t = calloc(1, sizeof *t);
    BIO *bio = t != NULL ? BIO_new(bio_method) : NULL;
    if (bio == NULL) {
        free(t);
        SSL_free(ssl);
        close(fd);
        return;
    }
    BIO_set_data(bio, t);
    SSL_set_bio(ssl, bio, bio); /* frees the helper's BIO; one reference, owned by the SSL */
    t->ssl = ssl;
    t->fd = fd;
    if (address_length > sizeof t->address) {
        address_length = sizeof t->address;
    }
    memcpy(&t->address, address, address_length);
    t->address_length = address_length;
    if (!backlog_append(t, queued, queued_length)) {
        t->fatal = true;
        tls_destroy(t);
        close(fd);
        return;
    }
    serve(t);
}

static void handshake_step(tls_conn *t)
{
    ERR_clear_error();
    int rc = SSL_do_handshake(t->ssl);
    int error = rc == 1 ? SSL_ERROR_NONE : SSL_get_error(t->ssl, rc);
    commit(t);
    if (t->write_errno != 0) {
        handshake_fail(t);
        return;
    }
    if (error == SSL_ERROR_NONE) {
        handshake_done(t);
        return;
    }
    if (error != SSL_ERROR_WANT_READ && error != SSL_ERROR_WANT_WRITE) {
        handshake_fail(t); /* bad client hello, no shared cipher, plain HTTP on the TLS port... */
        return;
    }
    uint32_t interest = PAMC_READ | (t->out_offset < t->out_length ? PAMC_WRITE : 0u);
    if (pamc_watch_set(&t->watch, interest) != 0) {
        handshake_fail(t);
    }
}

static void on_handshake_io(pamc_watch *watch, uint32_t events)
{
    tls_conn *t = watch->data;
    if (events & PAMC_ERROR) {
        handshake_fail(t);
        return;
    }
    if (t->out_offset < t->out_length && !backlog_flush(t) && t->write_errno != 0) {
        handshake_fail(t);
        return;
    }
    handshake_step(t);
}

static void on_handshake_timeout(pamc_timer *timer)
{
    handshake_fail(timer->data);
}

static bool tls_start(int fd, const struct sockaddr *address, socklen_t address_length)
{
    tls_conn *t = calloc(1, sizeof *t);
    if (t == NULL) {
        return false;
    }
    t->ssl = SSL_new(ssl_ctx);
    BIO *bio = t->ssl != NULL ? BIO_new(bio_method) : NULL;
    if (bio == NULL) {
        SSL_free(t->ssl);
        free(t);
        return false;
    }
    BIO_set_data(bio, t);
    SSL_set_bio(t->ssl, bio, bio); /* one reference, owned by the SSL */
    SSL_set_accept_state(t->ssl);
    t->fd = fd;
    if (address_length > sizeof t->address) {
        address_length = sizeof t->address;
    }
    memcpy(&t->address, address, address_length);
    t->address_length = address_length;
    t->handshaking = true;
    handshakes++;
    pamc_watch_init(&t->watch, fd, on_handshake_io, t);
    t->watch.edge = true;
    pamc_timer_init(&t->timer, on_handshake_timeout, t);
    pamc_timer_start(&t->timer, pamc_now_ms() + (cfg.header_read_timeout_ms > 0 ? cfg.header_read_timeout_ms : 10000));
    /* the first step (key exchange and signature, the expensive one) runs
     * from the loop, in turn with the connections already ready, instead of
     * inside a burst of accepts: that burst held their Finished and first
     * request (p99) */
    if (pamc_watch_set(&t->watch, PAMC_READ) != 0) {
        handshake_fail(t);
    }
    return true;
}

/* ---- context ---- */

static int select_alpn(SSL *ssl, const unsigned char **out, unsigned char *out_length, const unsigned char *in,
                       unsigned int in_length, void *arg)
{
    (void) ssl;
    (void) arg;
    unsigned char *selected = NULL;
    if (SSL_select_next_proto(&selected, out_length, alpn_protocols, sizeof alpn_protocols - 1, in, in_length)
        != OPENSSL_NPN_NEGOTIATED) {
        return SSL_TLSEXT_ERR_NOACK; /* no ALPN in common: HTTP/1.1 */
    }
    *out = selected;
    return SSL_TLSEXT_ERR_OK;
}

static const char *ssl_error_text(char *buffer, size_t size)
{
    unsigned long code = ERR_peek_last_error();
    if (code == 0) {
        snprintf(buffer, size, "unknown error");
    } else {
        ERR_error_string_n(code, buffer, size);
    }
    ERR_clear_error();
    return buffer;
}

static SSL_CTX *build_context(const char *certificate, const char *key, char *error, size_t error_size)
{
    char reason[256];
    SSL_CTX *ctx = SSL_CTX_new(TLS_server_method());
    if (ctx == NULL) {
        snprintf(error, error_size, "%s", ssl_error_text(reason, sizeof reason));
        return NULL;
    }
    SSL_CTX_set_min_proto_version(ctx, TLS1_2_VERSION);
    SSL_CTX_set_options(ctx, SSL_OP_NO_COMPRESSION | SSL_OP_NO_RENEGOTIATION | SSL_OP_CIPHER_SERVER_PREFERENCE
                                 | SSL_OP_IGNORE_UNEXPECTED_EOF | SSL_OP_NO_SESSION_RESUMPTION_ON_RENEGOTIATION);
    SSL_CTX_set_mode(ctx, SSL_MODE_RELEASE_BUFFERS);
    SSL_CTX_set_read_ahead(ctx, 1);
    /* ECDHE + AEAD only (the rustls suite list), in Mozilla's recommended
     * order: AES-128-GCM first. Its SHA-256 key schedule makes a handshake
     * (and a resumption) cheaper than AES-256-GCM's SHA-384 for both sides
     * (wrk: 10% more handshakes per client core). */
    if (SSL_CTX_set_cipher_list(ctx, "ECDHE-ECDSA-AES128-GCM-SHA256:ECDHE-RSA-AES128-GCM-SHA256:"
                                     "ECDHE-ECDSA-AES256-GCM-SHA384:ECDHE-RSA-AES256-GCM-SHA384:"
                                     "ECDHE-ECDSA-CHACHA20-POLY1305:ECDHE-RSA-CHACHA20-POLY1305")
            != 1
        || SSL_CTX_set_ciphersuites(ctx, "TLS_AES_128_GCM_SHA256:TLS_AES_256_GCM_SHA384:TLS_CHACHA20_POLY1305_SHA256")
               != 1
        || SSL_CTX_set1_groups_list(ctx, "X25519:P-256:P-384") != 1) {
        snprintf(error, error_size, "%s", ssl_error_text(reason, sizeof reason));
        SSL_CTX_free(ctx);
        return NULL;
    }
    /* resumption: stateless tickets (keys shared by the forked workers) plus a bounded cache */
    SSL_CTX_set_session_cache_mode(ctx, SSL_SESS_CACHE_SERVER);
    SSL_CTX_sess_set_cache_size(ctx, 1024);
    SSL_CTX_set_session_id_context(ctx, (const unsigned char *) "pam", 3);
    if (ticket_keys_ready) {
        SSL_CTX_set_tlsext_ticket_keys(ctx, ticket_keys, sizeof ticket_keys);
    }
    SSL_CTX_set_alpn_select_cb(ctx, select_alpn, NULL);
    if (SSL_CTX_use_certificate_chain_file(ctx, certificate) != 1) {
        snprintf(error, error_size, "cannot load certificate %s: %s", certificate, ssl_error_text(reason, sizeof reason));
        SSL_CTX_free(ctx);
        return NULL;
    }
    if (SSL_CTX_use_PrivateKey_file(ctx, key, SSL_FILETYPE_PEM) != 1) {
        snprintf(error, error_size, "cannot load private key %s: %s", key, ssl_error_text(reason, sizeof reason));
        SSL_CTX_free(ctx);
        return NULL;
    }
    if (SSL_CTX_check_private_key(ctx) != 1) {
        snprintf(error, error_size, "the private key does not match the certificate: %s",
                 ssl_error_text(reason, sizeof reason));
        SSL_CTX_free(ctx);
        return NULL;
    }
    return ctx;
}

static uint32_t clamp_window(uint64_t bytes)
{
    if (bytes < 65535) {
        return 65535;
    }
    if (bytes > 0x7fffffffu) {
        return 0x7fffffffu;
    }
    return (uint32_t) bytes;
}

/* ---- hooks ---- */

static void tls_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    cfg = *config;
    uint64_t value;
    pamc_h2_settings settings = {
        .max_concurrent_streams = 256,
        .stream_window = 1024 * 1024,
        .connection_window = 4 * 1024 * 1024,
    };
    if (pamc_json_u64(config_json, length, "http2MaxConcurrentStreams", &value)) {
        settings.max_concurrent_streams = value == 0 ? 1 : value > 0x7fffffffu ? 0x7fffffffu : (uint32_t) value;
    }
    if (pamc_json_u64(config_json, length, "http2StreamWindowBytes", &value)) {
        settings.stream_window = clamp_window(value);
    }
    if (pamc_json_u64(config_json, length, "http2ConnectionWindowBytes", &value)) {
        settings.connection_window = clamp_window(value);
    }
    if (settings.connection_window < settings.stream_window) {
        settings.connection_window = settings.stream_window;
    }
    pamc_h2_configure(config, &settings);

    if (getenv("PAM_INTERNAL_LISTEN_ADDRESS") != NULL) {
        return; /* pool and task workers: TLS ends at the public ingress (Rust run_async) */
    }
    static char certificate[4096], key[4096];
    bool has_certificate = pamc_json_string(config_json, length, "tlsCert", certificate, sizeof certificate)
                           && certificate[0] != '\0';
    bool has_key = pamc_json_string(config_json, length, "tlsKey", key, sizeof key) && key[0] != '\0';
    if (!has_certificate && !has_key) {
        return;
    }
    if (has_certificate != has_key) {
        exit(pamc_fail(PAMC_E_SERVER, "cannot configure TLS: both tlsCert and tlsKey must be configured"));
    }
    char error[768];
    if (!bio_setup()) {
        exit(pamc_fail(PAMC_E_SERVER, "cannot configure TLS: out of memory"));
    }
    ssl_ctx = build_context(certificate, key, error, sizeof error);
    if (ssl_ctx == NULL) {
        exit(pamc_fail(PAMC_E_SERVER, "cannot configure TLS: %s", error));
    }
    /* PAM_TLS_THREADS=N overrides the default (0: TLS on the worker thread) */
    const char *threads = getenv("PAM_TLS_THREADS");
    if (threads != NULL && *threads != '\0') {
        unsigned long count = strtoul(threads, NULL, 10);
        offload_threads = count > 16 ? 16 : (unsigned) count;
    }
    /* PAM_TLS_OFFLOAD=handshake: helpers run only the handshakes, records stay on the worker */
    const char *offload = getenv("PAM_TLS_OFFLOAD");
    offload_handshakes_only = offload != NULL && strcmp(offload, "handshake") == 0;
}

/*
 * PAM_TLS_THREADS default: helper threads only where this worker has cores to
 * spare (CPUs it may run on, divided by the workers): 2 from 3 CPUs per
 * worker (handshakes scale with them), none below. With 2 CPUs per worker
 * (4 workers on 8 CPUs) one helper gave +4% keep-alive but 8x the p99
 * (3.0 ms against 0.37 ms) and 14% fewer handshakes than TLS on the worker
 * thread, whose sibling CPU already runs another worker.
 */
static unsigned auto_threads(void)
{
    cpu_set_t set;
    long cpus = sched_getaffinity(0, sizeof set, &set) == 0 ? CPU_COUNT(&set) : sysconf(_SC_NPROCESSORS_ONLN);
    unsigned workers = pamc_worker_count > 1 ? pamc_worker_count : 1;
    long per_worker = cpus > 0 ? cpus / (long) workers : 1;
    return per_worker >= 3 ? 2 : 0;
}

static void tls_worker_started(unsigned worker_index)
{
    (void) worker_index;
    if (offload_threads == UINT_MAX) {
        offload_threads = auto_threads();
    }
    if (ssl_ctx != NULL && offload_threads > 0
        && !pamc_tls_offload_start(ssl_ctx, offload_threads,
                                   cfg.header_read_timeout_ms > 0 ? cfg.header_read_timeout_ms : 10000,
                                   offload_handshakes_only)) {
        fprintf(stderr, "pam: TLS helper threads unavailable, TLS runs on the worker thread\n");
    }
}

static bool tls_accept(int fd, const struct sockaddr *address, socklen_t address_length)
{
    if (ssl_ctx != NULL) {
        if (pamc_tls_offload_accept(fd, address, address_length) || tls_start(fd, address, address_length)) {
            return true;
        }
        close(fd); /* out of memory: refuse the connection */
        return true;
    }
    return pamc_h2c_sniff(fd, address, address_length);
}

static size_t tls_connections(void)
{
    return handshakes + pamc_tls_offload_connections() + pamc_h2_connections();
}

static void tls_worker_stopping(void)
{
    pamc_tls_offload_stop();
    pamc_h2_release_pools();
}

/* order 0: the accept hook must see every connection first (TLS, h2c preface) */
static const pamc_module tls_module = {
    .name = "tls-h2",
    .order = 0,
    .configure = tls_configure,
    .worker_started = tls_worker_started,
    .accept = tls_accept,
    .worker_stopping = tls_worker_stopping,
    .connections = tls_connections,
    .drain = pamc_h2_drain,
};

PAMC_MODULE(tls_module)
