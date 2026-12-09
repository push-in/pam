/*
 * pam_cli_spawn(): start a child process for the PHP CLI commands.
 *
 *   pam_cli_spawn(array $argv, ?array $env, ?string $cwd, array $stdio, bool $newSession = false,
 *                 int $parentDeathSignal = 0): int|false
 *
 * - $argv: the program (searched in PATH when it has no slash) and its arguments.
 * - $env: name => value for the child, or null to inherit this process environment.
 * - $stdio: entries 0, 1 and 2, each one of: missing/null (inherit), a path
 *   (0 opens it for reading, 1 and 2 append to it, created 0600), or a stream.
 * - $newSession: setsid() in the child, detaching it from the terminal.
 * - $parentDeathSignal: on Linux, the signal the kernel sends the child when
 *   this process dies (PR_SET_PDEATHSIG); if this process is already gone
 *   when the child starts, the child does not exec. Ignored elsewhere.
 *
 * Every descriptor above stderr is close-on-exec in the child, so a detached
 * daemon never keeps the caller's pipes (or PHP's STDOUT duplicates) open.
 * Signal mask and dispositions are reset to the defaults. Returns the PID; the
 * caller reaps it with pcntl_waitpid(). Exec failures are reported here, not
 * as a child exiting with 127.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <signal.h>
#include <string.h>
#include <sys/syscall.h>
#ifdef __linux__
#include <sys/prctl.h>
#endif
#include <sys/wait.h>
#include <unistd.h>

#include "php.h"

#define SPAWN_MAX_ARGUMENTS 4096
#define SPAWN_MAX_ENVIRONMENT 4096

extern char **environ;

/* Opens one stdio entry in the parent; returns the fd to dup2 (or -1 to inherit). *owned tells the caller to close it. */
static int spawn_stdio_fd(zval *entry, int target, bool *owned)
{
    *owned = false;
    if (entry == NULL || Z_TYPE_P(entry) == IS_NULL) {
        return -1;
    }
    if (Z_TYPE_P(entry) == IS_STRING) {
        if (zend_str_has_nul_byte(Z_STR_P(entry))) {
            zend_value_error("stdio path must not contain NUL bytes");
            return -2;
        }
        int flags = target == 0 ? O_RDONLY : (O_WRONLY | O_CREAT | O_APPEND);
        int fd = open(Z_STRVAL_P(entry), flags | O_CLOEXEC | O_NOCTTY, 0600);
        if (fd < 0) {
            php_error_docref(NULL, E_WARNING, "cannot open %s: %s", Z_STRVAL_P(entry), strerror(errno));
            return -2;
        }
        *owned = true;
        return fd;
    }
    if (Z_TYPE_P(entry) == IS_RESOURCE) {
        php_stream *stream;
        php_stream_from_zval_no_verify(stream, entry);
        int fd = -1;
        if (stream == NULL || php_stream_cast(stream, PHP_STREAM_AS_FD, (void **) &fd, 0) != SUCCESS || fd < 0) {
            zend_value_error("stdio entry %d is not a descriptor-backed stream", target);
            return -2;
        }
        return fd;
    }
    zend_type_error("stdio entry %d must be null, a path or a stream", target);
    return -2;
}

static void mark_descriptors_cloexec(void)
{
#ifdef SYS_close_range
    if (syscall(SYS_close_range, 3U, ~0U, 4U /* CLOSE_RANGE_CLOEXEC */) == 0) {
        return;
    }
#endif
    long limit = sysconf(_SC_OPEN_MAX);
    if (limit <= 0 || limit > 65536) {
        limit = 65536;
    }
    for (int fd = 3; fd < limit; fd++) {
        int flags = fcntl(fd, F_GETFD);
        if (flags >= 0) {
            fcntl(fd, F_SETFD, flags | FD_CLOEXEC);
        }
    }
}

