/*
 * Tooling commands answered in C (cli_native*.c), byte for byte as the PHP
 * commands under c/cli/src print them.
 *
 * Every native command handles the argument lists and inputs it is sure
 * about and returns CN_FALLBACK for anything else, before anything is
 * written: output goes to cn_out/cn_err and reaches the terminal only when
 * the command returns an exit status. Only libc: the small front binary of
 * the static bundle links these files without PHP.
 */
#ifndef PAMC_CLI_NATIVE_H
#define PAMC_CLI_NATIVE_H

#include <stdbool.h>
#include <stddef.h>

#define CN_FALLBACK (-1)

/* pamc_error_kind / Fail kinds */
enum { CN_E_SCRIPT_UNAVAILABLE = 1, CN_E_NOT_A_FILE = 2, CN_E_DEVELOPMENT = 3, CN_E_COMMAND = 5 };

typedef struct { const char *path; int kind; } cnd_artifact;
typedef struct { const char *name; const char *type; int has_default; long long value; const char *text; } cnd_field;

/* ---- output ------------------------------------------------------------- */

typedef struct {
    char *data;
    size_t length;
    size_t capacity;
} cn_buf;

extern cn_buf cn_out;
extern cn_buf cn_err;

void cn_put(cn_buf *buffer, const char *text, size_t length);
void cn_puts(cn_buf *buffer, const char *text);
void cn_printf(cn_buf *buffer, const char *format, ...) __attribute__((format(printf, 2, 3)));
char *cn_strdup_printf(const char *format, ...) __attribute__((format(printf, 1, 2)));

/* Io colors (PAM_COLOR, NO_COLOR, TERM=dumb, then the TTY), per stream. */
bool cn_color(bool stderr_stream);
/* Io::paint into the buffer: "\e[<code>m<text>\e[0m" with colors, else the text. */
void cn_paint(cn_buf *buffer, const char *text, const char *code, bool stderr_stream);
#define CN_BRAND "1;96"
#define CN_HEADING "1;97"
#define CN_MUTED "2;37"
#define CN_COMMAND "1;96"
#define CN_RULE "────────────────────────────────────────────────────────────"

/* Fail::report into the buffers; the exit code, or CN_FALLBACK (json errors
 * with a message that is not UTF-8). */
int cn_fail(int kind, const char *format, ...) __attribute__((format(printf, 2, 3)));
/* Same for an already formatted message of the given length. */
int cn_fail_message(int kind, const char *message, size_t length);

/* ---- JSON (PHP json_decode / json_encode semantics) ----------------------- */

enum { JN_NULL, JN_FALSE, JN_TRUE, JN_INT, JN_FLOAT, JN_STRING, JN_ARRAY, JN_OBJECT };

typedef struct jn {
    int type;
    long long integer;
    char *string;          /* JN_STRING: bytes (NUL terminated, may hold NULs) */
    size_t length;         /* JN_STRING: bytes; JN_ARRAY/JN_OBJECT: items */
    size_t capacity;
    struct jn **items;
    char **keys;           /* JN_OBJECT */
    size_t *key_lengths;
} jn;

/*
 * Decodes like json_decode($text, ..., $depth): NULL for invalid JSON and
 * for anything whose PHP value this decoder does not model exactly (big
 * integers, duplicate or numeric or NUL keys, nesting past the depth), so
 * callers fall back. Floats decode as JN_FLOAT (value not kept).
 */
jn *jn_parse(const char *text, size_t length, int depth);
jn *jn_get(const jn *object, const char *key);   /* object member or NULL */
bool jn_has(const jn *object, const char *key);
bool jn_is_list(const jn *value);                 /* PHP array_is_list after an assoc decode */

jn *jn_new(int type);
jn *jn_int(long long value);
jn *jn_bool(bool value);
jn *jn_str(const char *text);
jn *jn_strn(const char *text, size_t length);
void jn_push(jn *array, jn *value);
void jn_set(jn *object, const char *key, jn *value);  /* appends */
void jn_sort(jn *value);                               /* Json::sorted: object keys in byte order, recursively */

/* json_encode with JSON_UNESCAPED_SLASHES|UNESCAPED_UNICODE (+ PRETTY_PRINT at
 * two spaces, as Json::pretty): false when a string is not valid UTF-8 or a
 * float is present (callers fall back). */
bool jn_encode(cn_buf *buffer, const jn *value, bool pretty);
bool jn_encode_string(cn_buf *buffer, const char *text, size_t length);

/* ---- files -------------------------------------------------------------- */

/* A path PHP's plain-file functions treat as this file system path, with
 * nothing realpath() resolves differently ("." components, wrappers, ...). */
bool cn_plain_path(const char *path);
/* PHP realpath(): false when it does not resolve. Only for cn_plain_path paths. */
bool cn_realpath(const char *path, char *resolved);
bool cn_is_file(const char *path);
bool cn_is_dir(const char *path);
bool cn_is_link(const char *path);
bool cn_exists(const char *path);
/* Paths::join */
void cn_join(char *out, const char *base, const char *relative);
/* Paths::startsWith (whole components) */
bool cn_starts_with_path(const char *path, const char *prefix);
/* Whole file; NULL when it cannot be read (errno set). */
char *cn_read_file(const char *path, size_t *length, size_t limit);
bool cn_utf8_valid(const char *text, size_t length);
size_t cn_utf8_length(const char *text, size_t length);
/* "<strerror> (os error N)" for Args::osError */
const char *cn_os_error(const char *path);
/* Text::bytes */
void cn_bytes(char *out, size_t size, long long bytes);

/* ---- projects ----------------------------------------------------------- */

typedef struct {
    char root[4096];
    int kind;
} cn_project;

typedef struct {
    char *name;
    char *description;
} cn_command;

/* Project::discover($start): 1 found, 0 none, CN_FALLBACK. */
int cn_project_discover(const char *start, cn_project *project);
/* Project::current(): 1, 0 or CN_FALLBACK. */
int cn_project_current(cn_project *project);
/* Project::registeredCommands(), sorted: count, or CN_FALLBACK when PHP may
 * fail or read package commands. */
int cn_registered_commands(const cn_project *project, cn_command **commands);
const char *cn_project_label(int kind);

/* ---- commands ----------------------------------------------------------- */

typedef int (*cn_handler)(char **arguments, int count);

int cn_cmd_info(char **arguments, int count);
int cn_cmd_clean(char **arguments, int count);
int cn_cmd_commands(char **arguments, int count);
int cn_cmd_packages(char **arguments, int count);
int cn_cmd_doctor(char **arguments, int count);
int cn_cmd_support(char **arguments, int count);
int cn_cmd_catalog(char **arguments, int count);
int cn_cmd_benchmark(char **arguments, int count);
int cn_cmd_top(char **arguments, int count);
int cn_cmd_dev(char **arguments, int count);
int cn_cmd_timeline(char **arguments, int count);
int cn_cmd_plan(char **arguments, int count);
int cn_cmd_apply(char **arguments, int count);
int cn_cmd_completion(char **arguments, int count);
int cn_cmd_extensions(char **arguments, int count);
int cn_cmd_logs(char **arguments, int count);

extern const char *cn_version(void);

#endif
