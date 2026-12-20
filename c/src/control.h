/*
 * `pam start` control planes (Rust: src/control_plane.rs, src/admin_auth.rs,
 * src/ingress.rs and the pool parts of src/cluster.rs).
 *
 *   control_plane.c  admin endpoints (/live /startup /ready /metrics
 *                    /diagnostics), bearer token, the cluster snapshot, the
 *                    per-worker metrics slots and the master services thread
 *   ingress.c        HTTP reverse proxy of `--ingress-address` to the pools
 *   pools.c          `--pool` table, reserved loopback addresses, worker side
 *
 * The master stays single threaded for supervision; the admin plane and the
 * ingress share one epoll thread (Rust runs both on the master's
 * current-thread runtime). Workers publish their metrics into a MAP_SHARED
 * array the master allocates before forking; the admin thread reads it.
 */
#ifndef PAMC_CONTROL_H
#define PAMC_CONTROL_H

#include <netinet/in.h>
#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>
#include <sys/socket.h>
#include <sys/types.h>

#include "cluster.h"
#include "pamc.h"

/* ---- admin token (admin_auth.rs) ---- */

/* Loads PAM_ADMIN_TOKEN / PAM_ADMIN_TOKEN_FILE. Returns false with `error`
 * set on an invalid credential; *present tells whether one was configured.
 * The SHA-256 digest is kept; the plaintext is wiped. */
bool pamc_admin_token_load(bool *present, char *error, size_t size);
/* Constant-time check of a bearer value against a digest (tests). */
bool pamc_admin_token_matches(const uint8_t digest[32], const char *candidate, size_t length);
void pamc_admin_sha256(const void *data, size_t length, uint8_t out[32]);

/* ---- per-worker metrics (worker_state.rs WorkerMetricsSnapshot) ---- */

enum {
    CPM_SEQUENCE, /* seqlock: odd while the worker's publisher writes the record */
    CPM_STATE,    /* lifecycle 1..4; 0 = no record published yet (Rust: no state file) */
    CPM_DEADLINE_MS, /* epoch ms of the oldest running PHP execution's deadline; 0 = none */
    CPM_REQUESTS,
    CPM_ERRORS,
    CPM_DISCONNECTS,
    CPM_ACTIVE,
    CPM_DURATION_US,
    CPM_BUCKET0, /* 11 histogram buckets */
    CPM_REQUEST_BYTES = CPM_BUCKET0 + 11,
    CPM_RESPONSE_BYTES,
    CPM_CACHE_HITS,
    CPM_CACHE_MISSES,
    CPM_CACHE_COLLAPSED,
    CPM_CACHE_STALE,
    CPM_CACHE_PURGES,
    CPM_CACHE_ENTRIES,
    CPM_CACHE_BYTES,
    CPM_CACHE_STORES,
    CPM_CACHE_EVICTIONS,
    CPM_CACHE_NOT_MODIFIED,
    CPM_CACHE_REVALIDATIONS,
    CPM_WS_CONNECTIONS,
    CPM_WS_MESSAGES,
    CPM_WS_BACKPRESSURE,
    CPM_LAG_US,
    CPM_LAG_MAX_US,
    CPM_LAG_TOTAL_US,
    CPM_LAG_SAMPLES,
    CPM_RSS,
    CPM_PHP_MEMORY,
    CPM_PHP_PEAK,
    CPM_PHP_FIBERS,
    CPM_COUNT
};

typedef struct pamc_cp_metrics {
    uint64_t v[CPM_COUNT];
} __attribute__((aligned(64))) pamc_cp_metrics;

/* Lifecycle codes (WorkerLifecycle). */
enum { CP_STARTING = 1, CP_READY = 2, CP_BUSY = 3, CP_DRAINING = 4 };

/* ---- cluster snapshot (ClusterSnapshot) ---- */

typedef struct pamc_cp_worker {
    unsigned id;
    uint64_t generation;
    pid_t pid;
    uint32_t slot;   /* index into the metrics/heartbeat slots */
    int pool;        /* 0: none; 1..N: --pool index; -1: the task pool */
} pamc_cp_worker;

/* A plain copy of the snapshot plus the metrics read for each worker. */
typedef struct pamc_cp_record {
    unsigned id;
    uint64_t generation;
    uint32_t pid;
    const char *pool; /* NULL: none */
    uint8_t state;    /* lifecycle code (may be invalid in tests) */
    bool deadline_exceeded;
    pamc_cp_metrics metrics;
} pamc_cp_record;

typedef struct pamc_cp_snapshot {
    bool live;
    bool startup_complete;
    size_t desired_workers;
    uint64_t generation;
    size_t count;
    pamc_cp_record *workers;
} pamc_cp_snapshot;

/* Response of one admin request (control_plane_response); body is malloc'd. */
typedef struct pamc_cp_response {
    int status;
    const char *content_type;
    char *body;
    size_t length;
} pamc_cp_response;

/* Pure renderers over a snapshot (ported unit tests use them). */
void pamc_cp_route(const char *method, const char *path, const pamc_cp_snapshot *snapshot, const uint8_t *digest,
                   const char *bearer, size_t bearer_length, pamc_cp_response *out);
/* WorkerRuntimeRecord::deadline_exceeded: Busy and the oldest PHP
 * execution's deadline (epoch ms, 0 = none) has passed. */