/* Child side between fork and exec: only async-signal-safe calls. */
static void spawn_child(char **argv, char **envp, const char *cwd, const int stdio[3], bool new_session,
                        int parent_death_signal, pid_t parent, int report)
{
    sigset_t empty;
    sigemptyset(&empty);
    struct sigaction defaults;
    memset(&defaults, 0, sizeof defaults);
    defaults.sa_handler = SIG_DFL;
    for (int signal_number = 1; signal_number < NSIG; signal_number++) {
        if (signal_number != SIGKILL && signal_number != SIGSTOP) {
            sigaction(signal_number, &defaults, NULL);
        }
    }
    sigprocmask(SIG_SETMASK, &empty, NULL);
    int error = 0;
#ifdef __linux__
    if (parent_death_signal > 0) {
        if (prctl(PR_SET_PDEATHSIG, parent_death_signal) != 0) {
            error = errno;
        } else if (getppid() != parent) {
            /* The parent died before prctl: nobody would ever stop this child. */
            error = ESRCH;
        }
    }
#else
    (void) parent_death_signal;
    (void) parent;
#endif
    if (error == 0 && new_session && setsid() < 0) {
        error = errno;
    }
    if (error == 0 && cwd != NULL && chdir(cwd) != 0) {
        error = errno;
    }
    /* Move sources out of the 0..2 range first so one dup2 cannot clobber another source. */
    int sources[3];
    for (int i = 0; i < 3 && error == 0; i++) {
        sources[i] = stdio[i];
        if (sources[i] >= 0 && sources[i] < 3 && sources[i] != i) {
            sources[i] = fcntl(sources[i], F_DUPFD_CLOEXEC, 3);
            if (sources[i] < 0) {
                error = errno;
            }
        }
    }
    for (int i = 0; i < 3 && error == 0; i++) {
        if (sources[i] < 0) {
            continue;
        }
        if (sources[i] == i) {
            int flags = fcntl(i, F_GETFD);
            if (flags < 0 || fcntl(i, F_SETFD, flags & ~FD_CLOEXEC) < 0) {
                error = errno;
            }
        } else if (dup2(sources[i], i) < 0) {
            error = errno;
        }
    }
    if (error == 0) {
        mark_descriptors_cloexec();
        if (envp != NULL) {
            execvpe(argv[0], argv, envp);
        } else {
            execvp(argv[0], argv);
        }
        error = errno;
    }
    ssize_t ignored = write(report, &error, sizeof error);
    (void) ignored;
    _exit(127);
}

