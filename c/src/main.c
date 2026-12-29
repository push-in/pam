/*
 * `pam` entry point: argument parsing and command dispatch.
 *
 * Fast paths (--version, help) never start PHP. Everything that runs PHP
 * goes through runtime.c; HTTP servers registered by the script are served by
 * server.c in the same process.
 *
 * Built with PAMC_FRONT (static bundle, c/mk/static.mk) this file is the
 * small bin/pam: it answers what needs no PHP and execs libexec/pam-engine,
 * the same file built without PAMC_FRONT, for everything else.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <time.h>
#include <unistd.h>

#include "pamc.h"
#include "hooks.h"

bool pamc_json_errors = false;

typedef struct { const char *name; const char *text; size_t length; } pamc_help_entry;
extern const pamc_help_entry pamc_help_entries[];
typedef struct { const char *name; const char *summary; } pamc_help_summary;
extern const pamc_help_summary pamc_help_summaries[];

static bool color_enabled(int fd);

/* Writes a help page with the styles of terminal::print_command_help (brand
 * title, muted summary, rule and descriptions, headings, commands, accented
 * options) when stderr takes color; the page text itself is plain. */
static void write_help_page(const char *text, size_t length)
{
    if (!color_enabled(STDERR_FILENO)) {
        fwrite(text, 1, length, stderr);
        return;
    }
    const char *section = "";
    size_t section_length = 0;
    for (const char *line = text, *end = text + length; line < end;) {
        const char *newline = memchr(line, '\n', (size_t) (end - line));
        int size = (int) ((newline == NULL ? end : newline) - line);
        const char *gap = size > 6 ? memmem(line + 6, (size_t) size - 6, "  ", 2) : NULL;
        if (line == text && size > 6 && strncmp(line, "PAM / ", 6) == 0 && gap != NULL) {
            int title = (int) (gap - line);
            fprintf(stderr, "\x1b[1;96m%.*s\x1b[0m  \x1b[2;37m%.*s\x1b[0m", title, line, size - title - 2, gap + 2);
        } else if (size > 0 && strncmp(line, "\xe2\x94\x80", 3) == 0) {
            fprintf(stderr, "\x1b[2;37m%.*s\x1b[0m", size, line);
        } else if (size > 0 && line[0] != ' ') {
            section = line;
            section_length = (size_t) size;
            fprintf(stderr, "\x1b[1;97m%.*s\x1b[0m", size, line);
        } else if (size > 2 && section_length == 5 && strncmp(section, "USAGE", 5) == 0
                   && strncmp(line, "  pam ", 6) == 0) {
            fprintf(stderr, "  \x1b[1;96mpam\x1b[0m %.*s", size - 6, line + 6);
        } else if (size > 34 && section_length == 7 && strncmp(section, "OPTIONS", 7) == 0 && line[33] == ' ') {
            fprintf(stderr, "  \x1b[96m%.31s\x1b[0m \x1b[2;37m%.*s\x1b[0m", line + 2, size - 34, line + 34);
        } else if (size > 2 && section_length == 8 && strncmp(section, "EXAMPLES", 8) == 0) {
            fprintf(stderr, "  \x1b[1;96m%.*s\x1b[0m", size - 2, line + 2);
        } else if (size > 2 && section_length == 8 && strncmp(section, "DISCOVER", 8) == 0) {
            fprintf(stderr, "  \x1b[2;37m%.*s\x1b[0m", size - 2, line + 2);
        } else {
            fwrite(line, 1, (size_t) size, stderr);
        }
        if (newline == NULL) {
            break;
        }
        fputc('\n', stderr);
        line = newline + 1;
    }
}

static bool print_named_help(const char *command);

/* Focused help goes to stderr, as the Rust CLI printed it. A catalog command
 * without a focused page gets the generic page of terminal::print_command_help.
 * A family member without a page of its own (make:controller, make:*,
 * production:certify) gets its family's page. */
bool pamc_print_command_help(const char *command)
{
    if (print_named_help(command)) {
        return true;
    }
    const char *colon = strchr(command, ':');
    char family[64];
    if (colon == NULL || colon == command || (size_t) (colon - command) >= sizeof family) {
        return false;
    }
    memcpy(family, command, (size_t) (colon - command));
    family[colon - command] = '\0';
    return print_named_help(family);
}

static bool print_named_help(const char *command)
{
    /* `pam new` is an alias of `pam init` (c/cli/src/Registry.php): one page */
    if (strcmp(command, "new") == 0) {
        command = "init";
    }
    for (const pamc_help_entry *entry = pamc_help_entries; entry->name != NULL; entry++) {
        if (strcmp(entry->name, command) == 0) {
            write_help_page(entry->text, entry->length);
            return true;
        }
    }
    for (const pamc_help_summary *entry = pamc_help_summaries; entry->name != NULL; entry++) {
        if (strcmp(entry->name, command) == 0) {
            char title[128];
            size_t length = strlen(command);
            if (length >= sizeof title) {
                return false;
            }
            for (size_t i = 0; i <= length; i++) {
                title[i] = command[i] >= 'a' && command[i] <= 'z' ? (char) (command[i] - 'a' + 'A') : command[i];
            }
            char page[1024];
            int size = snprintf(page, sizeof page,
                "PAM / %s  %s\n"
                "────────────────────────────────────────────────────────────\n"
                "\n"
                "USAGE\n"
                "  pam %s [options]\n"
                "\n"
                "DISCOVER\n"
                "  Run the command without options for contextual guidance.\n",
                title, entry->summary, command);
            if (size < 0 || (size_t) size >= sizeof page) {
                return false;
            }
            write_help_page(page, (size_t) size);
            return true;
        }
    }
    return false;
}

