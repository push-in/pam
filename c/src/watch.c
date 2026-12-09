/*
 * pam_cli: native helpers for the PHP CLI commands (dev, up, pamd, ...).
 *
 * PHP alone has neither inotify nor a way to start a child without leaking
 * the parent's descriptors, so this tiny internal module provides both:
 *
 *   pam_cli_inotify_init(): resource|false
 *       A non-blocking, close-on-exec inotify descriptor as a PHP stream
 *       (stream_select() works on it; fread() returns raw inotify events).
 *   pam_cli_inotify_add_watch(resource $inotify, string $path, int $mask): int|false
 *   pam_cli_inotify_rm_watch(resource $inotify, int $descriptor): bool
 *   pam_cli_spawn(array $argv, ?array $env, ?string $cwd, array $stdio, bool $newSession = false, int $parentDeathSignal = 0): int|false
 *       (spawn.c)
 *   pam_cli_set_child_subreaper(): bool
 *       prctl(PR_SET_CHILD_SUBREAPER): pamd adopts the masters it starts.
 *   pam_cli_peer_uid(resource $socket): int|false
 *       SO_PEERCRED UID of a connected Unix socket client.
 *   pam_cli_help(string $command): bool
 *       Writes the focused `pam help <command>` text to stderr (false when
 *       there is none), without starting `pam help` in a child.
 *   pam_cli_lean(): bool
 *       Whether this tooling PHP is the lean one (pamc_tooling_lean: only
 *       the extensions c/cli uses, no runtime prelude).
 *   pam_cli_static_extensions(): array
 *       Shared-bundle extensions linked into a static pam (static_extensions.c;
 *       [] in the shared build).
 *
 * The module registers itself without touching the core: a constructor
 * chains php_register_internal_extensions_func, which php_module_startup()
 * calls before any script runs. It is loaded only for the lean tooling
 * commands (pamc_cli_helpers and pamc_tooling_lean, set by run_tooling), so
 * scripts, including the project code the observe commands and doctor boot,
 * see the same extension list as the reference build.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <string.h>
#include <sys/inotify.h>
#include <sys/prctl.h>
#include <sys/socket.h>
#include <unistd.h>

#include "php.h"
#include "ext/standard/info.h"

#include "pamc.h"

ZEND_FUNCTION(pam_cli_spawn);

/* resource|false: like fopen(), no declared return type (a zend_type must not
 * contain IS_RESOURCE; PHP assumes so and the optimizer may act on it) */