ZEND_FUNCTION(pam_cli_spawn)
{
    HashTable *argv_table;
    HashTable *env_table = NULL;
    zend_string *cwd = NULL;
    HashTable *stdio_table;
    bool new_session = false;
    zend_long parent_death_signal = 0;
    ZEND_PARSE_PARAMETERS_START(4, 6)
        Z_PARAM_ARRAY_HT(argv_table)
        Z_PARAM_ARRAY_HT_OR_NULL(env_table)
        Z_PARAM_PATH_STR_OR_NULL(cwd)
        Z_PARAM_ARRAY_HT(stdio_table)
        Z_PARAM_OPTIONAL
        Z_PARAM_BOOL(new_session)
        Z_PARAM_LONG(parent_death_signal)
    ZEND_PARSE_PARAMETERS_END();
    if (parent_death_signal < 0 || parent_death_signal >= NSIG) {
        zend_argument_value_error(6, "must be 0 or a signal number");
        RETURN_THROWS();
    }

    uint32_t argument_count = zend_hash_num_elements(argv_table);
    if (argument_count == 0 || argument_count > SPAWN_MAX_ARGUMENTS) {
        zend_argument_value_error(1, "must hold 1 to %d arguments", SPAWN_MAX_ARGUMENTS);
        RETURN_THROWS();
    }
    uint32_t environment_count = env_table != NULL ? zend_hash_num_elements(env_table) : 0;
    if (environment_count > SPAWN_MAX_ENVIRONMENT) {
        zend_argument_value_error(2, "must hold at most %d variables", SPAWN_MAX_ENVIRONMENT);
        RETURN_THROWS();
    }

    /* Everything the child needs is prepared before fork (the child never allocates). */
    char **argv = ecalloc(argument_count + 1, sizeof *argv);
    char **envp = env_table != NULL ? ecalloc(environment_count + 1, sizeof *envp) : NULL;
    zend_string **owned_strings = ecalloc(argument_count + environment_count, sizeof *owned_strings);
    uint32_t owned_count = 0;
    int stdio[3] = {-1, -1, -1};
    bool stdio_owned[3] = {false, false, false};
    bool failed = false;

    uint32_t index = 0;
    zval *value;
    ZEND_HASH_FOREACH_VAL(argv_table, value) {
        zend_string *text = zval_get_string(value);
        owned_strings[owned_count++] = text;
        if (zend_str_has_nul_byte(text)) {
            zend_argument_value_error(1, "must not contain NUL bytes");
            failed = true;
            break;
        }
        argv[index++] = ZSTR_VAL(text);
    } ZEND_HASH_FOREACH_END();

    if (!failed && env_table != NULL) {
        zend_string *key;
        index = 0;
        ZEND_HASH_FOREACH_STR_KEY_VAL(env_table, key, value) {
            if (key == NULL || ZSTR_LEN(key) == 0 || memchr(ZSTR_VAL(key), '=', ZSTR_LEN(key)) != NULL) {
                zend_argument_value_error(2, "must use non-empty variable names without '='");
                failed = true;
                break;
            }
            zend_string *text = zval_get_string(value);
            zend_string *pair = zend_string_concat3(ZSTR_VAL(key), ZSTR_LEN(key), "=", 1, ZSTR_VAL(text), ZSTR_LEN(text));
            zend_string_release(text);
            owned_strings[owned_count++] = pair;
            if (zend_str_has_nul_byte(pair)) {
                zend_argument_value_error(2, "must not contain NUL bytes");
                failed = true;
                break;
            }
            envp[index++] = ZSTR_VAL(pair);
        } ZEND_HASH_FOREACH_END();
    }

    for (int i = 0; i < 3 && !failed; i++) {
        stdio[i] = spawn_stdio_fd(zend_hash_index_find(stdio_table, i), i, &stdio_owned[i]);
        if (stdio[i] == -2) {
            stdio[i] = -1;
            failed = true;
        }
    }

    pid_t pid = -1;
    int report[2] = {-1, -1};
    if (!failed && pipe2(report, O_CLOEXEC) != 0) {
        php_error_docref(NULL, E_WARNING, "cannot create a spawn pipe: %s", strerror(errno));
        failed = true;
    }
    if (!failed) {
        pid_t parent = getpid();
        pid = fork();
        if (pid == 0) {
            spawn_child(argv, envp, cwd != NULL ? ZSTR_VAL(cwd) : NULL, stdio, new_session,
                        (int) parent_death_signal, parent, report[1]);
        }
        if (pid < 0) {
            php_error_docref(NULL, E_WARNING, "cannot fork: %s", strerror(errno));
            failed = true;
        }
    }
    if (report[1] >= 0) {
        close(report[1]);
    }
    if (pid > 0) {
        int child_error = 0;
        ssize_t received;
        do {
            received = read(report[0], &child_error, sizeof child_error);
        } while (received < 0 && errno == EINTR);
        if (received == (ssize_t) sizeof child_error) {
            int status;
            while (waitpid(pid, &status, 0) < 0 && errno == EINTR) {
            }
            php_error_docref(NULL, E_WARNING, "cannot execute %s: %s", argv[0], strerror(child_error));
            failed = true;
        }
    }
    if (report[0] >= 0) {
        close(report[0]);
    }
    for (int i = 0; i < 3; i++) {
        if (stdio_owned[i]) {
            close(stdio[i]);
        }
    }
    for (uint32_t i = 0; i < owned_count; i++) {
        zend_string_release(owned_strings[i]);
    }
    efree(owned_strings);
    efree(argv);
    if (envp != NULL) {
        efree(envp);
    }
    if (EG(exception) != NULL) {
        RETURN_THROWS();
    }
    if (failed) {
        RETURN_FALSE;
    }
    RETURN_LONG(pid);
}
