/*
 * `pam start`: cluster master, prefork zygote and cluster workers.
 *
 * Process tree (Linux):
 *
 *   master (start.c)          no PHP; supervises, holds the listeners
 *    └─ zygote (prefork.c)    one per generation: boots PHP once, forks workers
 *        └─ worker ...        serves HTTP (server.c) on a listener of the master
 *
 * The master forks the zygote without exec (it never initialized PHP, so the
 * zygote starts from a pristine engine). Every worker of a generation shares
 * the zygote's OPcache/JIT shared memory segment and, in the post-boot mode,
 * the booted application copy-on-write.
 *
 * Channels are SOCK_SEQPACKET socket pairs: one message per record, file
 * descriptors travel with SCM_RIGHTS.
 *   master <-> zygote: struct pamc_zygote_message (spawn, signal / booted,
 *                      fallback, spawned, failed, exited)
 *   master <-> worker: struct pamc_worker_message (listener claim/register,
 *                      ready, recycle)
 * Liveness: a shared memory slot per worker incarnation (heartbeat).
 */
#ifndef PAMC_CLUSTER_H
#define PAMC_CLUSTER_H

#include <stdatomic.h>
#include <stdbool.h>
#include <stdint.h>
#include <sys/types.h>

#include "pamc.h"

#define PAMC_CLUSTER_MAX_WORKERS 256u
#define PAMC_CLUSTER_MAX_TASK_WORKERS 64u
#define PAMC_CLUSTER_ADDRESS_MAX 280u

/* Shared memory status of one worker incarnation (index = master slot). */
typedef struct pamc_worker_slot {
    _Atomic uint64_t heartbeat_ms; /* CLOCK_MONOTONIC ms, written every worker tick */
    _Atomic uint64_t timeout_ms;   /* the worker's request timeout (0 = unknown) */
    /* connection balancing between sibling workers (balance.c) */
    _Atomic uint64_t generation;
    _Atomic uint32_t pid;          /* owner; 0 = not balancing */
    _Atomic uint32_t accepting;    /* takes handed-off connections */
    _Atomic uint32_t connections;  /* open connections, plus those in flight to it */
    _Atomic uint32_t room;         /* connections it still takes under maxConnections (written by the owner) */
    _Atomic uint32_t incoming;     /* connections handed to it and not adopted yet */
    _Atomic uint32_t group;        /* worker pool: only siblings of one pool trade */
#ifdef __APPLE__
    _Atomic uint64_t last_accept_us; /* Darwin accept turns: equals take turns, oldest first */
#endif
} pamc_worker_slot;

/* Identity of one worker, sent by the master with each spawn. */
typedef struct pamc_worker_spec {
    uint32_t id;           /* 1-based, PAM_WORKER_ID */
    uint32_t slot;         /* index in the shared slot array */
    uint64_t generation;
    uint64_t max_requests; /* staggered --max-requests */
    uint64_t spawned_at_millis;
    uint8_t task;          /* member of the task worker pool */
} pamc_worker_spec;

enum pamc_zygote_message_type {
    PAMC_Z_SPAWN = 1,  /* master -> zygote: spec + worker channel (SCM_RIGHTS) */
    PAMC_Z_SIGNAL,     /* master -> zygote: pid, value = signal */
    PAMC_Z_BOOTED,     /* zygote -> master: ready to fork */
    PAMC_Z_FALLBACK,   /* zygote -> master: post-boot impossible, start an engine zygote */
    PAMC_Z_SPAWNED,    /* zygote -> master: pid */
    PAMC_Z_FAILED,     /* zygote -> master: text */
    PAMC_Z_EXITED,     /* zygote -> master: pid, value = wait status */
    PAMC_Z_BOOT_FAILED, /* zygote -> master: the application's boot failed (value = its exit
                         * status, already reported on stderr): booting it again in every
                         * worker would only repeat the error, so the master stops */
};

typedef struct pamc_zygote_message {
    uint32_t type;
    int32_t pid;
    int32_t value;
    pamc_worker_spec spec;
    char text[240];
} pamc_zygote_message;

