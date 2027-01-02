/*
 * Worker process: configuration, listening socket and the event loop that
 * drives the HTTP transports. Process supervision lives in cluster.c.
 *
 * Shutdown: SIGTERM/SIGINT stop accepting, mark PHP as draining
 * (pam_draining()), let in-flight requests finish (bounded by the request
 * timeout), then exit. A second signal exits at once.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <netdb.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <signal.h>
#include <stdatomic.h>
#include <stdio.h>
#include <malloc.h>
#include <stdlib.h>
#include <string.h>
#include <sys/file.h>
#include <sys/socket.h>
#include <sys/un.h>
#include <unistd.h>

#include "pamc.h"
#include "http1.h"
#include "loop.h"
#include "request.h"
#include "hooks.h"

static pamc_server_config cfg;
static volatile int stop_loop;
static volatile sig_atomic_t signals_received;
/* A drain this worker asked for itself (--max-requests without a master, the
 * request watchdog, an engine failure): the master's SIGTERM that retires it
 * afterwards must not count as the second, immediate-stop signal. */
static _Atomic int drain_requested;
static int listen_fd = -1;
/* The port lock of a single pam (pamc_server_run): released with its
 * listener, so a pam started while this one drains can take the port. */
static int single_port_lock = -1;
static pamc_watch listen_watch;
static pamc_timer tick_timer;
static pamc_timer accept_timer; /* re-arms the listener after EMFILE & co. */
static bool accept_paused;      /* maxConnections reached: new connections wait in the kernel queue */
static uint64_t drain_deadline;
/*
 * An idle worker (no connection, no request, no drain) parks its 50 ms tick
 * and sleeps in the loop until something happens: a connection or a request
 * (pamc_server_activity), or a signal or drain request, which write to
 * wake_pipe. macOS keeps the tick: its accept balancing reads the heartbeat
 * of idle siblings (prefork.c).
 */
static bool tick_parked;
static int wake_pipe[2] = {-1, -1};
static pamc_watch wake_watch;
unsigned pamc_worker_index;
unsigned pamc_worker_count;

int pamc_server_config_parse(const char *json, size_t length, pamc_server_config *config)
{
    memset(config, 0, sizeof *config);
    uint64_t value;
    if (!pamc_json_string(json, length, "host", config->host, sizeof config->host)) {
        snprintf(config->host, sizeof config->host, "127.0.0.1");
    }
    if (!pamc_json_u64(json, length, "port", &value) || value == 0 || value > 65535) {
        return -1;
    }
    config->port = (uint16_t) value;
    config->max_body_bytes = pamc_json_u64(json, length, "maxBodyBytes", &value) ? value : 2u * 1024u * 1024u;
    config->max_header_bytes = pamc_json_u64(json, length, "maxHeaderBytes", &value) ? value : 32u * 1024u;
    config->max_headers = pamc_json_u64(json, length, "maxHeaders", &value) ? value : 100;
    config->request_timeout_ms = pamc_json_u64(json, length, "requestTimeoutMs", &value) ? value : 30000;
    config->header_read_timeout_ms = pamc_json_u64(json, length, "headerReadTimeoutMs", &value) ? value : 10000;
    config->body_read_timeout_ms = pamc_json_u64(json, length, "bodyReadTimeoutMs", &value) ? value : 30000;
    /* 0 means unlimited (bounded by RLIMIT_NOFILE) */
    config->max_connections = pamc_json_u64(json, length, "maxConnections", &value) && value > 0 ? value : SIZE_MAX;
    config->max_response_bytes = pamc_json_u64(json, length, "maxResponseBytes", &value) ? value : 256u * 1024u * 1024u;
    config->max_response_chunk_bytes = pamc_json_u64(json, length, "maxResponseChunkBytes", &value) ? value : 1024u * 1024u;
    config->max_concurrent_requests = pamc_json_u64(json, length, "maxConcurrentRequests", &value) && value > 0 ? value : 4096;
    config->max_inflight_body_bytes = pamc_json_u64(json, length, "maxInflightBodyBytes", &value) ? value : 0;
    config->max_requests = pamc_json_u64(json, length, "maxRequests", &value) ? value : 0;
    const char *inflight = getenv("PAM_MAX_INFLIGHT_BODY_BYTES");
    if (inflight != NULL && *inflight != '\0') {
        config->max_inflight_body_bytes = (size_t) strtoull(inflight, NULL, 10);
    }
    if (config->max_header_bytes < 1024) {
        config->max_header_bytes = 1024;
    }
    const char *workers = getenv("PAM_WORKERS");
    config->workers = workers != NULL ? (unsigned) strtoul(workers, NULL, 10) : 0;
    return 0;
}

