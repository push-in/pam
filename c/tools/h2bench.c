/*
 * h2bench: a small HTTP/2 load generator (h2load is not packaged here).
 *
 *   h2bench [-t threads] [-c connections] [-m streams] [-d seconds] URL
 *
 * URL is https://host:port/path (TLS, ALPN h2) or http://host:port/path
 * (cleartext, prior knowledge). Every thread runs its own epoll loop with
 * `connections` connections, each keeping `streams` requests in flight.
 * Prints requests/s, bytes/s and non-2xx/failed counts.
 *
 * Build: make -C c h2bench (links the bundle's libssl, libcrypto, libnghttp2).
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <fcntl.h>
#include <netdb.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <pthread.h>
#include <stdatomic.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/epoll.h>
#include <sys/socket.h>
#include <time.h>
#include <unistd.h>

#include <nghttp2/nghttp2.h>
#include <openssl/err.h>
#include <openssl/ssl.h>

#define OUT_CAP (256 * 1024)

typedef struct conn {
    int fd;
    SSL *ssl;
    nghttp2_session *session;
    char *out;
    size_t out_length;
    bool dead;
    struct worker *worker;
} conn;

typedef struct worker {
    pthread_t thread;
    int epoll_fd;
    conn *conns;
    uint64_t done, failed, non2xx, bytes;
} worker;

static const char *host, *port, *path, *authority;
static bool use_tls;
static int connections = 10, streams = 10, threads = 1;
static double seconds = 5;
static SSL_CTX *ssl_ctx;
static atomic_bool stopping;

static double now_s(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (double) ts.tv_sec + (double) ts.tv_nsec / 1e9;
}

static int submit(conn *c);

static ssize_t on_send(nghttp2_session *session, const uint8_t *data, size_t length, int flags, void *user)
{
    (void) session;
    (void) flags;
    conn *c = user;
    size_t room = OUT_CAP - c->out_length;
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

static int on_header(nghttp2_session *session, const nghttp2_frame *frame, const uint8_t *name, size_t name_length,
                     const uint8_t *value, size_t value_length, uint8_t flags, void *user)
{
    (void) session;
    (void) frame;
    (void) flags;
    (void) value_length;
    conn *c = user;
    if (name_length == 7 && memcmp(name, ":status", 7) == 0 && value[0] != '2') {
        c->worker->non2xx++;
    }
    return 0;
}

static int on_data(nghttp2_session *session, uint8_t flags, int32_t stream_id, const uint8_t *data, size_t length,
                   void *user)
{
    (void) session;
    (void) flags;
    (void) stream_id;
    (void) data;
    ((conn *) user)->worker->bytes += length;
    return 0;
}

static int on_close(nghttp2_session *session, int32_t stream_id, uint32_t error_code, void *user)
{
    (void) session;
    (void) stream_id;
    conn *c = user;
    if (error_code != NGHTTP2_NO_ERROR) {
        c->worker->failed++;
    } else {
        c->worker->done++;
    }
    if (!atomic_load(&stopping)) {
        submit(c);
    }
    return 0;
}

static int submit(conn *c)
{
    const nghttp2_nv nva[] = {
        {(uint8_t *) ":method", (uint8_t *) "GET", 7, 3, 0},
        {(uint8_t *) ":scheme", (uint8_t *) (use_tls ? "https" : "http"), 7, use_tls ? 5 : 4, 0},
        {(uint8_t *) ":authority", (uint8_t *) authority, 10, strlen(authority), 0},
        {(uint8_t *) ":path", (uint8_t *) path, 5, strlen(path), 0},
    };
    return nghttp2_submit_request(c->session, NULL, nva, 4, NULL, NULL) < 0 ? -1 : 0;
}

static bool flush(conn *c)
{
    for (;;) {
        if (c->out_length > 0) {
            ssize_t n;
            if (c->ssl != NULL) {
                int rc = SSL_write(c->ssl, c->out, (int) c->out_length);
                if (rc <= 0) {
                    int error = SSL_get_error(c->ssl, rc);
                    return error == SSL_ERROR_WANT_WRITE || error == SSL_ERROR_WANT_READ;
                }
                n = rc;
            } else {
                n = send(c->fd, c->out, c->out_length, MSG_NOSIGNAL);
                if (n < 0) {
                    return errno == EAGAIN;
                }
            }
            memmove(c->out, c->out + n, c->out_length - (size_t) n);
            c->out_length -= (size_t) n;
            if (c->out_length > 0) {
                return true;
            }
        }
        if (!nghttp2_session_want_write(c->session)) {
            return true;
        }
        if (nghttp2_session_send(c->session) != 0) {
            return false;
        }
        if (c->out_length == 0) {
            return true;
        }
    }
}

static bool readable(conn *c)
{
    static __thread char buffer[65536];
    for (;;) {
        ssize_t n;
        if (c->ssl != NULL) {
            int rc = SSL_read(c->ssl, buffer, sizeof buffer);
            if (rc <= 0) {
                int error = SSL_get_error(c->ssl, rc);
                return error == SSL_ERROR_WANT_READ || error == SSL_ERROR_WANT_WRITE;
            }
            n = rc;
        } else {
            n = recv(c->fd, buffer, sizeof buffer, 0);
            if (n == 0) {
                return false;
            }
            if (n < 0) {
                return errno == EAGAIN;
            }
        }
        if (nghttp2_session_mem_recv(c->session, (uint8_t *) buffer, (size_t) n) < 0) {
            return false;
        }
    }
}

static int open_conn(conn *c)
{
    struct addrinfo hints = {.ai_family = AF_UNSPEC, .ai_socktype = SOCK_STREAM}, *res;
    if (getaddrinfo(host, port, &hints, &res) != 0) {
        return -1;
    }
    c->fd = socket(res->ai_family, SOCK_STREAM, 0);
    if (c->fd < 0 || connect(c->fd, res->ai_addr, res->ai_addrlen) != 0) {
        freeaddrinfo(res);
        return -1;
    }
    freeaddrinfo(res);
    int one = 1;
    setsockopt(c->fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    if (use_tls) {
        c->ssl = SSL_new(ssl_ctx);
        SSL_set_fd(c->ssl, c->fd);
        SSL_set_tlsext_host_name(c->ssl, host);
        if (SSL_connect(c->ssl) != 1) {
            return -1;
        }
        const unsigned char *alpn = NULL;
        unsigned int alpn_length = 0;
        SSL_get0_alpn_selected(c->ssl, &alpn, &alpn_length);
        if (alpn_length != 2 || memcmp(alpn, "h2", 2) != 0) {
            fprintf(stderr, "h2bench: the server did not select h2\n");
            return -1;
        }
    }
    fcntl(c->fd, F_SETFL, fcntl(c->fd, F_GETFL) | O_NONBLOCK);
    c->out = malloc(OUT_CAP);
    nghttp2_session_callbacks *callbacks;
    nghttp2_session_callbacks_new(&callbacks);
    nghttp2_session_callbacks_set_send_callback(callbacks, on_send);
    nghttp2_session_callbacks_set_on_header_callback(callbacks, on_header);
    nghttp2_session_callbacks_set_on_data_chunk_recv_callback(callbacks, on_data);
    nghttp2_session_callbacks_set_on_stream_close_callback(callbacks, on_close);
    nghttp2_session_client_new(&c->session, callbacks, c);
    nghttp2_session_callbacks_del(callbacks);
    nghttp2_settings_entry settings[] = {{NGHTTP2_SETTINGS_INITIAL_WINDOW_SIZE, 1 << 24}};
    nghttp2_submit_settings(c->session, NGHTTP2_FLAG_NONE, settings, 1);
    nghttp2_session_set_local_window_size(c->session, NGHTTP2_FLAG_NONE, 0, 1 << 28);
    for (int i = 0; i < streams; i++) {
        submit(c);
    }
    return 0;
}

static void *run(void *data)
{
    worker *w = data;
    w->epoll_fd = epoll_create1(0);
    w->conns = calloc((size_t) connections, sizeof *w->conns);
    for (int i = 0; i < connections; i++) {
        conn *c = &w->conns[i];
        c->worker = w;
        if (open_conn(c) != 0) {
            fprintf(stderr, "h2bench: cannot connect\n");
            c->dead = true;
            continue;
        }
        struct epoll_event event = {.events = EPOLLIN | EPOLLOUT | EPOLLET, .data.ptr = c};
        epoll_ctl(w->epoll_fd, EPOLL_CTL_ADD, c->fd, &event);
        flush(c);
    }
    struct epoll_event events[64];
    while (!atomic_load(&stopping)) {
        int n = epoll_wait(w->epoll_fd, events, 64, 100);
        for (int i = 0; i < n; i++) {
            conn *c = events[i].data.ptr;
            if (c->dead) {
                continue;
            }
            if (!readable(c) || !flush(c)) {
                c->dead = true;
                epoll_ctl(w->epoll_fd, EPOLL_CTL_DEL, c->fd, NULL);
            }
        }
    }
    for (int i = 0; i < connections; i++) {
        conn *c = &w->conns[i];
        if (c->session != NULL) {
            nghttp2_session_del(c->session);
        }
        if (c->ssl != NULL) {
            SSL_free(c->ssl);
        }
        if (c->fd > 0) {
            close(c->fd);
        }
        free(c->out);
    }
    free(w->conns);
    close(w->epoll_fd);
    return NULL;
}

int main(int argc, char **argv)
{
    int option;
    while ((option = getopt(argc, argv, "t:c:m:d:")) != -1) {
        switch (option) {
        case 't': threads = atoi(optarg); break;
        case 'c': connections = atoi(optarg); break;
        case 'm': streams = atoi(optarg); break;
        case 'd': seconds = atof(optarg); break;
        default: goto usage;
        }
    }
    if (optind != argc - 1) {
    usage:
        fprintf(stderr, "usage: h2bench [-t threads] [-c connections] [-m streams] [-d seconds] URL\n");
        return 2;
    }
    char *url = strdup(argv[optind]);
    char *rest;
    if (strncmp(url, "https://", 8) == 0) {
        use_tls = true;
        rest = url + 8;
    } else if (strncmp(url, "http://", 7) == 0) {
        rest = url + 7;
    } else {
        goto usage;
    }
    char *slash = strchr(rest, '/');
    path = slash != NULL ? strdup(slash) : "/";
    if (slash != NULL) {
        *slash = '\0';
    }
    authority = strdup(rest);
    char *colon = strrchr(rest, ':');
    port = colon != NULL ? colon + 1 : (use_tls ? "443" : "80");
    if (colon != NULL) {
        *colon = '\0';
    }
    host = rest;
    if (use_tls) {
        ssl_ctx = SSL_CTX_new(TLS_client_method());
        SSL_CTX_set_verify(ssl_ctx, SSL_VERIFY_NONE, NULL);
        SSL_CTX_set_alpn_protos(ssl_ctx, (const unsigned char *) "\x02h2", 3);
        SSL_CTX_set_mode(ssl_ctx, SSL_MODE_ENABLE_PARTIAL_WRITE | SSL_MODE_ACCEPT_MOVING_WRITE_BUFFER);
    }
    worker *workers = calloc((size_t) threads, sizeof *workers);
    double start = now_s();
    for (int i = 0; i < threads; i++) {
        pthread_create(&workers[i].thread, NULL, run, &workers[i]);
    }
    struct timespec pause = {(time_t) seconds, (long) ((seconds - (time_t) seconds) * 1e9)};
    nanosleep(&pause, NULL);
    atomic_store(&stopping, true);
    uint64_t done = 0, failed = 0, non2xx = 0, bytes = 0;
    for (int i = 0; i < threads; i++) {
        pthread_join(workers[i].thread, NULL);
        done += workers[i].done;
        failed += workers[i].failed;
        non2xx += workers[i].non2xx;
        bytes += workers[i].bytes;
    }
    double elapsed = now_s() - start;
    printf("requests: %llu in %.2fs, %.0f req/s, %.2f MB/s body, failed %llu, non-2xx %llu\n",
           (unsigned long long) done, elapsed, (double) done / elapsed, (double) bytes / elapsed / 1e6,
           (unsigned long long) failed, (unsigned long long) non2xx);
    free(workers);
    if (ssl_ctx != NULL) {
        SSL_CTX_free(ssl_ctx);
    }
    return done > 0 ? 0 : 1;
}
