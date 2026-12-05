/*
 * wsbench: a small epoll load client for the C vs Rust `pam` benchmark.
 *
 *   wsbench echo [-t threads] [-c connections] [-d seconds] [-w warmup] HOST PORT PATH
 *       WebSocket echo: every connection keeps one message in flight
 *       ({"event":"echo","data":"hello"}), and the round trip of each reply is
 *       recorded. Prints: msgs N rate R p50 MS p99 MS errors E
 *   wsbench hold [-c connections] [-s seconds] [--http] HOST PORT PATH
 *       Opens N idle connections (a WebSocket handshake, or with --http one
 *       keep-alive GET each), prints "READY N open E errors T s" once every
 *       connection is up, holds them for S seconds (answering pings) and exits.
 *
 * Build: cc -O2 -pthread wsbench.c -o wsbench
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <pthread.h>
#include <stdatomic.h>
#include <stdbool.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/epoll.h>
#include <sys/resource.h>
#include <sys/socket.h>
#include <time.h>
#include <unistd.h>

#define BUF_CAP (256 * 1024)
#define SAMPLE_CAP (8u * 1024u * 1024u)

enum { S_CONNECT, S_HANDSHAKE, S_OPEN, S_HTTP_WAIT, S_DONE, S_FAILED };

typedef struct conn {
    int fd;
    int state;
    size_t in_len;
    uint64_t sent_ns;
    bool in_flight;
    char in[BUF_CAP];
} conn;

typedef struct worker {
    pthread_t thread;
    int first, count;
    uint64_t msgs, errors;
    uint32_t *samples;
    size_t nsamples;
} worker;

static const char *host, *path;
static int port;
static int connections = 64, threads = 1;
static double duration = 3, warmup = 0, hold_seconds = 5;
static bool http_hold;
static conn *conns;
static atomic_bool stopping, recording;
static char handshake[1024], http_request[512];
static size_t handshake_len, http_request_len;
static unsigned char echo_frame[128];
static size_t echo_frame_len;

static uint64_t now_ns(void)
{
    struct timespec ts;
    clock_gettime(CLOCK_MONOTONIC, &ts);
    return (uint64_t) ts.tv_sec * 1000000000ull + (uint64_t) ts.tv_nsec;
}

static size_t make_frame(unsigned char *out, int opcode, const void *payload, size_t len)
{
    static const unsigned char mask[4] = {0x12, 0x34, 0x56, 0x78};
    size_t n = 0;
    out[n++] = (unsigned char) (0x80 | opcode);
    if (len < 126) {
        out[n++] = (unsigned char) (0x80 | len);
    } else {
        out[n++] = 0x80 | 126;
        out[n++] = (unsigned char) (len >> 8);
        out[n++] = (unsigned char) len;
    }
    memcpy(out + n, mask, 4);
    n += 4;
    for (size_t i = 0; i < len; i++) {
        out[n + i] = ((const unsigned char *) payload)[i] ^ mask[i & 3];
    }
    return n + len;
}

static bool write_all(int fd, const void *data, size_t len)
{
    const char *p = data;
    while (len > 0) {
        ssize_t w = send(fd, p, len, MSG_NOSIGNAL);
        if (w < 0) {
            if (errno == EINTR) {
                continue;
            }
            if (errno == EAGAIN) {
                struct timespec pause = {0, 50000};
                nanosleep(&pause, NULL);
                continue;
            }
            return false;
        }
        p += w;
        len -= (size_t) w;
    }
    return true;
}

static int open_conn(void)
{
    int fd = socket(AF_INET, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return -1;
    }
    int one = 1;
    setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    struct sockaddr_in a = {.sin_family = AF_INET, .sin_port = htons((uint16_t) port)};
    inet_pton(AF_INET, host, &a.sin_addr);
    if (connect(fd, (struct sockaddr *) &a, sizeof a) < 0 && errno != EINPROGRESS) {
        close(fd);
        return -1;
    }
    return fd;
}

/* Parses complete server frames in c->in; returns text/binary frames seen, -1 on error. */
static int consume_frames(conn *c)
{
    int messages = 0;
    size_t off = 0;
    while (c->in_len - off >= 2) {
        unsigned char *p = (unsigned char *) c->in + off;
        int opcode = p[0] & 0x0f;
        uint64_t len = p[1] & 0x7f;
        size_t head = 2;
        if (p[1] & 0x80) {
            return -1; /* servers never mask */
        }
        if (len == 126) {
            if (c->in_len - off < 4) {
                break;
            }
            len = ((uint64_t) p[2] << 8) | p[3];
            head = 4;
        } else if (len == 127) {
            if (c->in_len - off < 10) {
                break;
            }
            len = 0;
            for (int i = 0; i < 8; i++) {
                len = (len << 8) | p[2 + i];
            }
            head = 10;
        }
        if (len > BUF_CAP - 16) {
            return -1;
        }
        if (c->in_len - off < head + len) {
            break;
        }
        if (opcode == 0x9) { /* ping -> pong */
            unsigned char pong[160];
            if (len <= 125) {
                size_t n = make_frame(pong, 0xA, p + head, (size_t) len);
                write_all(c->fd, pong, n);
            }
        } else if (opcode == 0x8) {
            return -1;
        } else if (opcode == 0x1 || opcode == 0x2 || opcode == 0x0) {
            messages++;
        }
        off += head + (size_t) len;
    }
    if (off > 0) {
        memmove(c->in, c->in + off, c->in_len - off);
        c->in_len -= off;
    }
    return messages;
}