int pamc_server_listen_socket(const pamc_server_config *config)
{
    int error = 0;
    int fd = pamc_server_open_listener(config, &error);
    if (fd < 0 && error != 0) {
        fprintf(stderr, "pam: cannot listen on %s:%u: %s\n", config->host, config->port, strerror(error));
    }
    return fd;
}

int pamc_server_fail_listen(const pamc_server_config *config, int os_error)
{
    return pamc_fail(PAMC_E_SERVER, "cannot listen on %s:%u: %s (os error %d)", config->host, config->port,
                     strerror(os_error), os_error);
}

/* SO_REUSEPORT lets the workers of one pam share the port, but the kernel
 * also lets any other SO_REUSEPORT socket of the same user join it: a second
 * pam on the port would split the traffic with the first instead of failing.
 * So a lone server listens without it, and every pam that opens listeners
 * with it first proves the port free with pamc_server_probe_port(). */
static int bind_listener(const pamc_server_config *config, bool reuse_port, bool probe, int *os_error)
{
    *os_error = 0;
    struct addrinfo hints = {.ai_family = AF_UNSPEC, .ai_socktype = SOCK_STREAM, .ai_flags = AI_PASSIVE | AI_NUMERICSERV};
    struct addrinfo *addresses = NULL;
    char port[8];
    snprintf(port, sizeof port, "%u", config->port);
    const char *host = strcmp(config->host, "localhost") == 0 ? "127.0.0.1" : config->host;
    int rc = getaddrinfo(host, port, &hints, &addresses);
    if (rc != 0) {
        if (probe) {
            return 0; /* the listener reports it, as without the probe */
        }
        fprintf(stderr, "pam: cannot resolve %s: %s\n", config->host, gai_strerror(rc));
        return -1;
    }
    int fd = -1, error = 0;
    for (struct addrinfo *a = addresses; a != NULL; a = a->ai_next) {
        fd = socket(a->ai_family, a->ai_socktype | SOCK_NONBLOCK | SOCK_CLOEXEC, a->ai_protocol);
        if (fd < 0) {
            error = errno;
            continue;
        }
        int one = 1;
        setsockopt(fd, SOL_SOCKET, SO_REUSEADDR, &one, sizeof one);
        if (reuse_port) {
            setsockopt(fd, SOL_SOCKET, SO_REUSEPORT, &one, sizeof one);
        }
        if (probe) {
            /* bind() alone conflicts with a listening socket, whatever its
             * options; the address the listener would take decides */
            if (bind(fd, a->ai_addr, a->ai_addrlen) == 0) {
                close(fd);
                fd = -1;
                error = 0;
                break;
            }
            error = errno;
            close(fd);
            fd = -1;
            if (error == EADDRINUSE) {
                break;
            }
            continue;
        }
        int defer = 5;
        setsockopt(fd, IPPROTO_TCP, TCP_DEFER_ACCEPT, &defer, sizeof defer);
        if (bind(fd, a->ai_addr, a->ai_addrlen) == 0 && listen(fd, 4096) == 0) {
            break;
        }
        error = errno;
        close(fd);
        fd = -1;
    }
    freeaddrinfo(addresses);
    if (probe) {
        *os_error = error;
        return error == 0 ? 0 : -1;
    }
    if (fd < 0) {
        *os_error = error != 0 ? error : EADDRNOTAVAIL;
    }
    return fd;
}

