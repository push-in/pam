/*
 * PAM C core: the `pam` executable without Rust.
 *
 * Process model (Linux): every worker is a single-threaded process that owns
 * one PHP engine and one event loop. Workers share nothing; the kernel
 * balances connections between them with SO_REUSEPORT. PHP runs inline on the
 * loop thread, so a request never crosses a thread or a queue.
 */
#ifndef PAMC_H
#define PAMC_H

#include <stddef.h>
#include <stdint.h>
#include <stdbool.h>
#include <sys/types.h>

#include "../../native/pam.h"

#define PAMC_VERSION "2.2.46"

#define PAMC_EX_USAGE 64
#define PAMC_EX_NOINPUT 66
#define PAMC_EX_SOFTWARE 70
#define PAMC_EX_TEMPFAIL 75

/* ---- runtime.c: PHP lifecycle ---------------------------------------- */

typedef struct pamc_runtime_options {
    const char *script;       /* absolute path of the main script, or logical name */
    /* $argv[0] when it is not the script (`-r`: "Standard input code", like
     * php -r); NULL uses script. Composer autoload is still found from script. */
    const char *argv0;
    char **arguments;         /* script arguments (argv after the script) */
    int argument_count;
    bool preload_composer;
    /* Servers that fork workers: OPcache in shared memory (one segment for
     * every forked worker), no one-shot file cache. */
    bool shared_opcache;
} pamc_runtime_options;

/*
 * True when the script is a symfony/runtime front controller: the project has
 * vendor/autoload_runtime.php next to the autoload.php pam would preload, and
 * the first 8 KiB of the script name it. That file returns without running the
 * application when the Composer autoloader is already loaded (it takes it for
 * another front controller's include), so `pam <script>` must not preload it.
 */
bool pamc_script_uses_autoload_runtime(const char *script);
/* Only the first half: vendor/autoload_runtime.php sits next to the script's
 * Composer autoload.php. No read of the script itself, so `pam start` can name
 * symfony/runtime when a worker returned before readiness. */
bool pamc_project_has_autoload_runtime(const char *script);
/* Starts PHP, loads Composer autoload (when found) and the PAM runtime. */
int pamc_runtime_start(const pamc_runtime_options *options);
/* The two halves of pamc_runtime_start: the bare engine (a prefork zygote
 * forks from here), then Composer autoload and the PAM runtime prelude. */
int pamc_runtime_start_engine(const pamc_runtime_options *options);
int pamc_runtime_load(void);
/* A script that bootstraps itself like under php-cli, so the project's
 * Composer autoload must not be preloaded before it: its real
 * path is inside the vendor-dir whose autoload.php would be preloaded
 * (vendor/bin proxies and the package files they include), or it is a phar.
 * A tool's bundled copy of a package with autoload "files" shares the file
 * identifier with the project's copy, so the preload made Composer skip the
 * tool's copy (react/promise in PHPStan and Rector). */
bool pamc_runtime_script_is_tool(const char *script);
/* Epoch milliseconds when pamc_runtime_load() finished Composer autoload
 * (worker startup phases, as StartupMilestones in src/php.rs). */
extern uint64_t pamc_runtime_composer_ready_ms;
/* Runs the main script; returns its exit status. */
int pamc_runtime_execute(const char *script);
/* Runs inline code (`pam -r`); returns its exit status. */
int pamc_runtime_eval(const char *code, size_t length);
/* `pam -r`: php-cli's -r, uncaught exceptions and parse errors print and exit 255. */
int pamc_runtime_eval_main(const char *code, size_t length);
/* JSON server configuration registered by the script, or NULL (caller frees). */
char *pamc_runtime_server_config(size_t *length);
void pamc_runtime_stop(void);
/* Ends the request (output, shutdown functions, destructors) without the
 * module shutdown, for a process that exits next: tooling commands. */
void pamc_runtime_finish(void);
/* Root of the installation (directory that holds bin/, lib/, share/). */
const char *pamc_install_root(void);