bool pamc_cp_deadline_exceeded(uint8_t state, uint64_t deadline_ms, uint64_t now_ms);

char *pamc_cp_metrics_text(const pamc_cp_snapshot *snapshot, size_t *length);
/* Prometheus label escaping (prometheus::label). */
size_t pamc_cp_label(const char *value, char *out, size_t size);

/* ---- master side ---- */

/* Allocates the shared metrics slots (only with --admin-address); call before
 * the first fork. `heartbeats` are start.c's liveness slots. */
bool pamc_control_prepare(bool admin, size_t capacity, pamc_worker_slot *heartbeats);
/* Binds the ingress (when set) then the admin plane (when set) and starts the
 * services thread. Prints "Pam control plane listening on http://ADDR". */
bool pamc_control_start(const char *admin_address, const char *ingress_address, char *error, size_t size);
/* The bound admin address ("127.0.0.1:3010"), or NULL. */
const char *pamc_control_admin_address(void);
/* set_cluster_health: replaces the snapshot the admin plane serves. */
/* The master hands metrics slot `index` to a new worker incarnation. */
void pamc_control_reset_slot(size_t index);
/* The worker in metrics slot `index` has published a record past Starting
 * (Ready, Busy or Draining), so a snapshot taken now counts it. Also true
 * without an admin plane, where nothing is published. */
bool pamc_control_slot_published(size_t index);
void pamc_control_publish(bool live, bool startup_complete, uint64_t generation, size_t desired, const pamc_cp_worker *workers,
                          size_t count);
/* Stops the ingress (graceful) and the admin plane, joins the thread. */
void pamc_control_stop(void);

/* ---- pools (cluster.rs PoolSpec / RuntimePool) ---- */

#define PAMC_POOL_MAX 256

typedef struct pamc_pool {
    char name[129];
    unsigned workers;
    char **prefixes;
    size_t prefix_count;
    struct sockaddr_in address; /* reserved 127.0.0.1 port */
    char address_text[32];
    int reservation; /* bound socket holding the port (pamc_private_address_reserve); start.c owns it */
} pamc_pool;

/* Records a validated `--pool` value (start.c already checked it). */
bool pamc_pool_record(const char *value);
size_t pamc_pool_count(void);
const pamc_pool *pamc_pool_get(size_t index); /* 0-based */
/* prepare_pools: reserves one loopback port per pool. */
bool pamc_pools_prepare(char *error, size_t size);
/* Binds a new socket to a free 127.0.0.1 port, without listening, and returns
 * it (-1 with errno set on failure). It sets only SO_REUSEPORT: the listeners
 * of this user's workers (SO_REUSEADDR + SO_REUSEPORT) join the port, while a
 * socket of another user, or one with SO_REUSEADDR alone, gets EADDRINUSE. */
int pamc_private_address_reserve(struct sockaddr_in *address);
/* 1-based pool of HTTP worker `id` (ids are given in pool order), 0 if none. */
unsigned pamc_pool_for_worker(unsigned id);
const char *pamc_pool_name(int pool);

/* ---- worker side (prefork.c) ---- */

/* Pool workers: PAM_WORKER_POOL and PAM_INTERNAL_LISTEN_ADDRESS; remembers
 * the metrics slot. Call before the application boots. */
void pamc_control_worker_enter(const pamc_worker_spec *spec);
/* Pool workers listen on their pool's private address. */
void pamc_control_worker_listen(const pamc_worker_spec *spec, pamc_server_config *config);

/* PHP executions of a cluster worker (server.rs PhpExecutionGuard): Busy with
 * the oldest execution's deadline while any runs, Ready after the last one.
 * begin returns a token for end (0: state reporting is off). */
uint64_t pamc_control_execution_begin(void);
void pamc_control_execution_end(uint64_t token);

/* ---- ingress.c ---- */

/* Every object registered in the services epoll starts with a handle. */
typedef struct cp_handle {
    int kind; /* CP_KIND_* */
} cp_handle;
enum { CP_KIND_WAKE = 1, CP_KIND_ADMIN_LISTENER, CP_KIND_ADMIN_CONNECTION, CP_KIND_INGRESS = 10 };

/* Binds the ingress listener (tokio TcpListener::bind: SO_REUSEADDR, backlog 1024). */
int pamc_ingress_bind(const struct sockaddr *address, socklen_t length);
bool pamc_ingress_start(int epoll_fd, int listen_fd);
/* An event for a handle of kind >= CP_KIND_INGRESS. */
void pamc_ingress_event(cp_handle *handle, uint32_t events);
/* Called every ~100 ms on the services thread (idle sweeps). */
void pamc_ingress_tick(uint64_t now_ms);
/* Stop accepting, close idle clients; returns true once every exchange ended. */
bool pamc_ingress_drain(void);
void pamc_ingress_close_all(void);
void pamc_ingress_reap(void); /* after each epoll batch */

/* Formats a socket address like Rust's SocketAddr Display. */
void pamc_cp_format_address(const struct sockaddr *address, char *out, size_t size);
/* Parses "IPv4:port" / "[IPv6]:port". */
bool pamc_cp_parse_address(const char *text, struct sockaddr_storage *out, socklen_t *length);

#endif