/* HTTP response complete? (Content-Length or chunked terminator); consumes it. */
static bool http_response_done(conn *c)
{
    char *end = memmem(c->in, c->in_len, "\r\n\r\n", 4);
    if (end == NULL) {
        return false;
    }
    size_t head = (size_t) (end - c->in) + 4;
    long length = -1;
    for (char *line = c->in; line < end; line++) {
        if ((line == c->in || line[-1] == '\n') && strncasecmp(line, "content-length:", 15) == 0) {
            length = strtol(line + 15, NULL, 10);
        }
    }
    if (length >= 0) {
        return c->in_len >= head + (size_t) length;
    }
    return memmem(c->in + head, c->in_len - head, "0\r\n\r\n", 5) != NULL;
}

/* Reads what is available; drives the state machine. Returns false on a failed connection. */
static bool on_readable(conn *c, worker *w)
{
    for (;;) {
        if (c->in_len >= BUF_CAP) {
            return false;
        }
        ssize_t r = recv(c->fd, c->in + c->in_len, BUF_CAP - c->in_len, 0);
        if (r == 0) {
            return false;
        }
        if (r < 0) {
            if (errno == EINTR) {
                continue;
            }
            return errno == EAGAIN;
        }
        c->in_len += (size_t) r;
        if (c->state == S_HANDSHAKE) {
            char *end = memmem(c->in, c->in_len, "\r\n\r\n", 4);
            if (end == NULL) {
                continue;
            }
            if (strncmp(c->in, "HTTP/1.1 101", 12) != 0) {
                return false;
            }
            size_t head = (size_t) (end - c->in) + 4;
            memmove(c->in, c->in + head, c->in_len - head);
            c->in_len -= head;
            c->state = S_OPEN;
        }
        if (c->state == S_HTTP_WAIT) {
            if (http_response_done(c)) {
                c->in_len = 0;
                c->state = S_DONE;
            }
            continue;
        }
        if (c->state == S_OPEN) {
            int m = consume_frames(c);
            if (m < 0) {
                return false;
            }
            if (m > 0 && c->in_flight && w != NULL) {
                uint64_t t = now_ns();
                if (atomic_load_explicit(&recording, memory_order_relaxed)) {
                    w->msgs++;
                    if (w->nsamples < SAMPLE_CAP) {
                        uint64_t rtt = t - c->sent_ns;
                        w->samples[w->nsamples++] = rtt > UINT32_MAX ? UINT32_MAX : (uint32_t) rtt;
                    }
                }
                c->in_flight = false;
            }
        }
    }
}

static void send_echo(conn *c)
{
    c->sent_ns = now_ns();
    c->in_flight = true;
    if (!write_all(c->fd, echo_frame, echo_frame_len)) {
        c->state = S_FAILED;
    }
}