int pamc_server_open_listener(const pamc_server_config *config, int *os_error)
{
    return bind_listener(config, true, false, os_error);
}

int pamc_server_open_exclusive_listener(const pamc_server_config *config, int *os_error)
{
    return bind_listener(config, false, false, os_error);
}

int pamc_server_probe_port(const pamc_server_config *config)
{
    int error = 0;
    (void) bind_listener(config, false, true, &error);
    return error;
}

#if defined(__linux__)
int pamc_server_lock_port(const pamc_server_config *config, int *lock_fd)
{
    *lock_fd = -1;
    struct sockaddr_un name = {.sun_family = AF_UNIX};
    const char *host = strcmp(config->host, "localhost") == 0 ? "127.0.0.1" : config->host;
    /* sun_path[0] == '\0': the abstract namespace, no file to clean up */
    int length = snprintf(name.sun_path + 1, sizeof name.sun_path - 1, "pam/listen/%u/%s:%u", (unsigned) geteuid(),
                          host, config->port);
    if (length < 0 || (size_t) length >= sizeof name.sun_path - 1) {
        return 0;
    }
    socklen_t size = (socklen_t) (offsetof(struct sockaddr_un, sun_path) + 1 + (size_t) length);
    int fd = socket(AF_UNIX, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return 0;
    }
    if (bind(fd, (struct sockaddr *) &name, size) == 0 && listen(fd, SOMAXCONN) == 0) {
        *lock_fd = fd;
        return 0;
    }
    int error = errno;
    close(fd);
    if (error != EADDRINUSE) {
        return 0;
    }
    /* Any user can bind an abstract name: the holder counts only when it is
     * this user, the only one whose SO_REUSEPORT listener can join ours. A
     * name another user took leaves the probe alone to decide. */
    fd = socket(AF_UNIX, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return 0;
    }
    struct ucred holder = {.uid = (uid_t) -1};
    socklen_t holder_size = sizeof holder;
    bool ours = connect(fd, (struct sockaddr *) &name, size) == 0
                && getsockopt(fd, SOL_SOCKET, SO_PEERCRED, &holder, &holder_size) == 0 && holder.uid == geteuid();
    close(fd);
    return ours ? EADDRINUSE : 0;
}
#elif defined(__APPLE__)
int pamc_server_lock_port(const pamc_server_config *config, int *lock_fd)
{
    *lock_fd = -1;
    char directory[1024];
    size_t got = confstr(_CS_DARWIN_USER_TEMP_DIR, directory, sizeof directory);
    if (got == 0 || got > sizeof directory) {
        return 0;
    }
    const char *host = strcmp(config->host, "localhost") == 0 ? "127.0.0.1" : config->host;
    char path[1200];
    /* the directory ends with '/' and belongs to this user (mode 0700) */
    int length = snprintf(path, sizeof path, "%spam-listen-%s-%u.lock", directory, host, config->port);
    if (length < 0 || (size_t) length >= sizeof path || strchr(host, '/') != NULL) {
        return 0;
    }
    int fd = open(path, O_RDWR | O_CREAT | O_CLOEXEC | O_NOFOLLOW, 0600);
    if (fd < 0) {
        return 0;
    }
    if (flock(fd, LOCK_EX | LOCK_NB) == 0) {
        *lock_fd = fd;
        return 0;
    }
    int error = errno;
    close(fd);
    return error == EWOULDBLOCK ? EADDRINUSE : 0;
}
#else
int pamc_server_lock_port(const pamc_server_config *config, int *lock_fd)
{
    (void) config;
    *lock_fd = -1;
    return 0;
}
#endif

/* How many more connections maxConnections lets this worker take. */
static size_t balance_room(size_t open)
{
    return accept_paused || open >= cfg.max_connections ? 0 : cfg.max_connections - open;
}