static const char *const error_remediation[] = {
    [PAMC_E_SCRIPT_UNAVAILABLE] = "check that the path exists and points to the intended file",
    [PAMC_E_NOT_A_FILE] = "check that the path exists and points to the intended file",
    [PAMC_E_DEVELOPMENT] = "fix the reported development error, then restart `pam dev`",
    [PAMC_E_CLUSTER] = "run `pam doctor`, inspect worker logs, then retry the command",
    [PAMC_E_COMMAND] = "run `pam --help` or `pam help <command>` for valid usage",
    [PAMC_E_DOCTOR] = "run `pam doctor --fix`, then repeat `pam doctor`",
    [PAMC_E_RUNTIME] = "run `pam doctor` and inspect the PHP runtime diagnostics",
    [PAMC_E_SERVER] = "inspect the server configuration and retry after `pam doctor`",
    [PAMC_E_NETWORK] = "check the network connection and proxy settings, then retry",
};

static const char *error_verification(pamc_error_kind kind)
{
    switch (kind) {
    case PAMC_E_SCRIPT_UNAVAILABLE:
    case PAMC_E_NOT_A_FILE:
        return "pam doctor";
    case PAMC_E_COMMAND:
        return "pam --help";
    default:
        return "pam doctor --json";
    }
}

static int error_exit_code(pamc_error_kind kind)
{
    return kind == PAMC_E_SCRIPT_UNAVAILABLE || kind == PAMC_E_NOT_A_FILE ? PAMC_EX_NOINPUT : PAMC_EX_SOFTWARE;
}

static bool color_enabled(int fd)
{
    const char *mode = getenv("PAM_COLOR");
    if (mode != NULL && strcmp(mode, "never") == 0) {
        return false;
    }
    if (getenv("NO_COLOR") != NULL) {
        return false;
    }
    if (mode != NULL && strcmp(mode, "always") == 0) {
        return true;
    }
    return isatty(fd) == 1;
}

static void json_write_string(FILE *out, const char *value)
{
    fputc('"', out);
    for (const unsigned char *p = (const unsigned char *) value; *p != '\0'; p++) {
        switch (*p) {
        case '"': fputs("\\\"", out); break;
        case '\\': fputs("\\\\", out); break;
        case '\n': fputs("\\n", out); break;
        case '\r': fputs("\\r", out); break;
        case '\t': fputs("\\t", out); break;
        default:
            if (*p < 0x20) {
                fprintf(out, "\\u%04x", *p);
            } else {
                fputc(*p, out);
            }
        }
    }
    fputc('"', out);
}

static int fail(pamc_error_kind kind, const char *remediation, const char *message)
{
    int exit_code = error_exit_code(kind);

    if (pamc_json_errors) {
        /* keys sorted, as the Rust CLI printed them */
        printf("{\n  \"errorCode\": %d,\n  \"exitCode\": %d,\n  \"message\": ", (int) kind, exit_code);
        json_write_string(stdout, message);
        printf(",\n  \"remediation\": ");
        json_write_string(stdout, remediation);
        printf(",\n  \"schema\": 1,\n  \"verificationCommand\": ");
        json_write_string(stdout, error_verification(kind));
        printf("\n}\n");
        fflush(stdout);
        return exit_code;
    }
    bool color = color_enabled(STDERR_FILENO);
    const char *danger = color ? "\x1b[1;31m" : "";
    const char *muted = color ? "\x1b[2m" : "";
    const char *reset = color ? "\x1b[0m" : "";
    fprintf(stderr, "%s× ERROR%s %s[PAM-E%03d]%s %s\n", danger, reset, muted, (int) kind, reset, message);
    fprintf(stderr, "%s  Fix: %s%s\n", muted, remediation, reset);
    fprintf(stderr, "%s  Verify: %s%s\n", muted, error_verification(kind), reset);
    return exit_code;
}

int pamc_fail(pamc_error_kind kind, const char *format, ...)
{
    char message[4096];
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(message, sizeof message, format, arguments);
    va_end(arguments);
    return fail(kind, error_remediation[kind], message);
}

int pamc_fail_with(pamc_error_kind kind, const char *remediation, const char *format, ...)
{
    char message[4096];
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(message, sizeof message, format, arguments);
    va_end(arguments);
    return fail(kind, remediation, message);
}

static const char *const warning_fix[] = {
    [PAMC_W_EXTENSION_ISOLATION] = "Drop --php-extension, --isolate-php-extensions and the extension profile on this "
                                   "build, and harden workers with disable_functions in an .ini file of "
                                   "PAM_PHP_INI_SCAN_DIR (docs/process-manager.md). A module pam does not ship "
                                   "loads only by an explicit extension= line there.",
    [PAMC_W_IO_THREADS] = "Unset PAM_IO_THREADS. For blocking calls keep requestTimeoutMs short, run enough workers "
                          "and move long work to a queue (docs/production.md).",
};

void pamc_warn(pamc_warning_kind kind, const char *format, ...)
{
    char message[1024];
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(message, sizeof message, format, arguments);
    va_end(arguments);
    bool color = color_enabled(STDERR_FILENO);
    const char *warning = color ? "\x1b[1;33m" : "";
    const char *muted = color ? "\x1b[2m" : "";
    const char *reset = color ? "\x1b[0m" : "";
    fprintf(stderr, "%s! WARNING%s %s[PAM-W%03d]%s %s\n", warning, reset, muted, (int) kind, reset, message);
    fprintf(stderr, "%s  Fix: %s%s\n", muted, warning_fix[kind], reset);
}

void pamc_warn_io_threads(void)
{
    /* 0 was the inline default of 2.2.25-2.2.28, which is what the C core does. */
    const char *threads = getenv("PAM_IO_THREADS");
    if (threads == NULL || *threads == '\0' || strcmp(threads, "0") == 0) {
        return;
    }
    pamc_warn(PAMC_W_IO_THREADS,
              "PAM_IO_THREADS has no effect since 2.2.29: each worker serves HTTP on its PHP thread, so a blocking "
              "call holds the worker's other connections until it returns or the request times out");
}

/* Banner on stderr, command list on stdout (as the Rust CLI printed them). */
typedef struct { const char *command; const char *description; } usage_row;

static void usage_group(bool color, const char *title, const usage_row *rows)
{
    fprintf(stderr, "%s%s%s\n", color ? "\x1b[1;97m" : "", title, color ? "\x1b[0m" : "");
    for (; rows->command != NULL; rows++) {
        if (color) {
            fprintf(stderr, "  \x1b[1;96m%-31s\x1b[0m \x1b[2;37m%s\x1b[0m\n", rows->command, rows->description);
        } else {
            fprintf(stderr, "  %-31s %s\n", rows->command, rows->description);
        }
    }
    fputc('\n', stderr);
}

