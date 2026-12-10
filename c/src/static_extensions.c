/*
 * Extensions that the shared PAM bundle loads from lib/php/extensions
 * (etc/conf.d) and that the static build (make STATIC_PHP=..., c/mk/static.mk)
 * links into `pam` instead.
 *
 * The static binary always has them, so it keeps the shared bundle's view of
 * them as loadable modules:
 *   - `pam start --php-extension NAME` selects NAME without an
 *     `extension=NAME` entry (there is no NAME.so to load, PHP would warn);
 *   - `pam extensions` reports them as a dynamic selection, not as built into
 *     PHP (pam_cli_static_extensions()).
 *
 * Tooling commands (pamc_tooling_lean) start PHP with only the extensions
 * the c/cli sources use: pamc_register_tooling_extensions() replaces the
 * full module list of the static build (the shared build drops conf.d
 * instead, runtime.c).
 *
 * Loader names (`extension=` / `--php-extension` spelling), in the v2.2.27
 * bundle's conf.d order (c/tools/static-module-order.py). Empty in the shared
 * build, where these really are shared libraries.
 */
#define _GNU_SOURCE
#include <dirent.h>
#include <limits.h>
#include <stddef.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <unistd.h>

#ifdef PAMC_STATIC_PHP
#include "php.h"
#include "php_main.h"
#endif

#include "pamc.h"

const char *const pamc_static_extensions[] = {
#ifdef PAMC_STATIC_PHP
    "bcmath",   "calendar",  "ctype",     "curl",      "dom",        "exif",    "ffi",     "fileinfo",
    "ftp",      "gd",        "gettext",   "iconv",     "intl",       "mbstring", "mysqlnd", "mysqli",
    "pdo",      "pdo_mysql", "pdo_pgsql", "pdo_sqlite", "pgsql",     "phar",    "posix",   "shmop",
    "simplexml", "soap",     "sockets",   "sqlite3",   "sysvmsg",    "sysvsem", "sysvshm", "tokenizer",
    "xml",      "xmlreader", "xmlwriter", "xsl",       "zip",
#endif
    NULL,
};

bool pamc_static_extension(const char *name)
{
    for (const char *const *entry = pamc_static_extensions; *entry != NULL; entry++) {
        if (strcasecmp(*entry, name) == 0) {
            return true;
        }
    }
    return false;
}

/*
 * The install's shared PHP modules: PAM_EXTENSION_DIR, which the launcher
 * sets and the conf.d files load from, or <root>/lib/php/extensions. False
 * when neither is known.
 */
bool pamc_extension_directory(char *out, size_t size)
{
    const char *configured = getenv("PAM_EXTENSION_DIR");
    if (configured != NULL && configured[0] != '\0') {
        return (size_t) snprintf(out, size, "%s", configured) < size;
    }
    const char *root = pamc_install_root();
    return root != NULL && (size_t) snprintf(out, size, "%s/lib/php/extensions", root) < size;
}

/*
 * Shared PHP modules in the install's extension directory: `name`.so, or any
 * module when name is NULL. 1 or 0, and -1 when the directory is unknown
 * (a layout that cannot tell; isolation is then trusted to work).
 */
int pamc_install_modules(const char *name)
{
    char directory[PATH_MAX];
    if (!pamc_extension_directory(directory, sizeof directory)) {
        return -1;
    }
    if (name != NULL) {
        char path[PATH_MAX];
        snprintf(path, sizeof path, "%s/%s.so", directory, name);
        return access(path, R_OK) == 0 ? 1 : 0;
    }
    DIR *modules = opendir(directory);
    if (modules == NULL) {
        return 0;
    }
    int found = 0;
    for (struct dirent *entry; found == 0 && (entry = readdir(modules)) != NULL;) {
        size_t length = strlen(entry->d_name);
        found = length > 3 && strcmp(entry->d_name + length - 3, ".so") == 0;
    }
    closedir(modules);
    return found;
}

#ifdef PAMC_STATIC_PHP
/*
 * GnuTLS is linked in for libldap and librtmp, which both call
 * gnutls_global_init() before using it; its library constructor initializes
 * it again in every process (~0.3 ms of each start). This constructor runs
 * first (priority 101) and asks GnuTLS to skip that implicit init;
 * pamc_restore_environment() drops the variable before anything can start a
 * child, so other programs keep their GnuTLS behaviour.
 */
static bool gnutls_skip_set;

__attribute__((constructor(101))) static void skip_gnutls_implicit_init(void)
{
    if (getenv("GNUTLS_NO_IMPLICIT_INIT") == NULL && setenv("GNUTLS_NO_IMPLICIT_INIT", "1", 0) == 0) {
        gnutls_skip_set = true;
    }
}

void pamc_restore_environment(void)
{
    if (gnutls_skip_set) {
        unsetenv("GNUTLS_NO_IMPLICIT_INIT");
        gnutls_skip_set = false;
    }
}

/* Core comes from the engine itself. Keep in step with the functions and
 * classes c/cli uses (lean tooling commands never run project code);
 * Reflection stays out (only Registry::scan(), a test helper, needs it). */
extern zend_module_entry date_module_entry, pcre_module_entry, hash_module_entry, json_module_entry,
    random_module_entry, spl_module_entry, basic_functions_module, ctype_module_entry,
    filter_module_entry, mbstring_module_entry, pcntl_module_entry, posix_module_entry, sodium_module_entry,
    opcache_module_entry, lexbor_module_entry, uri_module_entry;

int pamc_register_tooling_extensions(void)
{
    static zend_module_entry *const modules[] = {
        &date_module_entry,   &lexbor_module_entry,  &pcre_module_entry,      &opcache_module_entry,
        &hash_module_entry,   &uri_module_entry,     &json_module_entry,      &pcntl_module_entry,
        &random_module_entry, &spl_module_entry,     &basic_functions_module, &sodium_module_entry,
        &ctype_module_entry,  &filter_module_entry,  &mbstring_module_entry,  &posix_module_entry,
    };
    return php_register_extensions(modules, (int) (sizeof modules / sizeof modules[0])) == SUCCESS ? 0 : -1;
}
#else
void pamc_restore_environment(void)
{
}

int pamc_register_tooling_extensions(void)
{
    return 1; /* shared build: every module of libphp, conf.d skipped by runtime.c */
}
#endif