/* ---- server.c: event loop + HTTP/1.1 --------------------------------- */

typedef struct pamc_server_config {
    char host[256];
    uint16_t port;
    size_t max_body_bytes;
    size_t max_header_bytes;
    size_t max_headers;
    uint64_t request_timeout_ms;
    uint64_t header_read_timeout_ms;
    uint64_t body_read_timeout_ms; /* request body (idle, for uploads) like src/server.rs */
    size_t max_connections;
    size_t max_response_bytes;
    size_t max_response_chunk_bytes;
    size_t max_concurrent_requests;
    size_t max_inflight_body_bytes; /* request bodies PHP holds at once (0 = no limit) */
    uint64_t max_requests; /* maxRequests: pam start recycles the worker after it (0 = no own limit) */
    unsigned workers; /* 0 = run in this process only */
} pamc_server_config;

int pamc_server_config_parse(const char *json, size_t length, pamc_server_config *config);
/* Serves until SIGINT/SIGTERM (in this process or through cluster workers). */
int pamc_server_run(const pamc_server_config *config);
/* Worker body: event loop on a listener (inherited_fd >= 0, or a new SO_REUSEPORT socket). */
int pamc_server_serve(const pamc_server_config *config, int inherited_fd);
int pamc_server_listen_socket(const pamc_server_config *config);
/* The same socket without the message: -1 with *os_error set to the errno of
 * the socket, bind or listen call that failed, or to 0 for a host that does
 * not resolve (that one is printed). */
int pamc_server_open_listener(const pamc_server_config *config, int *os_error);
/* The same without SO_REUSEPORT: no other socket can join the port. */
int pamc_server_open_exclusive_listener(const pamc_server_config *config, int *os_error);
/* 0 when no socket listens on the address pam would listen on, else the errno
 * of the bind (EADDRINUSE: another pam or program has the port). A host that
 * does not resolve gives 0: the listener reports it. Call it before the first
 * SO_REUSEPORT listener of a pam, which would join a pam already there. */
int pamc_server_probe_port(const pamc_server_config *config);
/* Two pams started at the same instant both pass the probe before either
 * listens, then both open SO_REUSEPORT listeners and split the port. The lock
 * closes that window: take it before the probe and keep *lock_fd open while
 * the pam serves (it is released when the last process holding it exits, by
 * kill -9 too). Returns EADDRINUSE when another pam of this user holds the
 * address; else 0 with *lock_fd >= 0, or -1 where no lock can be taken (the
 * probe alone decides, as before). Linux: an abstract unix socket, scoped to
 * the network namespace like SO_REUSEPORT groups; Darwin: flock(2) in the
 * per-user temporary directory. */
int pamc_server_lock_port(const pamc_server_config *config, int *lock_fd);
/* PAM-E008 for a port pam cannot listen on, as PAM 2.2.28 printed it. */
int pamc_server_fail_listen(const pamc_server_config *config, int os_error);
/* The "pam: serving <url>" line, unless PAM_QUIET: only once pam listens. */
void pamc_server_announce(const pamc_server_config *config);
/* Graceful drain of this worker (finish in-flight requests, then exit the loop). */
void pamc_server_request_drain(void);
/* PHP retired this worker: siblings take its connections while it is replaced. */
void pamc_server_worker_retired(void);
/* A connection closed: resumes accepting when maxConnections paused it. */
void pamc_server_connection_closed(void);
/* A connection was accepted or a request started: an idle worker's tick
 * (heartbeat, drain, trimming) runs again. */
void pamc_server_activity(void);
/* 0-based index of this worker (cluster.c sets it before serving). */
extern unsigned pamc_worker_index;
/* Workers serving this application (0 when unknown: one process). */
extern unsigned pamc_worker_count;

/* ---- cluster.c: worker supervision ------------------------------------ */

/* PAM_WORKERS > 1: the `Pam\Fork` prepare hooks and the disconnection of the
 * sockets the application left open (and of the pipes its boot opened), after
 * the script and before the modules configure. 0, or the exit status of a
 * failed hook (PAM-E004 reported). */
