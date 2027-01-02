/*
 * `pam start`: a resilient multi-worker cluster with zero-downtime reloads
 * (port of src/cluster.rs and the `start` branch of src/main.rs).
 *
 * The master never initializes PHP. It forks one zygote per generation (see
 * prefork.c), asks it for workers, and supervises them:
 *  - SIGHUP: a new generation boots and becomes ready before the previous one
 *    drains (make-before-break); a generation that fails readiness is dropped;
 *  - SIGTERM / SIGINT: every worker drains its in-flight requests, bounded by
 *    --graceful-timeout;
 *  - a crashed worker restarts with exponential backoff; a worker that reached
 *    --max-requests keeps serving until its replacement is ready.
 *
 * The master holds a duplicate of every worker listener (keyed by worker id
 * and address): the next incarnation of a worker adopts the same socket, so
 * a listener with queued connections is never closed while the cluster runs.
 * Everything is bounded by the worker count (fixed tables, no growth).
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <dirent.h>
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <netinet/in.h>
#include <netinet/tcp.h>
#include <poll.h>
#include <sched.h>
#include <signal.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/mman.h>
#include <sys/signalfd.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <sys/wait.h>
#include <unistd.h>

#include "php_version.h"
#if PHP_VERSION_ID < 80500
#error "pam start needs the PHP 8.5 engine: OPcache is part of it, never a module to load"
#endif

#include "cluster.h"
#include "control.h"

#define DEFAULT_MAX_REQUESTS 10000000ull
#define MAX_RESTART_BACKOFF_MS 30000ull
#define WORKER_SELF_TIMEOUT_ALLOWANCE_MS 1000ull
#define SPAWN_TIMEOUT_MS 10000ull
#define TICK_INTERVAL_MS 1000ull
#define TICK_TIMEOUT_MS 300000ull
#define MAX_ZYGOTES 8
#define MAX_EXTENSIONS 64

/* ---- options --------------------------------------------------------------- */

typedef struct start_options {
    char script[PATH_MAX];
    char **arguments; /* script arguments (pointers into argv) */
    int argument_count;
    unsigned workers;
    uint64_t max_requests;
    uint64_t graceful_timeout_ms;
    uint64_t startup_timeout_ms;
    uint64_t restart_backoff_ms;
    uint64_t watchdog_grace_ms;
    const char *admin_address;
    const char *state_file;
    const char *ingress_address;
    const char *listen_address; /* --listen: PAM_HOST and PAM_PORT of the workers */
    unsigned pool_count;
    bool isolate_extensions;
    const char **extensions;
    unsigned extension_count;
    unsigned task_workers;
} start_options;

static char option_error[512];

static bool option_fail(const char *format, ...) __attribute__((format(printf, 1, 2)));
static bool option_fail(const char *format, ...)
{
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(option_error, sizeof option_error, format, arguments);
    va_end(arguments);
    return false;
}

static unsigned available_parallelism(void)
{
    cpu_set_t set;
    if (sched_getaffinity(0, sizeof set, &set) == 0) {
        int count = CPU_COUNT(&set);
        if (count > 0) {
            return (unsigned) count;
        }
    }
    long online = sysconf(_SC_NPROCESSORS_ONLN);
    return online > 0 ? (unsigned) online : 1;
}

/* Rust's `str::parse::<usize>()`: optional '+', ASCII digits, no overflow. */
static bool parse_usize(const char *text, uint64_t *out)
{
    const char *p = text;
    if (*p == '+') {
        p++;
    }
    if (*p == '\0') {
        return false;
    }
    uint64_t value = 0;
    for (; *p != '\0'; p++) {
        if (*p < '0' || *p > '9') {
            return false;
        }
        if (__builtin_mul_overflow(value, 10u, &value) || __builtin_add_overflow(value, (uint64_t) (*p - '0'), &value)) {
            return false;
        }
    }
    *out = value;
    return true;
}

static bool parse_positive(const char *value, const char *option, uint64_t *out)
{
    if (value == NULL) {
        return option_fail("%s requires a value", option);
    }
    if (!parse_usize(value, out) || *out == 0) {
        return option_fail("%s requires a positive integer", option);
    }
    return true;
}

/* Rust's SocketAddr parser: `IPv4:port` or `[IPv6]:port`. */
static bool parse_socket_address(const char *text, bool *loopback)
{
    char host[INET6_ADDRSTRLEN + 2];
    const char *colon;
    size_t host_length;
    bool v6 = text[0] == '[';
    if (v6) {
        const char *close = strchr(text, ']');
        if (close == NULL || close[1] != ':') {
            return false;
        }
        host_length = (size_t) (close - text - 1);
        if (host_length >= sizeof host) {
            return false;
        }
        memcpy(host, text + 1, host_length);
        colon = close + 1;
    } else {
        colon = strrchr(text, ':');
        if (colon == NULL) {
            return false;
        }
        host_length = (size_t) (colon - text);
        if (host_length >= sizeof host) {
            return false;
        }
        memcpy(host, text, host_length);
    }
    host[host_length] = '\0';
    const char *port = colon + 1;
    if (*port == '\0' || *port == '+') {
        return false;
    }
    uint64_t number;
    if (!parse_usize(port, &number) || number > 65535) {
        return false;
    }
    if (v6) {
        struct in6_addr address;
        if (inet_pton(AF_INET6, host, &address) != 1) {
            return false;
        }
        *loopback = IN6_IS_ADDR_LOOPBACK(&address);
    } else {
        struct in_addr address;
        if (inet_pton(AF_INET, host, &address) != 1) {
            return false;
        }
        *loopback = (ntohl(address.s_addr) >> 24) == 127;
    }
    return true;
}

static bool parse_address(const char *value, const char *option, bool *loopback)
{
    if (value == NULL) {
        return option_fail("%s requires an IP:port value", option);
    }
    if (!parse_socket_address(value, loopback)) {
        return option_fail("%s requires a valid IP:port value", option);
    }
    return true;
}

