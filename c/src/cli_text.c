/*
 * Pure-text tooling commands answered without starting PHP.
 *
 *   pam completion bash|zsh|fish|powershell|pwsh
 *   pam catalog --json | --schema | --compat-schema
 *
 * Their output depends only on c/cli sources, so the build writes it to
 * share/pam/cli-text (c/tools/cli-text.sh) and the schemas are the files in
 * share/pam/cli/schemas. A text older than any source it comes from (c/cli
 * edited without `make`) or a missing one falls back to the PHP command,
 * which also handles every other argument list and its errors.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <stdio.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

#include "pamc.h"

/* Sources of the generated texts, relative to share/pam/cli. */
static const char *const text_sources[] = {
    "src/Catalog.php", "src/Command/Completion.php", "src/Doctor/CatalogDocument.php", "src/Json.php", NULL,
};

static bool newer_or_equal(const struct stat *a, const struct stat *b)
{
    return a->st_mtim.tv_sec > b->st_mtim.tv_sec
        || (a->st_mtim.tv_sec == b->st_mtim.tv_sec && a->st_mtim.tv_nsec >= b->st_mtim.tv_nsec);
}

static bool generated_is_current(const char *root, const char *path)
{
    struct stat text;
    if (stat(path, &text) != 0 || !S_ISREG(text.st_mode)) {
        return false;
    }
    for (size_t i = 0; text_sources[i] != NULL; i++) {
        char source[PATH_MAX];
        struct stat info;
        snprintf(source, sizeof source, "%s/share/pam/cli/%s", root, text_sources[i]);
        if (stat(source, &info) != 0 || !newer_or_equal(&text, &info)) {
            return false;
        }
    }
    return true;
}

/* Copies the file to stdout: 0, or -1 when it cannot be opened (nothing written). */
static int print_file(const char *path)
{
    int fd = open(path, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        return -1;
    }
    char buffer[16384];
    int status = 0;
    for (;;) {
        ssize_t length = read(fd, buffer, sizeof buffer);
        if (length < 0 && errno == EINTR) {
            continue;
        }
        if (length <= 0) {
            status = length < 0 ? 1 : 0;
            break;
        }
        for (ssize_t done = 0; done < length;) {
            ssize_t written = write(STDOUT_FILENO, buffer + done, (size_t) (length - done));
            if (written < 0 && errno == EINTR) {
                continue;
            }
            if (written <= 0) {
                close(fd);
                return 1;
            }
            done += written;
        }
    }
    close(fd);
    return status;
}

int pamc_cli_text(char **arguments, int argument_count)
{
    if (argument_count != 2) {
        return -1;
    }
    const char *command = arguments[0];
    const char *argument = arguments[1];
    const char *text = NULL;
    const char *schema = NULL;
    if (strcmp(command, "completion") == 0) {
        if (strcmp(argument, "bash") == 0) {
            text = "completion-bash";
        } else if (strcmp(argument, "zsh") == 0) {
            text = "completion-zsh";
        } else if (strcmp(argument, "fish") == 0) {
            text = "completion-fish";
        } else if (strcmp(argument, "powershell") == 0 || strcmp(argument, "pwsh") == 0) {
            text = "completion-powershell";
        }
    } else if (strcmp(command, "catalog") == 0) {
        if (strcmp(argument, "--json") == 0) {
            text = "catalog-json";
        } else if (strcmp(argument, "--schema") == 0) {
            schema = "cli-catalog.schema.json";
        } else if (strcmp(argument, "--compat-schema") == 0) {
            schema = "cli-catalog-compatibility.schema.json";
        }
    }
    const char *root = pamc_install_root();
    if (root == NULL || (text == NULL && schema == NULL)) {
        return -1;
    }
    char path[PATH_MAX];
    if (text != NULL) {
        snprintf(path, sizeof path, "%s/share/pam/cli-text/%s", root, text);
        if (!generated_is_current(root, path)) {
            return -1;
        }
    } else {
        snprintf(path, sizeof path, "%s/share/pam/cli/schemas/%s", root, schema);
    }
    return print_file(path);
}
