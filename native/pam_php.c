#include <sapi/embed/php_embed.h>
#include <main/php_memory_streams.h>
#include <main/php_network.h>
#if PHP_VERSION_ID >= 80200
#include <ext/random/php_random.h>
#endif
#include <Zend/zend_smart_str.h>
#include <Zend/zend_closures.h>
#include <ext/standard/url.h>
#include <ext/standard/file.h>
#include <ext/date/php_date.h>
#include <ext/standard/info.h>
#include <ext/standard/basic_functions.h>
#include <ext/standard/file.h>
#include <main/php_ini.h>
#include <Zend/zend_extensions.h>

#include "pam.h"

#include <errno.h>
#include <limits.h>
#include <locale.h>
#include <poll.h>
#include <stdbool.h>
#include <signal.h>
#include <stdlib.h>
#include <string.h>

#ifdef PAM_FIBER_STACK_POOL
/* native/fiber_stack_pool.c: Fiber C stack reuse (Linux). */
unsigned long pam_fiber_stack_pool_reuses(void);
#endif

enum pam_exit_code {
    PAM_SUCCESS = 0,
    PAM_EXECUTION_FAILURE = 1,
    PAM_INITIALIZATION_FAILURE = 70,
};

static bool pam_initialized = false;
/* SAPI output of the HTTP dispatch step in progress: see pam_native_sapi_capture(). */
static bool pam_sapi_capturing = false;
static smart_str pam_sapi_captured = {0};
/* Output handlers of suspended HTTP requests: see pam_native_output_park(). */
static HashTable *pam_parked_output = NULL;
static char *pam_ini_entries = NULL;
static char *pam_default_extension_dir = NULL;
static zend_class_entry *pam_runtime_class = NULL;
static zend_function *pam_server_config_function = NULL;
static zend_function *pam_runtime_info_function = NULL;
static zend_function *pam_runtime_metrics_function = NULL;
static zend_function *pam_runtime_diagnostics_function = NULL;
static zend_function *pam_routes_info_function = NULL;
static zend_function *pam_begin_http_dispatch_function = NULL;
static zend_function *pam_resume_http_dispatch_function = NULL;
static zend_function *pam_cancel_http_dispatch_function = NULL;
static zend_function *pam_run_shutdown_functions_function = NULL;
static zend_function *pam_dispatch_ws_function = NULL;