/* What balancing weighs: every open connection, the ones upgraded to
 * WebSocket too (a worker holding thousands of sockets is not idle). A
 * worker at maxConnections weighs PAMC_BALANCE_FULL instead, so macOS accept
 * turns do not leave new connections to it however few it holds; on Linux
 * its room of 0 keeps siblings from handing it any. */
static size_t balance_load(size_t open)
{
    return balance_room(open) == 0 ? PAMC_BALANCE_FULL : open + pamc_hook_upgraded_connections();
}

static void balance_publish(size_t open)
{
    pamc_balance_publish(balance_load(open), balance_room(open));
}

static void serve_accepted(int fd, const struct sockaddr *address, unsigned address_length)
{
    int one = 1;
    setsockopt(fd, IPPROTO_TCP, TCP_NODELAY, &one, sizeof one);
    pamc_server_activity();
    if (!pamc_hook_accept(fd, address, (socklen_t) address_length)
        && !pamc_http1_accept(fd, address, (socklen_t) address_length, NULL, NULL, "http")) {
        close(fd);
    }
    balance_publish(pamc_http1_connections() + pamc_hook_connections());
}

/* A task worker keeps the connections it accepts and serves them once its
 * backlog is empty: a task served at accept time runs PHP before the next
 * accept4, so a second task queued behind it could not be placed with an idle
 * sibling (two tasks of one batch ran in turn). HTTP workers serve each
 * connection as they accept it. */
static bool task_worker;
static struct {
    int fd;
    socklen_t address_length;
    struct sockaddr_storage address;
} kept[256];

static void on_accept(pamc_watch *watch, uint32_t events)
{
    (void) events;
    size_t count = 0;
    for (int accepted = 0; accepted < 256; accepted++) {
        size_t open = pamc_http1_connections() + pamc_hook_connections() + count;
        if (open + pamc_balance_incoming() >= cfg.max_connections) {
            /* past the limit connections wait in the kernel queue (or reach a
             * sibling) instead of running this worker out of descriptors;
             * pamc_server_connection_closed() resumes accepting */
            pamc_watch_stop(watch);
            accept_paused = true;
            balance_publish(open);
            break;
        }
        struct sockaddr_storage address;
        socklen_t address_length = sizeof address;
#ifdef __APPLE__
        if (!pamc_cluster_accept_turn((unsigned) balance_load(open))) {
            /* a less loaded sibling takes it; look again shortly */
            pamc_watch_stop(watch);
            pamc_timer_start(&accept_timer, pamc_now_ms() + 2);
            break;
        }
#endif
        int fd = accept4(watch->fd, (struct sockaddr *) &address, &address_length, SOCK_NONBLOCK | SOCK_CLOEXEC);
        if (fd < 0) {
            if (errno == EINTR || errno == ECONNABORTED) {
                continue;
            }
            if (errno == EMFILE || errno == ENFILE || errno == ENOBUFS || errno == ENOMEM) {
                /* the pending connection stays in the backlog, so the
                 * level-triggered listener would wake the loop again at once
                 * (100% CPU): pause accepting until some resources are back */
                pamc_watch_stop(watch);
                pamc_timer_start(&accept_timer, pamc_now_ms() + 100);
            }
            break; /* EAGAIN: next readiness event */
        }
#ifdef __APPLE__
        pamc_cluster_accepted();
#endif
        balance_publish(open); /* the kept ones count before they are served */
        if (pamc_balance_place(fd)) {
            continue; /* a less loaded sibling serves it */
        }
        if (!task_worker) {
            serve_accepted(fd, (struct sockaddr *) &address, address_length);
            continue;
        }
        kept[count].fd = fd;
        kept[count].address_length = address_length;
        memcpy(&kept[count].address, &address, sizeof address);
        count++;
    }
    if (count > 0) {
        /* busy from now on: siblings (and a task worker's relay) see it */
        balance_publish(pamc_http1_connections() + pamc_hook_connections() + count);
    }
    for (size_t i = 0; i < count; i++) {
        serve_accepted(kept[i].fd, (struct sockaddr *) &kept[i].address, kept[i].address_length);
    }
}