static bool parse_pool(const char *value, uint64_t *workers, bool *fallback)
{
    static const char usage[] = "--pool requires name=workers@prefix[,prefix]";
    if (value == NULL) {
        return option_fail("%s", usage);
    }
    const char *equals = strchr(value, '=');
    if (equals == NULL) {
        return option_fail("%s", usage);
    }
    const char *at = strchr(equals + 1, '@');
    if (at == NULL) {
        return option_fail("%s", usage);
    }
    if (equals == value) {
        return option_fail("pool name may only contain letters, numbers, '-' and '_'");
    }
    for (const char *p = value; p < equals; p++) {
        unsigned char c = (unsigned char) *p;
        if (!((c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '-' || c == '_')) {
            return option_fail("pool name may only contain letters, numbers, '-' and '_'");
        }
    }
    char count[32];
    size_t count_length = (size_t) (at - equals - 1);
    if (count_length >= sizeof count) {
        return option_fail("pool workers must be a positive integer");
    }
    memcpy(count, equals + 1, count_length);
    count[count_length] = '\0';
    if (!parse_usize(count, workers) || *workers == 0) {
        return option_fail("pool workers must be a positive integer");
    }
    *fallback = false;
    const char *prefix = at + 1;
    for (;;) {
        const char *comma = strchr(prefix, ',');
        size_t length = comma == NULL ? strlen(prefix) : (size_t) (comma - prefix);
        bool wildcard = length == 1 && prefix[0] == '*';
        if (!wildcard && (length == 0 || prefix[0] != '/')) {
            return option_fail("pool prefixes must be '*' or absolute paths");
        }
        *fallback = *fallback || wildcard;
        if (comma == NULL) {
            break;
        }
        prefix = comma + 1;
    }
    return true;
}

static bool valid_utf8(const char *text)
{
    const unsigned char *p = (const unsigned char *) text;
    while (*p != '\0') {
        int extra = *p < 0x80 ? 0 : (*p & 0xE0) == 0xC0 ? 1 : (*p & 0xF0) == 0xE0 ? 2 : (*p & 0xF8) == 0xF0 ? 3 : -1;
        if (extra < 0) {
            return false;
        }
        p++;
        for (int i = 0; i < extra; i++, p++) {
            if ((*p & 0xC0) != 0x80) {
                return false;
            }
        }
    }
    return true;
}

static bool parse_php_extension(const char *value)
{
    if (value == NULL) {
        return option_fail("--php-extension requires a module name");
    }
    if (!valid_utf8(value)) {
        return option_fail("--php-extension requires valid UTF-8");
    }
    size_t length = strlen(value);
    bool valid = length > 0 && length <= 64;
    for (size_t i = 0; valid && i < length; i++) {
        unsigned char c = (unsigned char) value[i];
        valid = (c >= 'a' && c <= 'z') || (c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9') || c == '_' || c == '-';
    }
    if (!valid) {
        return option_fail(
            "--php-extension requires a 1-64 character module name containing only letters, digits, '_' or '-'");
    }
    return true;
}

static int compare_strings(const void *a, const void *b)
{
    return strcmp(*(const char *const *) a, *(const char *const *) b);
}

/* admin_auth::load (control_plane.c): the token is validated and hashed at parse time. */
static bool admin_token_present(void)
{
    bool present = false;
    return pamc_admin_token_load(&present, option_error, sizeof option_error) && present;
}

/* --listen IP:port: the address of a server that listens without a port
 * (pam_handle_requests(), Server::listen()), as PAM_HOST and PAM_PORT. */
static bool export_listen_address(const char *address)
{
    char host[INET6_ADDRSTRLEN + 2];
    const char *colon = strrchr(address, ':');
    const char *start = address;
    size_t length = (size_t) (colon - address);
    if (address[0] == '[') {
        start = address + 1;
        length = (size_t) (strchr(address, ']') - start);
    }
    if (length >= sizeof host) {
        return false;
    }
    memcpy(host, start, length);
    host[length] = '\0';
    const char *port = colon + 1;
    while (*port == '0' && port[1] != '\0') {
        port++;
    }
    return setenv("PAM_HOST", host, 1) == 0 && setenv("PAM_PORT", port, 1) == 0;
}

/* StartOptions::parse. `arguments` are the argv entries after `start`. */
static bool parse_options(int argc, char **argv, start_options *options, const char **script_argument)
{
    memset(options, 0, sizeof *options);
    int index = 0;
    /* The first argument that is not an option, before `--`, is the script,
     * wherever it comes: `pam start --workers 2 app.php` serves app.php. */
    *script_argument = "index.php";
    bool script_given = false;
    if (index < argc && argv[index][0] != '-') {
        *script_argument = argv[index++];
        script_given = true;
    }
    options->workers = available_parallelism();
    options->max_requests = DEFAULT_MAX_REQUESTS;
    options->graceful_timeout_ms = 15000;
    options->startup_timeout_ms = 30000;
    options->restart_backoff_ms = 100;
    options->watchdog_grace_ms = 250;
    options->arguments = calloc((size_t) argc + 1, sizeof(char *));
    options->extensions = calloc((size_t) argc + 1, sizeof(char *));
    if (options->arguments == NULL || options->extensions == NULL) {
        return option_fail("out of memory");
    }
    uint64_t workers = options->workers;
    uint64_t task_workers = 0;
    uint64_t pool_total = 0;
    unsigned pool_fallbacks = 0;
    bool admin_loopback = true;

    while (index < argc) {
        const char *text = argv[index++];
        const char *value = index < argc ? argv[index] : NULL;
        uint64_t number = 0;
        if (strcmp(text, "--workers") == 0) {
            index++;
            if (!parse_positive(value, text, &workers)) {
                return false;
            }
        } else if (strcmp(text, "--max-requests") == 0) {
            index++;
            if (!parse_positive(value, text, &options->max_requests)) {
                return false;
            }
        } else if (strcmp(text, "--graceful-timeout") == 0) {
            index++;
            if (!parse_positive(value, text, &options->graceful_timeout_ms)) {
                return false;
            }
        } else if (strcmp(text, "--startup-timeout") == 0) {
            index++;
            if (!parse_positive(value, text, &options->startup_timeout_ms)) {
                return false;
            }
        } else if (strcmp(text, "--restart-backoff") == 0) {
            index++;
            if (!parse_positive(value, text, &options->restart_backoff_ms)) {
                return false;
            }
        } else if (strcmp(text, "--watchdog-grace") == 0) {
            index++;
            if (!parse_positive(value, text, &options->watchdog_grace_ms)) {
                return false;
            }
        } else if (strcmp(text, "--admin-address") == 0) {
            index++;
            if (!parse_address(value, text, &admin_loopback)) {
                return false;
            }
            options->admin_address = value;
        } else if (strcmp(text, "--state-file") == 0) {
            index++;
            if (value == NULL) {
                return option_fail("--state-file requires a path");
            }
            options->state_file = value;
        } else if (strcmp(text, "--listen") == 0) {
            index++;
            bool loopback;
            if (!parse_address(value, text, &loopback)) {
                return false;
            }
            if (strtoul(strrchr(value, ':') + 1, NULL, 10) == 0) {
                return option_fail("--listen requires a port between 1 and 65535");
            }
            options->listen_address = value;
        } else if (strcmp(text, "--ingress-address") == 0) {
            index++;
            bool loopback;
            if (!parse_address(value, text, &loopback)) {
                return false;
            }
            options->ingress_address = value;
        } else if (strcmp(text, "--pool") == 0) {
            index++;
            bool fallback = false;
            if (!parse_pool(value, &number, &fallback)) {
                return false;
            }
            if (!pamc_pool_record(value)) {
                return option_fail("out of memory");
            }
            options->pool_count++;
            pool_fallbacks += fallback ? 1 : 0;
            pool_total = pool_total + number < pool_total ? UINT64_MAX : pool_total + number;
        } else if (strcmp(text, "--php-extension") == 0) {
            index++;
            options->isolate_extensions = true;
            if (!parse_php_extension(value)) {
                return false;
            }
            options->extensions[options->extension_count++] = value;
        } else if (strcmp(text, "--isolate-php-extensions") == 0) {
            options->isolate_extensions = true;
        } else if (strcmp(text, "--recycle-worker-on-exception") == 0) {
            /* read by the runtime of every worker (Pam\Internal\Runtime) */
            setenv("PAM_RECYCLE_WORKER_ON_EXCEPTION", "1", 1);
        } else if (strcmp(text, "--task-workers") == 0) {
            index++;
            if (value == NULL) {
                return option_fail("--task-workers requires a number");
            }
            if (strcmp(value, "auto") == 0) {
                task_workers = available_parallelism();
            } else if (!parse_usize(value, &task_workers)) {
                return option_fail("--task-workers requires a number or auto");
            }
        } else if (strcmp(text, "--") == 0) {
            while (index < argc) {
                options->arguments[options->argument_count++] = argv[index++];
            }
        } else if (text[0] == '-') {
            return option_fail("unknown start option: %s", text);
        } else if (!script_given) {
            *script_argument = text;
            script_given = true;
        } else {
            /* A second script would otherwise run as nothing but an argument. */
            return option_fail("unexpected start argument: %s (the script is %s); script arguments go after --: "
                               "pam start <script.php> [options] -- [args]",
                               text, *script_argument);
        }
    }

    if (workers > PAMC_CLUSTER_MAX_WORKERS) {
        return option_fail("--workers cannot exceed 256");
    }
    if (task_workers > PAMC_CLUSTER_MAX_TASK_WORKERS) {
        return option_fail("--task-workers cannot exceed 64");
    }
    if (options->pool_count > 0) {
        if (options->ingress_address == NULL) {
            return option_fail("--pool requires --ingress-address");
        }
        if (pool_fallbacks != 1) {
            return option_fail("pool configuration requires exactly one '*' fallback");
        }
        if (pool_total > PAMC_CLUSTER_MAX_WORKERS) {
            return option_fail("total pool workers cannot exceed 256");
        }
        workers = pool_total;
    }
    options->workers = (unsigned) workers;
    options->task_workers = (unsigned) task_workers;
    pamc_worker_count = options->workers; /* inherited by the zygotes and workers */
    /* The application sees the size of its cluster too: Pam\WS warns once
     * when several workers serve WebSockets without an adapter. */
    char worker_count[16];
    snprintf(worker_count, sizeof worker_count, "%u", options->workers);
    setenv("PAM_WORKER_COUNT", worker_count, 1);
    /* A worker of pam start: what a framework runtime checks before it hands
     * its front controller to pam_handle_requests() (FRANKENPHP_WORKER). */
    setenv("PAM_WORKER", "1", 1);
    if (options->listen_address != NULL && !export_listen_address(options->listen_address)) {
        return option_fail("out of memory");
    }
    qsort(options->extensions, options->extension_count, sizeof(char *), compare_strings);
    unsigned unique = 0;
    for (unsigned i = 0; i < options->extension_count; i++) {
        if (unique == 0 || strcmp(options->extensions[unique - 1], options->extensions[i]) != 0) {
            options->extensions[unique++] = options->extensions[i];
        }
    }
    options->extension_count = unique;
    if (options->extension_count > MAX_EXTENSIONS) {
        return option_fail("--php-extension cannot select more than 64 extensions");
    }
    if (options->admin_address != NULL) {
        option_error[0] = '\0';
        bool token = admin_token_present();
        if (option_error[0] != '\0') {
            return false;
        }
        if (!admin_loopback && !token) {
            return option_fail("non-loopback --admin-address requires PAM_ADMIN_TOKEN or PAM_ADMIN_TOKEN_FILE with a 32 to "
                               "256 character ASCII token");
        }
    }
    return true;
}

/* main.c's resolve_script (same messages and codes). */
static int resolve_script(const char *argument, char *resolved)
{
    struct stat info;
    if (stat(argument, &info) != 0) {
        return pamc_fail(PAMC_E_SCRIPT_UNAVAILABLE, "cannot open %s: %s (os error %d)", argument, strerror(errno), errno);
    }
    if (!S_ISREG(info.st_mode)) {
        return pamc_fail(PAMC_E_NOT_A_FILE, "%s is not a file", argument);
    }
    if (realpath(argument, resolved) == NULL) {
        return pamc_fail(PAMC_E_SCRIPT_UNAVAILABLE, "cannot open %s: %s (os error %d)", argument, strerror(errno), errno);
    }
    /* Absolute, but with symlinks kept: the workers of every generation
     * resolve the entry again, so a SIGHUP after a deploy switched a `current`
     * symlink boots the new release instead of the one pinned at start. */
    if (argument[0] == '/') {
        if (snprintf(resolved, PATH_MAX, "%s", argument) >= PATH_MAX) {
            return pamc_fail(PAMC_E_SCRIPT_UNAVAILABLE, "cannot open %s: %s (os error %d)", argument, strerror(ENAMETOOLONG), ENAMETOOLONG);
        }
        return 0;
    }
    char cwd[PATH_MAX];
    if (getcwd(cwd, sizeof cwd) == NULL) {
        return pamc_fail(PAMC_E_SCRIPT_UNAVAILABLE, "cannot open %s: %s (os error %d)", argument, strerror(errno), errno);
    }
    while (argument[0] == '.' && argument[1] == '/') {
        argument += 2;
        while (argument[0] == '/') {
            argument++;
        }
    }
    if (snprintf(resolved, PATH_MAX, "%s%s%s", cwd, strcmp(cwd, "/") == 0 ? "" : "/", argument) >= PATH_MAX) {
        return pamc_fail(PAMC_E_SCRIPT_UNAVAILABLE, "cannot open %s: %s (os error %d)", argument, strerror(ENAMETOOLONG), ENAMETOOLONG);
    }
    return 0;
}

/* Appends `text` to PAM_INI_ENTRIES (read by native/pam_php.c). */
static bool append_ini_entries(const char *text)
{
    const char *current = getenv("PAM_INI_ENTRIES");
    size_t length = (current == NULL ? 0 : strlen(current)) + strlen(text) + 1;
    char *entries = malloc(length);
    if (entries == NULL) {
        return false;
    }
    snprintf(entries, length, "%s%s", current == NULL ? "" : current, text);
    setenv("PAM_INI_ENTRIES", entries, 1);
    free(entries);
    return true;
}

/* enable_server_opcache of src/main.rs: one shared OPcache/JIT segment per
 * generation, never revalidated (a reload starts a fresh segment). */
bool pamc_enable_server_opcache(void)
{
    static const char *const entries[][2] = {
        {"opcache.enable_cli", "1"},
        {"opcache.validate_timestamps", "0"},
        {"opcache.jit", "tracing"},
        {"opcache.jit_buffer_size", "128M"},
    };
    for (size_t i = 0; i < sizeof entries / sizeof entries[0]; i++) {
        const char *current = getenv("PAM_INI_ENTRIES");
        size_t name_length = strlen(entries[i][0]);
        bool present = false;
        for (const char *line = current; line != NULL && *line != '\0' && !present;) {
            while (*line == ' ' || *line == '\t') {
                line++;
            }
            present = strncmp(line, entries[i][0], name_length) == 0 && line[name_length] == '=';
            line = strchr(line, '\n');
            line = line == NULL ? NULL : line + 1;
        }
        if (!present) {
            char entry[128];
            snprintf(entry, sizeof entry, "%s=%s\n", entries[i][0], entries[i][1]);
            if (!append_ini_entries(entry)) {
                return false;
            }
        }
    }
    return true;
}

/* Shared tables module, when linked: the master serves the named segments
 * (Rust's start_shared_memory), so rows survive reloads and worker restarts. */
void pamc_shared_cluster_prepare(unsigned workers) __attribute__((weak));

/* ---- master state ------------------------------------------------------------- */

typedef enum worker_list {
    W_FREE = 0,
    W_STAGED,   /* next generation, waiting for readiness */
    W_ACTIVE,   /* serving */
    W_WARMING,  /* replacement of a recycling worker, booting */
    W_RETIRING, /* replaced, draining (deadline) */
    W_DOOMED,   /* killed, waiting to be reaped */
    W_PENDING,  /* crash restart waiting for its backoff */
} worker_list;

typedef struct zygote {
    bool used;
    pid_t pid;
    int channel;
    uint64_t generation;
    bool application;
    bool reaped;
    int status;
    bool disconnected;
    bool booted;   /* PAMC_Z_BOOTED: it reads spawns now */
    bool fallback;
    bool boot_failed; /* PAMC_Z_BOOT_FAILED: the application's boot failed */
    int boot_status;
    bool forked_once;
    bool reply;
    bool reply_failed;
    pid_t reply_pid;
    char reply_error[240];
} zygote;

typedef struct worker {
    worker_list list;
    unsigned id;
    uint64_t generation;
    bool task;
    pid_t pid;
    zygote *zygote; /* NULL: a direct child of the master */
    bool exited;
    int status;
    int channel;
    uint64_t started_ms;
    uint64_t spawned_at_millis;
    uint64_t ready_at_millis;
    bool has_phases; /* phases: WorkerStartupPhases, sent with PAMC_W_READY */
    uint64_t phases[6];
    uint32_t failures;
    bool claimed; /* asked for its listener (PAMC_W_CLAIM) */
    bool ready;
    bool recycle;
    bool watchdog_fired;
    bool terminating;
    pid_t replaces;
    uint64_t deadline_ms;
    uint64_t retry_after_ms;
    uint64_t restart_at_ms;
} worker;

typedef struct held_listener {
    bool used;
    unsigned id;
    char address[PAMC_CLUSTER_ADDRESS_MAX];
    int fd;
    uint64_t created;
    uint64_t claimed;
} held_listener;

static start_options opts;
static pamc_boot_plan plan;
static worker *workers;
static size_t worker_capacity;
static pamc_worker_slot *slots;
static zygote zygotes[MAX_ZYGOTES];
static zygote *current_zygote;
static zygote *staged_zygote;
static held_listener *registry;
static size_t registry_capacity;
/* Addresses this pam proved free (pamc_server_probe_port) whose first
 * listener is not registered yet: the workers that claim one meanwhile bind
 * their SO_REUSEPORT listeners without a probe of their own, which a
 * sibling's listener would answer as busy. Up to registry_capacity entries. */
static char (*probed)[PAMC_CLUSTER_ADDRESS_MAX];
static size_t probed_count;
/* pamc_server_lock_port() locks of the addresses this pam probed or holds,
 * so a pam started at the same instant cannot pass its own probe before this
 * one listens. Released once no listener nor probe needs the address. Up to
 * registry_capacity entries. */
static struct {
    char address[PAMC_CLUSTER_ADDRESS_MAX];
    int fd;
} *port_locks;
static size_t port_lock_count;
/* The probe of the generation being started found its address busy: the
 * failure is PAM-E008 for that address, not a worker that exited (PAM-E004). */
static int busy_error;
static char busy_address[PAMC_CLUSTER_ADDRESS_MAX];
static uint64_t generation = 1;
static int signal_fd = -1;
static struct pollfd *poll_set;
static void **poll_owner;
static size_t poll_capacity;
static bool stop_requested;
static bool reload_requested;
static char fatal_error[512];
/* The application failed while booting: PAM-E004 points to its own error. */
static bool application_boot_failed;
/* A worker exited with status 0 before readiness and the project uses
 * symfony/runtime: its runtime ran a runner that does not listen, such as
 * SymfonyRuntime's HttpKernelRunner, which handles the CLI request and exits. */
static bool autoload_runtime_returned;
#define AUTOLOAD_RUNTIME_REMEDIATION                                                                                   \
    "serve the application with pushinbr/pam-symfony-runtime (docs/compatibility.md, Symfony): the runtime of the "   \
    "front controller has to listen in the PAM worker"

static struct {
    bool enabled;
    struct sockaddr_in address;
    char request[512];
    size_t request_length;
    int fd;
    size_t sent;
    uint64_t deadline;
    uint64_t next_tick;
} ticker = {.fd = -1};

static uint64_t now_ms(void)
{
    return pamc_cluster_monotonic_ms();
}

static void describe(int status, char *out, size_t size)
{
    pamc_cluster_describe_status(status, out, size);
}

/* ---- listener registry ------------------------------------------------------ */

/*
 * Private addresses (the task pool's, each --pool's): the master holds their
 * loopback ports for the whole life of the cluster. A port it let go of,
 * between the reservation and the bind of the first worker or while the only
 * worker of the address waits for its restart, could be bound by another
 * local user, who would then get the task token with the tasks, or the
 * pool's requests (#239). While no listener holds such a port, a bound socket
 * that does not listen does (connections are refused, as they were); the
 * first worker that claims the address gets that socket, now listening, the
 * way a restarted worker gets the listener the master kept for it.
 */
typedef struct private_address {
    char address[PAMC_CLUSTER_ADDRESS_MAX];
    int guard; /* bound, not listening; -1 while a listener holds the port */
} private_address;

static private_address private_addresses[PAMC_POOL_MAX + 1];
static size_t private_count;

static void private_add(const char *address, int fd)
{
    private_address *entry = &private_addresses[private_count++];
    snprintf(entry->address, sizeof entry->address, "%s", address);
    entry->guard = fd;
}

static private_address *private_find(const char *address)
{
    for (size_t i = 0; i < private_count; i++) {
        if (strcmp(private_addresses[i].address, address) == 0) {
            return &private_addresses[i];
        }
    }
    return NULL;
}

/* A bound socket on the port of `listener`, which is about to close. */
static int private_guard(const char *address, int listener)
{
    struct sockaddr_in bound;
    socklen_t length = sizeof bound;
    int one = 1;
    int fd = getsockname(listener, (struct sockaddr *) &bound, &length) == 0 && bound.sin_family == AF_INET
                 ? socket(AF_INET, SOCK_STREAM | SOCK_CLOEXEC, 0)
                 : -1;
    if (fd < 0 || setsockopt(fd, SOL_SOCKET, SO_REUSEPORT, &one, sizeof one) != 0
        || bind(fd, (struct sockaddr *) &bound, sizeof bound) != 0) {
        fprintf(stderr, "pam: cannot keep the private address %s while no worker serves it: %s\n", address,
                strerror(errno));
        if (fd >= 0) {
            close(fd);
        }
        return -1;
    }
    return fd;
}

static bool registry_holds(const char *address);

/* Closes the listener of `held` (the port goes with it: see registry_drop). */
static void registry_close(held_listener *held)
{
    if (held->used) {
        close(held->fd);
        held->used = false;
    }
}

/* Closes the listener of `held`; the port of a private address stays held. */
static void registry_drop(held_listener *held)
{
    if (!held->used) {
        return;
    }
    held->used = false;
    private_address *private = private_find(held->address);
    if (private != NULL && private->guard < 0 && !registry_holds(held->address)) {
        private->guard = private_guard(held->address, held->fd);
    }
    close(held->fd);
}

static held_listener *registry_find(unsigned id, const char *address)
{
    for (size_t i = 0; i < registry_capacity; i++) {
        if (registry[i].used && registry[i].id == id && strcmp(registry[i].address, address) == 0) {
            return &registry[i];
        }
    }
    return NULL;
}

static bool is_tcp_listener(int fd)
{
    int value = 0;
    socklen_t length = sizeof value;
    if (getsockopt(fd, SOL_SOCKET, SO_ACCEPTCONN, &value, &length) != 0 || value != 1) {
        return false;
    }
    length = sizeof value;
    return getsockopt(fd, SOL_SOCKET, SO_DOMAIN, &value, &length) == 0 && (value == AF_INET || value == AF_INET6);
}

static bool registry_holds(const char *address)
{
    for (size_t i = 0; i < registry_capacity; i++) {
        if (registry[i].used && strcmp(registry[i].address, address) == 0) {
            return true;
        }
    }
    return false;
}

static size_t probed_find(const char *address)
{
    for (size_t i = 0; i < probed_count; i++) {
        if (strcmp(probed[i], address) == 0) {
            return i;
        }
    }
    return SIZE_MAX;
}

static void probed_forget(const char *address)
{
    size_t i = probed_find(address);
    if (i != SIZE_MAX) {
        memmove(probed[i], probed[probed_count - 1], sizeof probed[i]);
        probed_count--;
    }
}

static bool port_lock_held(const char *address)
{
    for (size_t i = 0; i < port_lock_count; i++) {
        if (strcmp(port_locks[i].address, address) == 0) {
            return true;
        }
    }
    return false;
}

/* Keeps the lock while a listener or a probe of this pam needs the address;
 * `all` releases every lock (shutdown). */
static void port_locks_release(bool all)
{
    for (size_t i = 0; i < port_lock_count;) {
        const char *address = port_locks[i].address;
        if (!all && (registry_holds(address) || probed_find(address) != SIZE_MAX)) {
            i++;
            continue;
        }
        close(port_locks[i].fd);
        port_locks[i] = port_locks[--port_lock_count];
    }
}

/* SO_REUSEPORT lets a worker's listener join any socket of this user on the
 * port, another pam included, which then shares its traffic with this one.
 * So the first listener of an address this pam does not hold yet waits for a
 * bind without SO_REUSEPORT to prove the port free (server.c). Returns the
 * errno that makes the port unusable, or 0. */
static int probe_address(const char *address)
{
    if (registry_holds(address) || probed_find(address) != SIZE_MAX) {
        return 0;
    }
    pamc_server_config config;
    memset(&config, 0, sizeof config);
    const char *colon = strrchr(address, ':');
    if (colon == NULL || (size_t) (colon - address) >= sizeof config.host) {
        return 0;
    }
    snprintf(config.host, sizeof config.host, "%.*s", (int) (colon - address), address);
    unsigned long port = strtoul(colon + 1, NULL, 10);
    if (port == 0 || port > 65535) {
        return 0;
    }
    config.port = (uint16_t) port;
    int lock = -1;
    int error = port_lock_held(address) ? 0 : pamc_server_lock_port(&config, &lock);
    if (error == 0) {
        error = pamc_server_probe_port(&config);
    }
    if (error == 0 && probed_count < registry_capacity) {
        snprintf(probed[probed_count++], PAMC_CLUSTER_ADDRESS_MAX, "%s", address);
    }
    if (lock >= 0) {
        if (error == 0 && port_lock_count < registry_capacity) {
            snprintf(port_locks[port_lock_count].address, PAMC_CLUSTER_ADDRESS_MAX, "%s", address);
            port_locks[port_lock_count++].fd = lock;
        } else {
            close(lock);
        }
    }
    return error;
}

/* The guard of a private address that no listener holds, now listening and
 * registered as the listener of worker `w` (NULL when there is none). */
static held_listener *private_listen(const worker *w, const char *address)
{
    private_address *private = private_find(address);
    if (private == NULL || private->guard < 0) {
        return NULL;
    }
    held_listener *held = NULL;
    for (size_t i = 0; i < registry_capacity && held == NULL; i++) {
        if (!registry[i].used) {
            held = &registry[i];
        }
    }
    if (held == NULL) {
        return NULL;
    }
    if (listen(private->guard, 4096) != 0) {
        /* the worker binds a listener of its own, as before #239 */
        fprintf(stderr, "pam: cannot listen on the private address %s: %s\n", address, strerror(errno));
        close(private->guard);
        private->guard = -1;
        return NULL;
    }
    held->used = true;
    held->id = w->id;
    snprintf(held->address, sizeof held->address, "%s", address);
    held->fd = private->guard;
    held->created = w->generation;
    held->claimed = w->generation;
    private->guard = -1;
    return held;
}

static void registry_claim(worker *w, const char *address)
{
    held_listener *held = registry_find(w->id, address);
#ifdef __APPLE__
    /* Darwin's SO_REUSEPORT does not balance a port between sockets (the
     * newest one gets every connection): workers share the first listener. */
    for (size_t i = 0; held == NULL && i < registry_capacity; i++) {
        if (registry[i].used && strcmp(registry[i].address, address) == 0) {
            held = &registry[i];
        }
    }
#endif
    if (held == NULL) {
        held = private_listen(w, address);
    }
    pamc_worker_message reply = {.type = PAMC_W_CLAIM, .ok = held != NULL};
    if (held != NULL && held->claimed < w->generation) {
        held->claimed = w->generation;
    }
    int error = held == NULL ? probe_address(address) : 0;
    if (error != 0) {
        /* the worker exits; the readiness wait reports the address */
        reply.ok = PAMC_CLAIM_BUSY;
        snprintf(reply.address, sizeof reply.address, "%d", error);
        if (busy_error == 0) {
            busy_error = error;
            snprintf(busy_address, sizeof busy_address, "%s", address);
        }
    }
    pamc_cluster_send(w->channel, &reply, sizeof reply, held != NULL ? held->fd : -1);
}

static void registry_register(worker *w, const char *address, int fd)
{
    pamc_worker_message reply = {.type = PAMC_W_REGISTER, .ok = 0};
#ifdef __APPLE__
    /* workers that claimed at the same time each bound a socket: the first
     * registered stays the one listener, the others get it in the reply */
    for (size_t i = 0; fd >= 0 && i < registry_capacity; i++) {
        held_listener *shared = &registry[i];
        if (shared->used && shared->id != w->id && strcmp(shared->address, address) == 0) {
            close(fd);
            if (shared->claimed < w->generation) {
                shared->claimed = w->generation;
            }
            reply.ok = 1;
            pamc_cluster_send(w->channel, &reply, sizeof reply, shared->fd);
            return;
        }
    }
#endif
    if (fd >= 0 && is_tcp_listener(fd)) {
        held_listener *held = registry_find(w->id, address);
        if (held != NULL) {
            registry_close(held); /* the new listener holds the port */
        } else {
            for (size_t i = 0; i < registry_capacity && held == NULL; i++) {
                if (!registry[i].used) {
                    held = &registry[i];
                }
            }
        }
        if (held != NULL) {
            probed_forget(address);
            private_address *private = private_find(address);
            if (private != NULL && private->guard >= 0) {
                close(private->guard);
                private->guard = -1;
            }
            held->used = true;
            held->id = w->id;
            snprintf(held->address, sizeof held->address, "%s", address);
            held->fd = fd;
            held->created = w->generation;
            held->claimed = w->generation;
            fd = -1;
            reply.ok = 1;
        }
    }
    if (fd >= 0) {
        close(fd);
    }
    pamc_cluster_send(w->channel, &reply, sizeof reply, -1);
}

/* Generation `active` serves: listeners none of its workers claimed close. */
static void registry_activate(uint64_t active)
{
    for (size_t i = 0; i < registry_capacity; i++) {
        if (registry[i].used && registry[i].claimed < active) {
            registry_drop(&registry[i]);
        }
    }
    port_locks_release(false);
}

/* Generation `failed` never served: listeners only it created close. */
static void registry_discard(uint64_t failed)
{
    for (size_t i = 0; i < registry_capacity; i++) {
        if (registry[i].used && registry[i].created == failed) {
            registry_drop(&registry[i]);
        }
    }
    port_locks_release(false);
}

/* Worker `id` is not restarted at once: the kernel stops queuing on its listener. */
static void registry_release(unsigned id, bool task)
{
#ifdef __APPLE__
    /* the listener is shared (registry_claim): a live sibling keeps serving it */
    for (size_t i = 0; i < worker_capacity; i++) {
        const worker *sibling = &workers[i];
        if (sibling->list == W_ACTIVE && sibling->id != id && sibling->task == task && sibling->pid > 0
            && !sibling->exited) {
            for (size_t j = 0; j < registry_capacity; j++) {
                if (registry[j].used && registry[j].id == id) {
                    registry[j].id = sibling->id;
                }
            }
            return;
        }
    }
#else
    (void) task;
#endif
    for (size_t i = 0; i < registry_capacity; i++) {
        if (registry[i].used && registry[i].id == id) {
            registry_drop(&registry[i]);
        }
    }
}

static void registry_clear(void)
{
    for (size_t i = 0; i < registry_capacity; i++) {
        registry_close(&registry[i]);
    }
    for (size_t i = 0; i < private_count; i++) {
        if (private_addresses[i].guard >= 0) {
            close(private_addresses[i].guard);
            private_addresses[i].guard = -1;
        }
    }
}

/* In a child of the master: the master's listeners and guards are not the
 * child's. A worker gets its listener through PAMC_W_CLAIM; a copy left in a
 * zygote or a worker would keep a port the master dropped open (and queuing). */
static void registry_close_inherited(void)
{
    for (size_t i = 0; i < registry_capacity; i++) {
        if (registry[i].used) {
            close(registry[i].fd);
        }
    }
    for (size_t i = 0; i < private_count; i++) {
        if (private_addresses[i].guard >= 0) {
            close(private_addresses[i].guard);
        }
    }
    port_locks_release(true);
}

/* ---- events ------------------------------------------------------------------ */

static void worker_free(worker *w)
{
    if (w->channel >= 0) {
        close(w->channel);
    }
    memset(w, 0, sizeof *w);
    w->channel = -1;
    w->list = W_FREE;
}

static void zygote_close_channel(zygote *z)
{
    if (z->channel >= 0) {
#ifdef __APPLE__
        /* the channel is a datagram pair there (compat.h): closing it wakes
         * nobody, an empty message reads as the end of the channel */
        (void) send(z->channel, "", 0, MSG_DONTWAIT);
#endif
        close(z->channel);
        z->channel = -1;
    }
    z->disconnected = true;
}

static void zygote_read(zygote *z)
{
    bool reset = false;
    while (z->channel >= 0) {
        pamc_zygote_message message;
        int fd = -1;
        ssize_t got = pamc_cluster_receive(z->channel, &message, sizeof message, &fd, MSG_DONTWAIT);
        if (fd >= 0) {
            close(fd);
        }
        if (got < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return;
        }
        if (got < 0 && errno == ECONNRESET && !reset) {
            /* The zygote exited with a command of ours unread (a signal
             * sent as it died). Linux reports that once, before the messages
             * it sent last: read them, its exit events first. */
            reset = true;
            continue;
        }
        if (got <= 0) {
            zygote_close_channel(z);
            return;
        }
        if (got != (ssize_t) sizeof message) {
            continue;
        }
        message.text[sizeof message.text - 1] = '\0';
        switch (message.type) {
        case PAMC_Z_BOOTED:
            z->booted = true;
            break;
        case PAMC_Z_FALLBACK:
            z->fallback = true;
            break;
        case PAMC_Z_BOOT_FAILED:
            z->boot_failed = true;
            z->boot_status = message.value;
            break;
        case PAMC_Z_SPAWNED:
            z->reply = true;
            z->reply_failed = false;
            z->reply_pid = message.pid;
            break;
        case PAMC_Z_FAILED:
            z->reply = true;
            z->reply_failed = true;
            snprintf(z->reply_error, sizeof z->reply_error, "%s", message.text);
            break;
        case PAMC_Z_EXITED:
            for (size_t i = 0; i < worker_capacity; i++) {
                worker *w = &workers[i];
                if (w->list != W_FREE && w->zygote == z && w->pid == message.pid && !w->exited) {
                    w->exited = true;
                    w->status = message.value;
                    break;
                }
            }
            break;
        default:
            break;
        }
    }
}

static void reap_children(void)
{
    for (;;) {
        int status = 0;
        pid_t pid = waitpid(-1, &status, WNOHANG);
        if (pid <= 0) {
            return;
        }
        for (size_t i = 0; i < MAX_ZYGOTES; i++) {
            zygote *z = &zygotes[i];
            if (!z->used || z->pid != pid || z->reaped) {
                continue;
            }
            zygote_read(z); /* exit events it sent before dying */
            z->reaped = true;
            z->status = status;
            zygote_close_channel(z);
            /* PR_SET_PDEATHSIG already killed the workers of a dead zygote. */
            for (size_t j = 0; j < worker_capacity; j++) {
                worker *w = &workers[j];
                if (w->list != W_FREE && w->zygote == z && w->pid > 0 && !w->exited) {
                    w->exited = true;
                    w->status = SIGKILL;
                }
            }
        }
        for (size_t i = 0; i < worker_capacity; i++) {
            worker *w = &workers[i];
            if (w->list != W_FREE && w->zygote == NULL && w->pid == pid && !w->exited) {
                w->exited = true;
                w->status = status;
            }
        }
    }
}

static void worker_read(worker *w)
{
    while (w->channel >= 0) {
        pamc_worker_message message;
        int fd = -1;
        ssize_t got = pamc_cluster_receive(w->channel, &message, sizeof message, &fd, MSG_DONTWAIT);
        if (got < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            return;
        }
        if (got <= 0) {
            if (fd >= 0) {
                close(fd);
            }
            close(w->channel);
            w->channel = -1;
            return;
        }
        if (got != (ssize_t) sizeof message) {
            if (fd >= 0) {
                close(fd);
            }
            continue;
        }
        message.address[sizeof message.address - 1] = '\0';
        switch (message.type) {
        case PAMC_W_CLAIM:
            w->claimed = true;
            registry_claim(w, message.address);
            break;
        case PAMC_W_REGISTER:
            registry_register(w, message.address, fd);
            fd = -1;
            break;
        case PAMC_W_READY:
            w->ready = true;
            w->ready_at_millis = pamc_cluster_epoch_ms();
            {
                unsigned long long p[6];
                w->has_phases = sscanf(message.address, "%llu %llu %llu %llu %llu %llu", &p[0], &p[1], &p[2], &p[3],
                                       &p[4], &p[5]) == 6;
                for (size_t i = 0; w->has_phases && i < 6; i++) {
                    w->phases[i] = p[i];
                }
            }
            break;
        case PAMC_W_RECYCLE:
            w->recycle = true;
            break;
        default:
            break;
        }
        if (fd >= 0) {
            close(fd);
        }
    }
}

/* ---- task pool ticker ------------------------------------------------------------ */

static void ticker_close(void)
{
    if (ticker.fd >= 0) {
        close(ticker.fd);
        ticker.fd = -1;
    }
}

/* One tick per second to the task pool, never two at once. */
static void ticker_tick(void)
{
    if (ticker.fd >= 0) {
        if (now_ms() < ticker.deadline) {
            return;
        }
        ticker_close();
    }
    int fd = socket(AF_INET, SOCK_STREAM | SOCK_NONBLOCK | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return;
    }
    if (connect(fd, (struct sockaddr *) &ticker.address, sizeof ticker.address) != 0 && errno != EINPROGRESS) {
        close(fd);
        return;
    }
    ticker.fd = fd;
    ticker.sent = 0;
    ticker.deadline = now_ms() + TICK_TIMEOUT_MS;
}

static void ticker_progress(short revents)
{
    if (ticker.sent < ticker.request_length) {
        if ((revents & (POLLERR | POLLHUP)) != 0) {
            ticker_close();
            return;
        }
        ssize_t sent = send(ticker.fd, ticker.request + ticker.sent, ticker.request_length - ticker.sent, MSG_NOSIGNAL);
        if (sent < 0) {
            if (errno != EAGAIN && errno != EINTR) {
                ticker_close();
            }
            return;
        }
        ticker.sent += (size_t) sent;
        return;
    }
    char discard[4096];
    for (;;) {
        ssize_t got = recv(ticker.fd, discard, sizeof discard, 0);
        if (got > 0) {
            continue;
        }
        if (got < 0 && (errno == EAGAIN || errno == EINTR)) {
            return;
        }
        ticker_close(); /* the task worker answered and closed */
        return;
    }
}

static bool random_hex(char *out, size_t bytes)
{
    unsigned char buffer[64];
    int fd = open("/dev/urandom", O_RDONLY | O_CLOEXEC);
    if (fd < 0 || bytes > sizeof buffer || read(fd, buffer, bytes) != (ssize_t) bytes) {
        if (fd >= 0) {
            close(fd);
        }
        return false;
    }
    close(fd);
    for (size_t i = 0; i < bytes; i++) {
        snprintf(out + i * 2, 3, "%02x", buffer[i]);
    }
    return true;
}

/* Reserves the task pool's private address and token (prepare_task_pool). */
static bool prepare_task_pool(char *error, size_t size)
{
    struct sockaddr_in address;
    int fd = pamc_private_address_reserve(&address);
    if (fd < 0) {
        snprintf(error, size, "cannot reserve the task worker address: %s", strerror(errno));
        return false;
    }
    char token[129];
    if (!random_hex(token, 32)) {
        snprintf(error, size, "cannot read system randomness: %s", strerror(errno));
        close(fd);
        return false;
    }
    char text[64];
    snprintf(text, sizeof text, "127.0.0.1:%u", ntohs(address.sin_port));
    private_add(text, fd);
    setenv("PAM_TASK_ADDRESS", text, 1);
    setenv("PAM_TASK_TOKEN", token, 1);
    ticker.enabled = true;
    ticker.address = address;
    ticker.request_length = (size_t) snprintf(ticker.request, sizeof ticker.request,
                                              "POST / HTTP/1.1\r\nhost: pam-task-workers\r\nx-pam-task: tick\r\n"
                                              "x-pam-task-token: %s\r\ncontent-type: application/octet-stream\r\n"
                                              "content-length: 0\r\nconnection: close\r\n\r\n",
                                              token);
    ticker.next_tick = now_ms() + TICK_INTERVAL_MS;
    return true;
}

/* ---- pump: every wait of the master goes through here ------------------------------ */

static void pump(uint64_t timeout_ms)
{
    size_t count = 0;
    poll_set[count] = (struct pollfd){.fd = signal_fd, .events = POLLIN};
    poll_owner[count++] = NULL;
    for (size_t i = 0; i < MAX_ZYGOTES; i++) {
        if (zygotes[i].used && zygotes[i].channel >= 0) {
            poll_set[count] = (struct pollfd){.fd = zygotes[i].channel, .events = POLLIN};
            poll_owner[count++] = &zygotes[i];
        }
    }
    for (size_t i = 0; i < worker_capacity; i++) {
        if (workers[i].list != W_FREE && workers[i].channel >= 0) {
            poll_set[count] = (struct pollfd){.fd = workers[i].channel, .events = POLLIN};
            poll_owner[count++] = &workers[i];
        }
    }
    if (ticker.fd >= 0) {
        short events = ticker.sent < ticker.request_length ? POLLOUT : POLLIN;
        poll_set[count] = (struct pollfd){.fd = ticker.fd, .events = events};
        poll_owner[count++] = &ticker;
    }
    int ready = poll(poll_set, (nfds_t) count, (int) (timeout_ms > 60000 ? 60000 : timeout_ms));
    if (ready <= 0) {
        return;
    }
    if (poll_set[0].revents != 0) {
        struct signalfd_siginfo info[16];
        ssize_t got;
        while ((got = read(signal_fd, info, sizeof info)) > 0) {
            for (size_t i = 0; i < (size_t) got / sizeof info[0]; i++) {
                switch (info[i].ssi_signo) {
                case SIGCHLD:
                    break;
                case SIGHUP:
                    reload_requested = true;
                    break;
                default:
                    stop_requested = true;
                    break;
                }
            }
        }
        reap_children();
    }
    for (size_t i = 1; i < count; i++) {
        if (poll_set[i].revents == 0) {
            continue;
        }
        void *owner = poll_owner[i];
        if (owner == (void *) &ticker) {
            if (ticker.fd == poll_set[i].fd) {
                ticker_progress(poll_set[i].revents);
            }
        } else if ((char *) owner >= (char *) zygotes && (char *) owner < (char *) (zygotes + MAX_ZYGOTES)) {
            zygote *z = owner;
            if (z->channel == poll_set[i].fd) {
                zygote_read(z);
            }
        } else {
            worker *w = owner;
            if (w->channel == poll_set[i].fd) {
                worker_read(w);
            }
        }
    }
}

/* ---- zygotes and workers ------------------------------------------------------------ */

static bool zygote_alive(const zygote *z)
{
    return z != NULL && !z->reaped && !z->disconnected && !z->fallback;
}

static zygote *zygote_start(uint64_t for_generation, bool application, char *error, size_t size)
{
    zygote *z = NULL;
    for (size_t i = 0; i < MAX_ZYGOTES && z == NULL; i++) {
        if (!zygotes[i].used) {
            z = &zygotes[i];
        }
    }
    if (z == NULL) {
        snprintf(error, size, "cannot start the PHP zygote: too many zygotes");
        return NULL;
    }
    int pair[2];
    if (socketpair(AF_UNIX, SOCK_SEQPACKET | SOCK_CLOEXEC, 0, pair) != 0) {
        snprintf(error, size, "cannot start the PHP zygote: %s", strerror(errno));
        return NULL;
    }
    fflush(NULL);
    pid_t pid = fork();
    if (pid < 0) {
        snprintf(error, size, "cannot start the PHP zygote: %s", strerror(errno));
        close(pair[0]);
        close(pair[1]);
        return NULL;
    }
    if (pid == 0) {
        registry_close_inherited();
        pamc_boot_plan child_plan = plan;
        child_plan.application = application;
        pamc_zygote_main(&child_plan, pair[1], for_generation);
    }
    close(pair[1]);
    fcntl(pair[0], F_SETFL, fcntl(pair[0], F_GETFL) | O_NONBLOCK);
    memset(z, 0, sizeof *z);
    z->used = true;
    z->pid = pid;
    z->channel = pair[0];
    z->generation = for_generation;
    z->application = application;
    return z;
}

static void zygote_failure(const zygote *z, char *error, size_t size)
{
    if (z->reaped) {
        char status[64];
        describe(z->status, status, sizeof status);
        snprintf(error, size, "the PHP zygote exited with %s", status);
    } else {
        snprintf(error, size, "the PHP zygote closed its channel");
    }
}

/*
 * Waits until the zygote booted (PAMC_Z_BOOTED) or fell back (PAMC_Z_FALLBACK).
 * When the application's own boot failed (PAMC_Z_BOOT_FAILED), fails once with
 * that, instead of the zygote's exit a moment later.
 *
 * No spawn is sent before: a post-boot zygote that falls back exits without
 * reading its channel, and the worker channel of a spawn queued there dies in
 * flight. On Darwin the kernel's descriptor garbage collector, run by that
 * exit, could then also sweep the channel in flight to the next zygote: its
 * worker read end-of-file where the master's reply to its listener claim was
 * (#121, "cannot adopt the listener (reply: Protocol error)").
 */
static bool zygote_wait_boot(zygote *z, char *error, size_t size)
{
    uint64_t deadline = now_ms() + (opts.startup_timeout_ms > SPAWN_TIMEOUT_MS ? opts.startup_timeout_ms : SPAWN_TIMEOUT_MS);
    while (!z->booted && !z->fallback && !z->boot_failed) {
        if (z->reaped || z->disconnected) {
            zygote_failure(z, error, size);
            return false;
        }
        if (stop_requested) {
            snprintf(error, size, "stopped before the PHP zygote booted");
            return false;
        }
        uint64_t now = now_ms();
        if (now >= deadline) {
            snprintf(error, size, "the PHP zygote did not boot in time");
            return false;
        }
        pump(deadline - now < 100 ? deadline - now : 100);
    }
    if (z->boot_failed) {
        snprintf(error, size, "the application failed while booting (exit status %d); see the error above",
                 z->boot_status);
        application_boot_failed = true;
        return false;
    }
    return true;
}

/* Forks one worker from `*slot`'s zygote (synchronous, like Zygote::fork_worker).
 * A zygote that fell back is replaced by an engine zygote of the same generation. */
static bool spawn_from_zygote(zygote **slot, worker *w, const pamc_worker_spec *spec, char *error, size_t size)
{
    for (int attempt = 0; attempt < 3; attempt++) {
        zygote *z = *slot;
        if (!zygote_wait_boot(z, error, size)) {
            return false;
        }
        if (z->fallback) {
            zygote *engine = zygote_start(z->generation, false, error, size);
            if (engine == NULL) {
                return false;
            }
            if (current_zygote == z) {
                current_zygote = engine;
            }
            if (staged_zygote == z) {
                staged_zygote = engine;
            }
            *slot = engine;
            continue;
        }
        if (z->reaped || z->disconnected) {
            zygote_failure(z, error, size);
            return false;
        }
        int pair[2];
        if (socketpair(AF_UNIX, SOCK_SEQPACKET | SOCK_CLOEXEC, 0, pair) != 0) {
            snprintf(error, size, "%s", strerror(errno));
            return false;
        }
        pamc_zygote_message message;
        memset(&message, 0, sizeof message);
        message.type = PAMC_Z_SPAWN;
        message.spec = *spec;
        z->reply = false;
        if (pamc_cluster_send(z->channel, &message, sizeof message, pair[1]) != 0) {
            snprintf(error, size, "the PHP zygote is unavailable: %s", strerror(errno));
            close(pair[0]);
            close(pair[1]);
            return false;
        }
        close(pair[1]);
        uint64_t wait = z->forked_once ? SPAWN_TIMEOUT_MS
                                       : (opts.startup_timeout_ms > SPAWN_TIMEOUT_MS ? opts.startup_timeout_ms : SPAWN_TIMEOUT_MS);
        uint64_t deadline = now_ms() + wait;
        for (;;) {
            if (z->reply) {
                if (z->reply_failed) {
                    snprintf(error, size, "%s", z->reply_error);
                    close(pair[0]);
                    return false;
                }
                z->forked_once = true;
                w->pid = z->reply_pid;
                w->zygote = z;
                w->channel = pair[0];
                fcntl(pair[0], F_SETFL, fcntl(pair[0], F_GETFL) | O_NONBLOCK);
                return true;
            }
            if (z->reaped || z->disconnected) {
                zygote_failure(z, error, size);
                close(pair[0]);
                return false;
            }
            uint64_t now = now_ms();
            if (now >= deadline) {
                snprintf(error, size, "the PHP zygote did not fork a worker in time");
                close(pair[0]);
                return false;
            }
            pump(deadline - now < 100 ? deadline - now : 100);
        }
    }
    snprintf(error, size, "the PHP zygote fell back repeatedly");
    return false;
}

/* A worker forked straight from the master (prefork disabled or its zygote died). */
static bool spawn_direct(worker *w, const pamc_worker_spec *spec, char *error, size_t size)
{
    int pair[2];
    if (socketpair(AF_UNIX, SOCK_SEQPACKET | SOCK_CLOEXEC, 0, pair) != 0) {
        snprintf(error, size, "%s", strerror(errno));
        return false;
    }
    fflush(NULL);
    pid_t pid = fork();
    if (pid < 0) {
        snprintf(error, size, "%s", strerror(errno));
        close(pair[0]);
        close(pair[1]);
        return false;
    }
    if (pid == 0) {
        registry_close_inherited();
        pamc_direct_worker_main(&plan, spec, pair[1]);
    }
    close(pair[1]);
    fcntl(pair[0], F_SETFL, fcntl(pair[0], F_GETFL) | O_NONBLOCK);
    w->pid = pid;
    w->zygote = NULL;
    w->channel = pair[0];
    return true;
}

/* Lowers --max-requests by up to 25% per worker so balanced workers do not
 * all recycle at the same moment (staggered_max_requests). */
static uint64_t staggered_max_requests(unsigned id)
{
    return pamc_cluster_stagger_requests(opts.max_requests, id, opts.workers);
}

static zygote **zygote_slot_for(uint64_t for_generation)
{
    return for_generation == generation ? &current_zygote : &staged_zygote;
}

static worker *launch_worker(unsigned id, uint64_t for_generation, uint32_t failures, bool task, worker_list list,
                             char *error, size_t size)
{
    worker *w = NULL;
    size_t index = 0;
    for (; index < worker_capacity; index++) {
        if (workers[index].list == W_FREE) {
            w = &workers[index];
            break;
        }
    }
    if (w == NULL) {
        snprintf(error, size, "cannot start worker %u: too many worker processes", id);
        return NULL;
    }
    memset(w, 0, sizeof *w);
    w->channel = -1;
    atomic_store(&slots[index].heartbeat_ms, 0);
    atomic_store(&slots[index].timeout_ms, 0);
    pamc_control_reset_slot(index);
    atomic_store(&slots[index].accepting, 0);
    atomic_store(&slots[index].pid, 0);
    pamc_worker_spec spec;
    memset(&spec, 0, sizeof spec); /* padding travels over the channel */
    spec.id = id;
    spec.slot = (uint32_t) index;
    spec.generation = for_generation;
    spec.max_requests = staggered_max_requests(id);
    spec.spawned_at_millis = pamc_cluster_epoch_ms();
    spec.task = task;
    char reason[400];
    zygote **slot = zygote_slot_for(for_generation);
    bool spawned = zygote_alive(*slot) ? spawn_from_zygote(slot, w, &spec, reason, sizeof reason)
                                       : spawn_direct(w, &spec, reason, sizeof reason);
    if (!spawned) {
        worker_free(w);
        snprintf(error, size, "cannot start worker %u: %s", id, reason);
        return NULL;
    }
    w->list = list;
    w->id = id;
    w->generation = for_generation;
    w->task = task;
    w->failures = failures;
    w->started_ms = now_ms();
    w->spawned_at_millis = spec.spawned_at_millis;
    return w;
}

static void signal_worker(worker *w, int number)
{
    if (w->exited || w->pid <= 0) {
        return;
    }
    if (w->zygote == NULL) {
        kill(w->pid, number); /* an unreaped child of this process */
        return;
    }
    zygote *z = w->zygote;
    if (z->reaped || z->channel < 0) {
        return;
    }
    /* Only the zygote knows whether the PID is still unreaped. */
    pamc_zygote_message message;
    memset(&message, 0, sizeof message);
    message.type = PAMC_Z_SIGNAL;
    message.pid = w->pid;
    message.value = number;
    if (pamc_cluster_send(z->channel, &message, sizeof message, -1) != 0) {
        fprintf(stderr, "pam: cannot signal worker %d: the PHP zygote is unavailable: %s\n", (int) w->pid, strerror(errno));
    }
}

/* Closes the channel of zygotes no worker needs; frees reaped ones. */
static void collect_zygotes(void)
{
    for (size_t i = 0; i < MAX_ZYGOTES; i++) {
        zygote *z = &zygotes[i];
        if (!z->used) {
            continue;
        }
        bool referenced = z == current_zygote || z == staged_zygote;
        for (size_t j = 0; j < worker_capacity && !referenced; j++) {
            referenced = workers[j].list != W_FREE && workers[j].zygote == z && !workers[j].exited;
        }
        if (referenced) {
            continue;
        }
        zygote_close_channel(z); /* EOF: the zygote exits */
        if (z->reaped) {
            for (size_t j = 0; j < worker_capacity; j++) {
                if (workers[j].zygote == z) {
                    workers[j].zygote = NULL;
                    workers[j].pid = 0; /* reaped by the dead zygote: never signal it */
                }
            }
            memset(z, 0, sizeof *z);
            z->channel = -1;
        }
    }
}

/* SIGTERM to every marked worker, wait up to --graceful-timeout, then SIGKILL. */
static void terminate_marked(void)
{
    for (size_t i = 0; i < worker_capacity; i++) {
        worker *w = &workers[i];
        if (w->list == W_FREE || !w->terminating) {
            continue;
        }
        if (w->list == W_PENDING) {
            worker_free(w);
            continue;
        }
        signal_worker(w, SIGTERM);
    }
    uint64_t deadline = now_ms() + opts.graceful_timeout_ms;
    bool killed = false;
    for (;;) {
        bool running = false;
        for (size_t i = 0; i < worker_capacity; i++) {
            worker *w = &workers[i];
            if (w->list != W_FREE && w->terminating && !w->exited && w->pid > 0) {
                running = true;
            }
        }
        uint64_t now = now_ms();
        if (!running || (killed && now >= deadline)) {
            break;
        }
        if (!killed && now >= deadline) {
            for (size_t i = 0; i < worker_capacity; i++) {
                worker *w = &workers[i];
                if (w->list != W_FREE && w->terminating && !w->exited) {
                    signal_worker(w, SIGKILL);
                }
            }
            killed = true;
            deadline = now + 5000;
        }
        pump(50);
    }
    for (size_t i = 0; i < worker_capacity; i++) {
        if (workers[i].list != W_FREE && workers[i].terminating) {
            worker_free(&workers[i]);
        }
    }
    collect_zygotes();
}

static void mark_lists(worker_list a, worker_list b)
{
    for (size_t i = 0; i < worker_capacity; i++) {
        if (workers[i].list != W_FREE && (workers[i].list == a || workers[i].list == b)) {
            workers[i].terminating = true;
        }
    }
}

/* Spawns every worker of `for_generation` into W_STAGED. */
static bool spawn_generation(uint64_t for_generation, char *error, size_t size)
{
    probed_count = 0;
    busy_error = 0;
    zygote **slot = zygote_slot_for(for_generation);
    *slot = NULL;
    const char *prefork = getenv("PAM_PREFORK");
    if (opts.workers + opts.task_workers >= 2 && !(prefork != NULL && strcmp(prefork, "0") == 0)) {
        *slot = zygote_start(for_generation, plan.application, error, size);
        if (*slot == NULL) {
            return false;
        }
    }
    unsigned id = 0;
    for (unsigned i = 0; i < opts.workers + opts.task_workers; i++) {
        id++;
        if (launch_worker(id, for_generation, 0, i >= opts.workers, W_STAGED, error, size) == NULL) {
            return false;
        }
    }
    return true;
}

/* A worker that read end-of-file on its channel while it claimed its listener
 * (prefork.c: PAMC_EX_TEMPFAIL): its application booted, the channel broke. */
static bool lost_its_channel(const worker *w)
{
    return w->claimed && !w->ready && WIFEXITED(w->status) && WEXITSTATUS(w->status) == PAMC_EX_TEMPFAIL;
}

/* Workers of one generation started again after losing their channel. */
#define CHANNEL_RESTARTS 2u

static bool wait_generation_ready(char *error, size_t size)
{
    uint64_t deadline = now_ms() + opts.startup_timeout_ms;
    unsigned restarts = 0;
    for (;;) {
        size_t total = 0, ready = 0;
        bool restarted = false;
        for (size_t i = 0; i < worker_capacity && !restarted; i++) {
            worker *w = &workers[i];
            if (w->list != W_STAGED) {
                continue;
            }
            total++;
            if (w->exited && lost_its_channel(w) && restarts < CHANNEL_RESTARTS) {
                unsigned id = w->id;
                uint64_t for_generation = w->generation;
                bool task = w->task;
                fprintf(stderr, "pam: worker %u generation %llu lost its channel to the master before readiness; "
                                "starting it again\n",
                        id, (unsigned long long) for_generation);
                worker_free(w);
                restarts++;
                if (launch_worker(id, for_generation, 0, task, W_STAGED, error, size) == NULL) {
                    return false;
                }
                restarted = true;
                continue;
            }
            if (w->exited) {
                if (busy_error != 0) {
                    /* the format of PAM-E008 (pamc_server_fail_listen) */
                    snprintf(error, size, "cannot listen on %s: %s (os error %d)", busy_address, strerror(busy_error),
                             busy_error);
                    return false;
                }
                char status[64];
                describe(w->status, status, sizeof status);
                bool php_failed = WIFEXITED(w->status) && WEXITSTATUS(w->status) == PAMC_PHP_FAILURE_STATUS;
                bool runtime_returned = WIFEXITED(w->status) && WEXITSTATUS(w->status) == 0
                                        && pamc_project_has_autoload_runtime(opts.script);
                snprintf(error, size, "worker %u generation %llu exited before readiness with %s%s", w->id,
                         (unsigned long long) w->generation, status,
                         php_failed         ? "; the application failed while booting, see the error above"
                         : runtime_returned ? "; the project has vendor/autoload_runtime.php: the symfony/runtime "
                                              "runner of the front controller returned without listening"
                                            : "");
                application_boot_failed = application_boot_failed || php_failed;
                autoload_runtime_returned = autoload_runtime_returned || runtime_returned;
                return false;
            }
            ready += w->ready ? 1 : 0;
        }
        if (restarted) {
            continue;
        }
        if (ready == total) {
            return true;
        }
        if (stop_requested) {
            snprintf(error, size, "stopped before the generation became ready");
            return false;
        }
        uint64_t now = now_ms();
        if (now >= deadline) {
            snprintf(error, size, "only %zu/%zu workers became ready before %llu ms", ready, total,
                     (unsigned long long) opts.startup_timeout_ms);
            return false;
        }
        pump(deadline - now < 100 ? deadline - now : 100);
    }
}

static void promote_staged(void)
{
    for (size_t i = 0; i < worker_capacity; i++) {
        if (workers[i].list == W_STAGED) {
            workers[i].list = W_ACTIVE;
        }
    }
}

/* SIGHUP: make-before-break generation switch. */
static void reload(void)
{
    uint64_t next = generation + 1;
    char error[600];
    bool ok = spawn_generation(next, error, sizeof error) && wait_generation_ready(error, sizeof error);
    if (ok) {
        generation = next;
        mark_lists(W_ACTIVE, W_WARMING);
        mark_lists(W_RETIRING, W_DOOMED);
        mark_lists(W_PENDING, W_PENDING);
        current_zygote = staged_zygote; /* the staged slot was the generation's */
        staged_zygote = NULL;
        terminate_marked();
        promote_staged();
        registry_activate(generation);
        fprintf(stderr, "Pam master activated worker generation %llu\n", (unsigned long long) generation);
        return;
    }
    if (!stop_requested) {
        fprintf(stderr, "pam: generation %llu failed readiness; keeping generation %llu: %s\n", (unsigned long long) next,
                (unsigned long long) generation, error);
    }
    mark_lists(W_STAGED, W_STAGED);
    staged_zygote = NULL;
    terminate_marked();
    registry_discard(next);
}

static uint32_t restart_failures(bool clean_exit, uint64_t uptime_ms, uint32_t previous)
{
    if (clean_exit) {
        return 0;
    }
    if (uptime_ms >= 60000) {
        return 1;
    }
    return previous == UINT32_MAX ? previous : previous + 1;
}

static worker *find_active(pid_t pid)
{
    for (size_t i = 0; i < worker_capacity; i++) {
        if (workers[i].list == W_ACTIVE && workers[i].pid == pid && pid > 0) {
            return &workers[i];
        }
    }
    return NULL;
}

static bool warming_for(pid_t pid)
{
    for (size_t i = 0; i < worker_capacity; i++) {
        if (workers[i].list == W_WARMING && workers[i].replaces == pid) {
            return true;
        }
    }
    return false;
}

/* Make-before-break in the admin snapshot too: a ready replacement takes over
 * only once its control plane record says Ready (the worker publishes it about
 * 10 ms after it reports ready on its channel). Promoting it earlier retired the
 * old worker before the new one was counted, and a snapshot taken in between
 * listed neither: /ready answered 503 until the next 100 ms publish. A replacement whose record never comes takes over after
 * REPLACEMENT_RECORD_WAIT_MS, as before. */
#define REPLACEMENT_RECORD_WAIT_MS 1000u

static bool replacement_published(const worker *r, size_t index)
{
    return pamc_control_slot_published(index)
           || pamc_cluster_epoch_ms() - r->ready_at_millis >= REPLACEMENT_RECORD_WAIT_MS;
}

/*
 * How long the main loop may wait for an event (a signal, SIGCHLD, a worker
 * or zygote message, the ticker socket) before the next supervise() pass.
 * While a worker boots, recycles, retires or restarts, and while the admin
 * plane's health snapshot is refreshed, supervise() runs every 100 ms as in
 * cluster.rs. Otherwise the only deadlines are the ticker's next tick and the
 * watchdog of each worker: a busy one (heartbeat > 0) is due at heartbeat +
 * its hard deadline, and an idle one (heartbeat 0) can be due no sooner than
 * a hard deadline from now, so an idle cluster wakes the master about once
 * per request timeout instead of 10 times a second.
 */
static uint64_t supervision_wait(void)
{
    if (pamc_control_admin_address() != NULL) {
        return 100;
    }
    for (size_t i = 0; i < MAX_ZYGOTES; i++) {
        if (zygotes[i].used && &zygotes[i] != current_zygote && &zygotes[i] != staged_zygote) {
            return 100; /* an old zygote still to collect */
        }
    }
    uint64_t now = now_ms();
    uint64_t due = UINT64_MAX;
    if (ticker.enabled) {
        due = ticker.next_tick;
    }
    for (size_t i = 0; i < worker_capacity; i++) {
        const worker *w = &workers[i];
        if (w->list == W_FREE) {
            continue;
        }
        if (w->list != W_ACTIVE || w->exited || !w->ready || w->recycle || w->watchdog_fired) {
            return 100;
        }
        uint64_t heartbeat = atomic_load_explicit(&slots[i].heartbeat_ms, memory_order_relaxed);
        uint64_t timeout = atomic_load_explicit(&slots[i].timeout_ms, memory_order_relaxed);
        if (timeout == 0) {
            continue;
        }
        uint64_t at = (heartbeat > 0 ? heartbeat : now) + timeout + opts.watchdog_grace_ms + WORKER_SELF_TIMEOUT_ALLOWANCE_MS;
        if (at < due) {
            due = at;
        }
    }
    return due == UINT64_MAX ? 60000 : due > now ? due - now : 0;
}

/* The supervision pass (the 100 ms `checks` branch of cluster.rs). */
static bool supervise(void)
{
    uint64_t now = now_ms();
    if (ticker.enabled && now >= ticker.next_tick) {
        ticker.next_tick += TICK_INTERVAL_MS;
        if (ticker.next_tick <= now) {
            ticker.next_tick = now + TICK_INTERVAL_MS;
        }
        ticker_tick();
    }
    char error[600];
    for (size_t i = 0; i < worker_capacity; i++) {
        worker *w = &workers[i];
        if (w->list != W_ACTIVE) {
            continue;
        }
        uint64_t heartbeat = atomic_load_explicit(&slots[i].heartbeat_ms, memory_order_relaxed);
        uint64_t timeout = atomic_load_explicit(&slots[i].timeout_ms, memory_order_relaxed);
        if (!w->exited && w->ready && !w->recycle && !w->watchdog_fired && heartbeat > 0 && timeout > 0
            && now >= heartbeat + timeout + opts.watchdog_grace_ms + WORKER_SELF_TIMEOUT_ALLOWANCE_MS) {
            /* Make-before-break, as for --max-requests: the replacement takes
             * this worker's listener and the connections waiting in it, then
             * retires it (SIGTERM, SIGKILL after --graceful-timeout). Killing
             * it at once released the listener for the crash backoff, and the
             * kernel reset every connection waiting there. */
            fprintf(stderr, "pam: worker %u generation %llu exceeded the hard request deadline; replacing it\n", w->id,
                    (unsigned long long) w->generation);
            w->watchdog_fired = true;
            w->recycle = true;
            w->deadline_ms = now + opts.graceful_timeout_ms;
            /* Its siblings, the replacement first, stop handing it
             * connections: its loop is stuck in PHP and would never serve
             * them (the worker's own watchdog says so too). */
            atomic_store_explicit(&slots[i].accepting, 0, memory_order_release);
        }
        if (w->watchdog_fired && !w->exited && now >= w->deadline_ms && !warming_for(w->pid)) {
            /* No replacement got ready in time: the old way, a crash restart. */
            fprintf(stderr, "pam: worker %u generation %llu is still stuck and has no replacement; killing it\n", w->id,
                    (unsigned long long) w->generation);
            signal_worker(w, SIGKILL);
            w->deadline_ms = UINT64_MAX;
        }
        if (w->exited) {
            char status[64];
            describe(w->status, status, sizeof status);
            if (warming_for(w->pid)) {
                fprintf(stderr, "pam: worker %u generation %llu exited with %s while its replacement boots\n", w->id,
                        (unsigned long long) w->generation, status);
                worker_free(w);
                continue;
            }
            fprintf(stderr, "pam: worker %u generation %llu exited with %s; restarting\n", w->id,
                    (unsigned long long) w->generation, status);
            bool clean = WIFEXITED(w->status) && WEXITSTATUS(w->status) == 0;
            uint32_t failures = restart_failures(clean, now - w->started_ms, w->failures);
            unsigned id = w->id;
            bool task = w->task;
            worker_free(w);
            if (failures > 0) {
                /* Nobody accepts on this listener during the backoff: close it so
                 * the kernel routes new connections to the live siblings. */
                registry_release(id, task);
                uint32_t shift = failures - 1 > 8 ? 8 : failures - 1;
                uint64_t backoff = opts.restart_backoff_ms << shift;
                if (backoff > MAX_RESTART_BACKOFF_MS || backoff < opts.restart_backoff_ms) {
                    backoff = MAX_RESTART_BACKOFF_MS;
                }
                w->list = W_PENDING; /* the freed entry holds the pending restart */
                w->id = id;
                w->task = task;
                w->generation = generation;
                w->failures = failures;
                w->restart_at_ms = now + backoff;
                continue;
            }
            if (launch_worker(id, generation, 0, task, W_ACTIVE, error, sizeof error) == NULL) {
                snprintf(fatal_error, sizeof fatal_error, "%s", error);
                return false;
            }
            continue;
        }
        /* Make-before-break recycling: keeps serving while its replacement boots. */
        if (w->recycle && !warming_for(w->pid) && now >= w->retry_after_ms) {
            pid_t pid = w->pid;
            unsigned id = w->id;
            uint64_t worker_generation = w->generation;
            bool task = w->task;
            worker *replacement = launch_worker(id, worker_generation, 0, task, W_WARMING, error, sizeof error);
            if (replacement == NULL) {
                snprintf(fatal_error, sizeof fatal_error, "%s", error);
                return false;
            }
            replacement->replaces = pid;
        }
    }

    now = now_ms();
    for (size_t i = 0; i < worker_capacity; i++) {
        worker *r = &workers[i];
        if (r->list != W_WARMING) {
            continue;
        }
        if (!r->exited && r->ready) {
            worker *old = find_active(r->replaces);
            if (old != NULL && !old->watchdog_fired && !replacement_published(r, i)) {
                continue;
            }
            if (old != NULL && old->watchdog_fired) {
                /* One stuck worker per slot drains at a time: one stuck
                 * earlier and still retiring is killed now, or a client that
                 * keeps a handler blocking would pile them up, one more per
                 * request deadline until --graceful-timeout ends. */
                for (size_t j = 0; j < worker_capacity; j++) {
                    worker *earlier = &workers[j];
                    if (earlier->list == W_RETIRING && earlier->watchdog_fired && earlier->id == old->id
                        && earlier->task == old->task) {
                        signal_worker(earlier, SIGKILL);
                        earlier->list = W_DOOMED;
                    }
                }
            }
            if (old != NULL) {
                signal_worker(old, SIGTERM);
                old->list = W_RETIRING;
                old->deadline_ms = now + opts.graceful_timeout_ms;
            }
            r->list = W_ACTIVE;
            r->replaces = 0;
            continue;
        }
        bool timed_out = now - r->started_ms >= opts.startup_timeout_ms;
        if (r->exited || timed_out) {
            char status[64] = "startup timeout";
            if (r->exited) {
                describe(r->status, status, sizeof status);
            }
            fprintf(stderr,
                    "pam: replacement for worker %u generation %llu failed to start (%s); the current worker keeps serving\n",
                    r->id, (unsigned long long) r->generation, status);
            pid_t replaces = r->replaces;
            unsigned id = r->id;
            bool task = r->task;
            if (r->exited) {
                worker_free(r);
            } else {
                signal_worker(r, SIGKILL);
                r->list = W_DOOMED;
            }
            uint64_t retry = now + (opts.restart_backoff_ms > 1000 ? opts.restart_backoff_ms : 1000);
            worker *old = find_active(replaces);
            if (old != NULL) {
                old->retry_after_ms = retry;
            } else if (launch_worker(id, generation, 1, task, W_ACTIVE, error, sizeof error) == NULL) {
                snprintf(fatal_error, sizeof fatal_error, "%s", error);
                return false;
            }
        }
    }

    now = now_ms();
    for (size_t i = 0; i < worker_capacity; i++) {
        worker *w = &workers[i];
        if (w->list == W_PENDING && now >= w->restart_at_ms) {
            unsigned id = w->id;
            bool task = w->task;
            uint32_t failures = w->failures;
            worker_free(w);
            if (launch_worker(id, generation, failures, task, W_ACTIVE, error, sizeof error) == NULL) {
                snprintf(fatal_error, sizeof fatal_error, "%s", error);
                return false;
            }
        } else if (w->list == W_RETIRING) {
            if (w->exited) {
                worker_free(w);
            } else if (now >= w->deadline_ms) {
                fprintf(stderr, "pam: retired worker %u generation %llu did not drain in time; killing it\n", w->id,
                        (unsigned long long) w->generation);
                signal_worker(w, SIGKILL);
                w->list = W_DOOMED;
            }
        } else if (w->list == W_DOOMED && (w->exited || w->pid <= 0)) {
            worker_free(w);
        }
    }
    collect_zygotes();
    return true;
}

/* ---- state file --------------------------------------------------------------- */

static bool process_start(pid_t pid, unsigned long long *start)
{
    char path[64], buffer[1024];
    snprintf(path, sizeof path, "/proc/%d/stat", (int) pid);
    int fd = open(path, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        return false;
    }
    ssize_t got = read(fd, buffer, sizeof buffer - 1);
    close(fd);
    if (got <= 0) {
        return false;
    }
    buffer[got] = '\0';
    char *p = strrchr(buffer, ')');
    if (p == NULL || p[1] != ' ') {
        return false;
    }
    p += 2;
    for (int field = 0; field < 19; field++) {
        p = strchr(p, ' ');
        if (p == NULL) {
            return false;
        }
        p++;
    }
    char *end;
    *start = strtoull(p, &end, 10);
    return end != p;
}

static int compare_u64(const void *a, const void *b)
{
    uint64_t x = *(const uint64_t *) a, y = *(const uint64_t *) b;
    return x < y ? -1 : x > y;
}

static char state_path[PATH_MAX];

static bool write_state_file(char *error, size_t size)
{
    const char *path = opts.state_file;
    char parent[PATH_MAX];
    snprintf(parent, sizeof parent, "%s", path);
    char *slash = strrchr(parent, '/');
    if (slash != NULL && slash != parent) {
        *slash = '\0';
        for (char *p = parent + 1; *p != '\0'; p++) {
            if (*p == '/') {
                *p = '\0';
                mkdir(parent, 0777);
                *p = '/';
            }
        }
        if (mkdir(parent, 0777) != 0 && errno != EEXIST) {
            snprintf(error, size, "cannot create PAM state directory %s: %s (os error %d)", parent, strerror(errno), errno);
            return false;
        }
        if (chmod(parent, 0700) != 0) {
            snprintf(error, size, "cannot secure PAM state directory %s: %s (os error %d)", parent, strerror(errno), errno);
            return false;
        }
    }
    struct stat info;
    if (lstat(path, &info) == 0 && S_ISLNK(info.st_mode)) {
        snprintf(error, size, "refusing symlink PAM state file %s", path);
        return false;
    }
    uint64_t startup[PAMC_CLUSTER_MAX_WORKERS + PAMC_CLUSTER_MAX_TASK_WORKERS];
    static uint64_t phases[6][PAMC_CLUSTER_MAX_WORKERS + PAMC_CLUSTER_MAX_TASK_WORKERS];
    bool all_phases = true;
    size_t count = 0;
    uint64_t first = UINT64_MAX, last = 0;
    for (size_t i = 0; i < worker_capacity && count < sizeof startup / sizeof startup[0]; i++) {
        worker *w = &workers[i];
        if (w->list != W_ACTIVE) {
            continue;
        }
        all_phases = all_phases && w->has_phases;
        for (size_t p = 0; p < 6; p++) {
            phases[p][count] = w->phases[p];
        }
        startup[count++] = w->ready_at_millis > w->spawned_at_millis ? w->ready_at_millis - w->spawned_at_millis : 0;
        first = w->spawned_at_millis < first ? w->spawned_at_millis : first;
        last = w->spawned_at_millis > last ? w->spawned_at_millis : last;
    }
    char summary[256] = "\"workerSpawnSpreadMillis\": null,\n  \"workerStartupP95Millis\": null,\n"
                        "  \"workerStartupMaxMillis\": null";
    if (count > 0) {
        qsort(startup, count, sizeof startup[0], compare_u64);
        size_t p95 = (count * 95 + 99) / 100;
        p95 = p95 > 0 ? p95 - 1 : 0;
        snprintf(summary, sizeof summary,
                 "\"workerSpawnSpreadMillis\": %llu,\n  \"workerStartupP95Millis\": %llu,\n  \"workerStartupMaxMillis\": %llu",
                 (unsigned long long) (last - first), (unsigned long long) startup[p95],
                 (unsigned long long) startup[count - 1]);
    }
    /* generation_startup_phase_p95 of src/cluster.rs: only when every worker reported its phases */
    char phase_summary[320] = "null";
    if (count > 0 && all_phases) {
        static const char *const names[6] = {"spawnToProcessMillis", "phpEngineMillis", "spawnToEngineMillis",
                                             "composerMillis", "runtimeBootstrapMillis", "applicationMillis"};
        size_t p95 = (count * 95 + 99) / 100;
        p95 = p95 > 0 ? p95 - 1 : 0;
        size_t used = 0;
        int written = snprintf(phase_summary, sizeof phase_summary, "{\n");
        used = written > 0 && (size_t) written < sizeof phase_summary ? (size_t) written : sizeof phase_summary - 1;
        for (size_t p = 0; p < 6; p++) {
            qsort(phases[p], count, sizeof phases[p][0], compare_u64);
            written = snprintf(phase_summary + used, sizeof phase_summary - used, "    \"%s\": %llu%s\n", names[p],
                               (unsigned long long) phases[p][p95], p < 5 ? "," : "");
            /* clamp: a truncated summary stays NUL-terminated inside the buffer */
            used = written > 0 && (size_t) written < sizeof phase_summary - used ? used + (size_t) written
                                                                              : sizeof phase_summary - 1;
        }
        snprintf(phase_summary + used, sizeof phase_summary - used, "  }");
    }
    unsigned long long start = 0;
    char start_text[32] = "null";
    if (process_start(getpid(), &start)) {
        snprintf(start_text, sizeof start_text, "%llu", start);
    }
    char temporary[PATH_MAX + 32];
    /* Path::with_extension("tmp-PID"): replaces the extension of the file name. */
    snprintf(temporary, sizeof temporary, "%s", path);
    char *name = strrchr(temporary, '/');
    name = name == NULL ? temporary : name + 1;
    char *dot = strrchr(name, '.');
    if (dot != NULL && dot != name) {
        *dot = '\0';
    }
    size_t length = strlen(temporary);
    snprintf(temporary + length, sizeof temporary - length, ".tmp-%d", (int) getpid());
    int fd = open(temporary, O_WRONLY | O_CREAT | O_TRUNC | O_CLOEXEC | O_NOFOLLOW, 0600);
    if (fd < 0) {
        snprintf(error, size, "cannot write PAM state %s: %s (os error %d)", temporary, strerror(errno), errno);
        return false;
    }
    char admin_json[96] = "null";
    if (pamc_control_admin_address() != NULL) {
        snprintf(admin_json, sizeof admin_json, "\"%s\"", pamc_control_admin_address());
    }
    char json[2048];
    int json_length = snprintf(json, sizeof json,
                               "{\n  \"version\": 1,\n  \"pid\": %d,\n  \"processStart\": %s,\n  \"workers\": %u,\n"
                               "  \"adminAddress\": %s,\n  \"startedAtMillis\": %llu,\n  %s,\n"
                               "  \"workerStartupPhaseP95Millis\": %s\n}",
                               (int) getpid(), start_text, opts.workers, admin_json, (unsigned long long) pamc_cluster_epoch_ms(),
                               summary, phase_summary);
    bool written = write(fd, json, (size_t) json_length) == json_length;
    close(fd);
    if (!written || chmod(temporary, 0600) != 0) {
        snprintf(error, size, "cannot write PAM state %s: %s (os error %d)", temporary, strerror(errno), errno);
        unlink(temporary);
        return false;
    }
    if (rename(temporary, path) != 0) {
        snprintf(error, size, "cannot publish PAM state %s: %s (os error %d)", path, strerror(errno), errno);
        unlink(temporary);
        return false;
    }
    snprintf(state_path, sizeof state_path, "%s", path);
    return true;
}

/* ---- master ------------------------------------------------------------------- */

/* set_cluster_health: the snapshot the admin plane serves (`list` W_FREE: none). */
static void publish_health(bool live, bool startup_complete, worker_list list)
{
    static pamc_cp_worker *records;
    if (pamc_control_admin_address() == NULL) {
        return;
    }
    if (records == NULL && (records = calloc(worker_capacity, sizeof *records)) == NULL) {
        return;
    }
    size_t count = 0;
    for (size_t i = 0; list != W_FREE && i < worker_capacity; i++) {
        const worker *w = &workers[i];
        if (w->list == list && w->pid > 0 && !w->exited) {
            records[count++] = (pamc_cp_worker){w->id, w->generation, w->pid, (uint32_t) i,
                                                w->task ? -1 : (int) pamc_pool_for_worker(w->id)};
        }
    }
    /* Every process the master supervises: startup and reloads wait for the
     * HTTP and the task workers, so readiness does too. */
    pamc_control_publish(live, startup_complete, generation, opts.workers + opts.task_workers, records, count);
}

/* `PAM_PREFORK_BOOT=app` forks workers from a booted application, `engine`
 * from a bare engine. The C core boots the application in the zygote by
 * default; the zygote falls back to `engine` when the booted state cannot be
 * forked safely, or (unless `app` was asked for, *requested) when the boot
 * left connections open. */
static bool prefork_application_mode(bool *requested_application)
{
    *requested_application = false;
    const char *requested = getenv("PAM_PREFORK_BOOT");
    if (requested == NULL) {
        return true;
    }
    char value[32];
    size_t length = 0;
    const char *p = requested;
    while (*p == ' ' || *p == '\t' || *p == '\n' || *p == '\r') {
        p++;
    }
    for (; *p != '\0' && length + 1 < sizeof value; p++) {
        value[length++] = (char) (*p >= 'A' && *p <= 'Z' ? *p - 'A' + 'a' : *p);
    }
    while (length > 0 && (value[length - 1] == ' ' || value[length - 1] == '\t' || value[length - 1] == '\n'
                          || value[length - 1] == '\r')) {
        length--;
    }
    value[length] = '\0';
    static const char *const engine[] = {"engine", "pre", "preboot", "pre-boot", "0", "off", "false", NULL};
    static const char *const application[] = {"app", "application", "post", "postboot", "post-boot", "1", "on", "true", NULL};
    for (size_t i = 0; engine[i] != NULL; i++) {
        if (strcmp(value, engine[i]) == 0) {
            return false;
        }
    }
    for (size_t i = 0; application[i] != NULL; i++) {
        if (strcmp(value, application[i]) == 0) {
            *requested_application = true;
            return true;
        }
    }
    fprintf(stderr, "pam: ignoring PAM_PREFORK_BOOT=\"%s\"; expected app or engine\n", requested);
    return true;
}

/*
 * The cluster's private runtime directory (Rust's RuntimeDirectory): holds the
 * page cache invalidation log every worker tails, so a purge received by one
 * worker reaches all of them (PAM_CACHE_INVALIDATION_LOG, unless the server
 * sets responseCacheInvalidationLog).
 */
static char runtime_directory[PATH_MAX];
static char invalidation_log[PATH_MAX + 32];

static bool create_runtime_directory(char *error, size_t size)
{
    const char *parent = getenv("TMPDIR");
    snprintf(runtime_directory, sizeof runtime_directory, "%s/pam-master-%d-XXXXXX",
             parent != NULL && parent[0] != '\0' ? parent : "/tmp", (int) getpid());
    if (mkdtemp(runtime_directory) == NULL) { /* mode 0700, a fresh unpredictable name */
        snprintf(error, size, "cannot create runtime directory %s: %s (os error %d)", runtime_directory, strerror(errno),
                 errno);
        runtime_directory[0] = '\0';
        return false;
    }
    snprintf(invalidation_log, sizeof invalidation_log, "%s/cache-invalidations.log", runtime_directory);
    setenv("PAM_CACHE_INVALIDATION_LOG", invalidation_log, 1);
    return true;
}

static void remove_runtime_directory(void)
{
    if (runtime_directory[0] == '\0') {
        return;
    }
    DIR *directory = opendir(runtime_directory);
    if (directory != NULL) {
        struct dirent *item;
        while ((item = readdir(directory)) != NULL) {
            if (strcmp(item->d_name, ".") != 0 && strcmp(item->d_name, "..") != 0) {
                unlinkat(dirfd(directory), item->d_name, 0); /* the log and any rotation leftover */
            }
        }
        closedir(directory);
    }
    if (rmdir(runtime_directory) != 0 && errno != ENOENT) {
        fprintf(stderr, "pam: cannot remove runtime directory %s: %s (os error %d)\n", runtime_directory, strerror(errno),
                errno);
    }
    runtime_directory[0] = '\0';
}

static void shutdown_cluster(void)
{
    for (size_t i = 0; i < worker_capacity; i++) {
        if (workers[i].list != W_FREE) {
            workers[i].terminating = true;
        }
    }
    current_zygote = NULL;
    staged_zygote = NULL;
    terminate_marked();
    registry_clear();
    ticker_close();
    collect_zygotes();
    uint64_t deadline = now_ms() + 5000;
    for (;;) {
        bool alive = false;
        for (size_t i = 0; i < MAX_ZYGOTES; i++) {
            alive = alive || (zygotes[i].used && !zygotes[i].reaped);
        }
        if (!alive) {
            break;
        }
        if (now_ms() >= deadline) {
            for (size_t i = 0; i < MAX_ZYGOTES; i++) {
                if (zygotes[i].used && !zygotes[i].reaped) {
                    kill(zygotes[i].pid, SIGKILL); /* our unreaped child */
                }
            }
            deadline = now_ms() + 5000;
        }
        pump(50);
        collect_zygotes();
    }
}

static int run_master(void)
{
    char error[600];
    sigset_t blocked;
    sigemptyset(&blocked);
    sigaddset(&blocked, SIGINT);
    sigaddset(&blocked, SIGTERM);
    sigaddset(&blocked, SIGHUP);
    sigaddset(&blocked, SIGCHLD);
    sigprocmask(SIG_BLOCK, &blocked, NULL);
    signal(SIGPIPE, SIG_IGN);
    signal_fd = signalfd(-1, &blocked, SFD_CLOEXEC | SFD_NONBLOCK);
    if (signal_fd < 0) {
        return pamc_fail(PAMC_E_CLUSTER, "cannot create the cluster supervisor: %s", strerror(errno));
    }

    size_t total = (size_t) opts.workers + opts.task_workers;
    worker_capacity = 3 * total + 8;
    registry_capacity = 2 * total + 8;
    poll_capacity = 1 + MAX_ZYGOTES + worker_capacity + 1;
    workers = calloc(worker_capacity, sizeof *workers);
    registry = calloc(registry_capacity, sizeof *registry);
    probed = calloc(registry_capacity, sizeof *probed);
    port_locks = calloc(registry_capacity, sizeof *port_locks);
    poll_set = calloc(poll_capacity, sizeof *poll_set);
    poll_owner = calloc(poll_capacity, sizeof *poll_owner);
    slots = mmap(NULL, worker_capacity * sizeof *slots, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_ANONYMOUS, -1, 0);
    if (workers == NULL || registry == NULL || probed == NULL || port_locks == NULL || poll_set == NULL || poll_owner == NULL || slots == MAP_FAILED) {
        return pamc_fail(PAMC_E_CLUSTER, "cannot create the cluster supervisor: out of memory");
    }
    for (size_t i = 0; i < worker_capacity; i++) {
        workers[i].channel = -1;
    }
    for (size_t i = 0; i < MAX_ZYGOTES; i++) {
        zygotes[i].channel = -1;
    }
    bool application_requested = false;
    bool application = prefork_application_mode(&application_requested);
    plan = (pamc_boot_plan){
        .script = opts.script,
        .arguments = opts.arguments,
        .argument_count = opts.argument_count,
        .application = application,
        .application_requested = application_requested,
        .master_pid = getpid(),
        .slots = slots,
        .slot_count = worker_capacity,
    };

    int status = 0;
    if (!create_runtime_directory(error, sizeof error)) {
        status = pamc_fail(PAMC_E_CLUSTER, "%s", error);
        goto done;
    }
    if (pamc_shared_cluster_prepare != NULL) {
        pamc_shared_cluster_prepare(opts.workers + opts.task_workers);
    }
    if (opts.task_workers > 0 && !prepare_task_pool(error, sizeof error)) {
        status = pamc_fail(PAMC_E_CLUSTER, "%s", error);
        goto done;
    }
    if (!pamc_control_prepare(opts.admin_address != NULL, worker_capacity, slots) || !pamc_pools_prepare(error, sizeof error)
        || !pamc_control_start(opts.admin_address, opts.ingress_address, error, sizeof error)) {
        status = pamc_fail(PAMC_E_CLUSTER, "%s", error[0] != '\0' ? error : "cannot start the control plane: out of memory");
        goto done;
    }
    for (size_t i = 0; i < pamc_pool_count(); i++) {
        private_add(pamc_pool_get(i)->address_text, pamc_pool_get(i)->reservation);
    }
    publish_health(true, false, W_FREE);
    if (!spawn_generation(generation, error, sizeof error) || !wait_generation_ready(error, sizeof error)) {
        mark_lists(W_STAGED, W_STAGED);
        current_zygote = NULL;
        terminate_marked();
        registry_clear();
        shutdown_cluster();
        /* SIGTERM/SIGINT during startup is a clean stop, not a failure */
        status = stop_requested ? 0
                 : application_boot_failed
                     ? pamc_fail_with(PAMC_E_CLUSTER, PAMC_APPLICATION_BOOT_REMEDIATION, "%s", error)
                 : autoload_runtime_returned
                     ? pamc_fail_with(PAMC_E_CLUSTER, AUTOLOAD_RUNTIME_REMEDIATION, "%s", error)
                     : pamc_fail(busy_error != 0 ? PAMC_E_SERVER : PAMC_E_CLUSTER, "%s", error);
        goto done;
    }
    promote_staged();
    publish_health(true, true, W_ACTIVE);
    if (opts.state_file != NULL && !write_state_file(error, sizeof error)) {
        shutdown_cluster();
        status = pamc_fail(PAMC_E_CLUSTER, "%s", error);
        goto done;
    }
    fprintf(stderr, "Pam master %d started %u worker(s); send SIGHUP for zero-downtime reload\n", (int) getpid(),
            opts.workers);

    uint64_t next_health_ms = pamc_cluster_monotonic_ms() + 100;
    while (!stop_requested) {
        pump(supervision_wait());
        if (stop_requested) {
            break;
        }
        if (reload_requested) {
            reload_requested = false;
            reload();
            continue;
        }
        if (!supervise()) {
            shutdown_cluster();
            status = pamc_fail(PAMC_E_CLUSTER, "%s", fatal_error);
            goto done;
        }
        /* Rust refreshes the snapshot on its 100 ms supervision tick */
        uint64_t now = pamc_cluster_monotonic_ms();
        if (now >= next_health_ms) {
            publish_health(true, true, W_ACTIVE);
            next_health_ms = now - next_health_ms < 100 ? next_health_ms + 100 : now + 100;
        }
    }
    publish_health(true, false, W_ACTIVE);
    shutdown_cluster();
    publish_health(false, false, W_FREE);

done:
    pamc_control_stop();
    remove_runtime_directory();
    if (state_path[0] != '\0' && unlink(state_path) != 0 && errno != ENOENT) {
        fprintf(stderr, "pam: cannot remove state file %s: %s (os error %d)\n", state_path, strerror(errno), errno);
    }
    close(signal_fd);
    munmap(slots, worker_capacity * sizeof *slots);
    free(workers);
    free(registry);
    free(probed);
    free(port_locks);
    free(poll_set);
    free(poll_owner);
    fflush(NULL);
    return status;
}

int pamc_start_main(int argc, char **argv)
{
    /* PAM_COMPOSER_MODE gives CLI identity to Composer and to what its
     * scripts run with PHP_BINARY (`@php x.php` is this binary as PHP).
     * A server started from a Composer script serves HTTP: drop the marker
     * before any worker boots, so the workers report the pam SAPI
     * and the processes they start do not inherit it. */
    unsetenv("PAM_COMPOSER_MODE");
    const char *script_argument;
    if (!parse_options(argc, argv, &opts, &script_argument)) {
        free(opts.arguments);
        free(opts.extensions);
        return pamc_fail(PAMC_E_CLUSTER, "%s", option_error);
    }
    int failed = resolve_script(script_argument, opts.script);
    if (failed == 0 && !pamc_enable_server_opcache()) {
        failed = pamc_fail(PAMC_E_RUNTIME, "out of memory");
    }
    if (failed != 0) {
        free(opts.arguments);
        free(opts.extensions);
        return failed;
    }
    const char *name = strrchr(opts.script, '/');
    if (strcmp(name == NULL ? opts.script : name + 1, "artisan") == 0) {
        /* Children inherit the console identity before booting Laravel. */
        setenv("PAM_CLI_MODE", "1", 1);
        setenv("APP_RUNNING_IN_CONSOLE", "true", 1);
    }
    if (opts.isolate_extensions) {
        /* The static Linux x86_64 build and the macOS build link every
         * bundled extension into PHP: isolation cannot leave one out.
         * Clearing the INI scan would then only drop the operator's own .ini
         * files (a disable_functions hardening), so the scan stays unless a
         * requested extension really is a module to load. Any other name
         * that is not linked into a static pam is not passed to PHP: the
         * module it would find outside the install (the distro's php8.5-*
         * packages) is built for another PHP. The warning names them. */
        bool built_in = pamc_static_extensions[0] != NULL || pamc_install_modules(NULL) == 0;
        bool load_module = !built_in;
        char ignored[512] = "";
        size_t ignored_length = 0;
        unsigned ignored_more = 0;
        for (unsigned i = 0; built_in && i < opts.extension_count; i++) {
            const char *extension = opts.extensions[i];
            if (strcmp(extension, "opcache") == 0 || pamc_static_extension(extension)) {
                continue;
            }
            if (pamc_install_modules(extension) > 0) {
                load_module = true;
                continue;
            }
            int written = snprintf(ignored + ignored_length, sizeof ignored - ignored_length, "%s%s",
                                   ignored_length == 0 ? "" : ", ", extension);
            if (written < 0 || (size_t) written >= sizeof ignored - ignored_length) {
                ignored[ignored_length] = '\0';
                ignored_more++;
            } else {
                ignored_length += (size_t) written;
            }
        }
        if (built_in) {
            char ignored_note[640] = "";
            if (ignored_length > 0 || ignored_more > 0) {
                char more[48] = "";
                if (ignored_more > 0) {
                    snprintf(more, sizeof more, "%s%u more", ignored_length == 0 ? "" : " and ", ignored_more);
                }
                snprintf(ignored_note, sizeof ignored_note,
                         "; ignored (not a module of this install): %s%s", ignored, more);
            }
            pamc_warn(PAMC_W_EXTENSION_ISOLATION,
                      "PHP extension isolation has no effect on this build: every PHP extension is built into pam, "
                      "so workers keep all of them%s%s",
                      ignored_note,
                      load_module ? "; a requested extension is a shared module of the install, so the INI scan "
                                    "(PAM_PHP_INI_SCAN_DIR) is off"
                                  : "; the INI scan (PAM_PHP_INI_SCAN_DIR) stays on");
        }
        if (load_module) {
            setenv("PHP_INI_SCAN_DIR", "", 1);
        }
        for (unsigned i = 0; i < opts.extension_count; i++) {
            char entry[2 * PATH_MAX];
            char directory[PATH_MAX];
            if (strcmp(opts.extensions[i], "opcache") == 0) {
                /* PHP 8.5 builds OPcache into the engine: there is no
                 * opcache.so, and a zend_extension=opcache entry only made
                 * every worker boot warn "Failed loading Zend extension". */
                continue;
            } else if (pamc_static_extension(opts.extensions[i])) {
                continue; /* linked into a static pam: already loaded */
            } else if (pamc_install_modules(opts.extensions[i]) > 0
                       && pamc_extension_directory(directory, sizeof directory)) {
                /* By path, as conf.d loads it: PHP's own extension_dir is
                 * where its build looked (/usr/lib/php/<api> for the Linux
                 * aarch64 release), not this install's modules. */
                snprintf(entry, sizeof entry, "extension=\"%s/%s.so\"\n", directory, opts.extensions[i]);
            } else if (built_in) {
                continue; /* ignored, named in PAM-W001 */
            } else {
                /* not shipped with pam: the operator's extension_dir decides */
                snprintf(entry, sizeof entry, "extension=%s\n", opts.extensions[i]);
            }
            append_ini_entries(entry);
        }
    }
    unsetenv("PAM_ADMIN_TOKEN");
    unsetenv("PAM_ADMIN_TOKEN_FILE");
    pamc_warn_io_threads();
    int status = run_master();
    free(opts.arguments);
    free(opts.extensions);
    return status;
}