/* Connects conns[first..first+count) on epoll fd ep; returns the number opened. */
static int connect_all(int ep, int first, int count, int *errors)
{
    int open = 0;
    for (int i = first; i < first + count; i++) {
        conn *c = &conns[i];
        c->fd = open_conn();
        if (c->fd < 0) {
            c->state = S_FAILED;
            (*errors)++;
            continue;
        }
        c->state = S_CONNECT;
        struct epoll_event ev = {.events = EPOLLIN | EPOLLOUT, .data.u32 = (uint32_t) i};
        epoll_ctl(ep, EPOLL_CTL_ADD, c->fd, &ev);
    }
    /* finish connects and handshakes */
    int pending = count - *errors;
    struct epoll_event events[256];
    uint64_t deadline = now_ns() + 30000000000ull;
    while (pending > 0 && now_ns() < deadline) {
        int n = epoll_wait(ep, events, 256, 100);
        for (int k = 0; k < n; k++) {
            conn *c = &conns[events[k].data.u32];
            if (c->state == S_CONNECT && (events[k].events & EPOLLOUT)) {
                int err = 0;
                socklen_t len = sizeof err;
                getsockopt(c->fd, SOL_SOCKET, SO_ERROR, &err, &len);
                if (err != 0) {
                    c->state = S_FAILED;
                } else if (http_hold) {
                    c->state = write_all(c->fd, http_request, http_request_len) ? S_HTTP_WAIT : S_FAILED;
                } else {
                    c->state = write_all(c->fd, handshake, handshake_len) ? S_HANDSHAKE : S_FAILED;
                }
                struct epoll_event ev = {.events = EPOLLIN, .data.u32 = events[k].data.u32};
                epoll_ctl(ep, EPOLL_CTL_MOD, c->fd, &ev);
            } else if (events[k].events & (EPOLLIN | EPOLLHUP | EPOLLERR)) {
                int before = c->state;
                if (!on_readable(c, NULL)) {
                    c->state = S_FAILED;
                }
                if (before != c->state && (c->state == S_OPEN || c->state == S_DONE)) {
                    open++;
                    pending--;
                }
            }
            if (c->state == S_FAILED) {
                epoll_ctl(ep, EPOLL_CTL_DEL, c->fd, NULL);
                close(c->fd);
                c->fd = -1;
                c->state = S_DONE + 10;
                (*errors)++;
                pending--;
            }
        }
    }
    return open;
}

static void *echo_thread(void *arg)
{
    worker *w = arg;
    int ep = epoll_create1(EPOLL_CLOEXEC);
    int errors = 0;
    connect_all(ep, w->first, w->count, &errors);
    w->errors += (uint64_t) errors;
    for (int i = w->first; i < w->first + w->count; i++) {
        if (conns[i].state == S_OPEN) {
            send_echo(&conns[i]);
        }
    }
    struct epoll_event events[256];
    while (!atomic_load(&stopping)) {
        int n = epoll_wait(ep, events, 256, 50);
        for (int k = 0; k < n; k++) {
            conn *c = &conns[events[k].data.u32];
            if (c->state != S_OPEN) {
                continue;
            }
            if (!on_readable(c, w)) {
                c->state = S_FAILED;
            }
            if (c->state == S_OPEN && !c->in_flight) {
                send_echo(c);
            }
            if (c->state == S_FAILED) {
                epoll_ctl(ep, EPOLL_CTL_DEL, c->fd, NULL);
                close(c->fd);
                c->state = S_DONE + 10;
                w->errors++;
            }
        }
    }
    for (int i = w->first; i < w->first + w->count; i++) {
        if (conns[i].state == S_OPEN) {
            close(conns[i].fd);
        }
    }
    close(ep);
    return NULL;
}

static int cmp_u32(const void *a, const void *b)
{
    uint32_t x = *(const uint32_t *) a, y = *(const uint32_t *) b;
    return x < y ? -1 : x > y;
}

static int run_echo(void)
{
    worker *ws = calloc((size_t) threads, sizeof *ws);
    int per = connections / threads, extra = connections % threads, first = 0;
    for (int i = 0; i < threads; i++) {
        ws[i].first = first;
        ws[i].count = per + (i < extra ? 1 : 0);
        first += ws[i].count;
        ws[i].samples = malloc(SAMPLE_CAP * sizeof(uint32_t));
        pthread_create(&ws[i].thread, NULL, echo_thread, &ws[i]);
    }
    struct timespec w = {(time_t) warmup, (long) ((warmup - (time_t) warmup) * 1e9)};
    nanosleep(&w, NULL);
    uint64_t start = now_ns();
    atomic_store(&recording, true);
    struct timespec d = {(time_t) duration, (long) ((duration - (time_t) duration) * 1e9)};
    nanosleep(&d, NULL);
    atomic_store(&recording, false);
    double elapsed = (double) (now_ns() - start) / 1e9;
    atomic_store(&stopping, true);
    uint64_t msgs = 0, errors = 0;
    size_t total = 0;
    for (int i = 0; i < threads; i++) {
        pthread_join(ws[i].thread, NULL);
        msgs += ws[i].msgs;
        errors += ws[i].errors;
        total += ws[i].nsamples;
    }
    uint32_t *all = malloc((total + 1) * sizeof *all);
    size_t at = 0;
    for (int i = 0; i < threads; i++) {
        memcpy(all + at, ws[i].samples, ws[i].nsamples * sizeof *all);
        at += ws[i].nsamples;
        free(ws[i].samples);
    }
    qsort(all, total, sizeof *all, cmp_u32);
    double p50 = total ? all[total / 2] / 1e6 : 0, p99 = total ? all[(size_t) ((double) total * 0.99)] / 1e6 : 0;
    printf("msgs %llu rate %.0f p50 %.3f p99 %.3f errors %llu\n", (unsigned long long) msgs, (double) msgs / elapsed,
           p50, p99, (unsigned long long) errors);
    free(all);
    free(ws);
    return msgs > 0 ? 0 : 1;
}