static void on_accept_timer(pamc_timer *timer)
{
    (void) timer;
    if (listen_fd >= 0 && !accept_paused) {
        pamc_watch_set(&listen_watch, PAMC_READ);
    }
}

/* A connection ended: resume accepting when maxConnections paused it. */
void pamc_server_connection_closed(void)
{
    if (accept_paused && listen_fd >= 0
        && pamc_http1_connections() + pamc_hook_connections() < cfg.max_connections) {
        accept_paused = false;
        if (!pamc_timer_armed(&accept_timer)) {
            pamc_watch_set(&listen_watch, PAMC_READ);
        }
    }
    balance_publish(pamc_http1_connections() + pamc_hook_connections());
}

/* Async-signal-safe: runs in on_signal and on helper threads. */
static void wake_loop(void)
{
    int fd = wake_pipe[1];
    if (fd >= 0) {
        int saved = errno;
        char byte = 1;
        ssize_t ignored = write(fd, &byte, 1); /* full pipe: a wakeup is already pending */
        (void) ignored;
        errno = saved;
    }
}

static void on_signal(int number)
{
    (void) number;
    signals_received++;
    wake_loop();
}

static void begin_drain(void)
{
    pamc_balance_withdraw();
#ifdef __APPLE__
    pamc_cluster_accept_stop();
#endif
    if (listen_fd >= 0) {
        pamc_watch_stop(&listen_watch);
        close(listen_fd);
        listen_fd = -1;
    }
    if (single_port_lock >= 0) {
        close(single_port_lock);
        single_port_lock = -1;
    }
    pam_php_set_draining(1);
    pamc_http1_drain();
    pamc_hook_drain();
    drain_deadline = pamc_now_ms() + cfg.request_timeout_ms + 1000;
}

/*
 * PHP retired this worker (an unhandled exception under
 * --recycle-worker-on-exception): it runs no more PHP. As for --max-requests,
 * the master boots a replacement and drains this worker once it is ready;
 * meanwhile the connections it accepts go to its siblings (a draining
 * worker's balancing), so only a request on a connection it already has gets
 * 503. With no sibling to take them, it answers them 503 too.
 */
void pamc_server_worker_retired(void)
{
    pamc_balance_withdraw();
    pamc_cluster_request_replacement();
}

/* Asks this worker to drain and exit (used by --max-requests and reloads). */
void pamc_server_request_drain(void)
{
    atomic_store(&drain_requested, 1);
    wake_loop();
}

/*
 * After a connection burst ends (10k idle keep-alives, a slowloris wave),
 * the freed connection structs and read buffers sit in the middle of the
 * heap and glibc keeps them resident. Once the open count fell 1024 below
 * its high-water mark, or 4 MiB of the read buffers and request scratches of
 * idle keep-alives were freed (the connections stay open), hand the free pages back (checked once
 * a second).
 */
#define TRIM_FREED_BYTES (4u << 20)

static void trim_after_burst(bool now)
{
    static size_t high_water;
    static size_t freed;
    static unsigned ticks;
    size_t open = pamc_http1_connections();
    if (open > high_water) {
        high_water = open;
    }
    if (++ticks < 20 && !now) {
        return;
    }
    ticks = 0;
    freed += pamc_http1_take_freed_bytes();
    if (high_water >= open + 1024 || freed >= TRIM_FREED_BYTES) {
        malloc_trim(0);
        high_water = open;
        freed = 0;
    }
}

static bool worker_idle(void)
{
#ifdef __APPLE__
    return false;
#else
    return wake_watch.registered && drain_deadline == 0 && signals_received == 0 && !atomic_load(&drain_requested) && !pamc_request_engine_failed()
           && pamc_request_live() == 0 && pamc_http1_connections() + pamc_hook_connections() == 0;
#endif
}

/* Every 50 ms while the worker is busy: signals, engine failure, drain
 * progress and heap trimming. */
