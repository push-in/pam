/*
 * Who may have written a file or directory that pam reads code or commands
 * from: the Composer preload (runtime.c) and the project lookup of the CLI
 * (cli_native.c, Paths::untrustedBecause() in PHP) stop at what fails here,
 * so nothing another local user planted above the working directory (/tmp,
 * /var/tmp, a shared checkout) runs as us. git's safe.directory, CWE-427.
 */
#ifndef PAMC_OWNER_TRUST_H
#define PAMC_OWNER_TRUST_H

#include <stdbool.h>
#include <stdio.h>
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
