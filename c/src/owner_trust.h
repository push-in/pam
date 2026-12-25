/*
 * Who may have written a file or directory that pam reads code or commands
 * from: the Composer preload (runtime.c) and the project lookup of the CLI
 * (cli_native.c, Paths::untrustedBecause() in PHP) stop at what fails here,
 * so nothing another local user planted above the working directory (/tmp,
 * /var/tmp, a shared checkout) runs as us. git's safe.directory, CWE-427.
 * PAM_TRUSTED_DIRS, read from the environment of the process only, lets whoever
 * runs pam vouch for directories the rule refuses (ADR 0048).
 */
#ifndef PAMC_OWNER_TRUST_H
#define PAMC_OWNER_TRUST_H

#include <limits.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

/*
 * We or root own it, and nobody outside our group can write it. Group write
 * counts only for our own group, since with the user private groups of Debian
 * and Ubuntu (umask 002) every project directory is group-writable. A sticky
 * directory counts as writable only for a directory a walk looks into
 * (`lookup`), where anyone can create a composer.json and a vendor/ next to
 * ours (/tmp); above a file already found it is enough, since nobody else can
 * rename our entries there.
 */
static inline bool pamc_trusted_by_owner(const struct stat *info, bool lookup)
{
    if (info->st_uid != geteuid() && info->st_uid != 0) {
        return false;
    }
    if (!lookup && S_ISDIR(info->st_mode) && (info->st_mode & S_ISVTX) != 0) {
        return true;
    }
    return (info->st_mode & S_IWOTH) == 0 && ((info->st_mode & S_IWGRP) == 0 || info->st_gid == getegid());
}

/*
 * `path` is, or is below, a directory listed in PAM_TRUSTED_DIRS: absolute
 * paths separated by ':', compared by their physical path (realpath), or `*`
 * for every path, as git's safe.directory=*. Relative, empty and missing
 * entries are ignored. Only the environment counts, never a file of the
 * project, so whoever runs pam decides it: root on a volume of the host user
 * (`docker run -e PAM_TRUSTED_DIRS=/app`), www-data running deploy's checkout.
 * An empty `path` is /.
 */
static inline bool pamc_trusted_dir_listed(const char *path)
{
    const char *list = getenv("PAM_TRUSTED_DIRS");
    if (list == NULL) {
        return false;
    }
    char physical[PATH_MAX];
    bool resolved = false;
    for (const char *entry = list;; entry++) {
        const char *end = strchr(entry, ':');
        size_t length = end == NULL ? strlen(entry) : (size_t) (end - entry);
        if (length == 1 && entry[0] == '*') {
            return true;
        }
        if (length > 0 && entry[0] == '/' && length < PATH_MAX) {
            if (!resolved) {
                if (realpath(path[0] == '\0' ? "/" : path, physical) == NULL) {
                    return false;
                }
                resolved = true;
            }
            char copy[PATH_MAX];
            char listed[PATH_MAX];
            memcpy(copy, entry, length);
            copy[length] = '\0';
            if (realpath(copy, listed) != NULL) {
                size_t prefix = strlen(listed);
                if (strncmp(physical, listed, prefix) == 0 &&
                    (physical[prefix] == '\0' || physical[prefix] == '/' || prefix == 1)) {
                    return true;
                }
            }
        }
        if (end == NULL) {
            return false;
        }
        entry = end;
    }
}

/* pamc_trusted_by_owner() for `info`, the stat of `path`, or `path` listed in PAM_TRUSTED_DIRS. */
static inline bool pamc_trusted_path(const char *path, const struct stat *info, bool lookup)
{
    return pamc_trusted_by_owner(info, lookup) || pamc_trusted_dir_listed(path);
}

/* Why pamc_trusted_by_owner() refused `info`, as the end of a sentence. */
static inline void pamc_untrusted_reason(const struct stat *info, char *reason, size_t size)
{
    if (info->st_uid != geteuid() && info->st_uid != 0) {
        snprintf(reason, size, "is owned by uid %u, not by you or root", (unsigned) info->st_uid);
    } else if ((info->st_mode & S_IWOTH) != 0) {
        snprintf(reason, size, "is writable by other users");
    } else {
        snprintf(reason, size, "is writable by group %u, not yours", (unsigned) info->st_gid);
    }
}

#endif