static void on_tick(pamc_timer *timer)
{
    pamc_cluster_heartbeat();
#ifdef __APPLE__
    (void) pamc_cluster_accept_turn((unsigned) balance_load(pamc_http1_connections() + pamc_hook_connections()));
#endif
    trim_after_burst(false);
    pamc_server_connection_closed(); /* connections of the hook transports */
    if (signals_received >= 2) {
        stop_loop = 1;
        return;
    }
    pamc_request_notice_retire(); /* PHP retired it outside a request's call (a shutdown function) */
    if ((signals_received == 1 || atomic_load(&drain_requested) || pamc_request_engine_failed()) && drain_deadline == 0) {
        begin_drain();
    }
    if (drain_deadline != 0
        && ((pamc_request_live() == 0 && pamc_http1_connections() + pamc_hook_connections() == 0) || pamc_now_ms() >= drain_deadline)) {
        stop_loop = 1;
        return;
    }
    if (worker_idle()) {
        /* the burst is over: trim now, as the tick will not come back */
        trim_after_burst(true);
        /* an idle loop is not stuck: the master's watchdog skips it */
        pamc_cluster_heartbeat_idle();
        tick_parked = true;
        pamc_hook_idle(true);
        return;
    }
    pamc_timer_start(timer, pamc_now_ms() + 50);
}

/* A connection or a request: the tick runs again while the worker is busy. */
void pamc_server_activity(void)
{
    if (tick_parked) {
        tick_parked = false;
        pamc_cluster_heartbeat();
        pamc_timer_start(&tick_timer, pamc_now_ms() + 50);
        pamc_hook_idle(false);
    }
}

#ifndef __APPLE__
static void on_wake(pamc_watch *watch, uint32_t events)
{
    (void) events;
    char buffer[64];
    while (read(watch->fd, buffer, sizeof buffer) > 0) {
    }
    if (tick_parked) {
        tick_parked = false;
        pamc_hook_idle(false);
        on_tick(&tick_timer); /* the signal or the drain, at once */
    }
}
#endif

int pamc_server_serve(const pamc_server_config *config, int inherited_fd)
{
    cfg = *config;
    struct sigaction action = {.sa_handler = on_signal};
    sigemptyset(&action.sa_mask);
    sigaction(SIGINT, &action, NULL);
    sigaction(SIGTERM, &action, NULL);
    signal(SIGPIPE, SIG_IGN);

    if (pamc_loop_init() != 0) {
        return pamc_fail(PAMC_E_SERVER, "cannot create the event loop: %s", strerror(errno));
    }
    int listen_error = 0;
    listen_fd = inherited_fd >= 0 ? inherited_fd : pamc_server_open_listener(&cfg, &listen_error);
    if (listen_fd < 0) {
        /* a cluster worker: the supervisor reports it once, as PAM-E008 */
        if (listen_error != 0 && !pamc_cluster_report_listen_error(listen_error)) {
            fprintf(stderr, "pam: cannot listen on %s:%u: %s\n", cfg.host, cfg.port, strerror(listen_error));
        }
        pamc_loop_destroy();
        return PAMC_EX_SOFTWARE;
    }
    if (cfg.max_connections != SIZE_MAX) {
        /* with a connection limit every established connection counts, idle
         * ones included: the kernel must not hold them back until data comes */
        int zero = 0;
        setsockopt(listen_fd, IPPROTO_TCP, TCP_DEFER_ACCEPT, &zero, sizeof zero);
    }
    pamc_request_limits limits = {
        .timeout_ms = cfg.request_timeout_ms,
        .max_response_bytes = cfg.max_response_bytes,
        .max_response_chunk_bytes = cfg.max_response_chunk_bytes,
        .max_concurrent_requests = cfg.max_concurrent_requests,
        .max_inflight_body_bytes = cfg.max_inflight_body_bytes,
    };
    pamc_request_configure(&limits);
    pamc_request_start_watchdog();
    pamc_http1_configure(&cfg);
    pamc_watch_init(&listen_watch, listen_fd, on_accept, NULL);
    pamc_watch_set(&listen_watch, PAMC_READ);
    pamc_timer_init(&tick_timer, on_tick, NULL);
    pamc_timer_init(&accept_timer, on_accept_timer, NULL);
    pamc_timer_start(&tick_timer, pamc_now_ms() + 50);
    tick_parked = false;
#ifndef __APPLE__
    /* kept for the life of the process: a helper thread may still write */
    if (wake_pipe[0] < 0 && pipe2(wake_pipe, O_NONBLOCK | O_CLOEXEC) != 0) {
        wake_pipe[0] = wake_pipe[1] = -1;
    }
    if (wake_pipe[0] >= 0) {
        pamc_watch_init(&wake_watch, wake_pipe[0], on_wake, NULL);
        if (pamc_watch_set(&wake_watch, PAMC_READ) != 0) {
            pamc_watch_stop(&wake_watch);
        }
    }
#endif
    task_worker = getenv("PAM_TASK_WORKER") != NULL;
    if (pamc_balance_start(serve_accepted)) {
        balance_publish(0); /* its room under maxConnections */
        if (task_worker) {
            pamc_balance_relay(listen_fd);
        }
    }
    pamc_cluster_report_ready();
    pamc_hook_worker_started(pamc_worker_index);

    pamc_loop_run(&stop_loop);
    pamc_hook_worker_stopping();

    pamc_timer_stop(&tick_timer);
    pamc_timer_stop(&accept_timer);
    if (wake_pipe[0] >= 0) {
        pamc_watch_stop(&wake_watch);
    }
    pamc_balance_stop();
    if (listen_fd >= 0) {
        pamc_watch_stop(&listen_watch);
        close(listen_fd);
        listen_fd = -1;
    }
    pamc_loop_destroy();
    pamc_http1_release_pools();
    return pamc_request_engine_failed() ? PAMC_EX_SOFTWARE : 0;
}

