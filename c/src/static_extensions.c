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
 * Loader names (`extension=` / `--php-extension` spelling), in the v2.2.27
 * bundle's conf.d order (c/tools/static-module-order.py). Empty in the shared
 * build, where these really are shared libraries.
 */
#include <stddef.h>
#include <strings.h>

#include "pamc.h"

const char *const pamc_static_extensions[] = {
#ifdef PAMC_STATIC_PHP
    "timezonedb", "bcmath",   "calendar", "ctype",   "curl",       "dom",        "exif",      "ffi",
    "fileinfo",   "ftp",      "gd",       "gettext", "iconv",      "intl",       "mbstring",  "mysqlnd",
    "mysqli",     "pdo",      "pdo_mysql", "pdo_pgsql", "pdo_sqlite", "pgsql",   "phar",      "posix",
    "shmop",      "simplexml", "soap",    "sockets", "sqlite3",    "sysvmsg",    "sysvsem",   "sysvshm",
    "tokenizer",  "xml",      "xmlreader", "xmlwriter", "xsl",      "zip",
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