static void pam_set_php_binary(const char *executable)
{
    zend_string *name;
    zend_constant *constant;

    if (executable == NULL) {
        return;
    }
    name = zend_string_init("PHP_BINARY", sizeof("PHP_BINARY") - 1, 0);
    constant = zend_get_constant_ptr(name);
    zend_string_release(name);
    if (constant == NULL) {
        return;
    }
    zval_ptr_dtor(&constant->value);
    ZVAL_STR(
        &constant->value,
        zend_string_init(executable, strlen(executable), 1)
    );
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(
    arginfo_pam_native_abi_version,
    0,
    0,
    IS_LONG,
    0
)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(pam_native_abi_version)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_LONG((zend_long) PAM_NATIVE_ABI_VERSION);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(
    arginfo_pam_native_fiber_stack_reuses,
    0,
    0,
    IS_LONG,
    0
)
ZEND_END_ARG_INFO()

/* Fiber C stacks served from the per-process pool (0 where there is none). */
static PHP_FUNCTION(pam_native_fiber_stack_reuses)
{
    ZEND_PARSE_PARAMETERS_NONE();
#ifdef PAM_FIBER_STACK_POOL
    RETURN_LONG((zend_long) pam_fiber_stack_pool_reuses());
#else
    RETURN_LONG(0);
#endif
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(
    arginfo_pam_native_encode_http_response,
    0,
    4,
    MAY_BE_STRING | MAY_BE_NULL
)
    ZEND_ARG_TYPE_INFO(0, status, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, headers, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, body, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, chunks, IS_ARRAY, 0)
ZEND_END_ARG_INFO()

static void pam_append_u16(smart_str *output, uint32_t value)
{
    char bytes[2] = {(char) ((value >> 8) & 0xff), (char) (value & 0xff)};
    smart_str_appendl(output, bytes, 2);
}

static void pam_append_u32(smart_str *output, size_t value)
{
    char bytes[4] = {
        (char) ((value >> 24) & 0xff),
        (char) ((value >> 16) & 0xff),
        (char) ((value >> 8) & 0xff),
        (char) (value & 0xff),
    };
    smart_str_appendl(output, bytes, 4);
}

/*
 * Runtime::encodeHttpResponse() in C: same bytes as its pack('n'/'N')
 * encoding. Returns null (the caller falls back to the PHP encoder, which
 * raises the precise error) when a limit is exceeded or a value is not a
 * plain string/int.
 */
static PHP_FUNCTION(pam_native_encode_http_response)
{
    zend_long status;
    HashTable *headers;
    zend_string *body;
    HashTable *chunks;
    smart_str output = {0};
    zend_string *name;
    zend_ulong index;
    zval *values;
    zval *value;

    ZEND_PARSE_PARAMETERS_START(4, 4)
        Z_PARAM_LONG(status)
        Z_PARAM_ARRAY_HT(headers)
        Z_PARAM_STR(body)
        Z_PARAM_ARRAY_HT(chunks)
    ZEND_PARSE_PARAMETERS_END();

    if (status < 100 || status > 999 || zend_hash_num_elements(headers) > 65535
        || ZSTR_LEN(body) > UINT32_MAX) {
        RETURN_NULL();
    }
    smart_str_alloc(&output, 64 + ZSTR_LEN(body), 0);
    pam_append_u16(&output, (uint32_t) status);
    pam_append_u16(&output, zend_hash_num_elements(headers));
    ZEND_HASH_FOREACH_KEY_VAL(headers, index, name, values) {
        char numeric[MAX_LENGTH_OF_LONG + 1];
        const char *name_value;
        size_t name_length;
        ZVAL_DEREF(values);
        if (name != NULL) {
            name_value = ZSTR_VAL(name);
            name_length = ZSTR_LEN(name);
        } else {
            char *end = zend_print_ulong_to_buf(numeric + sizeof(numeric) - 1, index);
            numeric[sizeof(numeric) - 1] = '\0';
            name_value = end;
            name_length = (size_t) (numeric + sizeof(numeric) - 1 - end);
        }
        if (Z_TYPE_P(values) != IS_ARRAY || name_length > 65535
            || zend_hash_num_elements(Z_ARRVAL_P(values)) > 65535) {
            smart_str_free(&output);
            RETURN_NULL();
        }
        pam_append_u16(&output, (uint32_t) name_length);
        smart_str_appendl(&output, name_value, name_length);
        pam_append_u16(&output, zend_hash_num_elements(Z_ARRVAL_P(values)));
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(values), value) {
            ZVAL_DEREF(value);
            if (Z_TYPE_P(value) == IS_STRING && Z_STRLEN_P(value) <= UINT32_MAX) {
                pam_append_u32(&output, Z_STRLEN_P(value));
                smart_str_appendl(&output, Z_STRVAL_P(value), Z_STRLEN_P(value));
            } else if (Z_TYPE_P(value) == IS_LONG) {
                char buffer[MAX_LENGTH_OF_LONG + 1];
                int length = snprintf(buffer, sizeof(buffer), ZEND_LONG_FMT, Z_LVAL_P(value));
                pam_append_u32(&output, (size_t) length);
                smart_str_appendl(&output, buffer, (size_t) length);
            } else {
                smart_str_free(&output);
                RETURN_NULL();
            }
        } ZEND_HASH_FOREACH_END();
    } ZEND_HASH_FOREACH_END();
    pam_append_u32(&output, ZSTR_LEN(body));
    smart_str_append(&output, body);
    pam_append_u32(&output, zend_hash_num_elements(chunks));
    ZEND_HASH_FOREACH_VAL(chunks, value) {
        ZVAL_DEREF(value);
        if (Z_TYPE_P(value) != IS_STRING || Z_STRLEN_P(value) > UINT32_MAX) {
            smart_str_free(&output);
            RETURN_NULL();
        }
        pam_append_u32(&output, Z_STRLEN_P(value));
        smart_str_appendl(&output, Z_STRVAL_P(value), Z_STRLEN_P(value));
    } ZEND_HASH_FOREACH_END();

    RETURN_STR(smart_str_extract(&output));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(
    arginfo_pam_native_stream_fd,
    0,
    1,
    MAY_BE_LONG | MAY_BE_FALSE
)
    ZEND_ARG_INFO(0, stream)
ZEND_END_ARG_INFO()

static PHP_FUNCTION(pam_native_stream_fd)
{
    zval *stream_value;
    php_stream *stream;
    php_socket_t file_descriptor = -1;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_RESOURCE(stream_value)
    ZEND_PARSE_PARAMETERS_END();

    php_stream_from_zval_no_verify(stream, stream_value);
    if (stream == NULL || php_stream_cast(
        stream,
        PHP_STREAM_AS_FD_FOR_SELECT | PHP_STREAM_CAST_INTERNAL,
        (void *) &file_descriptor,
        1
    ) != SUCCESS) {
        RETURN_FALSE;
    }
    if (file_descriptor < 0) {
        RETURN_FALSE;
    }
    RETURN_LONG((zend_long) file_descriptor);
}

/*
 * Resets the SAPI response state between logical requests without PHP's
 * userland warnings: header_remove() keeps a raw `HTTP/` status line (set by
 * header('HTTP/1.1 200 OK'), as Symfony's Response::send() does), and PHP 8.5
 * warns when http_response_code() runs after one.
 */
static void pam_header_callback_reset(void);

static void pam_reset_sapi_response(int status_code)
{
    /* First: sapi_header_op() refuses, with a warning, once the headers are
     * sent, and pam_native_mark_headers_sent() cleared no_headers. The worker
     * never sends headers through the SAPI. */
    SG(headers_sent) = 0;
    SG(request_info).no_headers = 1;
    sapi_header_op(SAPI_HEADER_DELETE_ALL, NULL);
    if (SG(sapi_headers).http_status_line != NULL) {
        efree(SG(sapi_headers).http_status_line);
        SG(sapi_headers).http_status_line = NULL;
    }
    SG(sapi_headers).http_response_code = status_code;
    SG(sapi_headers).send_default_content_type = 0;
    /* Output that reached the SAPI in an earlier request (an application
     * that ends every buffer, as Symfony's and Leaf's Response::send() do)
     * sets PHP_OUTPUT_SENT, which ini settings such as
     * zlib.output_compression treat as "headers already sent" for the rest
     * of the worker. */
    OG(flags) &= ~PHP_OUTPUT_SENT;
    if (OG(output_start_filename) != NULL) {
        zend_string_release(OG(output_start_filename));
        OG(output_start_filename) = NULL;
    }
    OG(output_start_lineno) = 0;
    pam_header_callback_reset();
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(
    arginfo_pam_native_reset_response,
    0,
    0,
    IS_VOID,
    0
)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, status_code, IS_LONG, 0, "200")
ZEND_END_ARG_INFO()

static PHP_FUNCTION(pam_native_reset_response)
{
    zend_long status_code = 200;

    ZEND_PARSE_PARAMETERS_START(0, 1)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(status_code)
    ZEND_PARSE_PARAMETERS_END();

    if (status_code < 100 || status_code > 999) {
        zend_argument_value_error(1, "must be a valid HTTP status code");
        RETURN_THROWS();
    }
    pam_reset_sapi_response((int) status_code);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_mark_headers_sent, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_mark_headers_sent(): void
 * What sapi_send_headers() leaves behind: headers_sent() is true, and
 * header_register_callback(), session_start() and the session ini settings
 * act as under PHP-FPM after the headers left. The runtime calls it once the
 * first chunk of a streamed response is out. It also clears no_headers, so a
 * later header(), setcookie() or http_response_code() warns "headers already
 * sent" and changes nothing, as under PHP-FPM.
 * pam_reset_sapi_response() puts both back.
 */
static PHP_FUNCTION(pam_native_mark_headers_sent)
{
    ZEND_PARSE_PARAMETERS_NONE();

    SG(headers_sent) = 1;
    SG(request_info).no_headers = 0;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_set_sid, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, value, IS_STRING, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_set_sid(string $value): string
 * Replaces the value of ext/session's SID constant, if it was defined, and
 * returns the previous value ('' when it was not defined): reading SID from
 * PHP raises a deprecation since PHP 8.4, which applications turn into
 * exceptions. The
 * session extension defines SID on the first session_start() of a PHP
 * request ("PHPSESSID=<id>" when the ID did not come from a cookie and
 * session.use_only_cookies is 0) and keeps it until php_request_shutdown().
 * A worker serves many logical requests inside one PHP request, so the
 * runtime empties it after each one: the next request must not print the
 * previous client's session ID. The value is replaced in place, as
 * php_session_reset_id() does: the constant cannot be deleted, because the
 * run-time caches of compiled code keep pointers to it.
 */
static PHP_FUNCTION(pam_native_set_sid)
{
    zend_string *value;
    zval *sid;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(value)
    ZEND_PARSE_PARAMETERS_END();

    sid = zend_get_constant_str("SID", sizeof("SID") - 1);
    if (sid == NULL || Z_TYPE_P(sid) != IS_STRING) {
        RETURN_EMPTY_STRING();
    }
    if (zend_string_equals(Z_STR_P(sid), value)) {
        RETURN_STR_COPY(value);
    }
    /* The constant's reference moves to the return value. */
    RETVAL_STR(Z_STR_P(sid));
    ZVAL_STR_COPY(sid, value);
}

/*
 * zend_string_init_interned while pam_native_parse_str() runs: a string that
 * is not interned. Without OPcache, the engine's handler adds every new
 * string to the request's interned table, which is only freed by
 * php_request_shutdown(), so the keys of every parsed query and form body
 * accumulated for the whole life of a worker (8 MiB per 100,000 unique
 * keys). OPcache's handler already returns a plain string for a string its
 * shared table does not hold.
 */
static zend_string *ZEND_FASTCALL pam_string_init_not_interned(const char *str, size_t size, bool permanent)
{
    if (size == 0) {
        return ZSTR_EMPTY_ALLOC();
    }
    if (size == 1) {
        return ZSTR_CHAR((zend_uchar) *str);
    }
    return zend_string_init(str, size, permanent);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_parse_str, 0, 1, IS_ARRAY, 0)
    ZEND_ARG_TYPE_INFO(0, input, IS_STRING, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_parse_str(string $input): array
 * parse_str() with the same rules (the SAPI's treat_data: arg_separator.input,
 * max_input_vars, max_input_nesting_level, the input filter), returning the
 * variables, without interning their names. PHP runs on the loop thread
 * only, so swapping the engine's handler for the call is not observed by
 * another thread; a bailout (a fatal error in an error handler that
 * treat_data's warning ran) restores it before unwinding.
 */
static PHP_FUNCTION(pam_native_parse_str)
{
    zend_string *input;
    zend_string_init_interned_func_t previous;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(input)
    ZEND_PARSE_PARAMETERS_END();

    array_init(return_value);
    if (ZSTR_LEN(input) == 0) {
        return;
    }
    previous = zend_string_init_interned;
    zend_string_init_interned = pam_string_init_not_interned;
    zend_try {
        /* treat_data takes ownership of the copy, as for parse_str(). */
        sapi_module.treat_data(PARSE_STRING, estrndup(ZSTR_VAL(input), ZSTR_LEN(input)), return_value);
    } zend_catch {
        zend_string_init_interned = previous;
        zend_bailout();
    } zend_end_try();
    zend_string_init_interned = previous;
}

/*
 * WebSocket commands that PHP queued outside a WebSocket event (an HTTP
 * handler emitting to a room), in the order PHP handed them over, until the
 * server takes them with pam_php_take_ws_outbound(). Loop thread only.
 */
typedef struct pam_ws_outbound {
    struct pam_ws_outbound *next;
    char *commands;
    size_t length;
} pam_ws_outbound;

static pam_ws_outbound *pam_ws_outbound_head = NULL;
static pam_ws_outbound **pam_ws_outbound_tail = &pam_ws_outbound_head;

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_ws_outbound, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, commands, IS_STRING, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_ws_outbound(string $commands): void
 * Hands the server a JSON array of WebSocket commands, in the format that
 * Runtime::dispatchWs() returns. The server applies them to its sockets once
 * the current PHP call returned; it validates them as it validates the
 * commands of an event.
 */
static PHP_FUNCTION(pam_native_ws_outbound)
{
    zend_string *commands;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(commands)
    ZEND_PARSE_PARAMETERS_END();

    if (ZSTR_LEN(commands) == 0) {
        return;
    }
    pam_ws_outbound *entry = malloc(sizeof *entry);
    char *copy = malloc(ZSTR_LEN(commands) + 1);
    if (entry == NULL || copy == NULL) {
        free(entry);
        free(copy);
        zend_throw_error(NULL, "Out of memory for WebSocket commands");
        RETURN_THROWS();
    }
    memcpy(copy, ZSTR_VAL(commands), ZSTR_LEN(commands));
    copy[ZSTR_LEN(commands)] = '\0';
    entry->next = NULL;
    entry->commands = copy;
    entry->length = ZSTR_LEN(commands);
    *pam_ws_outbound_tail = entry;
    pam_ws_outbound_tail = &entry->next;
}

int pam_php_take_ws_outbound(char **commands, size_t *length)
{
    pam_ws_outbound *entry = pam_ws_outbound_head;
    if (entry == NULL) {
        return 0;
    }
    pam_ws_outbound_head = entry->next;
    if (pam_ws_outbound_head == NULL) {
        pam_ws_outbound_tail = &pam_ws_outbound_head;
    }
    *commands = entry->commands;
    *length = entry->length;
    free(entry);
    return 1;
}

static void pam_discard_ws_outbound(void)
{
    char *commands;
    size_t length;
    while (pam_php_take_ws_outbound(&commands, &length)) {
        free(commands);
    }
}

static volatile pam_cache_purge_handler pam_cache_purge_callback = NULL;

void pam_php_set_cache_purge_handler(pam_cache_purge_handler handler)
{
    pam_cache_purge_callback = handler;
}

static pam_response_end_handler pam_response_end_callback = NULL;

void pam_php_set_response_end_handler(pam_response_end_handler handler)
{
    pam_response_end_callback = handler;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_response_end, 0, 2, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, request_id, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, encoded, IS_STRING, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_response_end(string $requestId, string $encoded): bool
 * fastcgi_finish_request() of a native HTTP handler: sends the encoded
 * response of request $requestId, when its PHP call is the one running now,
 * and the request goes on without its transport. False when it is not, or
 * when the server did not send it (see pam_response_end_handler).
 */
static PHP_FUNCTION(pam_native_response_end)
{
    zend_string *request_id;
    zend_string *encoded;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_STR(request_id)
        Z_PARAM_STR(encoded)
    ZEND_PARSE_PARAMETERS_END();

    RETURN_BOOL(pam_response_end_callback != NULL
                && pam_response_end_callback(ZSTR_VAL(request_id), ZSTR_LEN(request_id), ZSTR_VAL(encoded),
                                             ZSTR_LEN(encoded))
                       != 0);
}

static volatile int pam_worker_draining = 0;

void pam_php_set_draining(int draining)
{
    pam_worker_draining = draining != 0;
}

static volatile int pam_worker_retiring = 0;

int pam_php_worker_retiring(void)
{
    return pam_worker_retiring;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_retire_worker, 0, 0, IS_VOID, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_retire_worker(): void
 * The runtime calls it when an exception reached it unhandled and the worker
 * recycles on exceptions: the requests this worker holds finish, it takes no
 * new one, drains and is replaced (pam_php_worker_retiring()).
 */
static PHP_FUNCTION(pam_native_retire_worker)
{
    ZEND_PARSE_PARAMETERS_NONE();
    pam_worker_retiring = 1;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_draining, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

/*
 * pam_draining(): bool
 * True once this worker started draining (SIGTERM, reload, recycle): it
 * finishes the requests it holds and takes no new work. Application readiness
 * endpoints answer 503 from then on.
 */
static PHP_FUNCTION(pam_draining)
{
    ZEND_PARSE_PARAMETERS_NONE();
    RETURN_BOOL(pam_worker_draining != 0);
}

static bool pam_cache_purge_append(smart_str *lines, zend_string *value, const char *prefix)
{
    if (ZSTR_LEN(value) == 0 || memchr(ZSTR_VAL(value), '\n', ZSTR_LEN(value)) != NULL
        || memchr(ZSTR_VAL(value), '\r', ZSTR_LEN(value)) != NULL) {
        return false;
    }
    smart_str_appends(lines, prefix);
    smart_str_append(lines, value);
    smart_str_appendc(lines, '\n');
    return true;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_MASK_EX(
    arginfo_pam_cache_purge,
    0,
    0,
    MAY_BE_LONG | MAY_BE_FALSE
)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, tags, IS_ARRAY, 0, "[]")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, urls, IS_ARRAY, 0, "[]")
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, all, _IS_BOOL, 0, "false")
ZEND_END_ARG_INFO()

/*
 * pam_cache_purge(array $tags = [], array $urls = [], bool $all = false): int|false
 * Purges the PAM edge page cache of this worker and publishes the purge to
 * sibling workers. Returns the entries purged here, or false when no page
 * cache runs in this process (callers then use the invalidation log).
 */
static PHP_FUNCTION(pam_cache_purge)
{
    HashTable *tags = NULL;
    HashTable *urls = NULL;
    bool all = false;
    smart_str lines = {0};
    zval *item;
    int64_t result;

    ZEND_PARSE_PARAMETERS_START(0, 3)
        Z_PARAM_OPTIONAL
        Z_PARAM_ARRAY_HT(tags)
        Z_PARAM_ARRAY_HT(urls)
        Z_PARAM_BOOL(all)
    ZEND_PARSE_PARAMETERS_END();

    if (all) {
        smart_str_appends(&lines, "*\n");
    }
    if (tags != NULL) {
        ZEND_HASH_FOREACH_VAL(tags, item) {
            if (Z_TYPE_P(item) != IS_STRING || !pam_cache_purge_append(&lines, Z_STR_P(item), "")) {
                smart_str_free(&lines);
                zend_argument_value_error(1, "must contain only non-empty single-line strings");
                RETURN_THROWS();
            }
        } ZEND_HASH_FOREACH_END();
    }
    if (urls != NULL) {
        ZEND_HASH_FOREACH_VAL(urls, item) {
            if (Z_TYPE_P(item) != IS_STRING || !pam_cache_purge_append(&lines, Z_STR_P(item), "!url ")) {
                smart_str_free(&lines);
                zend_argument_value_error(2, "must contain only non-empty single-line strings");
                RETURN_THROWS();
            }
        } ZEND_HASH_FOREACH_END();
    }
    if (pam_cache_purge_callback == NULL) {
        smart_str_free(&lines);
        RETURN_FALSE;
    }
    smart_str_0(&lines);
    result = pam_cache_purge_callback(
        lines.s == NULL ? "" : ZSTR_VAL(lines.s),
        lines.s == NULL ? 0 : ZSTR_LEN(lines.s)
    );
    smart_str_free(&lines);
    if (result == -1) {
        RETURN_FALSE;
    }
    if (result == -2) {
        zend_value_error("pam_cache_purge(): invalid cache tag or URL");
        RETURN_THROWS();
    }
    if (result < 0) {
        zend_throw_error(NULL, "pam_cache_purge(): the invalidation log could not be written");
        RETURN_THROWS();
    }
    RETURN_LONG((zend_long) result);
}

ZEND_BEGIN_ARG_WITH_RETURN_OBJ_TYPE_MASK_EX(
    arginfo_pam_native_utc_datetime,
    0,
    2,
    DateTimeImmutable,
    MAY_BE_NULL
)
    ZEND_ARG_TYPE_INFO(0, value, IS_STRING, 0)
    ZEND_ARG_OBJ_INFO(0, prototype, DateTimeImmutable, 0)
ZEND_END_ARG_INFO()

static int pam_digits(const char *text, int count)
{
    int value = 0;
    for (int index = 0; index < count; index++) {
        if (text[index] < '0' || text[index] > '9') {
            return -1;
        }
        value = value * 10 + (text[index] - '0');
    }
    return value;
}

/* Days from 1970-01-01 to a proleptic Gregorian date (Howard Hinnant's days_from_civil). */
static int64_t pam_days_from_civil(int64_t year, int64_t month, int64_t day)
{
    year -= month <= 2;
    int64_t era = (year >= 0 ? year : year - 399) / 400;
    int64_t year_of_era = year - era * 400;
    int64_t day_of_year = (153 * (month + (month > 2 ? -3 : 9)) + 2) / 5 + day - 1;
    int64_t day_of_era = year_of_era * 365 + year_of_era / 4 - year_of_era / 100 + day_of_year;
    return era * 146097 + day_of_era - 719468;
}

/*
 * new DateTimeImmutable($value, UTC) for a database timestamp
 * "YYYY-MM-DD HH:MM:SS" (years 1-9999, a valid calendar date and time):
 * a clone of $prototype, an object constructed from a string of that same
 * shape in UTC, with the date, time and epoch seconds of $value. The parser
 * gives an identical object (same fields and flags); this skips its scanner
 * and time zone pass. Null for any other input, prototype or zone: the
 * caller constructs the object itself.
 */
static PHP_FUNCTION(pam_native_utc_datetime)
{
    zend_string *value;
    zval *prototype;
    static const int month_days[12] = {31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31};

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_STR(value)
        Z_PARAM_OBJECT_OF_CLASS(prototype, php_date_get_immutable_ce())
    ZEND_PARSE_PARAMETERS_END();

    zend_object *source = Z_OBJ_P(prototype);
    const timelib_time *base = php_date_obj_from_obj(source)->time;
    if (source->ce != php_date_get_immutable_ce() || base == NULL
        || base->zone_type != TIMELIB_ZONETYPE_ID || base->tz_info == NULL
        || base->tz_info->name == NULL || strcmp(base->tz_info->name, "UTC") != 0
        || !base->is_localtime || base->have_relative || base->us != 0
        || !base->have_time || !base->have_date
        || ZSTR_LEN(value) != 19) {
        RETURN_NULL();
    }
    const char *text = ZSTR_VAL(value);
    if (text[4] != '-' || text[7] != '-' || text[10] != ' ' || text[13] != ':' || text[16] != ':') {
        RETURN_NULL();
    }
    int year = pam_digits(text, 4);
    int month = pam_digits(text + 5, 2);
    int day = pam_digits(text + 8, 2);
    int hour = pam_digits(text + 11, 2);
    int minute = pam_digits(text + 14, 2);
    int second = pam_digits(text + 17, 2);
    if (year < 1 || month < 1 || month > 12 || day < 1 || hour < 0 || hour > 23
        || minute < 0 || minute > 59 || second < 0 || second > 59) {
        RETURN_NULL();
    }
    bool leap = (year % 4 == 0 && year % 100 != 0) || year % 400 == 0;
    if (day > month_days[month - 1] + (month == 2 && leap ? 1 : 0)) {
        RETURN_NULL();
    }

    zend_object *copy = source->handlers->clone_obj(source);
    if (copy == NULL) {
        RETURN_NULL();
    }
    timelib_time *time = php_date_obj_from_obj(copy)->time;
    if (time == NULL) {
        OBJ_RELEASE(copy);
        RETURN_NULL();
    }
    time->y = year;
    time->m = month;
    time->d = day;
    time->h = hour;
    time->i = minute;
    time->s = second;
    time->sse = pam_days_from_civil(year, month, day) * 86400 + hour * 3600 + minute * 60 + second;
    RETURN_OBJ(copy);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_sapi_capture, 0, 1, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, capture, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_sapi_capture(bool $capture): string
 * Returns what reached the SAPI writer since the previous call and sets
 * where the next writes go: a buffer (true) or the worker's stdout (false).
 * The runtime captures during each step of an HTTP dispatch, so output that
 * passes below its own output buffer reaches the response body, as under
 * PHP-FPM: Symfony's and Leaf's Response::send() end every buffer down to
 * level 0 when PHP_SAPI is not 'cli'.
 */
static PHP_FUNCTION(pam_native_sapi_capture)
{
    bool capture;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_BOOL(capture)
    ZEND_PARSE_PARAMETERS_END();

    pam_sapi_capturing = capture;
    if (pam_sapi_captured.s == NULL) {
        RETURN_EMPTY_STRING();
    }
    RETURN_STR(smart_str_extract(&pam_sapi_captured));
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_forget_included_file, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, path, IS_STRING, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_forget_included_file(string $path): void
 * Drops a runtime module from get_included_files() once the runtime's own
 * autoloader (runtime/lazy.php) has required it, as pamc_runtime_load() does
 * for the modules it requires at boot: tools that re-include the listed files
 * (PHPUnit's process isolation) must not declare the runtime's classes twice.
 */
static PHP_FUNCTION(pam_native_forget_included_file)
{
    zend_string *path;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_PATH_STR(path)
    ZEND_PARSE_PARAMETERS_END();

    pam_php_forget_included_file(ZSTR_VAL(path));
}

/* flush() during a step of a native HTTP handler: see pam_native_flush_handler(). */
static zval pam_flush_handler;
static zend_long pam_flush_capture_level = -1;
static bool pam_flush_implicit = false;
/* Bytes of captured output that start a response chunk without flush() (0: off). */
static size_t pam_flush_threshold = 0;
/* Fibers (by EG(active_fiber), NULL for the main context) that are inside
 * the flush handler: output they write there must not flush again. Per
 * Fiber, because the handler waits for a slow client, and the other
 * requests of the worker run their own steps meanwhile. */
static HashTable pam_flush_running_fibers;
static bool pam_flush_running_ready = false;

static bool pam_flush_handler_running(void)
{
    return pam_flush_running_ready
        && zend_hash_index_exists(&pam_flush_running_fibers, (zend_ulong) (uintptr_t) EG(active_fiber));
}
static void (*pam_embed_flush)(void *server_context) = NULL;

/* The name ob_list_handlers() gives the runtime's capture buffer (Runtime::CAPTURE_HANDLER). */
#define PAM_CAPTURE_HANDLER_NAME "Pam\\Internal\\Runtime::captureOutput"

static void pam_clear_flush_handler(void)
{
    pam_flush_capture_level = -1;
    pam_flush_threshold = 0;
    if (Z_TYPE(pam_flush_handler) == IS_UNDEF) {
        return;
    }
    zval handler;
    ZVAL_COPY_VALUE(&handler, &pam_flush_handler);
    ZVAL_UNDEF(&pam_flush_handler);
    if (SG(sapi_started)) {
        php_output_set_implicit_flush(pam_flush_implicit);
    }
    zval_ptr_dtor(&handler);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_flush_handler, 0, 2, IS_VOID, 0)
    ZEND_ARG_OBJ_INFO(0, handler, Closure, 1)
    ZEND_ARG_TYPE_INFO(0, capture_level, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO_WITH_DEFAULT_VALUE(0, threshold, IS_LONG, 0, "0")
ZEND_END_ARG_INFO()

/*
 * pam_native_flush_handler(?Closure $handler, int $captureLevel): void
 * What flush() does during the HTTP dispatch step in progress: while the
 * SAPI output is captured (pam_native_sapi_capture()), flush() calls
 * $handler with what reached the SAPI and what the capture buffer at
 * $captureLevel holds, in that order, and empties both. That is the output
 * PHP-FPM would have handed to the web server; the application's own
 * buffers above stay, as flush() leaves them there too. The runtime turns it
 * into a response chunk. Implicit flushing (the CLI's
 * implicit_flush=1) is off until the handler is cleared, so only an explicit
 * flush(), or ob_implicit_flush() in the request, sends a chunk. Null clears
 * the handler and puts implicit flushing back.
 *
 * A $threshold above 0 also calls $handler once that many bytes reached the
 * SAPI, as if the request had called flush(): a large body (readfile(), a
 * file response) leaves in chunks instead of growing in memory. The
 * capture buffer passes its content down at that size (its chunk_size), as
 * PHP-FPM's output_buffering does, and once such a chunk went out it is
 * disabled for the rest of the step: later output passes through it without
 * a copy (a single write of a mapped file, as readfile() does, would
 * otherwise be copied whole into the buffer first).
 */
static PHP_FUNCTION(pam_native_flush_handler)
{
    zval *handler = NULL;
    zend_long capture_level;
    zend_long threshold = 0;

    ZEND_PARSE_PARAMETERS_START(2, 3)
        Z_PARAM_OBJECT_OF_CLASS_OR_NULL(handler, zend_ce_closure)
        Z_PARAM_LONG(capture_level)
        Z_PARAM_OPTIONAL
        Z_PARAM_LONG(threshold)
    ZEND_PARSE_PARAMETERS_END();

    pam_clear_flush_handler();
    if (handler == NULL) {
        return;
    }
    ZVAL_COPY(&pam_flush_handler, handler);
    pam_flush_capture_level = capture_level;
    pam_flush_threshold = threshold > 0 ? (size_t) threshold : 0;
    pam_flush_implicit = (OG(flags) & PHP_OUTPUT_IMPLICITFLUSH) != 0;
    php_output_set_implicit_flush(0);
}

/* Hands what reached the SAPI and what the capture buffer holds to the
 * flush handler, which sends them as a response chunk. */
static void pam_flush_to_handler(void)
{
    smart_str output = pam_sapi_captured;
    pam_sapi_captured.s = NULL;
    pam_sapi_captured.a = 0;
    int count = zend_stack_count(&OG(handlers));
    if (pam_flush_capture_level >= 0 && pam_flush_capture_level < count) {
        php_output_handler *capture =
            ((php_output_handler **) zend_stack_base(&OG(handlers)))[pam_flush_capture_level];
        if (zend_string_equals_literal(capture->name, PAM_CAPTURE_HANDLER_NAME) && capture->buffer.used > 0) {
            smart_str_appendl(&output, capture->buffer.data, capture->buffer.used);
            capture->buffer.used = 0;
        }
    }

    zval handler, argument, result;
    /* The handler may suspend the request Fiber (client backpressure), and the
     * dispatch clears pam_flush_handler before the Fiber resumes. */
    ZVAL_COPY(&handler, &pam_flush_handler);
    ZVAL_STR(&argument, output.s != NULL ? smart_str_extract(&output) : ZSTR_EMPTY_ALLOC());
    ZVAL_UNDEF(&result);
    if (!pam_flush_running_ready) {
        zend_hash_init(&pam_flush_running_fibers, 8, NULL, NULL, 1);
        pam_flush_running_ready = true;
    }
    /* The Fiber is the same before and after the call, even when it waited
     * for the client in between; its entry goes when the call returns, which
     * it also does when the Fiber is destroyed while waiting. */
    zend_ulong fiber = (zend_ulong) (uintptr_t) EG(active_fiber);
    zend_hash_index_add_empty_element(&pam_flush_running_fibers, fiber);
    call_user_function(NULL, NULL, &handler, &result, 1, &argument);
    zend_hash_index_del(&pam_flush_running_fibers, fiber);
    zval_ptr_dtor(&result);
    zval_ptr_dtor(&argument);
    zval_ptr_dtor(&handler);
}

/* Output that reaches the SAPI now starts a response chunk at pam_flush_threshold bytes. */
static bool pam_output_streams(void)
{
    return pam_flush_threshold > 0 && Z_TYPE(pam_flush_handler) == IS_OBJECT && OG(running) == NULL
        && !pam_flush_handler_running();
}

/* The capture buffer lets output through, and gives back the memory it grew
 * to (up to pam_flush_threshold) while it held the start of the body. */
static void pam_disable_capture(php_output_handler *capture)
{
    capture->flags |= PHP_OUTPUT_HANDLER_DISABLED;
    if (capture->buffer.size > PHP_OUTPUT_HANDLER_ALIGNTO_SIZE) {
        capture->buffer.data = erealloc(capture->buffer.data, PHP_OUTPUT_HANDLER_ALIGNTO_SIZE);
        capture->buffer.size = PHP_OUTPUT_HANDLER_ALIGNTO_SIZE;
    }
}

/* A chunk of a large body went out: the capture buffer of the step stops
 * holding output, which then reaches the SAPI capture without a copy. */
static void pam_pass_through_capture(void)
{
    int count = zend_stack_count(&OG(handlers));
    if (pam_flush_capture_level < 0 || pam_flush_capture_level >= count) {
        return;
    }
    php_output_handler *capture = ((php_output_handler **) zend_stack_base(&OG(handlers)))[pam_flush_capture_level];
    if (zend_string_equals_literal(capture->name, PAM_CAPTURE_HANDLER_NAME) && capture->buffer.used == 0) {
        pam_disable_capture(capture);
    }
}

static void pam_sapi_flush(void *server_context)
{
    /* Not from inside an output handler, where PHP refuses output calls. */
    if (!pam_sapi_capturing || Z_TYPE(pam_flush_handler) != IS_OBJECT || OG(running) != NULL || pam_flush_handler_running()) {
        if (pam_embed_flush != NULL) {
            pam_embed_flush(server_context);
        }
        return;
    }
    pam_flush_to_handler();
}

/*
 * readfile() and fpassthru() map a plain file and write it in one piece, and
 * an enabled output buffer copies that piece whole before its handler runs:
 * a file larger than memory_limit fails in the capture buffer, as it does
 * under PHP-FPM with output_buffering on. When the file holds at least
 * pam_flush_threshold bytes and nothing but the step's capture buffer is on
 * the stack, the capture buffer hands what it holds to the SAPI capture and
 * the file is read in chunks that pam_cli_ub_write() sends as they come.
 * Smaller files, other streams and output under an application's own buffer
 * take PHP's path unchanged.
 */
static zif_handler pam_original_readfile = NULL;
static zif_handler pam_original_fpassthru = NULL;

static bool pam_stream_large_write(zend_off_t size)
{
    if (!pam_sapi_capturing || !pam_output_streams() || size < 0 || (size_t) size < pam_flush_threshold) {
        return false;
    }
    int count = zend_stack_count(&OG(handlers));
    if (pam_flush_capture_level < 0 || pam_flush_capture_level != count - 1) {
        return false;
    }
    php_output_handler *capture = ((php_output_handler **) zend_stack_base(&OG(handlers)))[pam_flush_capture_level];
    if (!zend_string_equals_literal(capture->name, PAM_CAPTURE_HANDLER_NAME)
        || (capture->flags & PHP_OUTPUT_HANDLER_DISABLED)) {
        return false;
    }
    /* What the step printed before the file comes first. */
    if (capture->buffer.used > 0) {
        smart_str_appendl(&pam_sapi_captured, capture->buffer.data, capture->buffer.used);
        capture->buffer.used = 0;
    }
    pam_disable_capture(capture);
    return true;
}

/*
 * PHP's passthru maps the whole file and writes the mapping in one piece,
 * which pam_cli_ub_write() then reads while the request waits for a slow
 * client: a file truncated meanwhile (rewritten in place, as an upload that
 * replaces it does) raises SIGBUS and takes down every request of the
 * worker. Streamed bodies read the file in chunks instead.
 */
static size_t pam_passthru_by_read(php_stream *stream)
{
    size_t total = 0;
    size_t chunk = MIN(MAX(pam_flush_threshold, (size_t) 8192), (size_t) 1 << 20);
    char *buffer = emalloc(chunk);
    ssize_t read;
    while ((read = php_stream_read(stream, buffer, chunk)) > 0) {
        if (ZEND_HAS_OOM()) {
            break;
        }
        PHPWRITE(buffer, (size_t) read);
        total += (size_t) read;
        if (EG(exception) != NULL) {
            break;
        }
    }
    efree(buffer);
    return total;
}

static PHP_FUNCTION(pam_readfile)
{
    /* readfile(string $filename, bool $use_include_path = false, $context = null) */
    zval *filename = ZEND_NUM_ARGS() >= 1 ? ZEND_CALL_ARG(execute_data, 1) : NULL;
    zval *include_path = ZEND_NUM_ARGS() >= 2 ? ZEND_CALL_ARG(execute_data, 2) : NULL;
    if (pam_flush_threshold > 0 && filename != NULL && Z_TYPE_P(filename) == IS_STRING
        && (include_path == NULL || !zend_is_true(include_path))
        && !CHECK_NULL_PATH(Z_STRVAL_P(filename), Z_STRLEN_P(filename))) {
        /* Only a size hint: the file is opened again with readfile()'s own checks. */
        const char *path = NULL;
        zend_stat_t status = {0};
        if (php_stream_locate_url_wrapper(Z_STRVAL_P(filename), &path, 0) == &php_plain_files_wrapper
            && php_check_open_basedir_ex(path, 0) == 0 && VCWD_STAT(path, &status) == 0 && S_ISREG(status.st_mode)) {
            if (pam_stream_large_write((zend_off_t) status.st_size)) {
                /* readfile() itself, without its mapping */
                char *name;
                size_t name_length;
                bool use_include_path = false;
                zval *zcontext = NULL;
                ZEND_PARSE_PARAMETERS_START(1, 3)
                    Z_PARAM_PATH(name, name_length)
                    Z_PARAM_OPTIONAL
                    Z_PARAM_BOOL(use_include_path)
                    Z_PARAM_RESOURCE_OR_NULL(zcontext)
                ZEND_PARSE_PARAMETERS_END();
                php_stream_context *context = php_stream_context_from_zval(zcontext, 0);
                php_stream *stream = php_stream_open_wrapper_ex(name, "rb", (use_include_path ? USE_PATH : 0) | REPORT_ERRORS, NULL, context);
                if (stream == NULL) {
                    RETURN_FALSE;
                }
                size_t size = pam_passthru_by_read(stream);
                php_stream_close(stream);
                RETURN_LONG((zend_long) size);
            }
        }
    }
    pam_original_readfile(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

static PHP_FUNCTION(pam_fpassthru)
{
    /* fpassthru($stream) */
    zval *argument = ZEND_NUM_ARGS() >= 1 ? ZEND_CALL_ARG(execute_data, 1) : NULL;
    if (pam_flush_threshold > 0 && argument != NULL && Z_TYPE_P(argument) == IS_RESOURCE) {
        php_stream *stream = (php_stream *) zend_fetch_resource2(
            Z_RES_P(argument), NULL, php_file_le_stream(), php_file_le_pstream());
        php_stream_statbuf status;
        if (stream != NULL && php_stream_mmap_possible(stream) && php_stream_stat(stream, &status) == 0
            && S_ISREG(status.sb.st_mode)) {
            zend_off_t position = php_stream_tell(stream);
            if (position >= 0 && position <= status.sb.st_size) {
                if (pam_stream_large_write(status.sb.st_size - position)) {
                    /* fpassthru() itself, without its mapping */
                    RETURN_LONG((zend_long) pam_passthru_by_read(stream));
                }
            }
        }
    }
    pam_original_fpassthru(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

static void pam_wrap_passthru_function(const char *name, size_t name_length, zif_handler *original, zif_handler wrapper)
{
    zend_function *function = zend_hash_str_find_ptr(CG(function_table), name, name_length);
    if (function != NULL && function->type == ZEND_INTERNAL_FUNCTION && function->internal_function.handler != wrapper) {
        *original = function->internal_function.handler;
        function->internal_function.handler = wrapper;
    }
}

static void pam_wrap_passthru(void)
{
    pam_wrap_passthru_function(ZEND_STRL("readfile"), &pam_original_readfile, ZEND_FN(pam_readfile));
    pam_wrap_passthru_function(ZEND_STRL("fpassthru"), &pam_original_fpassthru, ZEND_FN(pam_fpassthru));
}

static void pam_discard_sapi_capture(void)
{
    pam_sapi_capturing = false;
    smart_str_free(&pam_sapi_captured);
    pam_clear_flush_handler();
}

typedef struct {
    int count;
    php_output_handler *handlers[];
} pam_parked_handlers;

static void pam_parked_output_dtor(zval *entry)
{
    pam_parked_handlers *parked = Z_PTR_P(entry);
    for (int i = 0; i < parked->count; i++) {
        php_output_handler_free(&parked->handlers[i]);
    }
    efree(parked);
}

static void pam_output_activate_top(void)
{
    php_output_handler **top = zend_stack_top(&OG(handlers));
    OG(active) = top != NULL ? *top : NULL;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_output_park, 0, 2, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
    ZEND_ARG_TYPE_INFO(0, level, IS_LONG, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_output_park(string $key, int $level): int
 * Takes the output handlers above $level off the stack, unchanged (contents,
 * callbacks, flags), and keeps them under $key; returns how many moved, or
 * -1 when none can (an output handler is running, or $key holds some).
 * Concurrent requests of one worker share PHP's single output stack, so a
 * request whose Fiber suspends parks the buffers it opened; another request
 * cannot see or close them, and pam_native_output_unpark() puts them back
 * on top when the request resumes. The worker drops what is left at shutdown.
 */
static PHP_FUNCTION(pam_native_output_park)
{
    zend_string *key;
    zend_long level;

    ZEND_PARSE_PARAMETERS_START(2, 2)
        Z_PARAM_STR(key)
        Z_PARAM_LONG(level)
    ZEND_PARSE_PARAMETERS_END();

    if (level < 0) {
        zend_argument_value_error(2, "must be greater than or equal to 0");
        RETURN_THROWS();
    }
    int stacked = php_output_get_level();
    if (level >= stacked) {
        RETURN_LONG(0);
    }
    if (OG(running) != NULL || (pam_parked_output != NULL && zend_hash_exists(pam_parked_output, key))) {
        RETURN_LONG(-1);
    }
    if (pam_parked_output == NULL) {
        ALLOC_HASHTABLE(pam_parked_output);
        zend_hash_init(pam_parked_output, 8, NULL, pam_parked_output_dtor, 0);
    }

    int count = stacked - (int) level;
    pam_parked_handlers *parked = emalloc(
        sizeof(pam_parked_handlers) + (size_t) count * sizeof(php_output_handler *)
    );
    parked->count = count;
    for (int i = count - 1; i >= 0; i--) {
        parked->handlers[i] = *(php_output_handler **) zend_stack_top(&OG(handlers));
        zend_stack_del_top(&OG(handlers));
    }
    pam_output_activate_top();
    zend_hash_add_new_ptr(pam_parked_output, key, parked);
    RETURN_LONG(count);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_output_unpark, 0, 1, IS_LONG, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()

/*
 * pam_native_output_unpark(string $key): int
 * Pushes the handlers parked under $key back on top of the output stack, in
 * their order, and returns how many (0 when none were parked, -1 while an
 * output handler is running).
 */
static PHP_FUNCTION(pam_native_output_unpark)
{
    zend_string *key;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(key)
    ZEND_PARSE_PARAMETERS_END();

    pam_parked_handlers *parked = pam_parked_output != NULL
        ? zend_hash_find_ptr(pam_parked_output, key)
        : NULL;
    if (parked == NULL) {
        RETURN_LONG(0);
    }
    if (OG(running) != NULL) {
        RETURN_LONG(-1);
    }
    int count = parked->count;
    for (int i = 0; i < count; i++) {
        php_output_handler *handler = parked->handlers[i];
        /* The level is the handler's stack index: PHP passes the output of
         * level 0 to the SAPI and of the others to the handler below. */
        handler->level = zend_stack_push(&OG(handlers), &handler);
        OG(active) = handler;
    }
    parked->count = 0;
    zend_hash_del(pam_parked_output, key);
    RETURN_LONG(count);
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_output_drop, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()

/* pam_native_output_drop(string $key): void, frees the handlers parked under $key unflushed. */
static PHP_FUNCTION(pam_native_output_drop)
{
    zend_string *key;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(key)
    ZEND_PARSE_PARAMETERS_END();

    if (pam_parked_output != NULL) {
        zend_hash_del(pam_parked_output, key);
    }
}

static void pam_discard_parked_output(void)
{
    if (pam_parked_output == NULL) {
        return;
    }
    zend_hash_destroy(pam_parked_output);
    FREE_HASHTABLE(pam_parked_output);
    pam_parked_output = NULL;
}

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_send_header_callback, 0, 0, _IS_BOOL, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_header_callback_park, 0, 1, _IS_BOOL, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()

ZEND_BEGIN_ARG_WITH_RETURN_TYPE_INFO_EX(arginfo_pam_native_header_callback_unpark, 0, 1, IS_VOID, 0)
    ZEND_ARG_TYPE_INFO(0, key, IS_STRING, 0)
ZEND_END_ARG_INFO()

/* With the header callback's state, further down. */
static PHP_FUNCTION(pam_native_send_header_callback);
static PHP_FUNCTION(pam_native_header_callback_park);
static PHP_FUNCTION(pam_native_header_callback_unpark);

#include "pam_shared_php.inc"
#include "pam_pg_php.inc"

/*
 * The SAPI's own functions, the pam_native_* bridge included, stay registered
 * until the engine itself shuts down: objects destructed and shutdown
 * functions run during php_request_shutdown() may still call them, and their
 * call sites cache the function. A request Fiber that is still suspended
 * there (one the runtime gave up cancelling) unwinds through the runtime's
 * cleanup, which calls pam_native_set_sid(); unregistered before
 * php_embed_shutdown(), that call ran a freed function (SIGSEGV).
 * They are the SAPI's additional functions, registered by module startup
 * and released by zend_shutdown() with the rest of the function table.
 * Registered after the request had started, the executor's shutdown
 * discarded them without freeing them (valgrind: 14 definitely lost blocks),
 * and their request-interned names cannot be freed later.
 */
static const zend_function_entry pam_sapi_functions[] = {
    PHP_FE(pam_cache_purge, arginfo_pam_cache_purge)
    PHP_FE(pam_draining, arginfo_pam_draining)
    PHP_FE(pam_native_retire_worker, arginfo_pam_native_retire_worker)
    PHP_FE(pam_native_abi_version, arginfo_pam_native_abi_version)
    PHP_FE(pam_native_fiber_stack_reuses, arginfo_pam_native_fiber_stack_reuses)
    PHP_FE(pam_native_stream_fd, arginfo_pam_native_stream_fd)
    PHP_FE(pam_native_reset_response, arginfo_pam_native_reset_response)
    PHP_FE(pam_native_mark_headers_sent, arginfo_pam_native_mark_headers_sent)
    PHP_FE(pam_native_set_sid, arginfo_pam_native_set_sid)
    PHP_FE(pam_native_parse_str, arginfo_pam_native_parse_str)
    PHP_FE(pam_native_encode_http_response, arginfo_pam_native_encode_http_response)
    PHP_FE(pam_native_utc_datetime, arginfo_pam_native_utc_datetime)
    PHP_FE(pam_native_ws_outbound, arginfo_pam_native_ws_outbound)
    PHP_FE(pam_native_sapi_capture, arginfo_pam_native_sapi_capture)
    PHP_FE(pam_native_forget_included_file, arginfo_pam_native_forget_included_file)
    PHP_FE(pam_native_response_end, arginfo_pam_native_response_end)
    PHP_FE(pam_native_flush_handler, arginfo_pam_native_flush_handler)
    PHP_FE(pam_native_output_park, arginfo_pam_native_output_park)
    PHP_FE(pam_native_output_unpark, arginfo_pam_native_output_unpark)
    PHP_FE(pam_native_output_drop, arginfo_pam_native_output_drop)
    PHP_FE(pam_native_send_header_callback, arginfo_pam_native_send_header_callback)
    PHP_FE(pam_native_header_callback_park, arginfo_pam_native_header_callback_park)
    PHP_FE(pam_native_header_callback_unpark, arginfo_pam_native_header_callback_unpark)
    /* Shared tables and task workers (an Octane WorkerStopping listener or a
     * table's destructor calls them during shutdown), and pgsql's. */
    PAM_SHARED_FUNCTION_ENTRIES
    PAM_PG_FUNCTION_ENTRIES
    PHP_FE_END
};

uint32_t pam_native_abi_version(void)
{
    return PAM_NATIVE_ABI_VERSION;
}

static void pam_reset_runtime_cache(void)
{
    pam_runtime_class = NULL;
    pam_server_config_function = NULL;
    pam_runtime_info_function = NULL;
    pam_runtime_metrics_function = NULL;
    pam_runtime_diagnostics_function = NULL;
    pam_routes_info_function = NULL;
    pam_begin_http_dispatch_function = NULL;
    pam_resume_http_dispatch_function = NULL;
    pam_cancel_http_dispatch_function = NULL;
    pam_run_shutdown_functions_function = NULL;
    pam_dispatch_ws_function = NULL;
}

#ifndef PHP_WIN32
#include <unistd.h>
#endif

/* The computer's IANA time zone: TZ, then the /etc/localtime link
 * (".../zoneinfo/America/Sao_Paulo"). Empty when unknown. */
static bool pam_system_timezone(char *zone, size_t size)
{
    const char *environment = getenv("TZ");
    const char *name = NULL;
    char link[512];
    if (environment != NULL && environment[0] != '\0') {
        name = environment[0] == ':' ? environment + 1 : environment;
    }
#ifndef PHP_WIN32
    if (name == NULL || name[0] == '\0') {
        ssize_t length = readlink("/etc/localtime", link, sizeof(link) - 1);
        if (length > 0) {
            link[length] = '\0';
            const char *marker = strstr(link, "zoneinfo/");
            name = marker == NULL ? NULL : marker + strlen("zoneinfo/");
        }
    }
#endif
    if (name == NULL || name[0] == '\0' || name[0] == '/' || strlen(name) >= size) {
        return false;
    }
    for (const char *c = name; *c != '\0'; ++c) {
        bool allowed = (*c >= 'A' && *c <= 'Z') || (*c >= 'a' && *c <= 'z') ||
            (*c >= '0' && *c <= '9') || *c == '/' || *c == '_' || *c == '-' || *c == '+';
        if (!allowed) {
            return false;
        }
    }
    /* Bounded by the length check above: name plus its terminator fits. */
    memcpy(zone, name, strlen(name) + 1);
    return true;
}

/* Defaults php.ini can override: PHP ignores the system zone and falls back
 * to UTC, so date() was hours off wherever the user is not on UTC; the
 * embedder's extension_dir (pam_php_set_default_extension_dir). */
static void pam_hook_interrupt(void);

static void pam_ini_defaults(HashTable *configuration_hash)
{
    char zone[128];
    zval value;
    /* Not an INI matter: the embed SAPI's only callback between the engine's
     * startup and opcache's JIT setup (see pam_hook_interrupt). */
    pam_hook_interrupt();
    /* No X-Powered-By version banner unless php.ini asks for it (audit B4). */
    ZVAL_NEW_STR(&value, zend_string_init("0", 1, 1));
    zend_hash_str_update(configuration_hash, "expose_php", sizeof("expose_php") - 1, &value);
    /* error_reporting=E_ALL, PHP's own default, as a value: PHP 8.6 starts
     * every Fiber with the INI value, which is 0 when no php.ini sets one,
     * so warnings in requests (each runs in a Fiber) were silenced (#54). */
    {
        char level[16];
        int length = snprintf(level, sizeof level, "%d", E_ALL);
        ZVAL_NEW_STR(&value, zend_string_init(level, (size_t) length, 1));
        zend_hash_str_update(configuration_hash, "error_reporting", sizeof("error_reporting") - 1, &value);
    }
    if (pam_default_extension_dir != NULL) {
        ZVAL_NEW_STR(&value, zend_string_init(pam_default_extension_dir, strlen(pam_default_extension_dir), 1));
        zend_hash_str_update(configuration_hash, "extension_dir", sizeof("extension_dir") - 1, &value);
    }
    if (!pam_system_timezone(zone, sizeof(zone))) {
        return;
    }
    ZVAL_NEW_STR(&value, zend_string_init(zone, strlen(zone), 1));
    zend_hash_str_update(configuration_hash, "date.timezone", sizeof("date.timezone") - 1, &value);
}

void pam_php_set_default_extension_dir(const char *directory)
{
    free(pam_default_extension_dir);
    pam_default_extension_dir = directory != NULL ? strdup(directory) : NULL;
}

#ifndef PHP_WIN32
/* error_log() with no error_log ini, and every log line of the runtime
 * (Pam\Observability\Telemetry): one write(2) per line. The embed SAPI's
 * fprintf(stderr, "%s\n") goes out in pieces on an unbuffered stderr (128
 * bytes with glibc), and the workers of `pam start` share that stderr: lines
 * written at the same time interleaved, and a log collector lost the JSON
 * records. A line up to PIPE_BUF (4096 bytes with its
 * newline) is atomic on a pipe (systemd, Docker); on a file, every write is. */
static void pam_write_stderr(const char *data, size_t length)
{
    for (size_t written = 0; written < length;) {
        ssize_t sent = write(STDERR_FILENO, data + written, length - written);
        if (sent < 0 && errno == EINTR) {
            continue;
        }
        if (sent <= 0) {
            return;
        }
        written += (size_t) sent;
    }
}

static void pam_log_message(const char *message, int syslog_type)
{
    (void) syslog_type;
    size_t length = strlen(message);
    char stack[4096];
    char *line = length < sizeof(stack) ? stack : malloc(length + 1);
    if (line == NULL) {
        /* out of memory: the line in two writes rather than none */
        pam_write_stderr(message, length);
        pam_write_stderr("\n", 1);
        return;
    }
    memcpy(line, message, length);
    line[length] = '\n';
    pam_write_stderr(line, length + 1);
    if (line != stack) {
        free(line);
    }
}
#endif

/*
 * php_cli.c's sapi_cli_ub_write: a write to stdout that fails (a closed pipe,
 * `| head -c1`, fclose(STDOUT)) sets the exit status to 255 before aborting
 * the script. The embed SAPI aborted with status 0 (a script exited 0, `-r`
 * 70) and, with ignore_user_abort, retried the failed write forever.
 */
static size_t pam_cli_ub_write(const char *str, size_t str_length)
{
    if (pam_sapi_capturing) {
        /* PHP calls ub_write after the output handlers, with OG(running)
         * cleared: the request Fiber may wait for the client here, as in
         * flush(). A large write (readfile() of a mapped file) is held at
         * most pam_flush_threshold bytes at a time; `str` stays valid while
         * the Fiber waits, since it belongs to a frame of that Fiber. */
        size_t at = 0;
        while (at < str_length && pam_output_streams()) {
            size_t held = pam_sapi_captured.s != NULL ? ZSTR_LEN(pam_sapi_captured.s) : 0;
            if (held < pam_flush_threshold) {
                size_t take = MIN(str_length - at, pam_flush_threshold - held);
                smart_str_appendl(&pam_sapi_captured, str + at, take);
                at += take;
                held += take;
            }
            if (held >= pam_flush_threshold) {
                pam_flush_to_handler();
                if (EG(exception) != NULL) {
                    /* The client is gone: the rest of the write has nowhere to go. */
                    return str_length;
                }
                pam_pass_through_capture();
            }
        }
        if (at < str_length) {
            smart_str_appendl(&pam_sapi_captured, str + at, str_length - at);
        }
        return str_length;
    }

    const char *ptr = str;
    size_t remaining = str_length;

    while (remaining > 0) {
        ssize_t written = write(STDOUT_FILENO, ptr, remaining);
        if (written > 0) {
            ptr += written;
            remaining -= (size_t) written;
            continue;
        }
        if (written < 0 && errno == EINTR) {
            continue;
        }
        if (written < 0 && (errno == EAGAIN || errno == EWOULDBLOCK)) {
            /* a non-blocking stdout: wait default_socket_timeout, as php-cli */
            struct pollfd ready = {.fd = STDOUT_FILENO, .events = POLLOUT};
            zend_long timeout = FG(default_socket_timeout);
            int seconds = timeout < 0 || timeout > INT_MAX / 1000 ? -1 : (int) timeout;
            if (poll(&ready, 1, seconds < 0 ? -1 : seconds * 1000) > 0) {
                continue;
            }
        }
        EG(exit_status) = 255;
        php_handle_aborted_connection();
        break;
    }
    return (size_t) (ptr - str);
}

static int pam_embed_init(int argc, char **argv)
{
    static const char defaults[] =
        "html_errors=0\n"
        "register_argc_argv=1\n"
        "implicit_flush=1\n"
        "output_buffering=0\n"
        "max_execution_time=0\n"
        "max_input_time=-1\n";
    const char *overrides = getenv("PAM_INI_ENTRIES");
    size_t defaults_length = sizeof(defaults) - 1;
    size_t overrides_length = overrides == NULL ? 0 : strlen(overrides);

#ifdef SIGPIPE
    signal(SIGPIPE, SIG_IGN);
#endif
#ifdef ZTS
    php_tsrm_startup();
#ifdef PHP_WIN32
    ZEND_TSRMLS_CACHE_UPDATE();
#endif
#endif
    zend_signal_startup();
    sapi_startup(&php_embed_module);

    pam_ini_entries = malloc(defaults_length + overrides_length + 1);
    if (pam_ini_entries == NULL) {
        return FAILURE;
    }
    memcpy(pam_ini_entries, defaults, defaults_length);
    if (overrides_length > 0) {
        memcpy(pam_ini_entries + defaults_length, overrides, overrides_length);
    }
    pam_ini_entries[defaults_length + overrides_length] = '\0';
    php_embed_module.ini_entries = pam_ini_entries;
    php_embed_module.ini_defaults = pam_ini_defaults;
    php_embed_module.ub_write = pam_cli_ub_write;
    pam_embed_flush = php_embed_module.flush;
    php_embed_module.flush = pam_sapi_flush;
#ifndef PHP_WIN32
    php_embed_module.log_message = pam_log_message;
#endif
    /* Like the PHP CLI, never look for php.ini in the current directory.
     * The embed SAPI does by default: with PHPRC set to a directory (or
     * empty), `pam` run inside an untrusted checkout would load its
     * php-embed.ini / php-cli.ini / php.ini and run its auto_prepend_file. */
    php_embed_module.php_ini_ignore_cwd = 1;
    /* `pam -n`: like the PHP CLI, skip php.ini discovery (the compiled-in
     * prefix path, PHPRC and the scan directory) while keeping -d entries. */
    const char *ignore_ini = getenv("PAM_INI_IGNORE");
    if (ignore_ini != NULL && ignore_ini[0] == '1' && ignore_ini[1] == '\0') {
        php_embed_module.php_ini_ignore = 1;
    }
    if (argv != NULL && argc > 0) {
        php_embed_module.executable_location = argv[0];
    }

    if (php_embed_module.startup(&php_embed_module) == FAILURE) {
        php_embed_module.ini_entries = NULL;
        free(pam_ini_entries);
        pam_ini_entries = NULL;
        return FAILURE;
    }

    SG(options) |= SAPI_OPTION_NO_CHDIR;
    SG(request_info).argc = argc;
    SG(request_info).argv = argv;
    if (php_request_startup() == FAILURE) {
        php_module_shutdown();
        php_embed_module.ini_entries = NULL;
        free(pam_ini_entries);
        pam_ini_entries = NULL;
        return FAILURE;
    }
    SG(headers_sent) = 1;
    SG(request_info).no_headers = 1;
    php_register_variable("PHP_SELF", "-", NULL);
    return SUCCESS;
}

static zend_function *pam_runtime_function(const char *method)
{
    zend_function **cache = NULL;
    const char *normalized = NULL;
    size_t normalized_length = 0;

    if (strcmp(method, "serverConfig") == 0) {
        cache = &pam_server_config_function;
        normalized = "serverconfig";
    } else if (strcmp(method, "runtimeInfo") == 0) {
        cache = &pam_runtime_info_function;
        normalized = "runtimeinfo";
    } else if (strcmp(method, "runtimeMetrics") == 0) {
        cache = &pam_runtime_metrics_function;
        normalized = "runtimemetrics";
    } else if (strcmp(method, "runtimeDiagnostics") == 0) {
        cache = &pam_runtime_diagnostics_function;
        normalized = "runtimediagnostics";
    } else if (strcmp(method, "routesInfo") == 0) {
        cache = &pam_routes_info_function;
        normalized = "routesinfo";
    } else if (strcmp(method, "beginHttpDispatch") == 0) {
        cache = &pam_begin_http_dispatch_function;
        normalized = "beginhttpdispatch";
    } else if (strcmp(method, "resumeHttpDispatch") == 0) {
        cache = &pam_resume_http_dispatch_function;
        normalized = "resumehttpdispatch";
    } else if (strcmp(method, "cancelHttpDispatch") == 0) {
        cache = &pam_cancel_http_dispatch_function;
        normalized = "cancelhttpdispatch";
    } else if (strcmp(method, "runShutdownFunctions") == 0) {
        cache = &pam_run_shutdown_functions_function;
        normalized = "runshutdownfunctions";
    } else if (strcmp(method, "dispatchWs") == 0) {
        cache = &pam_dispatch_ws_function;
        normalized = "dispatchws";
    } else {
        return NULL;
    }

    if (*cache != NULL) {
        return *cache;
    }
    if (pam_runtime_class == NULL) {
        zend_string *class_name = zend_string_init(
            "Pam\\Internal\\Runtime",
            sizeof("Pam\\Internal\\Runtime") - 1,
            0
        );
        pam_runtime_class = zend_lookup_class(class_name);
        zend_string_release(class_name);
        if (pam_runtime_class == NULL) {
            return NULL;
        }
    }

    normalized_length = strlen(normalized);
    *cache = zend_hash_str_find_ptr(
        &pam_runtime_class->function_table,
        normalized,
        normalized_length
    );
    return *cache;
}

/* STDIN, STDOUT and STDERR as registered at startup. Outside the CLI SAPI,
 * php://stdout is a dup() of fd 1 (ext/standard/php_fopen_wrapper.c), so
 * fclose(STDOUT) closed only the copy: fd 1 stayed open and a reader of the
 * pipe saw EOF when the process exited. */
static php_stream *pam_stdio_streams[3];
static bool pam_stdio_closes_descriptors;
static zif_handler pam_original_fclose;

void pam_php_set_stdio_closes_descriptors(int enabled)
{
    pam_stdio_closes_descriptors = enabled != 0;
}

/* fclose() of a constant also closes fd 0, 1 or 2, as php-cli does (its
 * STDOUT is fd 1 itself): only while the runtime runs a script or -r code
 * (pam_php_set_stdio_closes_descriptors), never while it serves, where the
 * worker's fd 1 and 2 are the process output and a closed one would be
 * reused by the next accepted connection. Wraps the internal handler like
 * opcache wraps file_exists(). */
static ZEND_NAMED_FUNCTION(pam_fclose)
{
    int descriptor = -1;
    if (ZEND_NUM_ARGS() == 1) {
        zval *argument = ZEND_CALL_ARG(execute_data, 1);
        if (Z_TYPE_P(argument) == IS_RESOURCE) {
            php_stream *stream = zend_fetch_resource2(
                Z_RES_P(argument), NULL, php_file_le_stream(), php_file_le_pstream()
            );
            for (int fd = 0; stream != NULL && fd < 3; fd++) {
                if (stream == pam_stdio_streams[fd]) {
                    descriptor = fd;
                }
            }
        }
    }
    pam_original_fclose(INTERNAL_FUNCTION_PARAM_PASSTHRU);
    if (descriptor >= 0 && Z_TYPE_P(return_value) == IS_TRUE) {
        /* freed: a stream opened later may get its address */
        pam_stdio_streams[descriptor] = NULL;
        if (pam_stdio_closes_descriptors) {
            close(descriptor);
        }
    }
}

static void pam_wrap_fclose(void)
{
    zend_function *function = zend_hash_str_find_ptr(CG(function_table), "fclose", sizeof("fclose") - 1);
    if (function != NULL && function->type == ZEND_INTERNAL_FUNCTION
        && function->internal_function.handler != pam_fclose) {
        pam_original_fclose = function->internal_function.handler;
        function->internal_function.handler = pam_fclose;
    }
}

/*
 * mbstring state that is neither a directive nor reset by a later call: PHP-FPM gets it back from ext/mbstring's request
 * shutdown. The setters are wrapped, so that only a PHP call that changes one
 * pays for its restore; the wrappers are in place before any script is
 * compiled, so the JIT never calls the originals directly.
 */
enum {
    PAM_MB_DETECT_ORDER,
    PAM_MB_REGEX_ENCODING,
    PAM_MB_SUBSTITUTE_CHARACTER,
    PAM_MB_HTTP_OUTPUT,
    PAM_MB_SETTERS
};

static struct {
    const char *name;
    size_t name_length;
    zend_function *function; /* NULL: not loaded (mbstring, or its regex part) */
    zif_handler original;
    zval baseline;           /* what the getter returned at the worker's first request; IS_UNDEF: none */
} pam_mb_setters[PAM_MB_SETTERS] = {
    [PAM_MB_DETECT_ORDER] = {ZEND_STRL("mb_detect_order"), NULL, NULL, {{0}}},
    [PAM_MB_REGEX_ENCODING] = {ZEND_STRL("mb_regex_encoding"), NULL, NULL, {{0}}},
    [PAM_MB_SUBSTITUTE_CHARACTER] = {ZEND_STRL("mb_substitute_character"), NULL, NULL, {{0}}},
    [PAM_MB_HTTP_OUTPUT] = {ZEND_STRL("mb_http_output"), NULL, NULL, {{0}}},
};

/* Setters that succeeded in the current PHP call, one bit per pam_mb_setters entry. */
static uint32_t pam_mb_set_calls = 0;

static void pam_mb_setter_call(int index, INTERNAL_FUNCTION_PARAMETERS)
{
    pam_mb_setters[index].original(INTERNAL_FUNCTION_PARAM_PASSTHRU);
    /* each setter returns true, and only a setter does: the getters return the value */
    if (Z_TYPE_P(return_value) == IS_TRUE) {
        pam_mb_set_calls |= 1u << index;
    }
}

#define PAM_MB_SETTER(index) \
    static ZEND_NAMED_FUNCTION(pam_mb_setter_##index) \
    { \
        pam_mb_setter_call(index, INTERNAL_FUNCTION_PARAM_PASSTHRU); \
    }
PAM_MB_SETTER(0)
PAM_MB_SETTER(1)
PAM_MB_SETTER(2)
PAM_MB_SETTER(3)
#undef PAM_MB_SETTER

/*
 * PHP 8.6 deprecates mb_regex_encoding(). The calls PAM makes itself, to read
 * the baseline and to put it back, are not the script's: they run with the
 * flag cleared, so that they neither print the deprecation before the first
 * response's headers nor leave it in error_get_last(). No PHP code runs before
 * the flag is back, so a call from the script still gets its deprecation.
 * Returns the flag to OR back in.
 */
static uint32_t pam_mb_setter_quiet(int index)
{
    zend_function *function = pam_mb_setters[index].function;
    uint32_t deprecated = function->common.fn_flags & ZEND_ACC_DEPRECATED;
    function->common.fn_flags &= ~ZEND_ACC_DEPRECATED;
    return deprecated;
}

static void pam_wrap_mb_setters(void)
{
    static const zif_handler wrappers[PAM_MB_SETTERS] = {pam_mb_setter_0, pam_mb_setter_1, pam_mb_setter_2, pam_mb_setter_3};
    for (int index = 0; index < PAM_MB_SETTERS; index++) {
        zend_function *function = zend_hash_str_find_ptr(
            CG(function_table),
            pam_mb_setters[index].name,
            pam_mb_setters[index].name_length
        );
        if (function == NULL || function->type != ZEND_INTERNAL_FUNCTION
            || function->internal_function.handler == wrappers[index]) {
            continue;
        }
        pam_mb_setters[index].function = function;
        pam_mb_setters[index].original = function->internal_function.handler;
        function->internal_function.handler = wrappers[index];
    }
}

/*
 * Process state PHP-FPM gets back when a request ends, and that no directive
 * holds: the engine's error and exception handlers,
 * the last error, the umask and environment ext/standard's request shutdown
 * puts back, the response headers of the last outgoing HTTP request it drops,
 * the working directory, the mt_srand()/srand() seed ext/random forgets at
 * request start, ext/libxml's error mode, error list, entity
 * loader and stream context, the default stream context and the SAPI's header callback, which
 * belong to the request. As with the mbstring setters, the functions that
 * change them are wrapped, so that only a PHP call that changes one pays for
 * its restore.
 */
enum {
    PAM_PROC_ERROR_HANDLER,
    PAM_PROC_EXCEPTION_HANDLER,
    PAM_PROC_LAST_ERROR, /* no wrapper: every error sets it */
    PAM_PROC_LAST_HTTP_HEADERS, /* no wrapper: every http:// open sets it */
    PAM_PROC_UMASK,
    PAM_PROC_CWD,
    PAM_PROC_PUTENV,
    PAM_PROC_MT_RAND,
    PAM_PROC_LIBXML,
    PAM_PROC_STREAM_CONTEXT,
    PAM_PROC_HEADER_CALLBACK,
    PAM_PROC_STREAM_WRAPPERS,
    PAM_PROC_SIGNALS,
    PAM_PROC_SHUTDOWN_FUNCTIONS, /* not a state: the request's functions run when it ends (ADR 0050) */
    PAM_PROC_STATES
};

static struct {
    const char *name;
    size_t name_length;
    int state;
    bool needs_argument; /* only a call with a non-null argument changes the state */
    zend_function *function;
    zif_handler original;
} pam_proc_functions[] = {
    {ZEND_STRL("set_error_handler"), PAM_PROC_ERROR_HANDLER, false, NULL, NULL},
    {ZEND_STRL("restore_error_handler"), PAM_PROC_ERROR_HANDLER, false, NULL, NULL},
    {ZEND_STRL("set_exception_handler"), PAM_PROC_EXCEPTION_HANDLER, false, NULL, NULL},
    {ZEND_STRL("restore_exception_handler"), PAM_PROC_EXCEPTION_HANDLER, false, NULL, NULL},
    {ZEND_STRL("umask"), PAM_PROC_UMASK, true, NULL, NULL},
    {ZEND_STRL("chdir"), PAM_PROC_CWD, false, NULL, NULL},
    {ZEND_STRL("putenv"), PAM_PROC_PUTENV, false, NULL, NULL},
    {ZEND_STRL("mt_srand"), PAM_PROC_MT_RAND, false, NULL, NULL},
    {ZEND_STRL("srand"), PAM_PROC_MT_RAND, false, NULL, NULL},
    {ZEND_STRL("libxml_use_internal_errors"), PAM_PROC_LIBXML, true, NULL, NULL},
    {ZEND_STRL("libxml_set_external_entity_loader"), PAM_PROC_LIBXML, false, NULL, NULL},
    {ZEND_STRL("libxml_set_streams_context"), PAM_PROC_LIBXML, false, NULL, NULL},
    /* the handle it returns is the only way to change the default context's options and notifier */
    {ZEND_STRL("stream_context_get_default"), PAM_PROC_STREAM_CONTEXT, false, NULL, NULL},
    {ZEND_STRL("stream_context_set_default"), PAM_PROC_STREAM_CONTEXT, false, NULL, NULL},
    {ZEND_STRL("header_register_callback"), PAM_PROC_HEADER_CALLBACK, false, NULL, NULL},
    {ZEND_STRL("stream_wrapper_register"), PAM_PROC_STREAM_WRAPPERS, false, NULL, NULL},
    {ZEND_STRL("stream_register_wrapper"), PAM_PROC_STREAM_WRAPPERS, false, NULL, NULL},
    {ZEND_STRL("stream_wrapper_unregister"), PAM_PROC_STREAM_WRAPPERS, false, NULL, NULL},
    {ZEND_STRL("stream_wrapper_restore"), PAM_PROC_STREAM_WRAPPERS, false, NULL, NULL},
    {ZEND_STRL("pcntl_signal"), PAM_PROC_SIGNALS, false, NULL, NULL},
    {ZEND_STRL("register_shutdown_function"), PAM_PROC_SHUTDOWN_FUNCTIONS, false, NULL, NULL},
};

#define PAM_PROC_FUNCTIONS (sizeof pam_proc_functions / sizeof pam_proc_functions[0])

/* States a wrapped function was called for in the current PHP call, one bit per PAM_PROC_* state. */
static uint32_t pam_proc_set_calls = 0;

/*
 * register_shutdown_function() in the current PHP call: the keys of its
 * entries in BG(user_shutdown_function_names), in order. Those of the
 * bootstrap, before any request, are never attributed and run when the
 * worker ends, as before; those of a request run when it ends (ADR 0050).
 */
static zend_ulong *pam_shutdown_call_keys = NULL; /* persistent */
static uint32_t pam_shutdown_call_count = 0;
static uint32_t pam_shutdown_call_capacity = 0;

static zend_long pam_shutdown_next_key(void)
{
    HashTable *functions = BG(user_shutdown_function_names);
    return functions != NULL ? functions->nNextFreeElement : ZEND_LONG_MIN;
}

static void pam_shutdown_registered(void)
{
    HashTable *functions = BG(user_shutdown_function_names);
    if (functions == NULL || functions->nNextFreeElement <= 0) {
        return;
    }
    if (pam_shutdown_call_count == pam_shutdown_call_capacity) {
        pam_shutdown_call_capacity = pam_shutdown_call_capacity == 0 ? 4 : pam_shutdown_call_capacity * 2;
        pam_shutdown_call_keys = safe_perealloc(pam_shutdown_call_keys, pam_shutdown_call_capacity, sizeof *pam_shutdown_call_keys, 0, 1);
    }
    /* append_user_shutdown_function() inserts at the next index */
    pam_shutdown_call_keys[pam_shutdown_call_count++] = (zend_ulong) (functions->nNextFreeElement - 1);
}

static ZEND_NAMED_FUNCTION(pam_proc_function)
{
    zend_function *function = EX(func);
    for (size_t index = 0; index < PAM_PROC_FUNCTIONS; index++) {
        if (pam_proc_functions[index].function != function) {
            continue;
        }
        if (pam_proc_functions[index].state == PAM_PROC_SHUTDOWN_FUNCTIONS) {
            /* kept per request instead, see pam_shutdown_registered() */
        } else if (!pam_proc_functions[index].needs_argument
            || (ZEND_NUM_ARGS() > 0 && Z_TYPE_P(ZEND_CALL_ARG(execute_data, 1)) != IS_NULL)) {
            pam_proc_set_calls |= 1u << pam_proc_functions[index].state;
        }
        zend_long next = pam_shutdown_next_key();
        pam_proc_functions[index].original(INTERNAL_FUNCTION_PARAM_PASSTHRU);
        if (pam_proc_functions[index].state == PAM_PROC_SHUTDOWN_FUNCTIONS && pam_shutdown_next_key() != next) {
            pam_shutdown_registered();
        }
        return;
    }
}

static void pam_wrap_proc_functions(void)
{
    for (size_t index = 0; index < PAM_PROC_FUNCTIONS; index++) {
        zend_function *function = zend_hash_str_find_ptr(
            CG(function_table),
            pam_proc_functions[index].name,
            pam_proc_functions[index].name_length
        );
        if (function == NULL || function->type != ZEND_INTERNAL_FUNCTION
            || function->internal_function.handler == pam_proc_function) {
            continue;
        }
        pam_proc_functions[index].function = function;
        pam_proc_functions[index].original = function->internal_function.handler;
        function->internal_function.handler = pam_proc_function;
    }
}

static zend_function *pam_proc_wrapped(const char *name, size_t name_length)
{
    for (size_t index = 0; index < PAM_PROC_FUNCTIONS; index++) {
        if (pam_proc_functions[index].name_length == name_length
            && memcmp(pam_proc_functions[index].name, name, name_length) == 0) {
            return pam_proc_functions[index].function;
        }
    }
    return NULL;
}

static int pam_register_file_handles(void)
{
    php_stream *input;
    php_stream *output;
    php_stream *error;
    zend_constant constant;

    input = php_stream_open_wrapper("php://stdin", "rb", 0, NULL);
    output = php_stream_open_wrapper("php://stdout", "wb", 0, NULL);
    error = php_stream_open_wrapper("php://stderr", "wb", 0, NULL);
    if (input == NULL || output == NULL || error == NULL) {
        if (input != NULL) {
            php_stream_close(input);
        }
        if (output != NULL) {
            php_stream_close(output);
        }
        if (error != NULL) {
            php_stream_close(error);
        }
        return FAILURE;
    }

    input->flags |= PHP_STREAM_FLAG_NO_RSCR_DTOR_CLOSE;
    output->flags |= PHP_STREAM_FLAG_NO_RSCR_DTOR_CLOSE;
    error->flags |= PHP_STREAM_FLAG_NO_RSCR_DTOR_CLOSE;
    pam_stdio_streams[0] = input;
    pam_stdio_streams[1] = output;
    pam_stdio_streams[2] = error;

    php_stream_to_zval(input, &constant.value);
    Z_CONSTANT_FLAGS(constant.value) = 0;
    constant.name = zend_string_init_interned("STDIN", sizeof("STDIN") - 1, 0);
    zend_register_constant(&constant);

    php_stream_to_zval(output, &constant.value);
    Z_CONSTANT_FLAGS(constant.value) = 0;
    constant.name = zend_string_init_interned("STDOUT", sizeof("STDOUT") - 1, 0);
    zend_register_constant(&constant);

    php_stream_to_zval(error, &constant.value);
    Z_CONSTANT_FLAGS(constant.value) = 0;
    constant.name = zend_string_init_interned("STDERR", sizeof("STDERR") - 1, 0);
    zend_register_constant(&constant);

    return SUCCESS;
}

/* PHP entry points run since boot: the INI and state tracking knows when PHP ran in between. */
static uint64_t pam_php_entries = 0;

static int pam_runtime_call(
    const char *method,
    uint32_t parameter_count,
    zval *parameters,
    zval *result
)
{
    pam_php_entries++;
    zend_function *function = pam_runtime_function(method);
    if (function == NULL) {
        return FAILURE;
    }

    zend_call_known_function(
        function,
        NULL,
        pam_runtime_class,
        result,
        parameter_count,
        parameters,
        NULL
    );
    return Z_ISUNDEF_P(result) ? FAILURE : SUCCESS;
}

static int pam_copy_string_result(zval *result, char **output, size_t *output_length)
{
    char *copy;

    if (Z_TYPE_P(result) != IS_STRING) {
        return FAILURE;
    }

    copy = malloc(Z_STRLEN_P(result) + 1);
    if (copy == NULL) {
        return FAILURE;
    }

    memcpy(copy, Z_STRVAL_P(result), Z_STRLEN_P(result));
    copy[Z_STRLEN_P(result)] = '\0';
    *output = copy;
    *output_length = Z_STRLEN_P(result);

    return SUCCESS;
}

/*
 * DateTime::format() and DateTimeImmutable::format() with DATE_ATOM
 * ("Y-m-d\TH:i:sP", also DATE_RFC3339) for a time in UTC or at a fixed
 * offset: the bytes php_date.c's date_format() writes, without its seven
 * snprintf() calls. Every other format, time zone or range goes to PHP's own
 * handler. PAM_FAST_DATE_FORMAT=0 leaves the methods untouched.
 */
static zif_handler pam_php_date_format = NULL;

static void pam_write_2(char *output, int value)
{
    output[0] = (char) ('0' + value / 10);
    output[1] = (char) ('0' + value % 10);
}

static bool pam_format_atom(const timelib_time *time, char output[25])
{
    int offset;

    if (time == NULL || !time->is_localtime) {
        return false;
    }
    switch (time->zone_type) {
        case TIMELIB_ZONETYPE_OFFSET:
            offset = (int) time->z;
            break;
        case TIMELIB_ZONETYPE_ABBR:
            offset = (int) (time->z + (time->dst * 3600));
            break;
        case TIMELIB_ZONETYPE_ID:
            /* UTC has no transitions: its offset is always 0. */
            if (time->tz_info == NULL || time->tz_info->name == NULL
                || strcmp(time->tz_info->name, "UTC") != 0) {
                return false;
            }
            offset = 0;
            break;
        default:
            return false;
    }
    if (time->y < 0 || time->y > 9999
        || time->m < 0 || time->m > 99 || time->d < 0 || time->d > 99
        || time->h < 0 || time->h > 99 || time->i < 0 || time->i > 99
        || time->s < 0 || time->s > 99) {
        return false;
    }
    int hours = abs(offset / 3600);
    int minutes = abs((offset % 3600) / 60);
    if (hours > 99) {
        return false;
    }
    int year = (int) time->y;
    output[0] = (char) ('0' + year / 1000);
    output[1] = (char) ('0' + year / 100 % 10);
    output[2] = (char) ('0' + year / 10 % 10);
    output[3] = (char) ('0' + year % 10);
    output[4] = '-';
    pam_write_2(output + 5, (int) time->m);
    output[7] = '-';
    pam_write_2(output + 8, (int) time->d);
    output[10] = 'T';
    pam_write_2(output + 11, (int) time->h);
    output[13] = ':';
    pam_write_2(output + 14, (int) time->i);
    output[16] = ':';
    pam_write_2(output + 17, (int) time->s);
    output[19] = offset < 0 ? '-' : '+';
    pam_write_2(output + 20, hours);
    output[22] = ':';
    pam_write_2(output + 23, minutes);
    return true;
}

static ZEND_NAMED_FUNCTION(pam_date_format_method)
{
    if (ZEND_NUM_ARGS() == 1 && Z_TYPE(EX(This)) == IS_OBJECT) {
        zval *format = ZEND_CALL_ARG(execute_data, 1);
        if (Z_TYPE_P(format) == IS_STRING
            && zend_string_equals_literal(Z_STR_P(format), "Y-m-d\\TH:i:sP")) {
            php_date_obj *date = php_date_obj_from_obj(Z_OBJ(EX(This)));
            char output[25];
            if (pam_format_atom(date->time, output)) {
                RETURN_STRINGL(output, sizeof(output));
            }
        }
    }
    pam_php_date_format(INTERNAL_FUNCTION_PARAM_PASSTHRU);
}

static void pam_install_date_format(void)
{
    const char *setting = getenv("PAM_FAST_DATE_FORMAT");
    if (setting != NULL && strcmp(setting, "0") == 0) {
        return;
    }
    zend_class_entry *classes[] = {php_date_get_date_ce(), php_date_get_immutable_ce()};
    zend_function *methods[2];
    for (size_t index = 0; index < 2; index++) {
        methods[index] = classes[index] == NULL
            ? NULL
            : zend_hash_str_find_ptr(&classes[index]->function_table, "format", sizeof("format") - 1);
        if (methods[index] == NULL || methods[index]->type != ZEND_INTERNAL_FUNCTION) {
            return;
        }
    }
    /* Both methods are aliases of date_format(); anything else is left alone. */
    if (methods[0]->internal_function.handler != methods[1]->internal_function.handler
        || methods[0]->internal_function.handler == pam_date_format_method) {
        return;
    }
    pam_php_date_format = methods[0]->internal_function.handler;
    methods[0]->internal_function.handler = pam_date_format_method;
    methods[1]->internal_function.handler = pam_date_format_method;
}

/*
 * Request deadline interrupt. The request watchdog (c/src/request.c) runs on
 * its own thread; when PHP code keeps the loop thread past a request's
 * deadline (a CPU loop, a retry loop around sleeps), it asks for the stop
 * max_execution_time uses: EG(vm_interrupt), which the VM checks at loop
 * headers, function entries and after internal calls. A native call that
 * never returns is not reached: the master's SIGTERM ends a sleep() or a
 * blocking read, and the interrupt is taken when it returns.
 *
 * The first interrupt throws Pam\Http\RequestTimedOut (an \Error, so a
 * catch (\Exception) lets it through): the request's finally blocks and
 * catch-and-rethrow cleanups run (a framework's per-request state, a
 * transaction's rollback), and the worker stays fit to serve the requests it
 * already holds while it drains. Only when PHP still keeps the thread a grace
 * period after the VM took the interrupt (the exception was swallowed) does
 * the watchdog ask for the second stage, a fatal error, as under
 * max_execution_time: the dispatch leaves through its bailout, and the worker
 * runs no more PHP. The grace counts from pam_deadline_taken, not from the
 * deadline: a native call that outlasted it has not seen the exception yet.
 *
 * The engine is NTS, so EG() is one process global; the flags are atomics,
 * stored from the other thread as PHP's own SIGPROF handler stores them.
 */
static zend_atomic_int pam_deadline_interrupt;
/* The VM took the interrupt asked for last (pam_php_interrupt_taken). */
static zend_atomic_bool pam_deadline_taken;
static unsigned long long pam_deadline_timeout_ms;
static zend_atomic_bool *pam_vm_interrupt;
static void (*pam_previous_interrupt_function)(zend_execute_data *execute_data);

static void pam_interrupt_function(zend_execute_data *execute_data)
{
    int stage = zend_atomic_int_exchange_ex(&pam_deadline_interrupt, PAM_INTERRUPT_NONE);
    if (stage != PAM_INTERRUPT_NONE) {
        /* PHP code runs: from now on it has the grace period to return. With
         * an exception already in flight, that one unwinds the request. */
        zend_atomic_bool_store_ex(&pam_deadline_taken, true);
    }
    if (stage == PAM_INTERRUPT_THROW && EG(exception) == NULL) {
        /* Declared by the runtime prelude; looked up without autoloading, so
         * no PHP code runs inside the interrupt. */
        zend_class_entry *timed_out = zend_hash_str_find_ptr(
            EG(class_table),
            "pam\\http\\requesttimedout",
            sizeof("pam\\http\\requesttimedout") - 1
        );
        if (timed_out != NULL) {
            zend_throw_exception_ex(
                timed_out,
                0,
                "Maximum execution time of %llu ms exceeded (requestTimeoutMs): the request was answered with 504",
                pam_deadline_timeout_ms
            );
        } else {
            stage = PAM_INTERRUPT_FATAL;
        }
    }
    if (stage == PAM_INTERRUPT_FATAL) {
        zend_error_noreturn(
            E_ERROR,
            "Maximum execution time of %llu ms exceeded (requestTimeoutMs), and the code kept running after "
            "Pam\\Http\\RequestTimedOut: the request was answered with 504",
            pam_deadline_timeout_ms
        );
    }
    if (pam_previous_interrupt_function != NULL) {
        pam_previous_interrupt_function(execute_data);
    }
}

/*
 * Installs the hook while PHP starts, between zend_startup(), which resets
 * zend_interrupt_function, and opcache's post-startup, which builds the JIT's
 * interrupt stub with the function it finds then. Installed later (after
 * php_embed_init), the hook was never called from JIT-compiled code, and a
 * loop that `pam start` compiled with its default opcache.jit=tracing ran on
 * past the deadline. pam_ini_defaults() is the embed SAPI's callback in that
 * window; a module that chains the hook (pcntl) does so after it.
 */
static void pam_hook_interrupt(void)
{
    if (zend_interrupt_function != pam_interrupt_function) {
        pam_previous_interrupt_function = zend_interrupt_function;
        zend_interrupt_function = pam_interrupt_function;
    }
}

static void pam_install_interrupt(void)
{
    zend_atomic_int_store_ex(&pam_deadline_interrupt, PAM_INTERRUPT_NONE);
    zend_atomic_bool_store_ex(&pam_deadline_taken, false);
    pam_vm_interrupt = &EG(vm_interrupt);
}

static void pam_remove_interrupt(void)
{
    /* A module that chained the hook after it (pcntl) keeps calling it until
     * the engine shuts down; the next startup installs it afresh. */
    if (zend_interrupt_function == pam_interrupt_function) {
        zend_interrupt_function = pam_previous_interrupt_function;
        pam_previous_interrupt_function = NULL;
    }
    pam_vm_interrupt = NULL;
}

void pam_php_interrupt_request(unsigned long long timeout_ms, int stage)
{
    zend_atomic_bool *vm_interrupt = pam_vm_interrupt;
    if (vm_interrupt == NULL || (stage != PAM_INTERRUPT_THROW && stage != PAM_INTERRUPT_FATAL)) {
        return;
    }
    /* published by the sequentially consistent store of the stage below */
    pam_deadline_timeout_ms = timeout_ms;
    if (stage == PAM_INTERRUPT_THROW) {
        zend_atomic_bool_store_ex(&pam_deadline_taken, false);
    }
    zend_atomic_int_store_ex(&pam_deadline_interrupt, stage);
    zend_atomic_bool_store_ex(vm_interrupt, true);
}

int pam_php_interrupt_taken(void)
{
    return zend_atomic_bool_load_ex(&pam_deadline_taken) ? 1 : 0;
}

void pam_php_forget_interrupt(void)
{
    zend_atomic_int_store_ex(&pam_deadline_interrupt, PAM_INTERRUPT_NONE);
    zend_atomic_bool_store_ex(&pam_deadline_taken, false);
}

int pam_php_init(int argc, char **argv)
{
    /*
     * Embed does not normally expose PHP_BINARY and identifies as a web SAPI.
     * Composer deliberately rejects PHAR execution in that mode, while Laravel
     * package providers use CLI identity to register Artisan commands. Pam opts
     * into CLI identity only for explicit CLI processes. A pam start worker
     * (PAM_WORKER=1) is a web server SAPI of its own, `pam`, as FrankenPHP is
     * `frankenphp`: frameworks treat `embed` like `cli` and never flush() a
     * streamed response there (Symfony's EventStreamResponse). Scripts
     * keep the `embed` SAPI.
     */
    php_embed_module.executable_location = argc > 0 ? argv[0] : NULL;
    const char *worker = getenv("PAM_WORKER");
    if (getenv("PAM_COMPOSER_MODE") != NULL || getenv("PAM_CLI_MODE") != NULL) {
        php_embed_module.name = "cli";
        php_embed_module.pretty_name = "Pam CLI";
    } else if (worker != NULL && strcmp(worker, "1") == 0) {
        php_embed_module.name = "pam";
        php_embed_module.pretty_name = "PAM";
    } else {
        php_embed_module.name = "embed";
        php_embed_module.pretty_name = "PHP Embedded Library";
    }
    pam_reset_runtime_cache();
    php_embed_module.additional_functions = pam_sapi_functions;
    if (pam_embed_init(argc - 1, argv + 1) == FAILURE) {
        return PAM_INITIALIZATION_FAILURE;
    }

    pam_initialized = true;
    pam_set_php_binary(argc > 0 ? argv[0] : NULL);
    pam_install_date_format();
    if (pam_register_file_handles() == FAILURE) {
        php_embed_shutdown();
        pam_initialized = false;
        pam_reset_runtime_cache();
        return PAM_INITIALIZATION_FAILURE;
    }
    pam_wrap_fclose();
    pam_wrap_passthru();
    pam_wrap_mb_setters();
    pam_wrap_proc_functions();
    pam_install_interrupt();
    return PAM_SUCCESS;
}

int pam_php_eval(
    const char *source,
    size_t source_length,
    const char *source_name
)
{
    int exit_code = PAM_SUCCESS;

    if (!pam_initialized) {
        return PAM_INITIALIZATION_FAILURE;
    }

    pam_php_entries++;
    zend_first_try {
        if (zend_eval_stringl(
            source,
            source_length,
            NULL,
            source_name
        ) == FAILURE) {
            exit_code = PAM_INITIALIZATION_FAILURE;
        }

        if (EG(exit_status) != PAM_SUCCESS) {
            exit_code = EG(exit_status);
        }
    } zend_catch {
        exit_code = EG(exit_status);
        if (exit_code == PAM_SUCCESS) {
            exit_code = PAM_INITIALIZATION_FAILURE;
        }
    } zend_end_try();

    return exit_code;
}

/*
 * `php -r`: php_cli.c runs the code with zend_eval_string_ex(..., 1), so an
 * uncaught exception, an Error or a ParseError goes through the error handler
 * ("PHP Fatal error:  Uncaught ...", "PHP Parse error: ...") and sets
 * EG(exit_status) to 255. pam_php_eval leaves the exception pending (the code
 * ran "successfully", status 0) and a parse error was a silent 70. The status
 * is EG(exit_status) alone, as in php-cli: zend_exception_error() also returns
 * FAILURE for the unwind of a plain exit(0).
 */
int pam_php_eval_main(
    const char *source,
    size_t source_length,
    const char *source_name
)
{
    int exit_code = PAM_SUCCESS;

    if (!pam_initialized) {
        return PAM_INITIALIZATION_FAILURE;
    }

    pam_php_entries++;
    zend_first_try {
        (void) zend_eval_stringl_ex(source, source_length, NULL, source_name, true);
        exit_code = EG(exit_status);
    } zend_catch {
        exit_code = EG(exit_status);
    } zend_end_try();

    return exit_code;
}

/*
 * The PAM runtime prelude is required from files (so OPcache keeps its
 * opcodes), but it is part of the runtime, not of the application: the Rust
 * launcher eval'd it from strings and get_included_files() never listed it.
 */
void pam_php_forget_included_file(const char *filename)
{
    char resolved[MAXPATHLEN];

    if (pam_initialized && VCWD_REALPATH(filename, resolved) != NULL) {
        zend_hash_str_del(&EG(included_files), resolved, strlen(resolved));
    }
}

/*
 * php-cli runs the main script before anything else, so get_included_files()
 * starts with it. PAM preloads the Composer autoloader first; without this
 * the main script was listed after the autoloader's files, and tools that
 * drop the first entry as "the entry script" re-included it. PHPUnit's
 * process isolation (preserveGlobalState) required vendor/bin/phpunit inside
 * every child, which then ran the whole runner again.
 */
static void pam_list_primary_script_first(const char *filename)
{
    char resolved[MAXPATHLEN];
    HashTable reordered;
    zend_string *key;

    if (zend_hash_num_elements(&EG(included_files)) == 0 ||
        VCWD_REALPATH(filename, resolved) == NULL) {
        return;
    }
    zend_hash_init(&reordered, zend_hash_num_elements(&EG(included_files)) + 1, NULL, NULL, 0);
    zend_hash_str_add_empty_element(&reordered, resolved, strlen(resolved));
    ZEND_HASH_FOREACH_STR_KEY(&EG(included_files), key) {
        if (key != NULL) {
            zend_hash_add_empty_element(&reordered, key);
        }
    } ZEND_HASH_FOREACH_END();
    zend_hash_destroy(&EG(included_files));
    EG(included_files) = reordered;
}

int pam_php_execute_file(const char *filename, int primary)
{
    int exit_code = PAM_SUCCESS;

    if (!pam_initialized) {
        return PAM_INITIALIZATION_FAILURE;
    }

    /* Declared before the try block (its address escapes, so a bailout cannot
     * clobber it): the handle and its stream are destroyed even after exit(). */
    zend_file_handle script;
    zend_stream_init_filename(&script, filename);

    pam_php_entries++;
    zend_first_try {
        if (primary) {
            pam_list_primary_script_first(filename);
        }
        CG(skip_shebang) = 1;
        pam_reset_sapi_response(200);

        /*
         * php_execute_script() also returns false for a deliberate exit(0).
         * EG(exit_status) is the authoritative CLI-compatible status in that
         * case and for fatal/parse failures. Treating the boolean as an exit
         * code made successful PHPUnit and Pest runs appear to fail.
         */
        (void) php_execute_script(&script);
        exit_code = EG(exit_status);
    } zend_catch {
        exit_code = EG(exit_status);
    } zend_end_try();
    zend_destroy_file_handle(&script);

    return exit_code;
}

/* Exported by main/php_ini.c without a header; sapi/cli/php_cli.c declares them the same way. */
PHPAPI extern char *php_ini_opened_path;
PHPAPI extern char *php_ini_scanned_path;
PHPAPI extern char *php_ini_scanned_files;

/* php_cli.c's module_name_cmp: -m lists modules case-insensitively sorted. */
static int pam_module_name_compare(Bucket *first, Bucket *second)
{
    return strcasecmp(((zend_module_entry *) Z_PTR(first->val))->name, ((zend_module_entry *) Z_PTR(second->val))->name);
}

static int pam_zend_extension_compare(const zend_llist_element **first, const zend_llist_element **second)
{
    return strcmp(((zend_extension *) (*first)->data)->name, ((zend_extension *) (*second)->data)->name);
}

static void pam_print_zend_extension(zend_extension *extension)
{
    php_printf("%s\n", extension->name);
}

/*
 * The php-cli flags that inspect the engine without running code (#528):
 * 'v' (-v), 'm' (-m), 'i' (-i) and 'I' (--ini), with php_cli.c's output.
 */
int pam_php_cli_info(char mode)
{
    if (!pam_initialized) {
        return PAM_INITIALIZATION_FAILURE;
    }
    int exit_code = PAM_SUCCESS;
    zend_first_try {
        switch (mode) {
        case 'v': {
            /* the SAPI tools parse from the first line: "PHP 8.5.13 (cli) ..." */
            const char *name = php_embed_module.name;
            php_embed_module.name = "cli";
            php_print_version(&php_embed_module);
            php_embed_module.name = name;
            break;
        }
        case 'm': {
            HashTable sorted;
            zend_hash_init(&sorted, zend_hash_num_elements(&module_registry), NULL, NULL, 0);
            zend_hash_copy(&sorted, &module_registry, NULL);
            zend_hash_sort(&sorted, pam_module_name_compare, 0);
            php_printf("[PHP Modules]\n");
            zend_module_entry *module;
            ZEND_HASH_MAP_FOREACH_PTR(&sorted, module) {
                php_printf("%s\n", module->name);
            } ZEND_HASH_FOREACH_END();
            zend_hash_destroy(&sorted);
            php_printf("\n[Zend Modules]\n");
            zend_llist extensions;
            zend_llist_copy(&extensions, &zend_extensions);
            extensions.dtor = NULL;
            zend_llist_sort(&extensions, pam_zend_extension_compare);
            zend_llist_apply(&extensions, (llist_apply_func_t) pam_print_zend_extension);
            zend_llist_destroy(&extensions);
            php_printf("\n");
            break;
        }
        case 'i': {
            /* plain text like php_cli.c's SAPI, whatever this SAPI's phpinfo() prints,
             * and the same "Server API" as the "(cli)" of -v */
            int as_text = sapi_module.phpinfo_as_text;
            char *pretty_name = sapi_module.pretty_name;
            sapi_module.phpinfo_as_text = 1;
            sapi_module.pretty_name = (char *) "Command Line Interface";
            php_print_info(PHP_INFO_ALL & ~PHP_INFO_CREDITS);
            sapi_module.pretty_name = pretty_name;
            sapi_module.phpinfo_as_text = as_text;
            break;
        }
        case 'I':
            php_printf("Configuration File (php.ini) Path: \"%s\"\n", PHP_CONFIG_FILE_PATH);
            if (php_ini_opened_path != NULL) {
                php_printf("Loaded Configuration File:         \"%s\"\n", php_ini_opened_path);
            } else {
                php_printf("Loaded Configuration File:         (none)\n");
            }
            if (php_ini_scanned_path != NULL) {
                php_printf("Scan for additional .ini files in: \"%s\"\n", php_ini_scanned_path);
            } else {
                php_printf("Scan for additional .ini files in: (none)\n");
            }
            php_printf("Additional .ini files parsed:      %s\n",
                       php_ini_scanned_files != NULL ? php_ini_scanned_files : "(none)");
            break;
        default:
            exit_code = PAM_EXECUTION_FAILURE;
            break;
        }
        php_output_end_all();
    } zend_catch {
        exit_code = EG(exit_status) != PAM_SUCCESS ? EG(exit_status) : PAM_EXECUTION_FAILURE;
    } zend_end_try();
    return exit_code;
}

/*
 * A directory opens like a file but every read fails with EISDIR, which the
 * compiler turns into a notice and an include_path error. php_cli.c even
 * reports it as having no syntax errors; pam -l names it as not openable.
 * fstat() of the stream already open, so the name is not looked up again.
 */
static bool pam_lint_opened_directory(zend_file_handle *script)
{
    php_stream_statbuf stat_buffer;
    return script->type == ZEND_HANDLE_STREAM
        && php_stream_stat((php_stream *) script->handle.stream.handle, &stat_buffer) == 0
        && S_ISDIR(stat_buffer.sb.st_mode);
}

/*
 * php -l: compiles each file without running it, in a request of its own
 * like php_cli.c (top-level classes are declared at compile time, so two
 * files may define the same class). No file: stdin as "Standard input code".
 * 0 when every file compiles, 255 after a syntax error, 1 when a file cannot
 * be opened (or is a directory); the last failure wins, as in the PHP CLI.
 */
int pam_php_lint(char **files, int file_count)
{
    if (!pam_initialized) {
        return PAM_INITIALIZATION_FAILURE;
    }
    int exit_code = PAM_SUCCESS;
    int count = file_count > 0 ? file_count : 1;
    for (int i = 0; i < count; i++) {
        if (i > 0) {
            php_request_shutdown(NULL);
            if (php_request_startup() == FAILURE) {
                return PAM_INITIALIZATION_FAILURE;
            }
            SG(headers_sent) = 1;
            SG(request_info).no_headers = 1;
        }
        const char *name = file_count > 0 ? files[i] : "Standard input code";
        zend_file_handle script;
        if (file_count > 0) {
            /* Opened through PHP's stream layer like any script, so the file
             * honours open_basedir. Local files only, as php_cli.c's fopen():
             * a URL or phar:// name is not opened. Mode 0: no include_path
             * search and no warning of its own (the message is php_cli.c's). */
            zend_stream_init_filename(&script, name);
            if (
                php_stream_locate_url_wrapper(name, NULL, 0) != &php_plain_files_wrapper
                || php_stream_open_for_zend_ex(&script, 0) == FAILURE
                || pam_lint_opened_directory(&script)
            ) {
                zend_destroy_file_handle(&script);
                fprintf(stderr, "Could not open input file: %s\n", name);
                exit_code = PAM_EXECUTION_FAILURE;
                continue;
            }
            /* Errors name the file as given, like php_cli.c: the compiler
             * prefers opened_path (the resolved path) when it is set. */
            if (script.opened_path != NULL) {
                zend_string_release(script.opened_path);
                script.opened_path = NULL;
            }
        } else {
            zend_stream_init_fp(&script, stdin, name);
        }
        script.primary_script = 1;
        zend_first_try {
            if (php_lint_script(&script) == SUCCESS) {
                zend_printf("No syntax errors detected in %s\n", name);
            } else {
                zend_printf("Errors parsing %s\n", name);
                exit_code = 255;
            }
            php_output_end_all();
        } zend_catch {
            exit_code = 255;
        } zend_end_try();
        zend_destroy_file_handle(&script); /* zend_stream_stdio_closer never closes stdin */
    }
    return exit_code;
}

int pam_php_server_config(char **output, size_t *output_length)
{
    int status = FAILURE;
    zval result;
    ZVAL_UNDEF(&result);

    zend_first_try {
        if (pam_runtime_call("serverConfig", 0, NULL, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
    } zend_end_try();

    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }

    return status;
}

int pam_php_runtime_info(char **output, size_t *output_length)
{
    int status = FAILURE;
    zval result;
    ZVAL_UNDEF(&result);

    zend_first_try {
        if (pam_runtime_call("runtimeInfo", 0, NULL, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
    } zend_end_try();

    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }

    return status;
}

int pam_php_runtime_metrics(char **output, size_t *output_length)
{
    int status = FAILURE;
    zval result;
    ZVAL_UNDEF(&result);

    zend_first_try {
        if (pam_runtime_call("runtimeMetrics", 0, NULL, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
    } zend_end_try();

    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }

    return status;
}

int pam_php_runtime_diagnostics(char **output, size_t *output_length)
{
    int status = FAILURE;
    zval result;
    ZVAL_UNDEF(&result);

    zend_first_try {
        if (pam_runtime_call("runtimeDiagnostics", 0, NULL, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
    } zend_end_try();

    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }
    return status;
}

int pam_php_routes_info(char **output, size_t *output_length)
{
    int status = FAILURE;
    zval result;
    ZVAL_UNDEF(&result);

    zend_first_try {
        if (pam_runtime_call("routesInfo", 0, NULL, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
    } zend_end_try();

    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }

    return status;
}

/*
 * Runs Runtime::beginHttpDispatch with `parameters` while the SAPI request
 * body (php://input) points at `body`. Takes ownership of the parameters.
 */
static php_stream *pam_request_body_stream(zend_string *body)
{
#if PHP_VERSION_ID >= 80100
    /* A read-only memory stream over the body string PHP already holds as
     * the dispatch argument: php://input costs no second copy, which counts
     * against the worker's shared memory_limit. */
    return php_stream_memory_open(TEMP_STREAM_READONLY, body);
#else
    return php_stream_temp_open(
        TEMP_STREAM_DEFAULT,
        PHP_STREAM_MAX_MEM,
        ZSTR_VAL(body),
        ZSTR_LEN(body)
    );
#endif
}

/* Set when an HTTP dispatch left the engine through a bailout (fatal error,
 * memory limit, exit, uncaught exception without a PHP frame). Only then is
 * the Zend state untrustworthy; a dispatch that merely failed (a protocol
 * error answered with 500, an allocation failure on the C side) leaves the
 * engine intact and must not recycle the worker (audit A1). */
static bool pam_engine_bailed_out = false;

int pam_php_engine_bailed_out(void)
{
    return pam_engine_bailed_out ? 1 : 0;
}

/*
 * The time limit a request sets ends with it.
 *
 * Under FPM, php_request_shutdown() restores every directive the script
 * changed. Here every logical request runs inside the one PHP request the
 * embed SAPI started at boot, so nothing restored them, and set_time_limit(2)
 * armed a CPU timer that went on counting through the requests after it,
 * until an unrelated one failed with "Maximum execution time".
 *
 * Only max_execution_time (set_time_limit()) is scoped to the request (ADR
 * 0055). Every other directive a request changes stays in the worker, as in
 * the workers of FrankenPHP, RoadRunner and Octane: frameworks build
 * long-lived services in the first request that set a directive once
 * (Symfony's NativeFileSessionHandler and CodeIgniter's session set
 * session.save_path and session.name), and restoring it after that request
 * lost their sessions between workers.
 *
 * The engine's settings belong to the process, and requests suspended in
 * Fibers run interleaved, so the time limit cannot be confined to the request
 * that set it. What PAM guarantees instead:
 *  - a directive a request changes is attributed to it: whatever PHP call of
 *    that request (dispatch, resume, cancellation) left the directive with a
 *    different value, or restored it;
 *  - while the request runs, the change applies to the whole worker,
 *    requests running at the same time included;
 *  - when the last running request that changed a directive ends, the
 *    directive goes back to its value at the worker's first request: what
 *    php.ini, -d and the bootstrap script set (the bootstrap's own ini_set()
 *    calls stay).
 * A request never undoes a directive another running request also changed:
 * the last of them restores it.
 *
 * Cost: per PHP call, one name compare per modified directive (the runtime
 * itself keeps display_errors and log_errors modified); per request, nothing
 * unless it changed the time limit.
 */
/* The directives whose change ends with the request that made it. */
static bool pam_ini_request_scoped(const zend_ini_entry *entry)
{
    return zend_string_equals_literal(entry->name, "max_execution_time");
}

typedef struct pam_ini_seen {
    zend_ini_entry *entry;
    zend_string *value; /* a reference: it cannot be freed and reused during the call */
} pam_ini_seen;

static HashTable *pam_ini_baseline = NULL; /* entry -> value at the first request (IS_STRING or IS_NULL) */
static HashTable *pam_ini_owners = NULL;   /* entry -> running requests that changed it */
static HashTable *pam_ini_requests = NULL; /* request ID -> HashTable of the entries it changed */
static HashTable *pam_ini_pending = NULL;  /* entries whose restore failed: retried when a request ends */
static pam_ini_seen *pam_ini_before = NULL;
static uint32_t pam_ini_before_count = 0;
static uint32_t pam_ini_before_capacity = 0;

#define PAM_INI_KEY(entry) ((zend_ulong) (uintptr_t) (entry))

/*
 * Request state that is not a directive. At the end
 * of an FPM request, ext/date forgets the zone date_default_timezone_set()
 * chose, ext/standard puts back the locale setlocale() changed, and
 * ext/mbstring the encoding mb_internal_encoding() chose. Here they are
 * attributed, counted and restored like a directive, under a key no
 * zend_ini_entry pointer can have, and go back to their value at the
 * worker's first request.
 */
enum {
    PAM_STATE_TIMEZONE = 1,
    PAM_STATE_LOCALE,
    PAM_STATE_MB_ENCODING,
    PAM_STATE_MB_SETTERS, /* PAM_STATE_MB_SETTERS + PAM_MB_DETECT_ORDER and the 3 after it */
    PAM_STATE_PROC = PAM_STATE_MB_SETTERS + PAM_MB_SETTERS, /* PAM_STATE_PROC + PAM_PROC_* */
    PAM_STATE_END = PAM_STATE_PROC + PAM_PROC_STATES /* keys below are states, keys from here on are entries */
};

/* ext/date's globals, reached through its module entry: libphp exports no symbol for them. */
static zend_date_globals *pam_date_globals = NULL;
static char *pam_timezone_baseline = NULL; /* persistent; NULL: the date.timezone directive applies */
static char *pam_timezone_before = NULL;
static char *pam_locale_baseline = NULL;   /* setlocale(LC_ALL, NULL), persistent */
static zend_string *pam_ctype_baseline = NULL;
static bool pam_locale_changed_baseline = false;
static bool pam_locale_changed_before = false;
static zend_function *pam_mb_internal_encoding = NULL; /* NULL: mbstring is not loaded */
static char *pam_mb_baseline = NULL;
static zend_string *pam_mb_before = NULL;
/*
 * The encoding read when the last request call ended. The next call starts
 * from it without a PHP call (~350 instructions) as long as no PHP ran in
 * between (pam_php_entries) and no restore changed it.
 */
static zend_string *pam_mb_known = NULL;
static uint64_t pam_mb_known_entries = 0;

/* The process state at the worker's first request (see pam_proc_functions). */
typedef struct pam_handlers_baseline {
    zval handler;
    zval *stack;         /* the handlers set_*_handler() pushed, bottom first */
    int count;
    int reporting;       /* error handlers only: the error_reporting mask of each */
    int *reporting_stack;
} pam_handlers_baseline;

static pam_handlers_baseline pam_error_handlers_baseline; /* zeroed: IS_UNDEF, no stack */
static pam_handlers_baseline pam_exception_handlers_baseline;
static zend_string *pam_last_error_before = NULL; /* held, so that a new message cannot take its address */
#if PHP_VERSION_ID >= 80400
static zval pam_last_http_headers_before; /* IS_UNDEF; held, as the message above */
#endif

static void pam_last_error_forget(void)
{
    if (pam_last_error_before != NULL) {
        zend_string_release(pam_last_error_before);
        pam_last_error_before = NULL;
    }
#if PHP_VERSION_ID >= 80400
    zval_ptr_dtor(&pam_last_http_headers_before);
    ZVAL_UNDEF(&pam_last_http_headers_before);
#endif
}
static mode_t pam_umask_baseline = 0;
static char *pam_cwd_baseline = NULL;      /* persistent; NULL: getcwd() failed at boot */
static HashTable *pam_env_baseline = NULL; /* putenv() key -> its getenv() value at boot (IS_NULL: unset) */
static zend_function *pam_libxml_internal_errors = NULL; /* NULL: libxml is not loaded */
static zend_function *pam_libxml_clear_errors = NULL;
static zend_function *pam_libxml_set_loader = NULL;
static bool pam_libxml_internal_baseline = false;
static zval pam_libxml_loader_baseline;
/*
 * ext/libxml's globals, reached through its module entry like ext/date's: its
 * header needs libxml2's, and libphp may come without libxml. The layout is
 * the same from PHP 8.1 to 8.6; the module's globals size checks it.
 */
typedef struct {
    zval stream_context; /* libxml_set_streams_context(): what remote loads of the XML extensions use */
    smart_str error_buffer;
    zend_llist *error_list;
    zend_fcall_info_cache entity_loader_callback;
    bool entity_loader_disabled;
} pam_libxml_globals;
static pam_libxml_globals *pam_libxml_globals_ptr = NULL;
static zval pam_libxml_context_baseline; /* IS_UNDEF: none at boot */
static zval pam_stream_context_baseline; /* the default context's options at boot; IS_UNDEF: none */
/* header_register_callback() at boot, as a callable (IS_UNDEF: none). PHP 8.6 keeps the callback as a
 * counted zend_fcall_info_cache (SG(send_header_fcc)); one that goes through __call() owns its trampoline,
 * so the worker holds the callable and resolves a cache of its own on each restore instead of sharing it. */
static zval pam_header_callback_baseline;
static bool pam_header_callback_captured = false; /* the baseline above was taken (the worker's first request) */
/* Header callbacks of suspended HTTP requests: see pam_native_header_callback_park(). */
static HashTable *pam_parked_header_callbacks = NULL;
/* The per-request copy of the wrapper table the worker keeps (NULL: the global one), */
static HashTable *pam_stream_wrappers_baseline = NULL;
/* the resources of the user wrappers it has, each with a reference of its own: wrapper pointer => resource
 * (&pam_stream_wrapper_unheld: a user wrapper without one) */
static HashTable *pam_stream_wrapper_holds = NULL;
static int pam_stream_factory_type = 0; /* stream_wrapper_register()'s resource type, 0: unknown */
/* and the PHP handler and the disposition of each signal (pcntl_signal_get_handler() is NULL without pcntl). */
static zend_function *pam_signal_get_handler = NULL;
static zval pam_signal_handlers_baseline[NSIG];
static struct sigaction pam_signal_actions_baseline[NSIG];
/* register_shutdown_function() keys of each running request: request ID -> array of keys */
static HashTable *pam_shutdown_requests = NULL;

static void pam_ini_request_dtor(zval *element)
{
    HashTable *changed = Z_PTR_P(element);
    zend_hash_destroy(changed);
    FREE_HASHTABLE(changed);
}

static HashTable *pam_ini_table(dtor_func_t destructor)
{
    HashTable *table;
    ALLOC_HASHTABLE(table);
    zend_hash_init(table, 8, NULL, destructor, 0);
    return table;
}

static void *pam_module_globals(const char *name, size_t name_length, size_t size)
{
    zend_module_entry *module = zend_hash_str_find_ptr(&module_registry, name, name_length);
    if (module == NULL || !module->module_started || module->globals_size != size) {
        return NULL;
    }
#ifdef ZTS
    return module->globals_id_ptr != NULL ? TSRMG_BULK(*module->globals_id_ptr, void *) : NULL;
#else
    return module->globals_ptr;
#endif
}

/* mb_internal_encoding(): the encoding mbstring converts from when a call names none. */
static zend_string *pam_mb_encoding(void)
{
    zval result;
    ZVAL_UNDEF(&result);
    zend_call_known_function(pam_mb_internal_encoding, NULL, NULL, &result, 0, NULL, NULL);
    if (Z_TYPE(result) == IS_STRING) {
        return Z_STR(result);
    }
    zval_ptr_dtor(&result);
    return NULL;
}

/*
 * Calls an internal function between PHP calls, as a restore does: the call
 * is no change of the PHP call it may run in. The caller holds the error
 * handler of the application aside (a warning goes to the log) and catches a
 * bailout: one zend_try per caller, not per call, which every restore after a
 * bailout skips anyway (pam_ini_restore_or_retry).
 */
static bool pam_proc_call(zend_function *function, uint32_t argument_count, zval *arguments, zval *result_out)
{
    zval result;
    uint32_t set_calls = pam_proc_set_calls;
    ZVAL_UNDEF(&result);
    zend_call_known_function(function, NULL, NULL, &result, argument_count, arguments, NULL);
    pam_proc_set_calls = set_calls;
    if (result_out != NULL) {
        ZVAL_COPY_VALUE(result_out, &result);
    } else {
        zval_ptr_dtor(&result);
    }
    return EG(exception) == NULL;
}

/*
 * A copy of a table of pointers whose values it does not own:
 * FG(stream_wrappers) (ext/standard frees none of them). NULL for NULL.
 */
static HashTable *pam_proc_table_copy(HashTable *source)
{
    if (source == NULL) {
        return NULL;
    }
    HashTable *copy;
    ALLOC_HASHTABLE(copy);
    zend_hash_init(copy, zend_hash_num_elements(source), NULL, NULL, 0);
    zend_string *key;
    zval *value;
    ZEND_HASH_FOREACH_STR_KEY_VAL(source, key, value) {
        if (key != NULL) {
            zend_hash_add_new_ptr(copy, key, Z_PTR_P(value));
        }
    } ZEND_HASH_FOREACH_END();
    return copy;
}

static void pam_proc_table_free(HashTable *table)
{
    if (table != NULL) {
        zend_hash_destroy(table);
        FREE_HASHTABLE(table);
    }
}

/* the value of pam_stream_wrapper_holds for a user wrapper whose resource the worker could not hold */
static char pam_stream_wrapper_unheld;

/*
 * Reads the wrapper: only for one still in FG(stream_wrappers), never for a
 * kept pointer a request may have freed since (pam_stream_wrappers_settle()).
 */
static bool pam_stream_wrapper_is_user(const php_stream_wrapper *wrapper)
{
    return wrapper->abstract != NULL && wrapper->wops != NULL && wrapper->wops->label != NULL
        && strcmp(wrapper->wops->label, "user-space") == 0;
}

/*
 * A wrapper of stream_wrapper_register() lives in a resource, which
 * stream_wrapper_unregister() deletes (userspace.c): a pointer the worker
 * keeps would dangle once a request unregisters the scheme. The worker holds
 * a reference to the resource of every user wrapper it keeps, so the
 * request's delete only drops its own. The resource is found by the wrapper's
 * `abstract`, the struct around it being private to userspace.c (and not the
 * same in PHP 8.6). The references go with the request list when the worker
 * ends: a shutdown function of the bootstrap may still open the scheme.
 */
static void pam_stream_wrappers_hold(HashTable *table)
{
    if (table == NULL) {
        return;
    }
    if (pam_stream_wrapper_holds == NULL) {
        ALLOC_HASHTABLE(pam_stream_wrapper_holds);
        zend_hash_init(pam_stream_wrapper_holds, 8, NULL, NULL, 0);
    }
    zval *value;
    ZEND_HASH_FOREACH_VAL(table, value) {
        php_stream_wrapper *wrapper = Z_PTR_P(value);
        zend_ulong key = (zend_ulong) (uintptr_t) wrapper;
        if (zend_hash_index_exists(pam_stream_wrapper_holds, key) || !pam_stream_wrapper_is_user(wrapper)) {
            continue;
        }
        void *hold = &pam_stream_wrapper_unheld;
        zval *entry;
        ZEND_HASH_FOREACH_VAL(&EG(regular_list), entry) {
            zend_resource *resource = Z_RES_P(entry);
            if (pam_stream_factory_type != 0 && resource->type == pam_stream_factory_type && resource->ptr == wrapper->abstract) {
                GC_ADDREF(resource);
                hold = resource;
                break;
            }
        } ZEND_HASH_FOREACH_END();
        zend_hash_index_add_new_ptr(pam_stream_wrapper_holds, key, hold);
    } ZEND_HASH_FOREACH_END();
}

/*
 * FG(stream_wrappers) at the end of a request that changed it. A scheme the
 * worker had (at boot, or since an earlier request added it) gets its wrapper
 * back where the request removed or replaced it: otherwise one request could
 * take phar:// or http:// over for every later one. A scheme the request
 * added stays, and from then on is kept like the others: libraries register
 * theirs once per process behind a static flag (laravel/serializable-closure's
 * ClosureStream), as a worker of any SAPI lets them, and would never register
 * it again. A stream already open keeps its wrapper: a user wrapper's resource
 * lives until the worker ends. A user wrapper the worker holds no reference
 * to (its resource was not found) is dropped instead, with whatever the
 * request registered in its place, at the end of any request that changed
 * the table: the request's unregister may have freed it, and by its address
 * alone the worker cannot tell it from a new wrapper at the same place. Its
 * scheme is gone for the later requests rather than a dangling pointer.
 *
 * stream_filter_register() needs nothing of this: it only adds names, never
 * replaces one (user_filters.c and filter.c add, and refuse a name taken).
 */
static void pam_stream_wrappers_settle(void)
{
    HashTable *kept = pam_stream_wrappers_baseline != NULL ? pam_stream_wrappers_baseline : php_stream_get_url_stream_wrappers_hash_global();
    HashTable *current = FG(stream_wrappers);
    if (current == NULL) {
        return; /* still the global table: PHP keeps a request's copy until its shutdown */
    }
    zend_string *key;
    zval *value;
    ZEND_HASH_FOREACH_STR_KEY_VAL(kept, key, value) {
        if (key == NULL) {
            continue;
        }
        /* found by address only: the request may have freed an unheld user wrapper */
        php_stream_wrapper *wrapper = Z_PTR_P(value);
        zend_ulong address = (zend_ulong) (uintptr_t) wrapper;
        void *hold = pam_stream_wrapper_holds != NULL ? zend_hash_index_find_ptr(pam_stream_wrapper_holds, address) : NULL;
        if (hold == &pam_stream_wrapper_unheld) {
            /* Even at the same address: a wrapper the request registered after unregistering this one
             * can take its freed memory. So it goes, with whatever is in its place. */
            zend_hash_index_del(pam_stream_wrapper_holds, address);
            zend_hash_del(current, key);
            continue;
        }
        if (zend_hash_find_ptr(current, key) == wrapper) {
            continue;
        }
        zend_hash_update_ptr(current, key, wrapper);
        if (hold != NULL) {
            GC_ADDREF((zend_resource *) hold); /* the table's reference again, which the request's unregister deleted */
        }
    } ZEND_HASH_FOREACH_END();
    pam_proc_table_free(pam_stream_wrappers_baseline);
    pam_stream_wrappers_baseline = pam_proc_table_copy(current);
    pam_stream_wrappers_hold(pam_stream_wrappers_baseline);
}

/*
 * pcntl_signal(): each signal whose PHP handler changed gets the boot one
 * back. A signal PHP had no handler for at boot also gets its boot
 * disposition back: the worker's own, which pcntl_signal(SIG_DFL) alone
 * would replace.
 */
static bool pam_signals_restore(void)
{
    zend_function *set = pam_proc_wrapped(ZEND_STRL("pcntl_signal"));
    if (pam_signal_get_handler == NULL || set == NULL) {
        return true;
    }
    bool restored = true;
    for (int signal_number = 1; signal_number < NSIG; signal_number++) {
        zval *baseline = &pam_signal_handlers_baseline[signal_number];
        if (Z_ISUNDEF_P(baseline)) {
            continue;
        }
        zval arguments[2], current;
        ZVAL_LONG(&arguments[0], signal_number);
        if (!pam_proc_call(pam_signal_get_handler, 1, arguments, &current)) {
            zval_ptr_dtor(&current);
            zend_clear_exception();
            restored = false;
            continue;
        }
        bool same = zend_is_identical(&current, baseline);
        zval_ptr_dtor(&current);
        if (same) {
            continue;
        }
        ZVAL_COPY_VALUE(&arguments[1], baseline);
        if (!pam_proc_call(set, 2, arguments, NULL)) {
            zend_clear_exception();
            restored = false;
        }
        if (Z_TYPE_P(baseline) == IS_LONG && Z_LVAL_P(baseline) == (zend_long) (uintptr_t) SIG_DFL) {
            restored = sigaction(signal_number, &pam_signal_actions_baseline[signal_number], NULL) == 0 && restored;
        }
    }
    return restored;
}

static void pam_handlers_capture(pam_handlers_baseline *baseline, zval *handler, zend_stack *stack, zend_stack *reporting_stack, int reporting)
{
    ZVAL_COPY(&baseline->handler, handler);
    baseline->count = zend_stack_count(stack);
    baseline->stack = NULL;
    baseline->reporting_stack = NULL;
    if (baseline->count > 0) {
        zval *base = zend_stack_base(stack);
        baseline->stack = safe_emalloc(baseline->count, sizeof(zval), 0);
        for (int index = 0; index < baseline->count; index++) {
            ZVAL_COPY(&baseline->stack[index], &base[index]);
        }
    }
    /* set_error_handler() pushes a handler and its mask together, restore_error_handler() pops both */
    if (reporting_stack != NULL && baseline->count > 0 && zend_stack_count(reporting_stack) == baseline->count) {
        baseline->reporting_stack = safe_emalloc(baseline->count, sizeof(int), 0);
        memcpy(baseline->reporting_stack, zend_stack_base(reporting_stack), sizeof(int) * baseline->count);
    }
    baseline->reporting = reporting;
}

/* Puts the boot handlers back, then releases the request's: their destructors see the boot state. */
static void pam_handlers_restore(const pam_handlers_baseline *baseline, zval *handler, zend_stack *stack, zend_stack *reporting_stack, int *reporting)
{
    zval previous_handler;
    ZVAL_COPY_VALUE(&previous_handler, handler);
    int previous_count = zend_stack_count(stack);
    zval *previous = NULL;
    if (previous_count > 0) {
        previous = safe_emalloc(previous_count, sizeof(zval), 0);
        memcpy(previous, zend_stack_base(stack), sizeof(zval) * previous_count);
    }
    while (zend_stack_count(stack) > 0) {
        zend_stack_del_top(stack);
    }
    for (int index = 0; index < baseline->count; index++) {
        zval value;
        ZVAL_COPY(&value, &baseline->stack[index]);
        zend_stack_push(stack, &value);
    }
    if (reporting_stack != NULL) {
        while (zend_stack_count(reporting_stack) > 0) {
            zend_stack_del_top(reporting_stack);
        }
        for (int index = 0; index < baseline->count; index++) {
            int mask = baseline->reporting_stack != NULL ? baseline->reporting_stack[index] : E_ALL;
            zend_stack_push(reporting_stack, &mask);
        }
        *reporting = baseline->reporting;
    }
    ZVAL_COPY(handler, &baseline->handler);
    zval_ptr_dtor(&previous_handler);
    for (int index = 0; index < previous_count; index++) {
        zval_ptr_dtor(&previous[index]);
    }
    if (previous != NULL) {
        efree(previous);
    }
}

static void pam_handlers_discard(pam_handlers_baseline *baseline)
{
    zval_ptr_dtor(&baseline->handler);
    ZVAL_UNDEF(&baseline->handler);
    for (int index = 0; index < baseline->count; index++) {
        zval_ptr_dtor(&baseline->stack[index]);
    }
    if (baseline->stack != NULL) {
        efree(baseline->stack);
    }
    if (baseline->reporting_stack != NULL) {
        efree(baseline->reporting_stack);
    }
    baseline->stack = NULL;
    baseline->reporting_stack = NULL;
    baseline->count = 0;
}

static void pam_proc_capture_baseline(void)
{
    pam_handlers_capture(
        &pam_error_handlers_baseline,
        &EG(user_error_handler),
        &EG(user_error_handlers),
        &EG(user_error_handlers_error_reporting),
        EG(user_error_handler_error_reporting)
    );
    pam_handlers_capture(&pam_exception_handlers_baseline, &EG(user_exception_handler), &EG(user_exception_handlers), NULL, 0);

    pam_umask_baseline = umask(022);
    umask(pam_umask_baseline);

    char cwd[MAXPATHLEN];
    pam_cwd_baseline = VCWD_GETCWD(cwd, sizeof cwd) != NULL ? pestrdup(cwd, 1) : NULL;

    /* What the bootstrap set with putenv() stays (Dotenv's PutenvAdapter, for one). */
    pam_env_baseline = pam_ini_table(ZVAL_PTR_DTOR);
    zend_string *key;
    ZEND_HASH_FOREACH_STR_KEY(&BG(putenv_ht), key) {
        if (key == NULL) {
            continue;
        }
        const char *value = getenv(ZSTR_VAL(key));
        zval copy;
        if (value != NULL) {
            ZVAL_STRING(&copy, value);
        } else {
            ZVAL_NULL(&copy);
        }
        zend_hash_update(pam_env_baseline, key, &copy);
    } ZEND_HASH_FOREACH_END();

    ZVAL_UNDEF(&pam_libxml_loader_baseline);
    pam_libxml_internal_errors = pam_proc_wrapped(ZEND_STRL("libxml_use_internal_errors"));
    pam_libxml_set_loader = pam_proc_wrapped(ZEND_STRL("libxml_set_external_entity_loader"));
    pam_libxml_clear_errors = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("libxml_clear_errors"));
    zend_function *get_loader = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("libxml_get_external_entity_loader"));
    if (pam_libxml_internal_errors == NULL || pam_libxml_set_loader == NULL || pam_libxml_clear_errors == NULL || get_loader == NULL) {
        pam_libxml_internal_errors = NULL;
    } else {
        zval handler;
        ZVAL_COPY_VALUE(&handler, &EG(user_error_handler));
        ZVAL_UNDEF(&EG(user_error_handler));
        zend_try {
            zval internal;
            pam_proc_call(pam_libxml_internal_errors, 0, NULL, &internal);
            pam_libxml_internal_baseline = Z_TYPE(internal) == IS_TRUE;
            zval_ptr_dtor(&internal);
            pam_proc_call(get_loader, 0, NULL, &pam_libxml_loader_baseline);
        } zend_catch {
            pam_engine_bailed_out = true;
        } zend_end_try();
        ZVAL_COPY_VALUE(&EG(user_error_handler), &handler);
    }
    ZVAL_UNDEF(&pam_libxml_context_baseline);
    pam_libxml_globals_ptr = pam_libxml_internal_errors != NULL
        ? pam_module_globals(ZEND_STRL("libxml"), sizeof(pam_libxml_globals))
        : NULL;
    if (pam_libxml_globals_ptr != NULL && Z_TYPE(pam_libxml_globals_ptr->stream_context) == IS_RESOURCE) {
        ZVAL_COPY(&pam_libxml_context_baseline, &pam_libxml_globals_ptr->stream_context);
    }

    php_stream_context *context = FG(default_context);
    if (context != NULL && Z_TYPE(context->options) == IS_ARRAY && zend_hash_num_elements(Z_ARRVAL(context->options)) != 0) {
        ZVAL_COPY(&pam_stream_context_baseline, &context->options); /* php_stream_context_set_option() separates it */
    } else {
        ZVAL_UNDEF(&pam_stream_context_baseline);
    }

#if PHP_VERSION_ID >= 80600
    if (ZEND_FCC_INITIALIZED(SG(send_header_fcc))) {
        zend_get_callable_zval_from_fcc(&SG(send_header_fcc), &pam_header_callback_baseline);
    } else {
        ZVAL_UNDEF(&pam_header_callback_baseline);
    }
#else
    ZVAL_COPY(&pam_header_callback_baseline, &SG(callback_func));
#endif
    pam_header_callback_captured = true;

    pam_stream_wrappers_baseline = pam_proc_table_copy(FG(stream_wrappers));
    pam_stream_factory_type = zend_fetch_list_dtor_id("stream factory");
#ifdef PAM_TEST_UNKNOWN_STREAM_FACTORY
    pam_stream_factory_type = 0; /* test builds only (c/Makefile): the fallback below */
#endif
    if (pam_stream_factory_type == 0) {
        /* userspace.c registers the type at MINIT: a PHP that changed it keeps no user wrapper alive */
        php_log_err_with_severity("pam: no \"stream factory\" resource type in this PHP: a stream wrapper"
            " the bootstrap registered is dropped by the first request that registers or unregisters one", LOG_WARNING);
    }
    pam_stream_wrappers_hold(pam_stream_wrappers_baseline != NULL ? pam_stream_wrappers_baseline : php_stream_get_url_stream_wrappers_hash_global());

    pam_signal_get_handler = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("pcntl_signal_get_handler"));
    if (pam_proc_wrapped(ZEND_STRL("pcntl_signal")) == NULL) {
        pam_signal_get_handler = NULL;
    }
    if (pam_signal_get_handler != NULL) {
        zval handler;
        ZVAL_COPY_VALUE(&handler, &EG(user_error_handler));
        ZVAL_UNDEF(&EG(user_error_handler));
        zend_try {
            for (int signal_number = 1; signal_number < NSIG; signal_number++) {
                zval number;
                ZVAL_LONG(&number, signal_number);
                ZVAL_UNDEF(&pam_signal_handlers_baseline[signal_number]);
                if (signal_number != SIGKILL && signal_number != SIGSTOP) {
                    pam_proc_call(pam_signal_get_handler, 1, &number, &pam_signal_handlers_baseline[signal_number]);
                    sigaction(signal_number, NULL, &pam_signal_actions_baseline[signal_number]);
                }
            }
        } zend_catch {
            pam_engine_bailed_out = true;
        } zend_end_try();
        ZVAL_COPY_VALUE(&EG(user_error_handler), &handler);
    }

    pam_shutdown_requests = pam_ini_table(ZVAL_PTR_DTOR);
}

static void pam_proc_discard(void)
{
    pam_handlers_discard(&pam_error_handlers_baseline);
    pam_handlers_discard(&pam_exception_handlers_baseline);
    if (pam_cwd_baseline != NULL) {
        pefree(pam_cwd_baseline, 1);
        pam_cwd_baseline = NULL;
    }
    if (pam_env_baseline != NULL) {
        zend_hash_destroy(pam_env_baseline);
        FREE_HASHTABLE(pam_env_baseline);
        pam_env_baseline = NULL;
    }
    pam_libxml_internal_errors = NULL;
    pam_libxml_globals_ptr = NULL;
    zval *values[] = {&pam_libxml_loader_baseline, &pam_libxml_context_baseline, &pam_stream_context_baseline, &pam_header_callback_baseline};
    for (size_t index = 0; index < sizeof values / sizeof values[0]; index++) {
        zval_ptr_dtor(values[index]);
        ZVAL_UNDEF(values[index]);
    }
    pam_header_callback_captured = false;
    if (pam_parked_header_callbacks != NULL) {
        zend_hash_destroy(pam_parked_header_callbacks);
        FREE_HASHTABLE(pam_parked_header_callbacks);
        pam_parked_header_callbacks = NULL;
    }
    pam_last_error_forget();
    pam_proc_set_calls = 0;
    pam_proc_table_free(pam_stream_wrappers_baseline);
    pam_stream_wrappers_baseline = NULL;
    pam_proc_table_free(pam_stream_wrapper_holds); /* the references themselves go with the request list */
    pam_stream_wrapper_holds = NULL;
    for (int signal_number = 1; pam_signal_get_handler != NULL && signal_number < NSIG; signal_number++) {
        zval_ptr_dtor(&pam_signal_handlers_baseline[signal_number]);
        ZVAL_UNDEF(&pam_signal_handlers_baseline[signal_number]);
    }
    pam_signal_get_handler = NULL;
    if (pam_shutdown_requests != NULL) {
        zend_hash_destroy(pam_shutdown_requests);
        FREE_HASHTABLE(pam_shutdown_requests);
        pam_shutdown_requests = NULL;
    }
    pam_shutdown_call_count = 0;
    pam_shutdown_call_capacity = 0;
    if (pam_shutdown_call_keys != NULL) {
        pefree(pam_shutdown_call_keys, 1);
        pam_shutdown_call_keys = NULL;
    }
}

/* putenv(): ext/standard's request shutdown drops every entry, and each puts back the value it replaced. */
static bool pam_env_restore(void)
{
    HashTable *entries = &BG(putenv_ht);
    uint32_t count = 0;
    zend_string **added = NULL;
    zend_string *key;
    if (zend_hash_num_elements(entries) != 0) {
        added = safe_emalloc(zend_hash_num_elements(entries), sizeof *added, 0);
        ZEND_HASH_FOREACH_STR_KEY(entries, key) {
            if (key != NULL && !zend_hash_exists(pam_env_baseline, key)) {
                added[count++] = zend_string_copy(key);
            }
        } ZEND_HASH_FOREACH_END();
    }
    tsrm_env_lock();
    for (uint32_t index = 0; index < count; index++) {
        zend_hash_del(entries, added[index]);
        zend_string_release(added[index]);
    }
    tsrm_env_unlock();
    if (added != NULL) {
        efree(added);
    }

    /* A boot variable the request set again: its entry now holds the value from before the bootstrap. */
    zend_function *putenv_function = pam_proc_wrapped(ZEND_STRL("putenv"));
    bool restored = true;
    zval *value;
    ZEND_HASH_FOREACH_STR_KEY_VAL(pam_env_baseline, key, value) {
        const char *now = getenv(ZSTR_VAL(key));
        if (Z_TYPE_P(value) == IS_STRING ? now != NULL && strcmp(now, Z_STRVAL_P(value)) == 0 : now == NULL) {
            continue;
        }
        tsrm_env_lock();
        zend_hash_del(entries, key);
        tsrm_env_unlock();
        if (putenv_function == NULL) {
            restored = false;
            continue;
        }
        zval setting, result;
        if (Z_TYPE_P(value) == IS_STRING) {
            ZVAL_STR(&setting, zend_strpprintf(0, "%s=%s", ZSTR_VAL(key), Z_STRVAL_P(value)));
        } else {
            ZVAL_STR_COPY(&setting, key);
        }
        restored = pam_proc_call(putenv_function, 1, &setting, &result) && Z_TYPE(result) == IS_TRUE && restored;
        zval_ptr_dtor(&result);
        zval_ptr_dtor(&setting);
    } ZEND_HASH_FOREACH_END();
    return restored;
}

static bool pam_libxml_restore(void)
{
    if (pam_libxml_internal_errors == NULL) {
        return true;
    }
    zval internal, loader;
    ZVAL_BOOL(&internal, pam_libxml_internal_baseline);
    bool restored = pam_proc_call(pam_libxml_internal_errors, 1, &internal, NULL);
    restored = pam_proc_call(pam_libxml_clear_errors, 0, NULL, NULL) && restored;
    if (Z_ISUNDEF(pam_libxml_loader_baseline)) {
        ZVAL_NULL(&loader);
    } else {
        ZVAL_COPY_VALUE(&loader, &pam_libxml_loader_baseline);
    }
    restored = pam_proc_call(pam_libxml_set_loader, 1, &loader, NULL) && restored;
    /* What php_libxml_switch_context() does; ext/libxml's request shutdown only forgets it. */
    if (pam_libxml_globals_ptr == NULL) {
        return restored; /* a globals layout this build does not know */
    }
    zval previous;
    ZVAL_COPY_VALUE(&previous, &pam_libxml_globals_ptr->stream_context);
    if (Z_ISUNDEF(pam_libxml_context_baseline)) {
        ZVAL_UNDEF(&pam_libxml_globals_ptr->stream_context);
    } else {
        ZVAL_COPY(&pam_libxml_globals_ptr->stream_context, &pam_libxml_context_baseline);
    }
    zval_ptr_dtor(&previous);
    return restored;
}

/*
 * The SAPI's header callback, the one header_register_callback() keeps until
 * sapi_send_headers() calls it. PHP 8.6 keeps it as a counted
 * zend_fcall_info_cache, earlier versions as the callable itself.
 */
static bool pam_header_callback_present(void)
{
#if PHP_VERSION_ID >= 80600
    return ZEND_FCC_INITIALIZED(SG(send_header_fcc));
#else
    return !Z_ISUNDEF(SG(callback_func));
#endif
}

/* Replaces the header callback with `callable` (IS_UNDEF: none), as header_register_callback() does. */
static void pam_header_callback_set(zval *callable)
{
#if PHP_VERSION_ID >= 80600
    zend_fcall_info_cache previous = SG(send_header_fcc);
    SG(send_header_fcc) = empty_fcall_info_cache;
    zend_fcall_info fci;
    zend_fcall_info_cache fcc;
    /* what header_register_callback() does with its argument; the trampoline stays EG()'s until the dup */
    if (!Z_ISUNDEF_P(callable) && zend_fcall_info_init(callable, 0, &fci, &fcc, NULL, NULL) == SUCCESS) {
        zend_fcc_dup(&SG(send_header_fcc), &fcc);
    }
    if (ZEND_FCC_INITIALIZED(previous)) {
        zend_fcc_dtor(&previous);
    }
#else
    zval previous;
    ZVAL_COPY_VALUE(&previous, &SG(callback_func));
    ZVAL_COPY(&SG(callback_func), callable);
    SG(fci_cache) = empty_fcall_info_cache;
    zval_ptr_dtor(&previous);
#endif
}

/*
 * Each logical HTTP request starts, and every step of it resumes, with the
 * worker's callback, the one registered before its first request: under
 * PHP-FPM, each request registers its own and loses it at the end. A request
 * that is suspended keeps its own parked meanwhile. Before the baseline is
 * taken, the callback registered at boot is left as it is.
 */
static void pam_header_callback_reset(void)
{
    if (!pam_header_callback_captured || (!pam_header_callback_present() && Z_ISUNDEF(pam_header_callback_baseline))) {
        return;
    }
    pam_header_callback_set(&pam_header_callback_baseline);
}

/*
 * pam_native_send_header_callback(): bool
 * What sapi_send_headers() does with the callback before the headers leave:
 * takes it out, so that it runs once, and calls it. The worker never sends
 * headers through the SAPI (no_headers), so the runtime calls this before it
 * reads the response's headers and before the first chunk of a streamed
 * response. A header() inside the callback reaches the response, and what it
 * throws goes to the caller. False when there was none.
 */
static PHP_FUNCTION(pam_native_send_header_callback)
{
    ZEND_PARSE_PARAMETERS_NONE();

    if (!pam_header_callback_present()) {
        RETURN_FALSE;
    }
#if PHP_VERSION_ID >= 80600
    zend_fcall_info_cache fcc = SG(send_header_fcc);
    SG(send_header_fcc) = empty_fcall_info_cache;
    zend_call_known_fcc(&fcc, NULL, 0, NULL, NULL);
    zend_fcc_dtor(&fcc);
#else
    zval callback;
    ZVAL_COPY_VALUE(&callback, &SG(callback_func));
    ZVAL_UNDEF(&SG(callback_func));
    /* sapi_run_header_callback(), which is static */
    zend_fcall_info fci;
    char *callback_error = NULL;
    zval retval;
    if (zend_fcall_info_init(&callback, 0, &fci, &SG(fci_cache), NULL, &callback_error) == SUCCESS) {
        fci.retval = &retval;
        if (zend_call_function(&fci, &SG(fci_cache)) == SUCCESS) {
            zval_ptr_dtor(&retval);
        } else {
            php_error_docref(NULL, E_WARNING, "Could not call the sapi_header_callback");
        }
    } else {
        php_error_docref(NULL, E_WARNING, "Could not call the sapi_header_callback");
    }
    if (callback_error != NULL) {
        efree(callback_error);
    }
    SG(fci_cache) = empty_fcall_info_cache;
    zval_ptr_dtor(&callback);
#endif
    RETURN_TRUE;
}

static void pam_parked_header_callback_dtor(zval *entry)
{
#if PHP_VERSION_ID >= 80600
    zend_fcall_info_cache *fcc = Z_PTR_P(entry);
    if (ZEND_FCC_INITIALIZED(*fcc)) {
        zend_fcc_dtor(fcc);
    }
    efree(fcc);
#else
    zval_ptr_dtor(entry);
#endif
}

/*
 * pam_native_header_callback_park(string $key): bool
 * Takes the header callback of a request that suspends out of the SAPI and
 * keeps it under $key, as the runtime keeps its headers, so that the requests
 * that run meanwhile neither call nor replace it. Kept as it is, not as a
 * callable: on 8.6 it was resolved in the scope that registered it. False
 * when it had none.
 */
static PHP_FUNCTION(pam_native_header_callback_park)
{
    zend_string *key;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(key)
    ZEND_PARSE_PARAMETERS_END();

    if (!pam_header_callback_present()) {
        RETURN_FALSE;
    }
    if (pam_parked_header_callbacks == NULL) {
        ALLOC_HASHTABLE(pam_parked_header_callbacks);
        zend_hash_init(pam_parked_header_callbacks, 8, NULL, pam_parked_header_callback_dtor, 0);
    }
    zval parked;
#if PHP_VERSION_ID >= 80600
    zend_fcall_info_cache *fcc = emalloc(sizeof *fcc);
    *fcc = SG(send_header_fcc);
    SG(send_header_fcc) = empty_fcall_info_cache;
    ZVAL_PTR(&parked, fcc);
#else
    ZVAL_COPY_VALUE(&parked, &SG(callback_func));
    ZVAL_UNDEF(&SG(callback_func));
    SG(fci_cache) = empty_fcall_info_cache;
#endif
    zend_hash_update(pam_parked_header_callbacks, key, &parked);
    RETURN_TRUE;
}

/*
 * pam_native_header_callback_unpark(string $key): void
 * The callback parked under $key becomes the SAPI's again, replacing the
 * current one; none when nothing is parked there.
 */
static PHP_FUNCTION(pam_native_header_callback_unpark)
{
    zend_string *key;

    ZEND_PARSE_PARAMETERS_START(1, 1)
        Z_PARAM_STR(key)
    ZEND_PARSE_PARAMETERS_END();

    zval *parked = pam_parked_header_callbacks != NULL ? zend_hash_find(pam_parked_header_callbacks, key) : NULL;
#if PHP_VERSION_ID >= 80600
    zend_fcall_info_cache previous = SG(send_header_fcc);
    SG(send_header_fcc) = empty_fcall_info_cache;
    if (parked != NULL) {
        zend_fcall_info_cache *fcc = Z_PTR_P(parked);
        SG(send_header_fcc) = *fcc;
        *fcc = empty_fcall_info_cache;
    }
    if (ZEND_FCC_INITIALIZED(previous)) {
        zend_fcc_dtor(&previous);
    }
#else
    zval previous;
    ZVAL_COPY_VALUE(&previous, &SG(callback_func));
    ZVAL_UNDEF(&SG(callback_func));
    SG(fci_cache) = empty_fcall_info_cache;
    if (parked != NULL) {
        ZVAL_COPY_VALUE(&SG(callback_func), parked);
        ZVAL_UNDEF(parked);
    }
    zval_ptr_dtor(&previous);
#endif
    if (parked != NULL) {
        zend_hash_del(pam_parked_header_callbacks, key);
    }
}

/* What the request shutdown of PHP-FPM would undo, back to the value at the worker's first request. */
static bool pam_proc_restore(int state)
{
    bool restored = true;
    /* A restore that calls a PHP function (putenv(), the libxml setters) logs its warnings. */
    bool calls = state != PAM_PROC_ERROR_HANDLER;
    zval handler;
    if (calls) {
        ZVAL_COPY_VALUE(&handler, &EG(user_error_handler));
        ZVAL_UNDEF(&EG(user_error_handler));
    }
    zend_try {
        switch (state) {
            case PAM_PROC_ERROR_HANDLER:
                pam_handlers_restore(
                    &pam_error_handlers_baseline,
                    &EG(user_error_handler),
                    &EG(user_error_handlers),
                    &EG(user_error_handlers_error_reporting),
                    &EG(user_error_handler_error_reporting)
                );
                break;
            case PAM_PROC_EXCEPTION_HANDLER:
                pam_handlers_restore(&pam_exception_handlers_baseline, &EG(user_exception_handler), &EG(user_exception_handlers), NULL, NULL);
                break;
            case PAM_PROC_LAST_ERROR:
                /* error_clear_last() */
                if (PG(last_error_message) != NULL) {
                    PG(last_error_type) = 0;
                    PG(last_error_lineno) = 0;
                    zend_string_release(PG(last_error_message));
                    PG(last_error_message) = NULL;
                    if (PG(last_error_file) != NULL) {
                        zend_string_release(PG(last_error_file));
                        PG(last_error_file) = NULL;
                    }
                }
#if PHP_VERSION_ID >= 80500
                zval_ptr_dtor(&EG(last_fatal_error_backtrace));
                ZVAL_UNDEF(&EG(last_fatal_error_backtrace));
#endif
                break;
            case PAM_PROC_LAST_HTTP_HEADERS:
#if PHP_VERSION_ID >= 80400
                /* http_clear_last_response_headers() */
                zval_ptr_dtor(&BG(last_http_headers));
                ZVAL_UNDEF(&BG(last_http_headers));
#endif
                break;
            case PAM_PROC_UMASK:
                umask(pam_umask_baseline);
                break;
            case PAM_PROC_CWD:
                restored = pam_cwd_baseline != NULL && VCWD_CHDIR(pam_cwd_baseline) == 0;
                break;
            case PAM_PROC_PUTENV:
                restored = pam_env_restore();
                break;
            case PAM_PROC_MT_RAND:
                /* ext/random's RINIT: the next mt_rand(), rand(), shuffle() or array_rand() seeds afresh */
                RANDOM_G(mt19937_seeded) = false;
                break;
            case PAM_PROC_LIBXML:
                restored = pam_libxml_restore();
                break;
            case PAM_PROC_STREAM_CONTEXT: {
                /* The default context is a resource: a stream or a handle still using it keeps it alive. */
                php_stream_context *context = FG(default_context);
                FG(default_context) = NULL;
                if (!Z_ISUNDEF(pam_stream_context_baseline)) {
                    php_stream_context *fresh = php_stream_context_alloc();
                    zval_ptr_dtor(&fresh->options);
                    ZVAL_COPY(&fresh->options, &pam_stream_context_baseline);
                    FG(default_context) = fresh;
                }
                if (context != NULL) {
                    zend_list_delete(context->res);
                }
                break;
            }
            case PAM_PROC_STREAM_WRAPPERS:
                pam_stream_wrappers_settle();
                break;
            case PAM_PROC_SIGNALS:
                restored = pam_signals_restore();
                break;
            case PAM_PROC_HEADER_CALLBACK:
                pam_header_callback_set(&pam_header_callback_baseline);
                break;
        }
    } zend_catch {
        restored = false;
        pam_engine_bailed_out = true;
    } zend_end_try();
    if (calls) {
        /* set by a destructor the restore ran (set_error_handler()); its call marked the state for pam_php_end_http() */
        zval_ptr_dtor(&EG(user_error_handler));
        ZVAL_COPY_VALUE(&EG(user_error_handler), &handler);
    }
    return restored;
}

/* The register_shutdown_function() keys of this PHP call become the request's. */
static void pam_shutdown_attribute(const char *request_id, size_t request_id_length)
{
    zval *keys = zend_hash_str_find(pam_shutdown_requests, request_id, request_id_length);
    if (keys == NULL) {
        zval empty;
        array_init(&empty);
        keys = zend_hash_str_add_new(pam_shutdown_requests, request_id, request_id_length, &empty);
    }
    for (uint32_t index = 0; index < pam_shutdown_call_count; index++) {
        add_next_index_long(keys, (zend_long) pam_shutdown_call_keys[index]);
    }
}

static void pam_state_capture_baseline(void)
{
    pam_date_globals = pam_module_globals(ZEND_STRL("date"), sizeof(zend_date_globals));
    if (pam_date_globals != NULL && pam_date_globals->timezone != NULL) {
        pam_timezone_baseline = pestrdup(pam_date_globals->timezone, 1);
    }

    const char *locale = setlocale(LC_ALL, NULL);
    pam_locale_baseline = locale != NULL ? pestrdup(locale, 1) : NULL;
    pam_ctype_baseline = BG(ctype_string) != NULL ? zend_string_dup(BG(ctype_string), 1) : NULL;
    pam_locale_changed_baseline = BG(locale_changed);

    for (int index = 0; index < PAM_MB_SETTERS; index++) {
        ZVAL_UNDEF(&pam_mb_setters[index].baseline);
        if (pam_mb_setters[index].function != NULL) {
            uint32_t deprecated = pam_mb_setter_quiet(index);
            zend_call_known_function(pam_mb_setters[index].function, NULL, NULL, &pam_mb_setters[index].baseline, 0, NULL, NULL);
            pam_mb_setters[index].function->common.fn_flags |= deprecated;
        }
    }

    pam_mb_internal_encoding = zend_hash_str_find_ptr(CG(function_table), ZEND_STRL("mb_internal_encoding"));
    if (pam_mb_internal_encoding != NULL) {
        zend_string *encoding = pam_mb_encoding();
        if (encoding != NULL) {
            pam_mb_baseline = pestrndup(ZSTR_VAL(encoding), ZSTR_LEN(encoding), 1);
            zend_string_release(encoding);
        } else {
            pam_mb_internal_encoding = NULL;
        }
    }
    pam_proc_capture_baseline();
}

static void pam_mb_forget_known(void)
{
    if (pam_mb_known != NULL) {
        zend_string_release(pam_mb_known);
        pam_mb_known = NULL;
    }
}

static void pam_state_call_begin(void)
{
    if (pam_date_globals != NULL && pam_date_globals->timezone != NULL) {
        pam_timezone_before = estrdup(pam_date_globals->timezone);
    }
    /* setlocale() raises the flag on every change; it is lowered for the call and raised back after */
    pam_locale_changed_before = BG(locale_changed);
    BG(locale_changed) = 0;
    pam_mb_set_calls = 0;
    pam_proc_set_calls = 0;
    pam_shutdown_call_count = 0;
    pam_last_error_forget();
    pam_last_error_before = PG(last_error_message) != NULL ? zend_string_copy(PG(last_error_message)) : NULL;
#if PHP_VERSION_ID >= 80400
    ZVAL_COPY(&pam_last_http_headers_before, &BG(last_http_headers));
#endif
    if (pam_mb_internal_encoding != NULL && !pam_engine_bailed_out) {
        pam_mb_before = pam_mb_known != NULL && pam_mb_known_entries == pam_php_entries
            ? zend_string_copy(pam_mb_known)
            : pam_mb_encoding();
    }
}

static void pam_ini_attribute(HashTable **changed, const char *request_id, size_t request_id_length, zend_ulong key);

static void pam_state_call_end(bool track, HashTable **changed, const char *request_id, size_t request_id_length)
{
    if (pam_date_globals != NULL) {
        const char *now = pam_date_globals->timezone;
        if (track && (now == NULL || pam_timezone_before == NULL ? now != pam_timezone_before : strcmp(now, pam_timezone_before) != 0)) {
            pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_TIMEZONE);
        }
    }
    if (pam_timezone_before != NULL) {
        efree(pam_timezone_before);
        pam_timezone_before = NULL;
    }

    if (track && BG(locale_changed)) {
        pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_LOCALE);
    }
    BG(locale_changed) = BG(locale_changed) || pam_locale_changed_before;

    for (int index = 0; track && index < PAM_MB_SETTERS; index++) {
        if ((pam_mb_set_calls & (1u << index)) != 0) {
            pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_MB_SETTERS + index);
        }
    }
    pam_mb_set_calls = 0;

    for (int state = 0; track && state < PAM_PROC_STATES; state++) {
        if ((pam_proc_set_calls & (1u << state)) != 0) {
            pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_PROC + state);
        }
    }
    if (track && PG(last_error_message) != pam_last_error_before) {
        pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_PROC + PAM_PROC_LAST_ERROR);
    }
#if PHP_VERSION_ID >= 80400
    /* each response gets a new array; the held one keeps its address from being reused */
    if (track && (Z_TYPE(BG(last_http_headers)) != Z_TYPE(pam_last_http_headers_before)
            || (Z_TYPE(pam_last_http_headers_before) == IS_ARRAY && Z_ARR(BG(last_http_headers)) != Z_ARR(pam_last_http_headers_before)))) {
        pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_PROC + PAM_PROC_LAST_HTTP_HEADERS);
    }
#endif
    /* With internal errors on at boot, any XML parse can add to the error list. */
    if (track && pam_libxml_internal_errors != NULL && pam_libxml_internal_baseline) {
        pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_PROC + PAM_PROC_LIBXML);
    }
    pam_proc_set_calls = 0;
    pam_last_error_forget();
    if (track && pam_shutdown_call_count != 0 && pam_shutdown_requests != NULL) {
        pam_shutdown_attribute(request_id, request_id_length);
    }
    pam_shutdown_call_count = 0;

    if (pam_mb_internal_encoding != NULL && !pam_engine_bailed_out) {
        zend_string *now = pam_mb_encoding();
        if (track && (now == NULL || pam_mb_before == NULL ? now != pam_mb_before : !zend_string_equals(now, pam_mb_before))) {
            pam_ini_attribute(changed, request_id, request_id_length, PAM_STATE_MB_ENCODING);
        }
        pam_mb_forget_known();
        pam_mb_known = now;
        pam_mb_known_entries = pam_php_entries;
    }
    if (pam_mb_before != NULL) {
        zend_string_release(pam_mb_before);
        pam_mb_before = NULL;
    }
}

/* Calls the setter with the value its getter returned at the worker's first request. */
static bool pam_mb_setter_restore(int index)
{
    if (pam_mb_setters[index].function == NULL || Z_ISUNDEF(pam_mb_setters[index].baseline)) {
        return true; /* nothing to put back */
    }
    zval result, handler;
    bool restored = false;
    uint32_t set_calls = pam_mb_set_calls; /* a restore is no change of the call it may run in */
    ZVAL_UNDEF(&result);
    ZVAL_COPY_VALUE(&handler, &EG(user_error_handler));
    ZVAL_UNDEF(&EG(user_error_handler));
    uint32_t deprecated = pam_mb_setter_quiet(index);
    zend_try {
        zend_call_known_function(
            pam_mb_setters[index].function,
            NULL,
            NULL,
            &result,
            1,
            &pam_mb_setters[index].baseline,
            NULL
        );
        restored = Z_TYPE(result) == IS_TRUE;
    } zend_catch {
        pam_engine_bailed_out = true;
    } zend_end_try();
    pam_mb_setters[index].function->common.fn_flags |= deprecated;
    ZVAL_COPY_VALUE(&EG(user_error_handler), &handler);
    zval_ptr_dtor(&result);
    pam_mb_set_calls = set_calls;
    return restored;
}

/* What the RSHUTDOWN of ext/date, ext/standard or ext/mbstring would undo, back to the boot value. */
static bool pam_state_restore(zend_ulong key)
{
    switch (key) {
        case PAM_STATE_TIMEZONE:
            if (pam_date_globals->timezone != NULL) {
                efree(pam_date_globals->timezone);
            }
            pam_date_globals->timezone = pam_timezone_baseline != NULL ? estrdup(pam_timezone_baseline) : NULL;
            return true;
        case PAM_STATE_LOCALE: {
            bool restored = pam_locale_baseline != NULL && setlocale(LC_ALL, pam_locale_baseline) != NULL;
            zend_update_current_locale();
            if (BG(ctype_string) != NULL) {
                zend_string_release_ex(BG(ctype_string), 0);
            }
            BG(ctype_string) = pam_ctype_baseline != NULL ? zend_string_dup(pam_ctype_baseline, 0) : NULL;
            BG(locale_changed) = pam_locale_changed_baseline;
            return restored;
        }
        case PAM_STATE_MB_ENCODING: {
            zval argument, result;
            bool restored = false;
            zval handler;
            ZVAL_STRING(&argument, pam_mb_baseline);
            ZVAL_UNDEF(&result);
            ZVAL_COPY_VALUE(&handler, &EG(user_error_handler));
            ZVAL_UNDEF(&EG(user_error_handler));
            zend_try {
                zend_call_known_function(pam_mb_internal_encoding, NULL, NULL, &result, 1, &argument, NULL);
                restored = Z_TYPE(result) == IS_TRUE;
            } zend_catch {
                pam_engine_bailed_out = true;
            } zend_end_try();
            ZVAL_COPY_VALUE(&EG(user_error_handler), &handler);
            zval_ptr_dtor(&result);
            zval_ptr_dtor(&argument);
            return restored;
        }
    }
    if (key >= PAM_STATE_MB_SETTERS && key < PAM_STATE_PROC) {
        return pam_mb_setter_restore((int) (key - PAM_STATE_MB_SETTERS));
    }
    if (key >= PAM_STATE_PROC && key < PAM_STATE_END) {
        return pam_proc_restore((int) (key - PAM_STATE_PROC));
    }
    return false;
}

/* The worker's first request fixes what "the boot value" of a directive is. */
static void pam_ini_capture_baseline(void)
{
    if (pam_ini_baseline != NULL) {
        return;
    }
    pam_state_capture_baseline();
    pam_ini_baseline = pam_ini_table(ZVAL_PTR_DTOR);
    pam_ini_owners = pam_ini_table(NULL);
    pam_ini_requests = pam_ini_table(pam_ini_request_dtor);
    pam_ini_pending = pam_ini_table(NULL);
    if (EG(modified_ini_directives) == NULL) {
        return;
    }
    zend_ini_entry *entry;
    ZEND_HASH_FOREACH_PTR(EG(modified_ini_directives), entry) {
        zval value;
        if (entry->value != NULL) {
            ZVAL_STR_COPY(&value, entry->value);
        } else {
            ZVAL_NULL(&value);
        }
        zend_hash_index_update(pam_ini_baseline, PAM_INI_KEY(entry), &value);
    } ZEND_HASH_FOREACH_END();
}

static void pam_ini_call_begin(void)
{
    pam_ini_capture_baseline();
    pam_state_call_begin();
    pam_ini_before_count = 0;
    HashTable *modified = EG(modified_ini_directives);
    if (modified == NULL || zend_hash_num_elements(modified) == 0) {
        return;
    }
    if (zend_hash_num_elements(modified) > pam_ini_before_capacity) {
        pam_ini_before_capacity = zend_hash_num_elements(modified) * 2;
        pam_ini_before = perealloc(pam_ini_before, sizeof *pam_ini_before * pam_ini_before_capacity, 1);
    }
    zend_ini_entry *entry;
    ZEND_HASH_FOREACH_PTR(modified, entry) {
        if (!pam_ini_request_scoped(entry)) {
            continue;
        }
        pam_ini_before[pam_ini_before_count].entry = entry;
        pam_ini_before[pam_ini_before_count].value = entry->value != NULL ? zend_string_copy(entry->value) : NULL;
        pam_ini_before_count++;
    } ZEND_HASH_FOREACH_END();
}

static void pam_ini_attribute(HashTable **changed, const char *request_id, size_t request_id_length, zend_ulong key)
{
    if (*changed == NULL) {
        zval *existing = zend_hash_str_find(pam_ini_requests, request_id, request_id_length);
        if (existing != NULL) {
            *changed = Z_PTR_P(existing);
        } else {
            zval table;
            *changed = pam_ini_table(NULL);
            ZVAL_PTR(&table, *changed);
            zend_hash_str_add_new(pam_ini_requests, request_id, request_id_length, &table);
        }
    }
    if (zend_hash_index_add_empty_element(*changed, key) == NULL) {
        return; /* already this request's */
    }
    zval *owners = zend_hash_index_find(pam_ini_owners, key);
    if (owners != NULL) {
        Z_LVAL_P(owners)++;
    } else {
        zval one;
        ZVAL_LONG(&one, 1);
        zend_hash_index_add_new(pam_ini_owners, key, &one);
    }
    /* a request that changes it again takes over a failed restore */
    zend_hash_index_del(pam_ini_pending, key);
}

static bool pam_ini_seen_before(const zend_ini_entry *entry)
{
    for (uint32_t index = 0; index < pam_ini_before_count; index++) {
        if (pam_ini_before[index].entry == entry) {
            return true;
        }
    }
    return false;
}

/* Attributes to the request what its PHP call changed. */
static void pam_ini_call_end(const char *request_id, size_t request_id_length)
{
    HashTable *changed = NULL;
    HashTable *modified = EG(modified_ini_directives);
    bool track = !pam_engine_bailed_out && pam_ini_requests != NULL;

    for (uint32_t index = 0; index < pam_ini_before_count; index++) {
        zend_ini_entry *entry = pam_ini_before[index].entry;
        /* changed again, or ini_restore()d */
        if (track && (!entry->modified || entry->value != pam_ini_before[index].value)) {
            pam_ini_attribute(&changed, request_id, request_id_length, PAM_INI_KEY(entry));
        }
        if (pam_ini_before[index].value != NULL) {
            zend_string_release(pam_ini_before[index].value);
        }
    }
    if (track && modified != NULL) {
        zend_ini_entry *entry;
        ZEND_HASH_FOREACH_PTR(modified, entry) {
            if (pam_ini_request_scoped(entry) && !pam_ini_seen_before(entry)) {
                pam_ini_attribute(&changed, request_id, request_id_length, PAM_INI_KEY(entry));
            }
        } ZEND_HASH_FOREACH_END();
    }
    pam_ini_before_count = 0;
    pam_state_call_end(track, &changed, request_id, request_id_length);
}

/*
 * Restores one directive to its boot value. The engine is between PHP calls:
 * a warning an on_modify handler raises (memory_limit below the memory in
 * use) goes to the log, not to an error handler the application installed,
 * which would run PHP code with no frame to run in.
 */
static bool pam_ini_restore(zend_ini_entry *entry)
{
    zval *baseline = zend_hash_index_find(pam_ini_baseline, PAM_INI_KEY(entry));
    zend_result result = SUCCESS;
    zval handler;
    ZVAL_COPY_VALUE(&handler, &EG(user_error_handler));
    ZVAL_UNDEF(&EG(user_error_handler));

    zend_try {
        if (baseline == NULL || Z_TYPE_P(baseline) != IS_STRING) {
            if (entry->modified) {
                result = zend_restore_ini_entry(entry->name, ZEND_INI_STAGE_RUNTIME);
            }
        } else if (!entry->modified || entry->value == NULL || !zend_string_equals(entry->value, Z_STR_P(baseline))) {
            result = zend_alter_ini_entry_ex(entry->name, Z_STR_P(baseline), ZEND_INI_USER, ZEND_INI_STAGE_RUNTIME, 0);
        }
    } zend_catch {
        result = FAILURE;
        pam_engine_bailed_out = true;
    } zend_end_try();

    ZVAL_COPY_VALUE(&EG(user_error_handler), &handler);
    return result == SUCCESS;
}

static bool pam_ini_restore_key(zend_ulong key)
{
    /* a directive's on_modify (mbstring.internal_encoding) can change the encoding too */
    pam_mb_forget_known();
    return key < PAM_STATE_END ? pam_state_restore(key) : pam_ini_restore((zend_ini_entry *) (uintptr_t) key);
}

static void pam_ini_restore_or_retry(zend_ulong key)
{
    if (pam_engine_bailed_out) {
        return;
    }
    if (pam_ini_restore_key(key)) {
        zend_hash_index_del(pam_ini_pending, key);
    } else {
        zend_hash_index_add_empty_element(pam_ini_pending, key);
    }
}

/*
 * Runs, when the request ends, the functions it registered with
 * register_shutdown_function(), and drops them from the worker's list, as the
 * request shutdown of PHP-FPM does (ADR 0050). It is one more PHP call of the
 * request: what it changes is put back with the rest, and what it registers
 * runs next.
 */
static void pam_shutdown_run(const char *request_id, size_t request_id_length)
{
    zval *found;
    while (!pam_engine_bailed_out && EG(current_execute_data) == NULL && pam_shutdown_requests != NULL
           && (found = zend_hash_str_find(pam_shutdown_requests, request_id, request_id_length)) != NULL) {
        HashTable *registered = BG(user_shutdown_function_names);
        zval functions, result;
        array_init(&functions);
        zval *key;
        ZEND_HASH_FOREACH_VAL(Z_ARRVAL_P(found), key) {
            php_shutdown_function_entry *entry = registered != NULL
                ? zend_hash_index_find_ptr(registered, (zend_ulong) Z_LVAL_P(key))
                : NULL;
            if (entry == NULL) {
                continue;
            }
            zval item, callable, arguments;
            zend_get_callable_zval_from_fcc(&entry->fci_cache, &callable);
            array_init_size(&arguments, entry->param_count);
            for (uint32_t index = 0; index < entry->param_count; index++) {
                Z_TRY_ADDREF(entry->params[index]);
                add_next_index_zval(&arguments, &entry->params[index]);
            }
            array_init_size(&item, 2);
            add_next_index_zval(&item, &callable);
            add_next_index_zval(&item, &arguments);
            add_next_index_zval(&functions, &item);
            /* the copies hold the callable and its arguments */
            zend_hash_index_del(registered, (zend_ulong) Z_LVAL_P(key));
        } ZEND_HASH_FOREACH_END();
        zend_hash_str_del(pam_shutdown_requests, request_id, request_id_length);
        if (zend_hash_num_elements(Z_ARRVAL(functions)) == 0) {
            zval_ptr_dtor(&functions);
            break;
        }

        zval parameters[2];
        ZVAL_STRINGL(&parameters[0], request_id, request_id_length);
        ZVAL_COPY_VALUE(&parameters[1], &functions);
        ZVAL_UNDEF(&result);
        pam_ini_call_begin();
        zend_try {
            pam_runtime_call("runShutdownFunctions", 2, parameters, &result);
        } zend_catch {
            pam_engine_bailed_out = true;
        } zend_end_try();
        pam_ini_call_end(request_id, request_id_length);
        zval_ptr_dtor(&result);
        zval_ptr_dtor(&parameters[0]);
        zval_ptr_dtor(&parameters[1]);
    }
}

static void pam_ini_end_request(const char *request_id, size_t request_id_length)
{
    if (zend_hash_num_elements(pam_ini_pending) != 0 && !pam_engine_bailed_out) {
        zend_ulong key;
        ZEND_HASH_FOREACH_NUM_KEY(pam_ini_pending, key) {
            if (zend_hash_index_find(pam_ini_owners, key) == NULL && pam_ini_restore_key(key)) {
                zend_hash_index_del(pam_ini_pending, key);
            }
        } ZEND_HASH_FOREACH_END();
    }
    if (zend_hash_num_elements(pam_ini_requests) == 0) {
        return;
    }
    zval *found = zend_hash_str_find(pam_ini_requests, request_id, request_id_length);
    if (found == NULL) {
        return;
    }
    HashTable *changed = Z_PTR_P(found);
    zend_ulong key;
    uint32_t states = 0;
    ZEND_HASH_FOREACH_NUM_KEY(changed, key) {
        zval *owners = zend_hash_index_find(pam_ini_owners, key);
        if (owners != NULL && --Z_LVAL_P(owners) > 0) {
            continue; /* another running request changed it too: the last one restores it */
        }
        zend_hash_index_del(pam_ini_owners, key);
        if (key < PAM_STATE_END) {
            states |= 1u << key;
        } else {
            pam_ini_restore_or_retry(key);
        }
    } ZEND_HASH_FOREACH_END();
    /* After the directives: restoring mbstring.internal_encoding also resets the current encoding. */
    for (key = PAM_STATE_TIMEZONE; key < PAM_STATE_END; key++) {
        if ((states & (1u << key)) != 0) {
            pam_ini_restore_or_retry(key);
        }
    }
    zend_hash_str_del(pam_ini_requests, request_id, request_id_length);
}

void pam_php_end_http(const char *request_id, size_t request_id_length)
{
    if (!pam_initialized || pam_ini_requests == NULL) {
        return;
    }
    pam_shutdown_run(request_id, request_id_length);
    /* A request can end inside the PHP call of another, whose changes these are not. */
    uint32_t outer = pam_proc_set_calls;
    pam_proc_set_calls = 0;
    /* Held, so that a new value cannot take the address of the one compared with. */
    zend_string *last_error = PG(last_error_message) != NULL ? zend_string_copy(PG(last_error_message)) : NULL;
#if PHP_VERSION_ID >= 80400
    zval last_http_headers;
    ZVAL_COPY(&last_http_headers, &BG(last_http_headers));
#endif
    pam_ini_end_request(request_id, request_id_length);
    /*
     * Releasing the request's handlers runs their destructors, which can
     * change a state again (putenv(), set_error_handler()): put it back too,
     * unless a running request changed it as well and restores it at its end.
     */
    for (int round = 0; round < 3 && pam_proc_set_calls != 0 && !pam_engine_bailed_out; round++) {
        uint32_t again = pam_proc_set_calls;
        pam_proc_set_calls = 0;
        for (int state = 0; state < PAM_PROC_STATES; state++) {
            zend_ulong key = PAM_STATE_PROC + state;
            if ((again & (1u << state)) != 0 && zend_hash_index_find(pam_ini_owners, key) == NULL) {
                pam_ini_restore_or_retry(key);
            }
        }
    }
    /*
     * The states no function marks: an error a released handler's destructor
     * raised, or an http:// call it made, would stay for the next
     * request. Restored unless a running request changed it too.
     */
    bool restore_last_error = PG(last_error_message) != last_error;
#if PHP_VERSION_ID >= 80400
    bool restore_http_headers = Z_TYPE(BG(last_http_headers)) != Z_TYPE(last_http_headers)
        || (Z_TYPE(last_http_headers) == IS_ARRAY && Z_ARR(BG(last_http_headers)) != Z_ARR(last_http_headers));
    zval_ptr_dtor(&last_http_headers);
#else
    bool restore_http_headers = false;
#endif
    if (last_error != NULL) {
        zend_string_release(last_error);
    }
    zend_ulong unmarked[] = {PAM_STATE_PROC + PAM_PROC_LAST_ERROR, PAM_STATE_PROC + PAM_PROC_LAST_HTTP_HEADERS};
    bool changed[] = {restore_last_error, restore_http_headers};
    for (size_t index = 0; index < sizeof unmarked / sizeof unmarked[0]; index++) {
        if (changed[index] && zend_hash_index_find(pam_ini_owners, unmarked[index]) == NULL) {
            pam_ini_restore_or_retry(unmarked[index]);
        }
    }
    pam_proc_set_calls = outer;
}

static void pam_ini_discard(void)
{
    if (pam_ini_baseline != NULL) {
        HashTable **tables[] = {&pam_ini_baseline, &pam_ini_owners, &pam_ini_requests, &pam_ini_pending};
        for (size_t index = 0; index < sizeof tables / sizeof tables[0]; index++) {
            zend_hash_destroy(*tables[index]);
            FREE_HASHTABLE(*tables[index]);
            *tables[index] = NULL;
        }
    }
    pefree(pam_ini_before, 1);
    pam_ini_before = NULL;
    char **strings[] = {&pam_timezone_baseline, &pam_locale_baseline, &pam_mb_baseline};
    for (size_t index = 0; index < sizeof strings / sizeof strings[0]; index++) {
        if (*strings[index] != NULL) {
            pefree(*strings[index], 1);
            *strings[index] = NULL;
        }
    }
    if (pam_ctype_baseline != NULL) {
        zend_string_release_ex(pam_ctype_baseline, 1);
        pam_ctype_baseline = NULL;
    }
    for (int index = 0; index < PAM_MB_SETTERS; index++) {
        zval_ptr_dtor(&pam_mb_setters[index].baseline);
        ZVAL_UNDEF(&pam_mb_setters[index].baseline);
    }
    pam_proc_discard();
    pam_date_globals = NULL;
    pam_mb_internal_encoding = NULL;
    pam_mb_forget_known();
    pam_ini_before_count = 0;
    pam_ini_before_capacity = 0;
}

static int pam_begin_http_dispatch(
    zval *parameters,
    uint32_t parameter_count,
    zend_string *body,
    const char *request_id,
    size_t request_id_length,
    char **output,
    size_t *output_length
)
{
    size_t body_length = ZSTR_LEN(body);
    int status = FAILURE;
    php_stream *previous_request_body;
    zval result;
    ZVAL_UNDEF(&result);

    /* php_embed considers headers sent after the bootstrap script finishes.
     * Pam dispatches many logical HTTP requests inside that single PHP
     * lifecycle, so each dispatch needs a fresh SAPI header bag. */
    pam_reset_sapi_response(200);

    previous_request_body = SG(request_info).request_body;
    SG(request_info).request_body = body_length == 0 ? NULL : pam_request_body_stream(body);

    if (body_length != 0 && SG(request_info).request_body == NULL) {
        SG(request_info).request_body = previous_request_body;
        for (uint32_t index = 0; index < parameter_count; index++) {
            zval_ptr_dtor(&parameters[index]);
        }
        return FAILURE;
    }

    pam_ini_call_begin();
    zend_first_try {
        if (pam_runtime_call("beginHttpDispatch", parameter_count, parameters, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
        pam_engine_bailed_out = true;
    } zend_end_try();
    pam_ini_call_end(request_id, request_id_length);

    if (SG(request_info).request_body != NULL) {
        php_stream_close(SG(request_info).request_body);
    }
    SG(request_info).request_body = previous_request_body;

    for (uint32_t index = 0; index < parameter_count; index++) {
        zval_ptr_dtor(&parameters[index]);
    }
    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }

    return status;
}

int pam_php_dispatch_http(
    const char *method,
    size_t method_length,
    const char *target,
    size_t target_length,
    const char *headers,
    size_t headers_length,
    const char *body,
    size_t body_length,
    const char *context,
    size_t context_length,
    const char *request_id,
    size_t request_id_length,
    char **output,
    size_t *output_length
)
{
    zval parameters[6];

    ZVAL_STRINGL(&parameters[0], method, method_length);
    ZVAL_STRINGL(&parameters[1], target, target_length);
    ZVAL_STRINGL(&parameters[2], headers, headers_length);
    ZVAL_STRINGL(&parameters[3], body, body_length);
    ZVAL_STRINGL(&parameters[4], context, context_length);
    ZVAL_STRINGL(&parameters[5], request_id, request_id_length);

    return pam_begin_http_dispatch(parameters, 6, Z_STR(parameters[3]), request_id, request_id_length, output, output_length);
}

/* pam_header_read_u32() and pam_header_read_bytes(). */
#include "pam_header_reader.h"

/*
 * Keys of the per-request arrays ($_SERVER, the request context, header
 * names) live for the whole process: built once, hash precomputed, flagged
 * permanent interned like PHP's own known strings, so adding an entry no
 * longer allocates, hashes and frees its key on every request.
 */
static zend_string *pam_permanent_key(const char *key, size_t key_length)
{
    zend_string *permanent = zend_string_init(key, key_length, 1);
    zend_string_hash_val(permanent);
    GC_ADD_FLAGS(permanent, IS_STR_INTERNED | IS_STR_PERMANENT);
    return permanent;
}

static void pam_hash_add_key(HashTable *table, zend_string *key, const char *value, size_t value_length)
{
    zval entry;
    ZVAL_STRINGL_FAST(&entry, value, value_length);
    zend_hash_update(table, key, &entry);
}

#define PAM_LITERAL_KEY(key) \
    ({ \
        static zend_string *pam_literal_key = NULL; \
        if (UNEXPECTED(pam_literal_key == NULL)) { \
            pam_literal_key = pam_permanent_key((key), sizeof(key) - 1); \
        } \
        pam_literal_key; \
    })

#define PAM_HASH_ADD_LITERAL(table, key, value, value_length) \
    do { \
        static zend_string *pam_literal_key = NULL; \
        if (UNEXPECTED(pam_literal_key == NULL)) { \
            pam_literal_key = pam_permanent_key((key), sizeof(key) - 1); \
        } \
        pam_hash_add_key((table), pam_literal_key, (value), (value_length)); \
    } while (0)

/* Header names seen by this process (lowercase) and their $_SERVER names. */
typedef struct {
    zend_string *name;
    zend_string *server_name;
} pam_header_key;

#define PAM_HEADER_KEY_CAPACITY 64
static pam_header_key pam_header_keys[PAM_HEADER_KEY_CAPACITY];
static size_t pam_header_key_count = 0;

/* $_SERVER name of a lowercase header: CONTENT_TYPE, CONTENT_LENGTH or HTTP_*. */
static zend_string *pam_server_header_name(const char *name, size_t length)
{
    if (length == sizeof("content-type") - 1 && memcmp(name, "content-type", length) == 0) {
        return zend_string_init("CONTENT_TYPE", sizeof("CONTENT_TYPE") - 1, 0);
    }
    if (length == sizeof("content-length") - 1 && memcmp(name, "content-length", length) == 0) {
        return zend_string_init("CONTENT_LENGTH", sizeof("CONTENT_LENGTH") - 1, 0);
    }
    zend_string *server_name = zend_string_alloc(length + 5, 0);
    char *output = ZSTR_VAL(server_name);
    memcpy(output, "HTTP_", 5);
    for (size_t index = 0; index < length; index++) {
        char character = name[index];
        output[index + 5] = character == '-' ? '_' : zend_toupper_ascii(character);
    }
    output[length + 5] = '\0';
    return server_name;
}

/*
 * Header names whose keys are cached for the life of the process. The list is
 * fixed: learning names from traffic let the first 64 names a client invented
 * take every slot right after boot (audit B1). Other names still work, they
 * just allocate their keys per request.
 */
static const char *const pam_common_header_names[] = {
    "accept", "accept-encoding", "accept-language", "authorization",
    "cache-control", "connection", "content-encoding", "content-length",
    "content-type", "cookie", "dnt", "forwarded", "host", "if-match",
    "if-modified-since", "if-none-match", "if-range", "if-unmodified-since",
    "keep-alive", "origin", "pragma", "priority", "range", "referer",
    "sec-ch-ua", "sec-ch-ua-mobile", "sec-ch-ua-platform", "sec-fetch-dest",
    "sec-fetch-mode", "sec-fetch-site", "sec-fetch-user",
    "sec-websocket-extensions", "sec-websocket-key", "sec-websocket-protocol",
    "sec-websocket-version", "te", "traceparent", "tracestate",
    "transfer-encoding", "upgrade", "upgrade-insecure-requests", "user-agent",
    "via", "x-api-key", "x-csrf-token", "x-forwarded-for", "x-forwarded-host",
    "x-forwarded-port", "x-forwarded-proto", "x-real-ip", "x-request-id",
    "x-requested-with", "x-xsrf-token", "idempotency-key", "baggage",
};

static void pam_header_keys_init(void)
{
    size_t count = sizeof(pam_common_header_names) / sizeof(pam_common_header_names[0]);
    if (count > PAM_HEADER_KEY_CAPACITY) {
        count = PAM_HEADER_KEY_CAPACITY;
    }
    for (size_t index = 0; index < count; index++) {
        const char *name = pam_common_header_names[index];
        size_t length = strlen(name);
        zend_string *server_name = pam_server_header_name(name, length);
        pam_header_key *key = &pam_header_keys[index];
        key->name = pam_permanent_key(name, length);
        key->server_name = pam_permanent_key(ZSTR_VAL(server_name), ZSTR_LEN(server_name));
        zend_string_release(server_name);
    }
    pam_header_key_count = count;
}

/* The "Proxy" request header, which never becomes $_SERVER['HTTP_PROXY']. */
static bool pam_header_is_proxy(const char *name, size_t length)
{
    return length == sizeof("proxy") - 1
        && zend_binary_strcasecmp(name, length, "proxy", length) == 0;
}

/* The cached keys of a common header name; NULL for any other name. */
static const pam_header_key *pam_header_key_find(const char *name, size_t length)
{
    if (UNEXPECTED(pam_header_key_count == 0)) {
        pam_header_keys_init();
    }
    for (size_t index = 0; index < pam_header_key_count; index++) {
        const pam_header_key *key = &pam_header_keys[index];
        if (ZSTR_LEN(key->name) == length && memcmp(ZSTR_VAL(key->name), name, length) == 0) {
            return key;
        }
    }
    return NULL;
}

/*
 * The path and the query of a request target, split at the first "?" (a "#"
 * ends the target). Not parse_url(): it reads "//host/x" as a network-path
 * reference and drops "host" from the path the routes see (GET
 * //evil.example/admin was routed as /admin), while REQUEST_URI and any proxy
 * in front still see "//evil.example/admin"; and it gives up on some
 * origin-form targets, which then all became "/".
 */
static void pam_split_target(const char *target, size_t target_length, size_t *path_length, const char **query,
                             size_t *query_length)
{
    const char *fragment = memchr(target, '#', target_length);
    size_t length = fragment != NULL ? (size_t) (fragment - target) : target_length;
    const char *mark = memchr(target, '?', length);
    *path_length = mark != NULL ? (size_t) (mark - target) : length;
    *query = mark != NULL ? mark + 1 : NULL;
    *query_length = mark != NULL ? length - *path_length - 1 : 0;
}

/*
 * Builds the header list (name => list<string>) and appends the header
 * entries of $_SERVER, exactly as Runtime::populateSuperglobals() does.
 */
static bool pam_build_request_headers(
    const char *encoded,
    size_t encoded_length,
    zval *headers,
    HashTable *server
)
{
    pam_header_reader reader = {
        (const unsigned char *) encoded,
        (const unsigned char *) encoded + encoded_length,
    };
    uint32_t name_count = 0;

    if (encoded_length == 0) {
        array_init(headers);
        return true;
    }
    if (!pam_header_read_u32(&reader, &name_count) || name_count > PAM_HEADER_MAX_COUNT) {
        return false;
    }
    array_init_size(headers, name_count);
    for (uint32_t name_index = 0; name_index < name_count; name_index++) {
        const char *name;
        uint32_t name_length;
        uint32_t value_count;
        zval values;
        smart_str joined = {0};
        zval joined_value;

        if (!pam_header_read_bytes(&reader, &name, &name_length)
            || !pam_header_read_u32(&reader, &value_count)
            || value_count > PAM_HEADER_MAX_COUNT) {
            return false;
        }
        array_init_size(&values, value_count);
        zend_hash_real_init_packed(Z_ARRVAL(values));
        for (uint32_t value_index = 0; value_index < value_count; value_index++) {
            const char *value;
            uint32_t value_length;
            zval entry;
            if (!pam_header_read_bytes(&reader, &value, &value_length)) {
                zval_ptr_dtor(&values);
                smart_str_free(&joined);
                return false;
            }
            ZVAL_STRINGL_FAST(&entry, value, value_length);
            zend_hash_next_index_insert_new(Z_ARRVAL(values), &entry);
            if (value_count > 1) {
                if (value_index > 0) {
                    smart_str_appendl(&joined, ", ", 2);
                }
                smart_str_appendl(&joined, value, value_length);
            }
        }

        if (value_count == 0) {
            ZVAL_EMPTY_STRING(&joined_value);
        } else if (value_count == 1) {
            ZVAL_COPY(&joined_value, zend_hash_index_find(Z_ARRVAL(values), 0));
        } else {
            ZVAL_STR(&joined_value, smart_str_extract(&joined));
        }
        const pam_header_key *key = pam_header_key_find(name, name_length);
        if (key != NULL) {
            zend_hash_update(server, key->server_name, &joined_value);
            zend_hash_update(Z_ARRVAL_P(headers), key->name, &values);
        } else if (pam_header_is_proxy(name, name_length)) {
            /* httpoxy (CVE-2016-5385): HTTP_PROXY in $_SERVER is where CLI
             * HTTP clients look for the operator's proxy, so a client's
             * "Proxy:" header would pick where the app's outgoing requests
             * (and their credentials) go. Like Apache, nginx and Go's CGI,
             * the header stays out of $_SERVER; the header list (PSR-7,
             * Request::header()) still has it. */
            zval_ptr_dtor(&joined_value);
            zend_hash_str_update(Z_ARRVAL_P(headers), name, name_length, &values);
        } else if (memchr(name, '_', name_length) != NULL) {
            /* x-forwarded_for and x-forwarded-for would both become
             * HTTP_X_FORWARDED_FOR, letting a client overwrite what the proxy
             * set. Like nginx (underscores_in_headers off) and the CGI
             * spoofing fixes, such names stay out of $_SERVER; the header
             * list still has them (audit M13). */
            zval_ptr_dtor(&joined_value);
            zend_hash_str_update(Z_ARRVAL_P(headers), name, name_length, &values);
        } else {
            zend_string *server_name = pam_server_header_name(name, name_length);
            zend_hash_update(server, server_name, &joined_value);
            zend_string_release(server_name);
            zend_hash_str_update(Z_ARRVAL_P(headers), name, name_length, &values);
        }
    }
    return reader.cursor == reader.end;
}

int pam_php_dispatch_http_native(
    const char *method,
    size_t method_length,
    const char *target,
    size_t target_length,
    const char *headers,
    size_t headers_length,
    const char *body,
    size_t body_length,
    const pam_http_request_context *context,
    const char *request_id,
    size_t request_id_length,
    char **output,
    size_t *output_length
)
{
    zval parameters[7];
    HashTable *server;
    HashTable *context_table;
    size_t path_length, query_length;
    const char *query;
    zend_string *upper_method;
    const char *protocol_version = context->protocol_version_length == 0
        ? "1.1"
        : context->protocol_version;
    size_t protocol_version_length = context->protocol_version_length == 0
        ? 3
        : context->protocol_version_length;
    const char *scheme = context->scheme_length == 0 ? "http" : context->scheme;
    size_t scheme_length = context->scheme_length == 0 ? 4 : context->scheme_length;
    char server_protocol[32];
    int server_protocol_length;
    const char *public_request_id = context->public_request_id_length == 0
        ? request_id
        : context->public_request_id;
    size_t public_request_id_length = context->public_request_id_length == 0
        ? request_id_length
        : context->public_request_id_length;

    {
        zend_string *raw_method = zend_string_init_fast(method, method_length);
        upper_method = zend_string_toupper(raw_method);
        zend_string_release(raw_method);
    }

    /* $_SERVER, in Runtime::populateSuperglobals() order. */
    array_init_size(&parameters[6], 24);
    server = Z_ARRVAL(parameters[6]);
    {
        zval entry;
        ZVAL_STR_COPY(&entry, upper_method);
        zend_hash_update(server, PAM_LITERAL_KEY("REQUEST_METHOD"), &entry);
    }
    PAM_HASH_ADD_LITERAL(server, "REQUEST_URI", target, target_length);

    pam_split_target(target, target_length, &path_length, &query, &query_length);
    PAM_HASH_ADD_LITERAL(server, "QUERY_STRING", query != NULL ? query : "", query_length);
    {
        /* Not snprintf("%.*s"): PHP's snprintf runs strlen() on the
         * argument before applying the precision, and protocol_version is
         * not NUL terminated (an out-of-bounds read under ASan). */
        size_t version_length = protocol_version_length > 16 ? 16 : protocol_version_length;
        memcpy(server_protocol, "HTTP/", 5);
        memcpy(server_protocol + 5, protocol_version, version_length);
        server_protocol_length = (int) (5 + version_length);
    }
    PAM_HASH_ADD_LITERAL(server, "SERVER_PROTOCOL", server_protocol, (size_t) server_protocol_length);
    PAM_HASH_ADD_LITERAL(server, "REMOTE_ADDR", context->remote_address, context->remote_address_length);
    {
        zval entry;
        ZVAL_LONG(&entry, (zend_long) context->remote_port);
        zend_hash_update(server, PAM_LITERAL_KEY("REMOTE_PORT"), &entry);
    }
    PAM_HASH_ADD_LITERAL(server, "REQUEST_SCHEME", scheme, scheme_length);
    if (scheme_length == 5 && memcmp(scheme, "https", 5) == 0) {
        PAM_HASH_ADD_LITERAL(server, "HTTPS", "on", 2);
    } else {
        PAM_HASH_ADD_LITERAL(server, "HTTPS", "off", 3);
    }
    /* Placeholder keeps populateSuperglobals()' key order; the host header
     * (if any) overwrites it in place below. */
    PAM_HASH_ADD_LITERAL(server, "HTTP_HOST", "", 0);
    PAM_HASH_ADD_LITERAL(server, "PAM_REQUEST_ID", public_request_id, public_request_id_length);
    PAM_HASH_ADD_LITERAL(server, "PAM_TRACEPARENT", context->traceparent, context->traceparent_length);

    if (!pam_build_request_headers(headers, headers_length, &parameters[2], server)) {
        zend_string_release(upper_method);
        zval_ptr_dtor(&parameters[2]);
        zval_ptr_dtor(&parameters[6]);
        return FAILURE;
    }

    /* Request context: the keys Runtime::executeHttp() reads, plus the
     * already parsed path. multipart stays JSON (only uploads carry it). */
    array_init_size(&parameters[4], 8);
    context_table = Z_ARRVAL(parameters[4]);
    PAM_HASH_ADD_LITERAL(context_table, "protocolVersion", protocol_version, protocol_version_length);
    PAM_HASH_ADD_LITERAL(context_table, "remoteAddress", context->remote_address, context->remote_address_length);
    {
        zval entry;
        ZVAL_LONG(&entry, (zend_long) context->remote_port);
        zend_hash_update(context_table, PAM_LITERAL_KEY("remotePort"), &entry);
    }
    PAM_HASH_ADD_LITERAL(context_table, "scheme", scheme, scheme_length);
    PAM_HASH_ADD_LITERAL(context_table, "requestId", public_request_id, public_request_id_length);
    PAM_HASH_ADD_LITERAL(context_table, "traceparent", context->traceparent, context->traceparent_length);
    if (path_length != 0 && !(path_length == 1 && target[0] == '0')) {
        PAM_HASH_ADD_LITERAL(context_table, "path", target, path_length);
    } else {
        PAM_HASH_ADD_LITERAL(context_table, "path", "/", 1);
    }
    if (context->multipart_json_length != 0) {
        PAM_HASH_ADD_LITERAL(
            context_table,
            "multipartJson",
            context->multipart_json,
            context->multipart_json_length
        );
    }

    ZVAL_STR(&parameters[0], upper_method);
    ZVAL_STRINGL_FAST(&parameters[1], target, target_length);
    ZVAL_STRINGL_FAST(&parameters[3], body, body_length);
    ZVAL_STRINGL_FAST(&parameters[5], request_id, request_id_length);

    return pam_begin_http_dispatch(parameters, 7, Z_STR(parameters[3]), request_id, request_id_length, output, output_length);
}

int pam_php_resume_http(
    const char *request_id,
    size_t request_id_length,
    const char *body,
    size_t body_length,
    const char *operation_result,
    size_t operation_result_length,
    char **output,
    size_t *output_length
)
{
    int status = FAILURE;
    php_stream *previous_request_body;
    zval parameters[2];
    zval result;
    ZVAL_UNDEF(&result);
    ZVAL_STRINGL(&parameters[0], request_id, request_id_length);
    ZVAL_STRINGL(&parameters[1], operation_result, operation_result_length);

    pam_reset_sapi_response(200);

    previous_request_body = SG(request_info).request_body;
    SG(request_info).request_body = body_length == 0
        ? NULL
        : php_stream_temp_open(
            TEMP_STREAM_DEFAULT,
            PHP_STREAM_MAX_MEM,
            body,
            body_length
        );

    if (body_length != 0 && SG(request_info).request_body == NULL) {
        SG(request_info).request_body = previous_request_body;
        zval_ptr_dtor(&parameters[0]);
        zval_ptr_dtor(&parameters[1]);
        return FAILURE;
    }

    pam_ini_call_begin();
    zend_first_try {
        if (pam_runtime_call("resumeHttpDispatch", 2, parameters, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
        pam_engine_bailed_out = true;
    } zend_end_try();
    pam_ini_call_end(request_id, request_id_length);

    if (SG(request_info).request_body != NULL) {
        php_stream_close(SG(request_info).request_body);
    }
    SG(request_info).request_body = previous_request_body;
    zval_ptr_dtor(&parameters[0]);
    zval_ptr_dtor(&parameters[1]);
    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }
    return status;
}

static void pam_uploaded_file_dtor(zval *element)
{
    zend_string_release_ex(Z_STR_P(element), 0);
}

/* Registers a temporary file the transport streamed a multipart upload into,
 * exactly as PHP's own rfc1867 handler does, so is_uploaded_file() and
 * move_uploaded_file() accept it. */
int pam_php_register_upload(const char *path, size_t path_length)
{
    zend_string *name;

    if (SG(rfc1867_uploaded_files) == NULL) {
        ALLOC_HASHTABLE(SG(rfc1867_uploaded_files));
        zend_hash_init(SG(rfc1867_uploaded_files), 8, NULL, pam_uploaded_file_dtor, 0);
    }
    name = zend_string_init(path, path_length, 0);
    if (zend_hash_add_ptr(SG(rfc1867_uploaded_files), name, name) == NULL) {
        zend_string_release_ex(name, 0);
        return FAILURE;
    }
    return SUCCESS;
}

/* Forgets an upload at the end of its request. Returns 1 when the file was
 * still registered (the application did not move it) and must be deleted. */
int pam_php_release_upload(const char *path, size_t path_length)
{
    if (SG(rfc1867_uploaded_files) == NULL) {
        return 0;
    }
    return zend_hash_str_del(SG(rfc1867_uploaded_files), path, path_length) == SUCCESS ? 1 : 0;
}

int pam_php_cancel_http(const char *request_id, size_t request_id_length)
{
    int status = FAILURE;
    zval parameter;
    zval result;
    ZVAL_UNDEF(&result);
    ZVAL_STRINGL(&parameter, request_id, request_id_length);

    pam_ini_call_begin();
    zend_first_try {
        status = pam_runtime_call("cancelHttpDispatch", 1, &parameter, &result);
    } zend_catch {
        status = FAILURE;
        /* the cancelled request's cleanup (a finally, a catch, a destructor)
         * bailed out: the engine is as unusable as after an HTTP dispatch's
         * bailout */
        pam_engine_bailed_out = true;
    } zend_end_try();
    pam_ini_call_end(request_id, request_id_length);

    zval_ptr_dtor(&parameter);
    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }
    return status;
}

int pam_php_dispatch_ws(
    int event_kind,
    const char *socket_id,
    size_t socket_id_length,
    const char *payload,
    size_t payload_length,
    char **output,
    size_t *output_length
)
{
    int status = FAILURE;
    zval parameters[3];
    zval result;
    ZVAL_UNDEF(&result);

    ZVAL_LONG(&parameters[0], event_kind);
    ZVAL_STRINGL(&parameters[1], socket_id, socket_id_length);
    ZVAL_STRINGL(&parameters[2], payload, payload_length);

    zend_first_try {
        if (pam_runtime_call("dispatchWs", 3, parameters, &result) == SUCCESS) {
            status = pam_copy_string_result(&result, output, output_length);
        }
    } zend_catch {
        status = FAILURE;
        /* a WebSocket handler that bailed out leaves the engine as an HTTP
         * one does: the worker drains and runs no more PHP */
        pam_engine_bailed_out = true;
    } zend_end_try();

    for (size_t index = 0; index < 3; index++) {
        zval_ptr_dtor(&parameters[index]);
    }
    if (!Z_ISUNDEF(result)) {
        zval_ptr_dtor(&result);
    }

    return status;
}

void pam_php_string_free(char *value)
{
    free(value);
}

/*
 * A worker forked from a booted zygote inherits the zygote's PRNG states and
 * would draw the same mt_rand()/rand()/shuffle()/lcg_value()/uniqid() values
 * as every sibling. Clearing the "seeded" flags makes each process reseed
 * lazily from the CSPRNG, exactly like a fresh process. random_bytes() and
 * random_int() read the kernel CSPRNG and carry no state. setitimer() based
 * max_execution_time timers are not inherited by fork(2), so a configured
 * limit is re-armed here.
 */
void pam_php_after_fork(void)
{
    if (!pam_initialized) {
        return;
    }
#if PHP_VERSION_ID >= 80200
    RANDOM_G(mt19937_seeded) = false;
    RANDOM_G(combined_lcg_seeded) = false;
#endif
#if PHP_VERSION_ID >= 80400
    RANDOM_G(fallback_seed_state).initialized = false;
#endif
    if (EG(timeout_seconds) > 0) {
        zend_set_timeout(EG(timeout_seconds), 0);
    }
    pam_worker_retiring = 0;
}

void pam_php_shutdown(void)
{
    if (!pam_initialized) {
        return;
    }

    /*
     * The last request may have been cut short by a fatal error (memory_limit)
     * before PAM reset its response state, leaving a raw `HTTP/` status line.
     * Shutdown functions (Laravel's, then Whoops' through Collision) handle
     * that fatal again and call http_response_code(), which PHP 8.5 turns into
     * a warning, and Whoops into a second, uncaught fatal. The response was
     * already answered by the server; start shutdown from a clean slate.
     */
    if (SG(sapi_started)) {
        pam_reset_sapi_response(200);
    }

    pam_remove_interrupt();
    /* Before the request shutdown flushes the output buffers and frees the
     * callbacks the parked handlers still reference. */
    pam_discard_sapi_capture();
    pam_discard_parked_output();
    /* Before the request shutdown restores the directives and frees the memory. */
    pam_ini_discard();
    memset(pam_stdio_streams, 0, sizeof pam_stdio_streams);
    pam_stdio_closes_descriptors = false;
    php_embed_shutdown();
    /* After it: a destructor may still queue WebSocket commands. */
    pam_discard_ws_outbound();
    php_embed_module.ini_entries = NULL;
    free(pam_ini_entries);
    pam_ini_entries = NULL;
    pam_reset_runtime_cache();
    pam_initialized = false;
}