/* HTTP/3 module (h3.c), when linked: TLS scheme and " http3=true" as in the Rust READY line. */
const char *pamc_h3_ready_label(void) __attribute__((weak));
const char *pamc_h3_ready_scheme(void) __attribute__((weak));

void pamc_server_announce(const pamc_server_config *config)
{
    if (getenv("PAM_QUIET") == NULL) {
        fprintf(stderr, "pam: serving %s://%s:%u%s\n", pamc_h3_ready_scheme != NULL ? pamc_h3_ready_scheme() : "http",
                config->host, config->port, pamc_h3_ready_label != NULL ? pamc_h3_ready_label() : "");
    }
}

/* The serving line comes once pam listens: wrappers and deploy scripts wait
 * for it, and a busy port answers PAM-E008 without it, as in PAM 2.2.28. The
 * cluster announces when its first worker is ready (cluster.c). */
int pamc_server_run(const pamc_server_config *config)
{
    /* Before a PAM_WORKERS cluster forks and before any listener opens: one
     * warning, not one per worker, and also when the port is busy (PAM-E008),
     * because it is about the environment, not the bind. */
    pamc_warn_io_threads();
    if (config->workers > 1) {
        pamc_worker_count = config->workers;
        return pamc_cluster_run_workers(config);
    }
    /* SO_REUSEADDR lets two pams started at the same instant both bind, and
     * when their listen() calls revalidate the port together the kernel
     * fails both with EADDRINUSE: neither serves. The lock lets one through
     * and stops the other with PAM-E008, as in a cluster; it is held
     * while this pam listens (closed on exec, released by the drain or when
     * the process exits). */
    int port_lock = -1;
    int error = pamc_server_lock_port(config, &port_lock);
    if (error != 0) {
        return pamc_server_fail_listen(config, error);
    }
    int fd = pamc_server_open_exclusive_listener(config, &error);
    if (fd < 0) {
        if (port_lock >= 0) {
            close(port_lock);
        }
        return error != 0 ? pamc_server_fail_listen(config, error) : PAMC_EX_SOFTWARE;
    }
    single_port_lock = port_lock;
    pamc_server_announce(config);
    return pamc_server_serve(config, fd);
}