int pamc_cluster_prepare_fork(void);
/* Records the descriptors open before the application's code runs (prefork.c;
 * pamc_runtime_load() calls it before Composer's autoload): the sockets and
 * pipes opened after it are the application's, closed before a cluster forks. */
void pamc_fork_snapshot_boot(void);
/* Forks config->workers workers from this booted process and supervises them.
 * A worker that exits before it is ready stops the cluster (PAM-E004). */
int pamc_cluster_run_workers(const pamc_server_config *config);
/* Write end of the readiness pipe in a cluster.c worker; -1 in any other process. */
extern int pamc_cluster_ready_fd;
/* A cluster.c worker reports that its listener is up (a no-op elsewhere). */
void pamc_cluster_report_ready(void);
/* A cluster worker that could not listen tells the supervisor the errno
 * instead of printing it; false when it is not a cluster worker. */
bool pamc_cluster_report_listen_error(int os_error);
/* `pam start`: the multi-worker cluster master (start.c). */
int pamc_start_main(int argc, char **argv);
/* Server OPcache/JIT ini entries (src/main.rs enable_server_opcache). */
bool pamc_enable_server_opcache(void);
/* `pam cache:purge` (edge module; absent without it). */
int pamc_cache_purge_main(int argc, char **argv) __attribute__((weak));
/* `pam __traffic_proxy` (traffic module; absent without it). */
int pamc_traffic_proxy_main(int argc, char **argv) __attribute__((weak));
/* Called by the worker loop every tick while busy: liveness for the master's
 * watchdog. */
void pamc_cluster_heartbeat(void);
/* --max-requests reached or PHP retired the worker: replace it, make before break. */
void pamc_cluster_request_replacement(void);
/* The worker is idle and parks its tick: the watchdog skips it (heartbeat 0)
 * until the next pamc_cluster_heartbeat(). */
void pamc_cluster_heartbeat_idle(void);
#ifdef __APPLE__
/* Darwin accept balancing (prefork.c): publishes this worker's open
 * connections and answers whether it should accept the next one. */
bool pamc_cluster_accept_turn(unsigned connections);
/* This worker just accepted a connection. */
void pamc_cluster_accepted(void);
/* The worker stopped accepting (drain). */
void pamc_cluster_accept_stop(void);
#endif

/* ---- balance.c: least-connections hand-off between sibling cluster workers ---- */
struct sockaddr;
typedef void (*pamc_balance_adopt_cb)(int fd, const struct sockaddr *address, unsigned address_length);
/* Joins the sibling table (cluster workers only); `adopt` serves a received connection. */
bool pamc_balance_start(pamc_balance_adopt_cb adopt);
/* This worker's load changed: its open connections (WebSocket ones too) and
 * how many more maxConnections lets it take (0: siblings hand it none). */
void pamc_balance_publish(size_t load, size_t room);
/* The load a worker at maxConnections publishes (macOS accept turns skip it). */
#define PAMC_BALANCE_FULL 0x7fffffffu
/* Hands an accepted connection to a less loaded sibling: true when it left (fd closed). */
bool pamc_balance_place(int fd);
/* Connections siblings handed to this worker that it did not adopt yet
 * (they count against its maxConnections before they arrive). */
size_t pamc_balance_incoming(void);
/* Task workers: while this one runs a task, connections queued on `listen_fd`
 * go to an idle sibling (a relay thread; the loop's thread stays the owner). */
void pamc_balance_relay(int listen_fd);
/* Draining: siblings stop handing connections here. */
void pamc_balance_withdraw(void);
/* Only the shared "takes handed-off connections" flag, safe from any thread. */
void pamc_balance_stop_taking(void);
void pamc_balance_stop(void);

/* ---- json.c: tiny reader for flat configuration objects --------------- */