/* terminal::print_help of the Rust CLI, on stderr. */
static void print_usage(void)
{
    static const usage_row runtime[] = {
        {"dev [script.php]", "Watch files and reload the application"},
        {"start [script.php]", "Run a supervised multi-worker cluster"},
        {"exec <script.php>", "Execute a PHP script explicitly"},
        {"composer [args...]", "Run the embedded Composer toolchain"},
        {"extensions [path]", "Explain a locked Composer PHP extension profile"},
        {"test [path]", "Run Pest or PHPUnit inside Pam"},
        {"up [script.php]", "Start and detach a managed application"},
        {"plan [pam.toml]", "Preview declarative reconciliation safely"},
        {"apply [pam.toml]", "Reconcile declarative applications"},
        {"ps | logs | monit", "Operate and observe managed applications"},
        {NULL, NULL},
    };
    static const usage_row observe[] = {
        {"doctor [path]", "Validate PHP, Composer, and runtime compatibility"},
        {"inspect [index.php]", "Print runtime capabilities as JSON"},
        {"routes [index.php]", "Print registered routes as JSON"},
        {"diagnostics [index.php]", "Print the complete runtime snapshot"},
        {"support [path]", "Create a bounded redacted support report"},
        {"heap | fibers | connections", "Inspect one diagnostics subsystem"},
        {"profile | trace", "Capture profiling or trace diagnostics"},
        {"top [admin-url] [--json]", "Stream live runtime metrics or NDJSON diagnostics"},
        {"dashboard [output.html]", "Create a private manager health dashboard"},
        {"dashboard:start|status|stop", "Operate the authenticated local live dashboard"},
        {"monit:history [name] [--json]", "Inspect bounded process resource history"},
        {"benchmark <url>", "Measure throughput and latency"},
        {NULL, NULL},
    };
    static const usage_row project[] = {
        {"new | init [directory]", "Create a guided PAM project"},
        {"info", "Describe the current project and active toolchain"},
        {"packages", "Explore official ecosystem capabilities"},
        {"add | remove <capability>", "Manage an official capability"},
        {"add | remove target <name>", "Change the targets of a PAM Native app (android, ios, android-tv)"},
        {"make:*", "Generate project-native source files"},
        {"format | lint", "Format and statically validate project code"},
        {"outdated", "Inspect direct dependency updates"},
        {"commands", "List application and package commands"},
        {"editor:install [editor]", "Install or print PAM language-editor integration"},
        {NULL, NULL},
    };
    static const usage_row ship[] = {
        {"build [directory]", "Build a self-contained production bundle"},
        {"package", "Create a signed platform distributable"},
        {"sign", "Validate release-signing configuration"},
        {"release [--check]", "Run every local release gate"},
        {"production certify", "Run the product-specific production certification suite"},
        {"distribution:verify <manifest>", "Verify signed clean-host evidence offline"},
        {"distribution:sign <draft>", "Sign validated clean-host evidence"},
        {"desktop <command>", "Develop and diagnose a Pam Desktop app"},
        {"mobile <command>", "Build, run, profile, and extend a native app"},
        {NULL, NULL},
    };
    static const usage_row usage[] = {
        {"<command> [options]", NULL},
        {"--json-errors <command> [options]", NULL},
        {"<script.php> [arguments...]", NULL},
        {"-r <code> [arguments...]", NULL},
    };
    static const usage_row discover[] = {
        {"pam help <command>", "Show focused help and examples"},
        {"pam --version", "Print the installed version"},
        {"pam self-update", "Install the latest verified release"},
    };
    bool color = color_enabled(STDERR_FILENO);
    const char *brand = color ? "\x1b[1;96m" : "";
    const char *heading = color ? "\x1b[1;97m" : "";
    const char *command = color ? "\x1b[1;96m" : "";
    const char *accent = color ? "\x1b[96m" : "";
    const char *muted = color ? "\x1b[2;37m" : "";
    const char *reset = color ? "\x1b[0m" : "";
    char version[32];
    snprintf(version, sizeof version, "v%s", PAMC_VERSION);
    /* The box is 60 columns wide inside; the version is right aligned. */
    const char *title = "  PAM  /  PHP ALWAYS IN MEMORY";
    int padding = 60 - (int) strlen(title) - (int) strlen(version);
    if (padding < 1) {
        padding = 1;
    }
    fprintf(stderr, "%s╭────────────────────────────────────────────────────────────╮%s\n", brand, reset);
    fprintf(stderr, "%s│%s%*s%s│%s\n", brand, title, padding, "", version, reset);
    fprintf(stderr, "%s│  Persistent PHP runtime, powered by C + Embed SAPI        │%s\n", brand, reset);
    fprintf(stderr, "%s╰────────────────────────────────────────────────────────────╯%s\n", brand, reset);
    fprintf(stderr, "\n%sUSAGE%s\n", heading, reset);
    for (size_t i = 0; i < sizeof usage / sizeof usage[0]; i++) {
        fprintf(stderr, "  %spam%s %s%s%s\n", command, reset, accent, usage[i].command, reset);
    }
    fputc('\n', stderr);
    usage_group(color, "RUNTIME", runtime);
    usage_group(color, "OBSERVE", observe);
    usage_group(color, "PROJECT", project);
    usage_group(color, "SHIP", ship);
    fprintf(stderr, "%sDISCOVER%s\n", heading, reset);
    for (size_t i = 0; i < sizeof discover / sizeof discover[0]; i++) {
        fprintf(stderr, "  %s%-25s%s %s%s%s\n", command, discover[i].command, reset, muted, discover[i].description, reset);
    }
    fprintf(stderr, "\n%sColor: automatic in terminals · NO_COLOR=1 or PAM_COLOR=never disables it%s\n", muted, reset);
}

/* ---- helpers ----------------------------------------------------------- */

#ifndef PAMC_FRONT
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
    return 0;
}