ZEND_BEGIN_ARG_INFO_EX(arginfo_pam_cli_inotify_init, 0, 0, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(arginfo_pam_cli_inotify_add_watch, 0, 3, MAY_BE_LONG | MAY_BE_FALSE)
    ZEND_ARG_INFO(0, inotify)
    ZEND_ARG_TYPE_INFO(0, path, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, mask, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_cli_inotify_rm_watch, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_INFO(0, inotify)
    ZEND_ARG_TYPE_INFO(0, descriptor, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(arginfo_pam_cli_spawn, 0, 4, MAY_BE_LONG | MAY_BE_FALSE)
    ZEND_ARG_TYPE_INFO(0, argv, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, env, IS_ARRAY, 1)
    ZEND_ARG_TYPE_INFO(0, cwd, IS_STRING, 1)
    ZEND_ARG_TYPE_INFO(0, stdio, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, newSession, _IS_BOOL, 0, "false")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, parentDeathSignal, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

/* The inotify descriptor behind a stream argument, or -1 (with a TypeError/warning raised). */
static int inotify_descriptor(zval *value)
{
    php_stream *stream;
    php_stream_from_zval_no_verify(stream, value);
    if (stream == NULL) {
        zend_argument_type_error(1, "must be a stream returned by pam_cli_inotify_init()");
        return -1;
    }
    int fd = -1;
    if (php_stream_cast(stream, PHP_STREAM_AS_FD, (void **) &fd, 0) != SUCCESS || fd < 0) {
        zend_argument_value_error(1, "is not a descriptor-backed stream");
        return -1;
    }
    return fd;
}

ZEND_FUNCTION(pam_cli_inotify_init)
{
    ZEND_PARSE_PARAMETERS_NONE();
    int fd = inotify_init1(IN_NONBLOCK | IN_CLOEXEC);
    if (fd < 0) {
        php_error_docref(NULL, E_WARNING, "inotify_init1: %s", strerror(errno));
        RETURN_FALSE;
    }
    php_stream *stream = php_stream_fopen_from_fd(fd, "r", NULL);
    if (stream == NULL) {
        close(fd);
        RETURN_FALSE;
    }
    php_stream_to_zval(stream, return_value);
}

ZEND_FUNCTION(pam_cli_inotify_add_watch)
{
    zval *inotify;
    zend_string *path;
    zend_long mask;
    ZEND_PARSE_PARAMETERS_START(3, 3)
        Z_PARAM_RESOURCE(inotify)
        Z_PARAM_PATH_STR(path)
        Z_PARAM_LONG(mask)
    ZEND_PARSE_PARAMETERS_END();
    int fd = inotify_descriptor(inotify);
    if (fd < 0) {
        RETURN_THROWS();
    }
    if (mask <= 0 || mask > UINT32_MAX) {
        zend_argument_value_error(3, "must be a valid inotify event mask");
        RETURN_THROWS();
    }
    int watch = inotify_add_watch(fd, ZSTR_VAL(path), (uint32_t) mask);
    if (watch < 0) {
        php_error_docref(NULL, E_WARNING, "inotify_add_watch(%s): %s", ZSTR_VAL(path), strerror(errno));
        RETURN_FALSE;
    }
    RETURN_LONG(watch);
}

ZEND_FUNCTION(pam_cli_inotify_rm_watch)
{
    zval *inotify;
    zend_long watch;
    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_RESOURCE(inotify)
        Z_PARAM_LONG(watch)
    ZEND_PARSE_PARAMETERS_END();
    int fd = inotify_descriptor(inotify);
    if (fd < 0) {
        RETURN_THROWS();
    }
    RETURN_BOOL(watch >= 0 && watch <= INT32_MAX && inotify_rm_watch(fd, (int) watch) == 0);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_cli_set_child_subreaper, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(arginfo_pam_cli_peer_uid, 0, 1, MAY_BE_LONG | MAY_BE_FALSE)
    ZEND_ARG_INFO(0, socket)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_cli_help, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, command, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_FUNCTION(pam_cli_help)
{
    zend_string *command;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(command)
    ZEND_PARSE_PARAMETERS_END();
    if (ZSTR_LEN(command) != strlen(ZSTR_VAL(command))) {
        RETURN_FALSE;
    }
    fflush(stderr);
    bool found = pamc_print_command_help(ZSTR_VAL(command));
    fflush(stderr);
    RETURN_BOOL(found);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_cli_lean, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_FUNCTION(pam_cli_lean)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(pamc_tooling_lean);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_cli_static_extensions, 0, 0, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

ZEND_FUNCTION(pam_cli_static_extensions)
{
    ZEND_PARSE_PARAMETERS_NONE();
    array_init(return_value);
    for (const char *const *entry = pamc_static_extensions; *entry != NULL; entry++) {
        add_next_index_string(return_value, *entry);
    }
}

ZEND_FUNCTION(pam_cli_set_child_subreaper)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(prctl(PR_SET_CHILD_SUBREAPER, 1, 0, 0, 0) == 0);
}

ZEND_FUNCTION(pam_cli_peer_uid)
{
    zval *socket;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_RESOURCE(socket)
    ZEND_PARSE_PARAMETERS_END();
    php_stream *stream;
    php_stream_from_zval_no_verify(stream, socket);
    int fd = -1;
    if (stream == NULL || php_stream_cast(stream, PHP_STREAM_AS_FD | PHP_STREAM_CAST_INTERNAL, (void **) &fd, 0) != SUCCESS
        || fd < 0) {
        zend_argument_type_error(1, "must be a socket stream");
        RETURN_THROWS();
    }
    struct ucred credentials;
    socklen_t length = sizeof credentials;
    if (getsockopt(fd, SOL_SOCKET, SO_PEERCRED, &credentials, &length) != 0 || length != sizeof credentials) {
        php_error_docref(NULL, E_WARNING, "SO_PEERCRED: %s", strerror(errno));
        RETURN_FALSE;
    }
    RETURN_LONG((zend_long) credentials.uid);
}

#ifdef __APPLE__
/* /proc/<pid>/stat of the C layer (macOS has no /proc; c/src/compat_darwin.c
 * answers it from proc_pidinfo), for Pam\Cli\Ops\Proc::linuxStat(). */
ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(arginfo_pam_cli_proc_stat, 0, 1, MAY_BE_STRING | MAY_BE_FALSE)
    ZEND_ARG_TYPE_INFO(0, pid, IS_LONG, 0)
ZEND_END_ARG_INFO()

ZEND_FUNCTION(pam_cli_proc_stat)
{
    zend_long pid;
    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_LONG(pid)
    ZEND_PARSE_PARAMETERS_END();
    char path[64];
    snprintf(path, sizeof path, "/proc/" ZEND_LONG_FMT "/stat", pid);
    int fd = open(path, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        RETURN_FALSE;
    }
    char text[512];
    ssize_t got = read(fd, text, sizeof text);
    close(fd);
    if (got <= 0) {
        RETURN_FALSE;
    }
    RETURN_STRINGL(text, (size_t) got);
}
#endif

static const zend_function_entry pam_cli_functions[] = {
#ifdef __APPLE__
    ZEND_FE(pam_cli_proc_stat, arginfo_pam_cli_proc_stat)
#endif
    ZEND_FE(pam_cli_inotify_init, arginfo_pam_cli_inotify_init)
    ZEND_FE(pam_cli_inotify_add_watch, arginfo_pam_cli_inotify_add_watch)
    ZEND_FE(pam_cli_inotify_rm_watch, arginfo_pam_cli_inotify_rm_watch)
    ZEND_FE(pam_cli_spawn, arginfo_pam_cli_spawn)
    ZEND_FE(pam_cli_set_child_subreaper, arginfo_pam_cli_set_child_subreaper)
    ZEND_FE(pam_cli_peer_uid, arginfo_pam_cli_peer_uid)
    ZEND_FE(pam_cli_help, arginfo_pam_cli_help)
    ZEND_FE(pam_cli_lean, arginfo_pam_cli_lean)
    ZEND_FE(pam_cli_static_extensions, arginfo_pam_cli_static_extensions)
    ZEND_FE_END
};

static PHP_MINFO_FUNCTION(pam_cli)
{
    php_info_print_table_start();
    php_info_print_table_row(2, "PAM CLI helpers", "inotify, spawn, subreaper, peer credentials");
    php_info_print_table_end();
}

static zend_module_entry pam_cli_module_entry = {
    STANDARD_MODULE_HEADER,
    "pam_cli",
    pam_cli_functions,
    NULL,
    NULL,
    NULL,
    NULL,
    PHP_MINFO(pam_cli),
    PAMC_VERSION,
    STANDARD_MODULE_PROPERTIES,
};

static int (*previous_register_internal_extensions)(void);

bool pamc_cli_helpers = false;

bool pamc_tooling_lean = false;

static int pam_cli_register_internal_extensions(void)
{
    int lean = pamc_tooling_lean ? pamc_register_tooling_extensions() : 1;
    if (lean < 0) {
        return FAILURE;
    }
    if (lean > 0 && previous_register_internal_extensions != NULL && previous_register_internal_extensions() != SUCCESS) {
        return FAILURE;
    }
    /* The full tooling engine runs project code: it keeps the extension list
     * of a normal run, so only the lean one has these helpers (all optional). */
    if (!pamc_cli_helpers || !pamc_tooling_lean) {
        return SUCCESS;
    }
    return zend_register_internal_module(&pam_cli_module_entry) != NULL ? SUCCESS : FAILURE;
}

__attribute__((constructor)) static void pam_cli_install(void)
{
    previous_register_internal_extensions = php_register_internal_extensions_func;
    php_register_internal_extensions_func = pam_cli_register_internal_extensions;
}