enum pamc_worker_message_type {
    PAMC_W_CLAIM = 'C',    /* worker -> master: address; reply ok + listener, or PAMC_CLAIM_BUSY */
    PAMC_W_REGISTER = 'G', /* worker -> master: address + listener; reply ok */
    PAMC_W_READY = 'R',
    PAMC_W_RECYCLE = 'X',  /* --max-requests reached: replace me */
};

/* The ok of a claim reply when the port is not free (another pam or program
 * listens on it): the worker exits, and the master reports PAM-E008. The
 * address field holds the errno. */
#define PAMC_CLAIM_BUSY 2

typedef struct pamc_worker_message {
    uint8_t type;
    uint8_t ok;
    char address[PAMC_CLUSTER_ADDRESS_MAX];
} pamc_worker_message;

/* What the zygote and the workers it forks boot (filled by the master). */
typedef struct pamc_boot_plan {
    const char *script;   /* resolved absolute path */
    char **arguments;
    int argument_count;
    bool application;     /* post-boot: the zygote boots the application */
    /* PAM_PREFORK_BOOT=app asked for it: connections the boot left open are
     * closed in the zygote instead of making it fall back to pre-boot forking */
    bool application_requested;
    pid_t master_pid;
    pamc_worker_slot *slots;
    size_t slot_count;
} pamc_boot_plan;

/* prefork.c: never return. */
void pamc_zygote_main(const pamc_boot_plan *plan, int channel, uint64_t generation) __attribute__((noreturn));
/* A worker forked straight from the master (no zygote): boots everything itself. */
void pamc_direct_worker_main(const pamc_boot_plan *plan, const pamc_worker_spec *spec, int channel)
    __attribute__((noreturn));

/* Shared helpers (prefork.c). */
/* A recycle limit lowered by up to 25% for worker `id` of `workers`, so
 * balanced workers do not all recycle at the same moment. */
uint64_t pamc_cluster_stagger_requests(uint64_t limit, uint64_t id, uint64_t workers);

uint64_t pamc_cluster_monotonic_ms(void);
uint64_t pamc_cluster_epoch_ms(void);
/* Sends one SEQPACKET message with an optional descriptor; 0 on success. */
int pamc_cluster_send(int socket, const void *message, size_t length, int fd);
/* Receives one message; *fd gets a descriptor when one came (else -1).
 * Returns the message length, 0 on EOF, -1 on error (errno). */
ssize_t pamc_cluster_receive(int socket, void *message, size_t length, int *fd, int flags);
/* Closes every descriptor above 2 except `keep` (count entries). */
void pamc_cluster_close_descriptors(const int *keep, int count);
/* "exit status: N" / "signal: N (SIGNAME)" like Rust's ExitStatus. */
void pamc_cluster_describe_status(int status, char *out, size_t size);
/* PHP's exit status after an uncaught exception or a fatal error. */
#define PAMC_PHP_FAILURE_STATUS 255
/* The Fix line of PAM-E004 when the application itself failed while booting. */
#define PAMC_APPLICATION_BOOT_REMEDIATION "fix the application error printed above, then retry the command"

/*
 * Forking a booted application (the post-boot zygote of `pam start` and the
 * PAM_WORKERS cluster of cluster.c): before the first fork, run the
 * `Pam\Fork` prepare hooks and disconnect every socket the application left
 * open, and close every pipe and terminal its boot opened (except `keep`); in
 * each worker, reopen the inherited regular files and run the `Pam\Fork`
 * forked hooks. A phase returns 0 or the failing status.
 *
 * pamc_fork_snapshot_boot() (pamc.h) records the descriptors open before
 * the application boots (PAM's own, those a supervisor passed): what the boot
 * opened is what is open later on another file or descriptor. Without a
 * snapshot no pipe is touched (it may be a supervisor's).
 */
/* Connected sockets and pipes the boot left open (except `keep`): their
 * count, the first described in `out` ("fd 9: connection to 127.0.0.1:80"). */
size_t pamc_fork_boot_connections(int keep, char *out, size_t size);
void pamc_fork_disconnect_sockets(int keep);
size_t pamc_fork_reopen_files(void);
int pamc_fork_run_phase(const char *method, const char *label);
bool pamc_cluster_color(void);
/* This worker's view of the master's slot table: NULL outside a cluster worker. */
pamc_worker_slot *pamc_cluster_slot_table(size_t *count, size_t *own, pid_t *master_pid);

#endif