bool pamc_json_string(const char *json, size_t length, const char *key, char *out, size_t out_size);
bool pamc_json_u64(const char *json, size_t length, const char *key, uint64_t *out);

/* ---- cli output ------------------------------------------------------- */

typedef enum pamc_error_kind {
    PAMC_E_SCRIPT_UNAVAILABLE = 1,
    PAMC_E_NOT_A_FILE = 2,
    PAMC_E_DEVELOPMENT = 3,
    PAMC_E_CLUSTER = 4,
    PAMC_E_COMMAND = 5,
    PAMC_E_DOCTOR = 6,
    PAMC_E_RUNTIME = 7,
    PAMC_E_SERVER = 8,
    PAMC_E_NETWORK = 9, /* a download or lookup over the network failed (the PHP CLI reports it) */
} pamc_error_kind;

/* Prints the CLI error envelope (text or JSON) and returns the exit code. */
int pamc_fail(pamc_error_kind kind, const char *format, ...) __attribute__((format(printf, 2, 3)));
/* pamc_fail() with another Fix line than the kind's usual one. */
int pamc_fail_with(pamc_error_kind kind, const char *remediation, const char *format, ...)
    __attribute__((format(printf, 3, 4)));
/* Warning codes (PAM-W001...): stable identifiers, like the error kinds. */
typedef enum pamc_warning_kind {
    PAMC_W_EXTENSION_ISOLATION = 1, /* --php-extension on a pam with every extension built in */
    PAMC_W_IO_THREADS = 2,          /* PAM_IO_THREADS set: the C core has no I/O threads */
} pamc_warning_kind;
/* Prints `! WARNING [PAM-Wnnn] message` and its fix on stderr; the command goes on. */
void pamc_warn(pamc_warning_kind kind, const char *format, ...) __attribute__((format(printf, 2, 3)));
/* PAM-W002 when the environment asks for the I/O threads of 2.2.25-2.2.28.
 * Called once by the process that opens the listeners, never by a worker. */
void pamc_warn_io_threads(void);
extern bool pamc_json_errors;
/* Loads the pam_cli helper extension (inotify, spawn, ...) into the next PHP startup; tooling only. */
extern bool pamc_cli_helpers;
/* Shared-bundle extensions linked into a static `pam` (NULL-terminated; empty in the shared build). */
extern const char *const pamc_static_extensions[];
bool pamc_static_extension(const char *name);
/* The install's shared PHP module directory (PAM_EXTENSION_DIR, else
 * <root>/lib/php/extensions); false when unknown. */
bool pamc_extension_directory(char *out, size_t size);
/* 1 when that directory holds `name`.so (any module for NULL), 0 when not,
 * -1 when the directory is unknown. */
int pamc_install_modules(const char *name);
/* Writes the focused `pam help <command>` text to stderr; false when there is none. */
bool pamc_print_command_help(const char *command);
/* `pam completion` / `pam catalog` texts without PHP (cli_text.c): exit status, or -1 to run the PHP command. */
int pamc_cli_text(char **arguments, int argument_count);
/* Tooling commands answered in C (cli_native*.c): exit status, or -1 to run the PHP command. */
int pamc_cli_native(char **arguments, int argument_count);
/* Application::run before the engine's own `start` / `cache:purge` (the Rust
 * CLI looked up project commands first): true when the PHP CLI must answer,
 * because the project's pam.json registrations are invalid (every command
 * failed then) or name this command, or a PAM Native project may forward
 * `start` to its `dev` command. Installed package registrations are left to
 * the command itself, so a plain project costs one pam.json parse.
 * NULL `name`: a PHP script (`pam file.php`, `exec`, `-r`), which the Rust
 * CLI also refused while the project's registrations were invalid. */
bool pamc_cli_project_first(const char *name);
/* Lean PHP for the tooling CLI: only the extensions c/cli uses, no runtime prelude. */
extern bool pamc_tooling_lean;
/* Static build: registers the lean module list (0, or -1 on failure); 1 when not applicable. */
int pamc_register_tooling_extensions(void);

#endif