/* Appends one `name=value` line to PAM_INI_ENTRIES (read by native/pam_php.c). */
static int add_ini_entry(const char *directive)
{
    if (directive[0] == '\0' || strpbrk(directive, "\r\n") != NULL) {
        return pamc_fail(PAMC_E_COMMAND, "invalid -d directive");
    }
    const char *current = getenv("PAM_INI_ENTRIES");
    size_t current_length = current == NULL ? 0 : strlen(current);
    size_t length = current_length + strlen(directive) + 2;
    char *entries = malloc(length);
    if (entries == NULL) {
        return pamc_fail(PAMC_E_RUNTIME, "out of memory");
    }
    snprintf(entries, length, "%s%s\n", current == NULL ? "" : current, directive);
    setenv("PAM_INI_ENTRIES", entries, 1);
    free(entries);
    return 0;
}

/* Reads at most 64 MiB of PHP source from stdin. */
static char *read_stdin(size_t *length)
{
    const size_t limit = 64u * 1024u * 1024u;
    size_t capacity = 64 * 1024, used = 0;
    char *buffer = malloc(capacity);
    if (buffer == NULL) {
        return NULL;
    }
    for (;;) {
        if (used == capacity) {
            if (capacity > limit) {
                free(buffer);
                errno = EFBIG;
                return NULL;
            }
            capacity *= 2;
            char *grown = realloc(buffer, capacity);
            if (grown == NULL) {
                free(buffer);
                return NULL;
            }
            buffer = grown;
        }
        ssize_t got = read(STDIN_FILENO, buffer + used, capacity - used);
        if (got == 0) {
            break;
        }
        if (got < 0) {
            if (errno == EINTR) {
                continue;
            }
            free(buffer);
            return NULL;
        }
        used += (size_t) got;
    }
    if (used > limit) {
        free(buffer);
        errno = EFBIG;
        return NULL;
    }
    *length = used;
    return buffer;
}

/* Set by the tooling CLI (PAM_EXEC_ISOLATED=1) for Composer bin proxies and
 * PHARs. run_script also skips the preload for those by path
 * (pamc_runtime_script_is_tool), which reaches the workers a tool starts with
 * PHP_BINARY: the variable is not passed on to them. */
static bool skip_composer_preload;

/* sanitize_package_command_environment of src/main.rs: a package executable
 * (PAM_PACKAGE_COMMAND=1) that re-enters pam keeps the private loader path
 * until the embedded runtime is up; the script and its children must see the
 * host toolchain instead. */
static void sanitize_package_command_environment(void)
{
    if (getenv("PAM_PACKAGE_COMMAND") == NULL) {
        return;
    }
    unsetenv("LD_LIBRARY_PATH");
    unsetenv("DYLD_LIBRARY_PATH");
    unsetenv("PAM_PACKAGE_COMMAND");
}

/* Runs a script file and, when it registered an HTTP server, serves it. */
/* A script's fclose(STDOUT) closes fd 1 like php-cli (card #418). The server
 * that script starts must not hand fd 0, 1 or 2 to a connection: a closed one
 * gets /dev/null before the listeners open (a handler's fclose(STDOUT) closes
 * only its copy, pam_php_set_stdio_closes_descriptors is off by then). */
static void serve_with_standard_descriptors(void)
{
    for (int fd = 0; fd <= 2; fd++) {
        if (fcntl(fd, F_GETFD) >= 0 || errno != EBADF) {
            continue;
        }
        int null = open("/dev/null", fd == 0 ? O_RDONLY : O_WRONLY);
        if (null >= 0 && null != fd) {
            dup2(null, fd);
            close(null);
        }
    }
}

static int run_script(const char *script, char **arguments, int argument_count)
{
    pamc_runtime_options options = {
        .script = script,
        .arguments = arguments,
        .argument_count = argument_count,
        /* a symfony/runtime front controller loads the autoloader itself and
         * runs nothing when it is already loaded (#1117); a tool script (in
         * the vendor-dir, or a phar) bootstraps itself like under php */
        .preload_composer = !skip_composer_preload && !pamc_script_uses_autoload_runtime(script)
            && !pamc_runtime_script_is_tool(script),
    };
    int status = pamc_runtime_start(&options);
    if (status != 0) {
        return pamc_fail(PAMC_E_RUNTIME, "PHP initialization failed with status %d", status);
    }
    sanitize_package_command_environment();
    /* pamc_runtime_load() took the boot snapshot: what the application opened
     * since, a cluster (PAM_WORKERS) closes before forking
     * (pamc_cluster_prepare_fork). */
    pam_php_set_stdio_closes_descriptors(1);
    status = pamc_runtime_execute(script);
    pam_php_set_stdio_closes_descriptors(0);
    if (status == 0) {
        size_t length = 0;
        char *json = pamc_runtime_server_config(&length);
        if (json != NULL) {
            pamc_server_config config;
            if (pamc_server_config_parse(json, length, &config) != 0) {
                pam_php_string_free(json);
                pamc_runtime_stop();
                return pamc_fail(PAMC_E_SERVER, "invalid server configuration from PHP");
            }
            if (config.workers > 1) {
                int prepared = pamc_cluster_prepare_fork();
                if (prepared != 0) {
                    pam_php_string_free(json);
                    pamc_runtime_stop();
                    return prepared;
                }
            }
            pamc_hook_configure(json, length, &config);
            pam_php_string_free(json);
            serve_with_standard_descriptors();
            status = pamc_server_run(&config);
        }
    }
    pamc_runtime_stop();
    return status;
}