static int run_hold(void)
{
    int ep = epoll_create1(EPOLL_CLOEXEC);
    int errors = 0;
    uint64_t start = now_ns();
    int open = connect_all(ep, 0, connections, &errors);
    printf("READY %d open %d errors %.3f s\n", open, errors, (double) (now_ns() - start) / 1e9);
    fflush(stdout);
    uint64_t until = now_ns() + (uint64_t) (hold_seconds * 1e9);
    struct epoll_event events[256];
    while (now_ns() < until) {
        int n = epoll_wait(ep, events, 256, 100);
        for (int k = 0; k < n; k++) {
            conn *c = &conns[events[k].data.u32];
            if (c->state == S_OPEN && !on_readable(c, NULL)) {
                epoll_ctl(ep, EPOLL_CTL_DEL, c->fd, NULL);
                c->state = S_FAILED;
            }
        }
    }
    return open == connections ? 0 : 1;
}

static void usage(void)
{
    fprintf(stderr, "usage: wsbench echo [-t T] [-c N] [-d S] [-w S] HOST PORT PATH\n"
                    "       wsbench hold [-c N] [-s S] [--http] HOST PORT PATH\n");
    exit(2);
}

int main(int argc, char **argv)
{
    if (argc < 2) {
        usage();
    }
    const char *mode = argv[1];
    int i = 2;
    for (; i < argc && argv[i][0] == '-'; i++) {
        if (strcmp(argv[i], "--http") == 0) {
            http_hold = true;
        } else if (i + 1 < argc && strcmp(argv[i], "-t") == 0) {
            threads = atoi(argv[++i]);
        } else if (i + 1 < argc && strcmp(argv[i], "-c") == 0) {
            connections = atoi(argv[++i]);
        } else if (i + 1 < argc && strcmp(argv[i], "-d") == 0) {
            duration = atof(argv[++i]);
        } else if (i + 1 < argc && strcmp(argv[i], "-w") == 0) {
            warmup = atof(argv[++i]);
        } else if (i + 1 < argc && strcmp(argv[i], "-s") == 0) {
            hold_seconds = atof(argv[++i]);
        } else {
            usage();
        }
    }
    if (argc - i != 3 || connections < 1 || threads < 1) {
        usage();
    }
    host = argv[i];
    port = atoi(argv[i + 1]);
    path = argv[i + 2];
    if (threads > connections) {
        threads = connections;
    }
    struct rlimit rl;
    if (getrlimit(RLIMIT_NOFILE, &rl) == 0) {
        rl.rlim_cur = rl.rlim_max;
        setrlimit(RLIMIT_NOFILE, &rl);
    }
    handshake_len = (size_t) snprintf(handshake, sizeof handshake,
                                      "GET %s HTTP/1.1\r\nHost: %s:%d\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                                      "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n",
                                      path, host, port);
    http_request_len = (size_t) snprintf(http_request, sizeof http_request, "GET %s HTTP/1.1\r\nHost: %s:%d\r\n\r\n",
                                         path, host, port);
    static const char msg[] = "{\"event\":\"echo\",\"data\":\"hello\"}";
    echo_frame_len = make_frame(echo_frame, 0x1, msg, sizeof msg - 1);
    conns = calloc((size_t) connections, sizeof *conns);
    if (conns == NULL) {
        return 2;
    }
    if (strcmp(mode, "echo") == 0) {
        return run_echo();
    }
    if (strcmp(mode, "hold") == 0) {
        return run_hold();
    }
    usage();
    return 2;
}
