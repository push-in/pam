/*
 * `pam cache:purge [--tag=T]... [--url=U]... [--all] [--log=PATH]` (Rust's
 * page_cache::cli): appends purges to the invalidation log every worker of
 * the application tails, so running servers drop matching pages within
 * ~100 ms.
 */
#define _GNU_SOURCE
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>

#include "edge.h"
#include "pamc.h"

/* Default invalidation log of a Laravel application (pam-octane's default). */
#define LARAVEL_INVALIDATION_LOG "storage/framework/cache/pam-page-cache.log"

/* Rust's `{:?}` of a string: quoted, with \" \\ \n \r \t \0 and \u{..} escapes. */
static void debug_quote(const char *text, size_t length, edge_buf *out)
{
    edge_buf_char(out, '"');
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) text[i];
        char escaped[16];
        switch (c) {
        case '"': edge_buf_str(out, "\\\""); break;
        case '\\': edge_buf_str(out, "\\\\"); break;
        case '\n': edge_buf_str(out, "\\n"); break;
        case '\r': edge_buf_str(out, "\\r"); break;
        case '\t': edge_buf_str(out, "\\t"); break;
        case '\0': edge_buf_str(out, "\\0"); break;
        default:
            if (c < 0x20 || c == 0x7f) {
                snprintf(escaped, sizeof escaped, "\\u{%x}", c);
                edge_buf_str(out, escaped);
            } else {
                edge_buf_char(out, (char) c);
            }
        }
    }
    edge_buf_char(out, '"');
}

static int fail_quoted(const char *before, const char *value, size_t length, const char *after)
{
    edge_buf quoted = {0};
    debug_quote(value, length, &quoted);
    int status = pamc_fail(PAMC_E_COMMAND, "%s%s%s", before, quoted.data != NULL && !quoted.failed ? quoted.data : "\"\"",
                           after);
    edge_buf_free(&quoted);
    return status;
}

static void clear_purges(edge_purge *purges, size_t count)
{
    for (size_t i = 0; i < count; i++) {
        edge_purge_clear(&purges[i]);
    }
    free(purges);
}

int pamc_cache_purge_main(int argc, char **argv)
{
    edge_purge *purges = NULL;
    size_t count = 0, capacity = 0;
    const char **urls = calloc((size_t) argc + 1, sizeof *urls);
    size_t url_count = 0;
    const char *log = NULL;
    int status = 0;
    char *owned_name = NULL;
    if (urls == NULL) {
        return pamc_fail(PAMC_E_RUNTIME, "out of memory");
    }
#define PUSH(purge) \
    do { \
        if (count == capacity) { \
            size_t grown = capacity == 0 ? 8 : capacity * 2; \
            edge_purge *next = realloc(purges, grown * sizeof *next); \
            if (next == NULL) { \
                status = pamc_fail(PAMC_E_RUNTIME, "out of memory"); \
                goto done; \
            } \
            purges = next; \
            capacity = grown; \
        } \
        purges[count++] = (purge); \
    } while (0)

    for (int index = 0; index < argc; index++) {
        const char *argument = argv[index];
        const char *equals = strchr(argument, '=');
        free(owned_name);
        owned_name = equals != NULL ? strndup(argument, (size_t) (equals - argument)) : strdup(argument);
        if (owned_name == NULL) {
            status = pamc_fail(PAMC_E_RUNTIME, "out of memory");
            goto done;
        }
        const char *name = owned_name;
        const char *inline_value = equals != NULL ? equals + 1 : NULL;
        bool takes_value = strcmp(name, "--tag") == 0 || strcmp(name, "--tags") == 0 || strcmp(name, "--url") == 0
            || strcmp(name, "--log") == 0;
        const char *value = NULL;
        if (takes_value) {
            value = inline_value != NULL ? inline_value : (index + 1 < argc ? argv[++index] : NULL);
            if (value == NULL) {
                status = pamc_fail(PAMC_E_COMMAND, "%s requires a value", name);
                goto done;
            }
        }
        if (strcmp(name, "--all") == 0 && inline_value == NULL) {
            PUSH(((edge_purge) {.kind = EDGE_PURGE_ALL}));
        } else if (strcmp(name, "--tag") == 0 || strcmp(name, "--tags") == 0) {
            const char *p = value;
            for (;;) {
                const char *comma = strchr(p, ',');
                const char *start = p;
                size_t length = comma != NULL ? (size_t) (comma - p) : strlen(p);
                edge_trim(&start, &length);
                if (length > 0) {
                    if (!edge_valid_tag(start, length)) {
                        status = fail_quoted("invalid cache tag ", start, length, ": use letters, digits and - _ . : /");
                        goto done;
                    }
                    char *tag = strndup(start, length);
                    if (tag == NULL) {
                        status = pamc_fail(PAMC_E_RUNTIME, "out of memory");
                        goto done;
                    }
                    PUSH(((edge_purge) {.kind = EDGE_PURGE_TAG, .tag = tag}));
                }
                if (comma == NULL) {
                    break;
                }
                p = comma + 1;
            }
        } else if (strcmp(name, "--url") == 0) {
            urls[url_count++] = value;
        } else if (strcmp(name, "--log") == 0) {
            log = value;
        } else if (strcmp(name, "-h") == 0 || strcmp(name, "--help") == 0) {
            printf("Usage: pam cache:purge [--tag=TAG[,TAG]]... [--url=URL]... [--all] [--log=PATH]\n\n"
                   "Purges the PAM edge page cache of a running application.\n"
                   "URLs may be absolute or paths; a trailing * purges a path prefix.\n"
                   "The log defaults to $PAM_CACHE_INVALIDATION_LOG, then " LARAVEL_INVALIDATION_LOG "\n"
                   "in a Laravel application (the responseCacheInvalidationLog option).\n");
            goto done;
        } else {
            status = pamc_fail(PAMC_E_COMMAND, "unknown cache:purge option %s", name);
            goto done;
        }
    }
    static const edge_strings no_ignored = {0};
    for (size_t i = 0; i < url_count; i++) {
        edge_purge pattern;
        if (!edge_url_pattern_parse(urls[i], strlen(urls[i]), &no_ignored, &pattern)) {
            status = fail_quoted("invalid URL ", urls[i], strlen(urls[i]), ": use /path, /prefix* or http(s)://host/path");
            goto done;
        }
        PUSH(pattern);
    }
    if (count == 0) {
        status = pamc_fail(PAMC_E_COMMAND, "nothing to purge: pass --tag, --url or --all");
        goto done;
    }
    if (log == NULL) {
        log = getenv("PAM_CACHE_INVALIDATION_LOG");
    }
    if (log == NULL) {
        struct stat info;
        if (stat("artisan", &info) == 0 && S_ISREG(info.st_mode)) {
            log = LARAVEL_INVALIDATION_LOG;
        }
    }
    if (log == NULL) {
        status = pamc_fail(PAMC_E_COMMAND,
                           "cannot find the invalidation log: pass --log PATH (the server's responseCacheInvalidationLog)");
        goto done;
    }
    char error[4600];
    if (edge_publish_invalidations(log, purges, count, error, sizeof error) != 0) {
        status = pamc_fail(PAMC_E_COMMAND, "%s", error);
        goto done;
    }
    printf("Published %zu purge(s) to %s\n", count, log);
#undef PUSH
done:
    free(owned_name);
    free(urls);
    clear_purges(purges, count);
    fflush(stdout);
    return status;
}