/* `php -` semantics: the code is staged in a private temporary file. */
/* With usage_when_empty (`pam` without arguments) empty stdin prints the usage, as src/main.rs did. */
static int run_stdin_script(char **arguments, int argument_count, bool usage_when_empty)
{
    size_t length = 0;
    char *source = read_stdin(&length);
    if (source == NULL) {
        return pamc_fail(PAMC_E_COMMAND, "cannot read PHP script from stdin: %s", strerror(errno));
    }
    if (usage_when_empty && length == 0) {
        free(source);
        print_usage();
        return 0;
    }
    const char *directory = getenv("TMPDIR");
    char path[PATH_MAX];
    struct timespec now;
    clock_gettime(CLOCK_REALTIME, &now);
    snprintf(path, sizeof path, "%s/pam-stdin-%d-%lld%09ld.php", directory != NULL && directory[0] != '\0' ? directory : "/tmp",
             (int) getpid(), (long long) now.tv_sec, now.tv_nsec);
    int fd = open(path, O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
    if (fd < 0) {
        free(source);
        return pamc_fail(PAMC_E_COMMAND, "cannot stage PHP script from stdin: %s", strerror(errno));
    }
    size_t written = 0;
    while (written < length) {
        ssize_t n = write(fd, source + written, length - written);
        if (n < 0 && errno == EINTR) {
            continue;
        }
        if (n <= 0) {
            close(fd);
            unlink(path);
            free(source);
            return pamc_fail(PAMC_E_COMMAND, "cannot stage PHP script from stdin: %s", strerror(errno));
        }
        written += (size_t) n;
    }
    close(fd);
    free(source);
    int status = run_script(path, arguments, argument_count);
    unlink(path);
    return status;
}

static int run_code(const char *code, char **arguments, int argument_count)
{
    char cwd[PATH_MAX];
    if (getcwd(cwd, sizeof cwd) == NULL) {
        return pamc_fail(PAMC_E_COMMAND, "cannot resolve current directory: %s", strerror(errno));
    }
    char logical[PATH_MAX + 32];
    snprintf(logical, sizeof logical, "%s/Command line code", cwd);
    pamc_runtime_options options = {
        .script = logical,
        .argv0 = "Standard input code",
        .arguments = arguments,
        .argument_count = argument_count,
        .preload_composer = true,
    };
    int status = pamc_runtime_start(&options);
    if (status != 0) {
        return pamc_fail(PAMC_E_RUNTIME, "PHP initialization failed with status %d", status);
    }
    const char *source = code;
    if (strncmp(source, "<?php", 5) == 0) {
        source += 5;
    }
    pam_php_set_stdio_closes_descriptors(1);
    status = pamc_runtime_eval_main(source, strlen(source));
    pam_php_set_stdio_closes_descriptors(0);
    pamc_runtime_stop();
    return status;
}

#endif /* !PAMC_FRONT */

/* Tooling commands: implemented in PHP under share/pam/cli (c/cli). */
static bool is_tooling_command(const char *name)
{
    /* every catalog command except exec (src/catalog.rs), plus the hidden ones */
    static const char *const commands[] = {
        "new", "init", "info", "doctor", "support", "clean", "dev", "run", "logs", "daemon", "scale", "save",
        "resurrect", "startup", "monit", "dashboard", "apply", "plan", "config:check", "deploy", "deploy:history",
        "deploy:remote", "rollback", "traffic:start", "traffic:set", "traffic:promote", "traffic:abort",
        "traffic:status", "traffic:evaluate", "traffic:stop", "commands", "packages", "add", "remove", "outdated",
        "composer", "extensions", "format", "lint", "test", "views:check", "benchmark", "profile", "build",
        "package", "release", "release:verify", "up", "ps", "status", "describe", "reload", "restart",
        "stop", "delete", "inspect", "routes", "diagnostics", "timeline", "top", "cache:purge", "catalog",
        "completion", "editor:install", "self-update", "docs:generate", "serve", "heap", "fibers", "connections",
        "trace", "production", "desktop", "mobile", "sign",
        /* hidden: part B process manager and dashboard (pamd, its local runner, the live dashboard,
           the release traffic ingress) */
        "__pamd", "__manager_local", "__manager_dashboard_server", "__traffic_proxy", NULL,
    };
    for (size_t i = 0; commands[i] != NULL; i++) {
        if (strcmp(name, commands[i]) == 0) {
            return true;
        }
    }
    return strncmp(name, "make:", 5) == 0 || strncmp(name, "dashboard:", 10) == 0
        || strncmp(name, "monit:", 6) == 0 || strncmp(name, "distribution:", 13) == 0;
}

/* Tooling commands answered in C: the status, or -1 to run the PHP command. */
static int native_tooling(char **arguments, int argument_count)
{
    int status = pamc_cli_native(arguments, argument_count);
    return status >= 0 ? status : pamc_cli_text(arguments, argument_count);
}

/* A name a project could register (pam.json or package `extra.pam.commands`). */
static bool is_command_name(const char *name)
{
    if (name[0] == '\0' || strlen(name) > 96) {
        return false;
    }
    for (const char *p = name; *p != '\0'; p++) {
        if (!((*p >= 'a' && *p <= 'z') || (*p >= '0' && *p <= '9') || *p == ':' || *p == '-' || *p == '_')) {
            return false;
        }
    }
    return true;
}

/* True when the current directory is inside something project discovery recognizes. */
static bool inside_project(void)
{
    static const char *const markers[] = { "pam.json", "pam-native.json", "artisan", "composer.json", NULL };
    char directory[PATH_MAX];
    if (getcwd(directory, sizeof directory) == NULL) {
        return false;
    }
    for (;;) {
        for (size_t i = 0; markers[i] != NULL; i++) {
            char path[PATH_MAX + 32];
            struct stat info;
            snprintf(path, sizeof path, "%s/%s", strcmp(directory, "/") == 0 ? "" : directory, markers[i]);
            if (stat(path, &info) == 0 && S_ISREG(info.st_mode)) {
                return true;
            }
        }
        char *slash = strrchr(directory, '/');
        if (slash == NULL || strcmp(directory, "/") == 0) {
            return false;
        }
        slash[slash == directory ? 1 : 0] = '\0';
    }
}

#ifndef PAMC_FRONT
/*
 * Tooling commands that run project code inside the tooling PHP get every
 * extension and the runtime prelude: the observe commands when they boot an
 * existing app script, and the doctor audit, which loads the project's
 * Composer autoloader and reports on its own engine (Doctor.php re-executes
 * itself with PAM_CLI_FULL_ENGINE=1 once its arguments and project checked
 * out). Everything else, those commands' errors included, starts a lean PHP
 * (pamc_tooling_lean): about half the startup.
 */
static bool tooling_runs_project_code(char **arguments, int argument_count)
{
    static const char *const observe[] = {
        "inspect", "routes", "diagnostics", "heap", "fibers", "connections", "profile", "trace", NULL,
    };
    const char *full = getenv("PAM_CLI_FULL_ENGINE");
    if (full != NULL) {
        bool requested = strcmp(full, "1") == 0;
        unsetenv("PAM_CLI_FULL_ENGINE");
        if (requested) {
            return true;
        }
    }
    for (size_t i = 0; observe[i] != NULL; i++) {
        if (strcmp(arguments[0], observe[i]) == 0) {
            /* Observe::run: the script is the first argument (index.php by default) */
            struct stat info;
            return stat(argument_count > 1 ? arguments[1] : "index.php", &info) == 0 && S_ISREG(info.st_mode);
        }
    }
    return false;
}

/* Runs share/pam/cli/bin/pam-cli.php with argv = [command, args...] (no Composer preload). */
static int run_tooling(char **arguments, int argument_count)
{
    const char *root = pamc_install_root();
    char script[PATH_MAX];
    snprintf(script, sizeof script, "%s/share/pam/cli/bin/pam-cli.php", root == NULL ? "." : root);
    if (pamc_json_errors) {
        setenv("PAM_CLI_JSON_ERRORS", "1", 1);
    }
    pamc_runtime_options options = {
        .script = script,
        .arguments = arguments,
        .argument_count = argument_count,
        .preload_composer = false,
    };
    pamc_cli_helpers = true;
    pamc_tooling_lean = !tooling_runs_project_code(arguments, argument_count);
    int status = pamc_tooling_lean ? pamc_runtime_start_engine(&options) : pamc_runtime_start(&options);
    if (status != 0) {
        pamc_runtime_stop();
        return pamc_fail(PAMC_E_RUNTIME, "PHP initialization failed with status %d", status);
    }
    sanitize_package_command_environment();
    status = pamc_runtime_execute(script);
    if (pamc_tooling_lean) {
        pamc_runtime_finish();
    } else {
        pamc_runtime_stop();
    }
    return status;
}

#endif /* !PAMC_FRONT */

/* pam --version; --verbose adds where the install keeps the licenses of the
 * software it bundles (share/pam/THIRD-PARTY-NOTICES, card #533). */
static int print_version(bool verbose)
{
    printf("pam %s\n", PAMC_VERSION);
    if (verbose) {
        const char *root = pamc_install_root();
        char notices[PATH_MAX];
        snprintf(notices, sizeof notices, "%s/share/pam/THIRD-PARTY-NOTICES", root == NULL ? "." : root);
        printf("license: Apache-2.0\nthird-party notices: %s%s\n", notices,
               access(notices, R_OK) == 0 ? "" : " (missing from this install)");
    }
    return 0;
}

/* Called as `php` (#528): the install's bin/php launcher exports
 * PAM_AS_PHP=1, and a `php` link to bin/pam keeps that argv[0]. Then
 * --version answers like the PHP CLI, which IDEs read to detect PHP; `pam
 * --version` stays the PAM version. The engine drops the marker
 * (`consume`) so the processes the script starts do not inherit it. */
static bool invoked_as_php(const char *argv0, bool consume)
{
    const char *marker = getenv("PAM_AS_PHP");
    bool as_php = marker != NULL && strcmp(marker, "1") == 0;
    if (consume) {
        unsetenv("PAM_AS_PHP");
    }
    const char *name = argv0 == NULL ? NULL : strrchr(argv0, '/');
    name = name == NULL ? argv0 : name + 1;
    return as_php || (name != NULL && strcmp(name, "php") == 0);
}

#ifndef PAMC_FRONT
/* The value of an engine flag that takes one: `-c<v>`/`--php-ini=<v>` carry
 * it, `-c <v>`/`--php-ini <v>` take the next argument. `*consumed` is the
 * number of arguments used; NULL when the value is missing. */
static const char *engine_flag_value(int argc, char **argv, int index, const char *attached, int *consumed)
{
    if (attached != NULL) {
        *consumed = 1;
        return attached;
    }
    *consumed = 2;
    return index + 1 < argc ? argv[index + 1] : NULL;
}

/* Matches `argument` against a php-cli engine flag in its short (`-c`,
 * `-c<v>`) and long (`--php-ini`, `--php-ini=<v>`) forms. `*attached` gets the
 * value carried in the same argument, or NULL. */
static bool engine_flag(const char *argument, const char *short_form, const char *long_form, const char **attached)
{
    size_t short_length = strlen(short_form);
    size_t long_length = strlen(long_form);
    *attached = NULL;
    if (strcmp(argument, short_form) == 0 || strcmp(argument, long_form) == 0) {
        return true;
    }
    if (strncmp(argument, short_form, short_length) == 0 && argument[1] != '-') {
        *attached = argument + short_length;
        return true;
    }
    if (strncmp(argument, long_form, long_length) == 0 && argument[long_length] == '=') {
        *attached = argument + long_length + 1;
        return true;
    }
    return false;
}

/* php-cli engine flags (-n/--no-php-ini, -c/--php-ini, -d/--define): before
 * the script, and after -l as php-cli also takes them there (`php -l -n -d
 * display_errors=On -f x.php`, the VS Code PHP validator, #528). Symfony Flex
 * runs its auto-scripts with `--php-ini=<loaded ini>` (#1135). Returns
 * non-zero on a bad flag. */
static int parse_engine_flags(int argc, char **argv, int *cursor)
{
    int index = *cursor;
    for (;;) {
        const char *argument = index < argc ? argv[index] : "-";
        const char *attached = NULL;
        int consumed = 1;
        if (strcmp(argument, "-n") == 0 || strcmp(argument, "--no-php-ini") == 0) {
            unsetenv("PHPRC");
            setenv("PHP_INI_SCAN_DIR", "", 1);
            setenv("PAM_INI_IGNORE", "1", 1);
            index++;
            continue;
        }
        if (engine_flag(argument, "-c", "--php-ini", &attached)) {
            const char *name = argument[1] == '-' ? "--php-ini" : "-c";
            const char *path = engine_flag_value(argc, argv, index, attached, &consumed);
            if (path == NULL) {
                return pamc_fail(PAMC_E_COMMAND, "%s requires a php.ini path", name);
            }
            if (path[0] == '\0' || strpbrk(path, "\r\n") != NULL) {
                return pamc_fail(PAMC_E_COMMAND, "invalid %s php.ini path", name);
            }
            setenv("PHPRC", path, 1);
            index += consumed;
            continue;
        }
        if (engine_flag(argument, "-d", "--define", &attached)) {
            const char *name = argument[1] == '-' ? "--define" : "-d";
            const char *directive = engine_flag_value(argc, argv, index, attached, &consumed);
            if (directive == NULL) {
                return pamc_fail(PAMC_E_COMMAND, "%s requires name=value", name);
            }
            int failed = add_ini_entry(directive);
            if (failed != 0) {
                return failed;
            }
            index += consumed;
            continue;
        }
        *cursor = index;
        return 0;
    }
}

/* php-cli -v/-m/-i/--ini ('I') and -l: the bare engine, without the PAM
 * runtime prelude or the Composer autoload, like the PHP CLI. */
static int run_engine_info(char mode, char **files, int file_count)
{
    pamc_runtime_options options = {
        .script = file_count > 0 ? files[0] : "Standard input code",
        .arguments = files + (file_count > 0 ? 1 : 0),
        .argument_count = file_count > 0 ? file_count - 1 : 0,
        .preload_composer = false,
    };
    int status = pamc_runtime_start_engine(&options);
    if (status != 0) {
        pamc_runtime_stop();
        return pamc_fail(PAMC_E_RUNTIME, "PHP initialization failed with status %d", status);
    }
    status = mode == 'l' ? pam_php_lint(files, file_count) : pam_php_cli_info(mode);
    pamc_runtime_stop();
    return status;
}
#endif

#ifdef PAMC_FRONT
static int exec_engine(char **argv)
{
    const char *root = pamc_install_root();
    char engine[PATH_MAX];
    snprintf(engine, sizeof engine, "%s/libexec/pam-engine", root == NULL ? "." : root);
    execv(engine, argv);
    return pamc_fail(PAMC_E_RUNTIME, "cannot run %s: %s", engine, strerror(errno));
}

/* Same answers as the engine's main() below for these arguments; anything
 * else, engine flags and scripts included, goes to the engine unchanged. */
int main(int argc, char **argv)
{
    if (invoked_as_php(argv[0], false)) {
        return exec_engine(argv); /* the engine answers as the PHP CLI */
    }
    int index = 1;
    const char *format = getenv("PAM_ERROR_FORMAT");
    pamc_json_errors = format != NULL && strcmp(format, "json") == 0;
    if (index < argc && strcmp(argv[index], "--json-errors") == 0) {
        pamc_json_errors = true;
        index++;
    }
    if (index >= argc) {
        if (index == 1 && isatty(STDIN_FILENO) == 1) {
            print_usage();
            return 0;
        }
        return exec_engine(argv);
    }
    const char *command = argv[index];
    if (strcmp(command, "--help") == 0 || strcmp(command, "-h") == 0) {
        print_usage();
        return 0;
    }
    if (strcmp(command, "help") == 0) {
        if (index + 1 < argc) {
            if (!pamc_print_command_help(argv[index + 1])) {
                return pamc_fail(PAMC_E_COMMAND, "no focused help is available for \"%s\"", argv[index + 1]);
            }
            return 0;
        }
        print_usage();
        return 0;
    }
    if (strcmp(command, "--version") == 0 || strcmp(command, "-V") == 0) {
        return print_version(index + 1 < argc && strcmp(argv[index + 1], "--verbose") == 0);
    }
    /* engine flags (-r, -n, -c, -d, -f, -) are parsed by the engine before any
     * project command lookup: never answer them here */
    if (is_tooling_command(command)
        || (command[0] != '-' && is_command_name(command) && access(command, F_OK) != 0 && inside_project())) {
        int status = native_tooling(argv + index, argc - index);
        if (status >= 0) {
            return status;
        }
    }
    return exec_engine(argv);
}
#else
int main(int argc, char **argv)
{
#ifdef __APPLE__
    pamc_compat_startup(argv);
#endif
    /* PAM_WORKER=1 names a pam start worker, and pam start sets it again: a
     * command a worker runs (`pam bin/console`, `pam -r`, `pam composer`) is
     * not one, and keeps the embed or cli SAPI (#1481). */
    unsetenv("PAM_WORKER");
    int index = 1;
    const char *format = getenv("PAM_ERROR_FORMAT");
    pamc_json_errors = format != NULL && strcmp(format, "json") == 0;
    bool as_php = invoked_as_php(argv[0], true);

    if (index >= argc) {
        if (isatty(STDIN_FILENO) != 1) {
            return run_stdin_script(NULL, 0, true);
        }
        print_usage();
        return 0;
    }
    if (strcmp(argv[index], "--json-errors") == 0) {
        pamc_json_errors = true;
        index++;
        if (index >= argc) {
            return pamc_fail(PAMC_E_COMMAND, "--json-errors requires a command or PHP script");
        }
    }

    /* php-cli compatible engine flags before the script. */
    int flags_failed = parse_engine_flags(argc, argv, &index);
    if (flags_failed != 0) {
        return flags_failed;
    }
    if (index >= argc) {
        return run_stdin_script(NULL, 0, false);
    }

    const char *command = argv[index];
    /* php-cli flags that inspect the engine without running code (#528) */
    if (strcmp(command, "-v") == 0 || (as_php && strcmp(command, "--version") == 0)) {
        return run_engine_info('v', NULL, 0);
    }
    if (strcmp(command, "-m") == 0 || strcmp(command, "--modules") == 0) {
        return run_engine_info('m', NULL, 0);
    }
    if (strcmp(command, "-i") == 0 || strcmp(command, "--info") == 0) {
        return run_engine_info('i', NULL, 0);
    }
    if (strcmp(command, "--ini") == 0) {
        return run_engine_info('I', NULL, 0);
    }
    if (strcmp(command, "-l") == 0 || strcmp(command, "--syntax-check") == 0) {
        index++;
        int failed = parse_engine_flags(argc, argv, &index);
        if (failed != 0) {
            return failed;
        }
        if (index < argc && strcmp(argv[index], "-f") == 0) {
            index++;
            if (index >= argc) {
                return pamc_fail(PAMC_E_COMMAND, "-f requires a PHP script");
            }
            return run_engine_info('l', argv + index, 1);
        }
        if (index < argc && strcmp(argv[index], "--") == 0) {
            index++;
        }
        return run_engine_info('l', argv + index, argc - index);
    }
    /* `php -- args`: the script comes from stdin, every later argument is the script's */
    if (strcmp(command, "--") == 0) {
        return run_stdin_script(argv + index + 1, argc - index - 1, false);
    }
    /* `php -f file -- args` drops that "--" (without -f, `php file -- a` keeps it) */
    bool explicit_file = false;
    if (strcmp(command, "-f") == 0) {
        index++;
        if (index >= argc) {
            return pamc_fail(PAMC_E_COMMAND, "-f requires a PHP script");
        }
        command = argv[index];
        explicit_file = true;
    }
    if (strcmp(command, "-") == 0) {
        index++;
        if (index < argc && strcmp(argv[index], "--") == 0) {
            index++;
        }
        return run_stdin_script(argv + index, argc - index, false);
    }
    if (strcmp(command, "--help") == 0 || strcmp(command, "-h") == 0) {
        print_usage();
        return 0;
    }
    if (strcmp(command, "help") == 0) {
        if (index + 1 < argc) {
            if (!pamc_print_command_help(argv[index + 1])) {
                return pamc_fail(PAMC_E_COMMAND, "no focused help is available for \"%s\"", argv[index + 1]);
            }
            return 0;
        }
        print_usage();
        return 0;
    }
    if (strcmp(command, "--version") == 0 || strcmp(command, "-V") == 0) {
        return print_version(index + 1 < argc && strcmp(argv[index + 1], "--verbose") == 0);
    }
    if (strcmp(command, "-r") == 0) {
        if (index + 1 >= argc) {
            return pamc_fail(PAMC_E_COMMAND, "-r requires PHP code");
        }
        if (pamc_cli_project_first(NULL)) {
            return run_tooling(argv + index, argc - index); /* reports the registration error */
        }
        int first = index + 2;
        if (first < argc && strcmp(argv[first], "--") == 0) {
            first++; /* `php -r code -- args`: the "--" is not one of the script's arguments */
        }
        return run_code(argv[index + 1], argv + first, argc - first);
    }
    if (strcmp(command, "start") == 0 || (strcmp(command, "cache:purge") == 0 && pamc_cache_purge_main != NULL)) {
        /* PAM_PROJECT_CHECKED: the PHP CLI already resolved project commands and handed the command back */
        bool checked = getenv("PAM_PROJECT_CHECKED") != NULL;
        unsetenv("PAM_PROJECT_CHECKED");
        if (!checked && pamc_cli_project_first(command)) {
            int status = native_tooling(argv + index, argc - index);
            return status >= 0 ? status : run_tooling(argv + index, argc - index);
        }
    }
    if ((strcmp(command, "start") == 0 || strcmp(command, "exec") == 0 || strcmp(command, "cache:purge") == 0)
        && index + 1 < argc && (strcmp(argv[index + 1], "--help") == 0 || strcmp(argv[index + 1], "-h") == 0)
        && pamc_print_command_help(command)) {
        return 0; /* `pam <command> --help` is `pam help <command>` */
    }
    if (strcmp(command, "start") == 0) {
        return pamc_start_main(argc - index - 1, argv + index + 1);
    }
    if (strcmp(command, "cache:purge") == 0 && pamc_cache_purge_main != NULL) {
        return pamc_cache_purge_main(argc - index - 1, argv + index + 1);
    }
    if (strcmp(command, "__traffic_proxy") == 0 && pamc_traffic_proxy_main != NULL) {
        return pamc_traffic_proxy_main(argc - index - 1, argv + index + 1);
    }
    bool exec_command = false;
    if (strcmp(command, "exec") == 0) {
        const char *isolated = getenv("PAM_EXEC_ISOLATED");
        skip_composer_preload = isolated != NULL && strcmp(isolated, "1") == 0;
        unsetenv("PAM_EXEC_ISOLATED");
        if (index + 1 >= argc) {
            return pamc_fail(PAMC_E_COMMAND, "exec requires a PHP script");
        }
        command = argv[++index];
        exec_command = true;
    } else if (is_tooling_command(command)) {
        int status = native_tooling(argv + index, argc - index);
        return status >= 0 ? status : run_tooling(argv + index, argc - index);
    } else if (is_command_name(command) && access(command, F_OK) != 0 && inside_project()) {
        /* maybe a command registered by the project or one of its packages */
        int status = native_tooling(argv + index, argc - index);
        return status >= 0 ? status : run_tooling(argv + index, argc - index);
    }

    if (pamc_cli_project_first(NULL)) {
        return run_tooling(argv + index - (exec_command ? 1 : 0), argc - index + (exec_command ? 1 : 0));
    }
    char script[PATH_MAX];
    int failed = resolve_script(command, script);
    if (failed != 0) {
        return failed;
    }
    const char *name = strrchr(script, '/');
    if (!exec_command && strcmp(name == NULL ? script : name + 1, "artisan") == 0) {
        /* enter_artisan_console_identity of src/main.rs: `pam artisan ...`
         * runs with PHP CLI identity, like `pam start artisan`. Laravel only
         * detects the console for the cli/phpdbg SAPIs, and packages register
         * their Artisan commands only when runningInConsole() is true. */
        if (index + 1 < argc && strcmp(argv[index + 1], "pam:octane") == 0 && !pamc_enable_server_opcache()) {
            return pamc_fail(PAMC_E_RUNTIME, "out of memory");
        }
        setenv("PAM_CLI_MODE", "1", 1);
        setenv("APP_RUNNING_IN_CONSOLE", "true", 0);
    }
    int first = index + 1;
    if (explicit_file && first < argc && strcmp(argv[first], "--") == 0) {
        first++;
    }
    return run_script(script, argv + first, argc - first);
}
#endif /* PAMC_FRONT */
