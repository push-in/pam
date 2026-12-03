/* Install root of the running binary: <root>/bin/pam, or <root>/libexec/pam-engine
 * behind the small bin/pam of the static bundle (c/mk/front.mk). */
#define _GNU_SOURCE
#include <limits.h>
#include <stdio.h>
#include <string.h>
#include <unistd.h>

#include "pamc.h"

static char install_root[PATH_MAX];

const char *pamc_install_root(void)
{
    if (install_root[0] != '\0') {
        return install_root;
    }
    char executable[PATH_MAX];
    ssize_t length = readlink("/proc/self/exe", executable, sizeof executable - 1);
    if (length <= 0) {
        return NULL;
    }
    executable[length] = '\0';
    /* <root>/<dir>/<file> -> <root> */
    char *slash = strrchr(executable, '/');
    if (slash == NULL) {
        return NULL;
    }
    *slash = '\0';
    slash = strrchr(executable, '/');
    if (slash == NULL) {
        return NULL;
    }
    *slash = '\0';
    snprintf(install_root, sizeof install_root, "%s", executable);
    return install_root;
}
