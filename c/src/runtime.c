/*
 * PHP lifecycle for the C core.
 *
 * Differences from the Rust launcher, all for startup time:
 *  - no shell launcher: the install layout (PHPRC, scan dir, extension dir)
 *    is derived here from /proc/self/exe;
 *  - the PAM runtime prelude is `require`d from share/pam/runtime instead of
 *    eval'd from strings, so OPcache (and its file cache) keeps the compiled
 *    opcodes between runs.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <strings.h>
#include <sys/stat.h>
#include <time.h>
#include <unistd.h>

#include "pamc.h"
#include "hooks.h"
#include "owner_trust.h"

void pam_php_shutdown(void);
int pam_php_restart(void);

static char **native_argv;
/* where Composer autoload is looked up from: the script, or for -r "<cwd>/Command line code" */
static char composer_search[PATH_MAX + 32];
static bool started;
static bool loaded;
static bool load_composer;

/* Order matters: later files use classes of earlier ones (same as src/php.rs). */
static const char *const runtime_files[] = {
    "async.php", "io.php", "streams.php", "http_client.php", "redis.php", "tasks.php",
    "database.php", "ws.php", "observability.php", "scope.php", "native.php", "shared.php",
    "diagnostics.php", "bootstrap.php", "laravel.php", NULL,
};


static bool is_file(const char *path)
{
    struct stat info;
    return stat(path, &info) == 0 && S_ISREG(info.st_mode);
}

static void set_default_env(const char *name, const char *value)
{
    const char *current = getenv(name);
    if (current == NULL || current[0] == '\0') {
        setenv(name, value, 1);
    }
}

static void make_directories(char *path)
{
    for (char *p = path + 1; *p != '\0'; p++) {
        if (*p == '/') {
            *p = '\0';
            mkdir(path, 0700);
            *p = '/';
        }
    }
    mkdir(path, 0700);
}

/*
 * PHP loads file-cache opcodes without checking who wrote them, so whoever can
 * write the cache directory, or rename one of its parents, picks the code the
 * next run executes. A parent directory must belong to us or to root and be
 * writable by nobody else, unless it is sticky (/tmp): there nobody else can
 * rename our entries.
 */
static bool safe_parent(const char *path)
{
    struct stat info;
    if (lstat(path, &info) != 0 || !S_ISDIR(info.st_mode)) {
        return false;
    }
    if (info.st_uid != geteuid() && info.st_uid != 0) {
        return false;
    }
    return (info.st_mode & (S_IWGRP | S_IWOTH)) == 0 || (info.st_mode & S_ISVTX) != 0;
}

/* safe_parent() for every directory of the canonical `path` from offset
 * `from` on, `path` itself included ("/" when `from` is 0). */
static bool safe_parents(char *path, size_t from)
{
    size_t length = strlen(path);
    for (size_t i = from; i <= length; i++) {
        if (path[i] != '/' && path[i] != '\0') {
            continue;
        }
        if (i == 0) {
            if (!safe_parent("/")) {
                return false;
            }
            continue;
        }
        if (path[i - 1] == '/') {
            continue;
        }
        char saved = path[i];
        path[i] = '\0';
        bool safe = safe_parent(path);
        path[i] = saved;
        if (!safe) {
            return false;
        }
    }
    return true;
}

/*
 * The cache directory is used only when it is a real directory (not a
 * symlink) of ours that nobody else can write, inside `base` ($XDG_CACHE_HOME
 * or $HOME), every directory from `base` down passes safe_parent(), and we can
 * write it (a read-only HOME, `docker run --read-only`, systemd ProtectHome).
 * As root the whole path counts, from "/": `sudo -E pam` with a user's HOME
 * finds that user's directories and runs without the cache. `resolved`
 * receives the canonical path handed to PHP.
 */
static bool trusted_cache_directory(const char *base, const char *directory, char resolved[PATH_MAX])
{
    struct stat info;
    char base_path[PATH_MAX];
    if (lstat(directory, &info) != 0 || !S_ISDIR(info.st_mode) || realpath(base, base_path) == NULL ||
        realpath(directory, resolved) == NULL) {
        return false;
    }
    size_t base_length = strcmp(base_path, "/") == 0 ? 0 : strlen(base_path);
    char *name = strrchr(resolved, '/');
    if (strncmp(resolved, base_path, base_length) != 0 || resolved[base_length] != '/' || name == resolved + base_length) {
        return false;
    }
    *name = '\0';
    bool parents = safe_parents(resolved, geteuid() == 0 ? 0 : base_length);
    *name = '/';
    if (!parents || lstat(resolved, &info) != 0 || !S_ISDIR(info.st_mode) || info.st_uid != geteuid() ||
        (info.st_mode & (S_IWGRP | S_IWOTH)) != 0) {
        return false;
    }
    return faccessat(AT_FDCWD, resolved, W_OK | X_OK, AT_EACCESS) == 0;
}

/*
 * OPcache file cache for one-shot runs: the runtime prelude and the app are
 * compiled once and later runs load the opcodes from disk. Entries go first
 * in PAM_INI_ENTRIES so the user's -d flags still win.
 * PAM_OPCACHE_FILE_CACHE=0 disables it, and so does a cache directory that
 * trusted_cache_directory() refuses: the run goes on without it, silently
 * (`pam -r` feeds scripts and health checks).
 *
 * Only the lean tooling engine, which runs nothing but c/cli, skips the SHM
 * segment (opcache.file_cache_only=1, ~1.5 ms less per start). Project code
 * keeps it: file-cache-only scripts live in request memory, compiled twice
 * over on a cold cache, so a large app (PHPStan analysing a package) hit
 * memory_limit where the Rust pam (no OPcache in the CLI) did not. With the
 * SHM segment, compiled code stays out of memory_limit, and tools that tune
 * OPcache themselves (PHPStan's restart) still see a setup they can tune.
 */
/* PAM_INI_ENTRIES as the user set it (-d flags): restored after PHP read it,
 * so child processes never inherit the core's own OPcache settings. */
static char *user_ini_entries;
static bool user_ini_entries_set;

static void prepare_opcache(bool file_cache_only)
{
    const char *original = getenv("PAM_INI_ENTRIES");
    user_ini_entries_set = original != NULL;
    free(user_ini_entries);
    user_ini_entries = original != NULL ? strdup(original) : NULL;
    const char *disabled = getenv("PAM_OPCACHE_FILE_CACHE");
    if (disabled != NULL && strcmp(disabled, "0") == 0) {
        return;
    }
    char directory[PATH_MAX];
    const char *base = getenv("XDG_CACHE_HOME");
    const char *cache = "/pam";
    if (base == NULL || base[0] != '/') {
        base = getenv("HOME");
        cache = "/.cache/pam";
    }
    if (base == NULL || base[0] != '/' ||
        snprintf(directory, sizeof directory, "%s%s/opcache-%s", base, cache, PAMC_VERSION) >= (int) sizeof directory) {
        return;
    }
    /* root creates nothing under a directory another user could swap */
    char base_path[PATH_MAX];
    if (geteuid() == 0 && (realpath(base, base_path) == NULL || !safe_parents(base_path, 0))) {
        return;
    }
    make_directories(directory);
    char resolved[PATH_MAX];
    if (!trusted_cache_directory(base, directory, resolved)) {
        return;
    }
    const char *current = getenv("PAM_INI_ENTRIES");
    size_t length = strlen(resolved) + (current == NULL ? 0 : strlen(current)) + 192;
    char *entries = malloc(length);
    if (entries == NULL) {
        return;
    }
    /* the lean tooling engine runs only c/cli: no PCRE JIT (its first compile
     * costs ~0.3 ms, more than the CLI's regexes ever save) and no checksum of
     * the cached opcodes on every load (~0.1 ms; PHP writes them with O_EXCL
     * under an exclusive lock and rejects short files). Project code records
     * its compile-time diagnostics (deprecations, warnings) with the opcodes,
     * so a script loaded from the file cache reports them on every run, as a
     * fresh compile does (the Rust pam had no file cache). */
    snprintf(entries, length, "opcache.enable_cli=1\nopcache.file_cache=%s\nopcache.file_cache_only=%d\n%s%s", resolved,
             file_cache_only ? 1 : 0,
             file_cache_only ? "pcre.jit=0\nopcache.file_cache_consistency_checks=0\n" : "opcache.record_warnings=1\n",
             current == NULL ? "" : current);
    setenv("PAM_INI_ENTRIES", entries, 1);
    free(entries);
}

/*
 * Lean tooling PHP in the shared build: no conf.d scan (one dlopen per
 * extension), only the shared extensions c/cli needs; the rest it uses is
 * built into libphp. Static builds register their lean module list instead
 * (static_extensions.c). PHP_INI_SCAN_DIR is restored once PHP has read it,
 * so the processes the tooling starts load every extension.
 */
static char *lean_scan_dir;
static bool lean_scan_dir_set;

static void prepare_lean_tooling(void)
{
    static const char *const extensions[] = { "ctype", "mbstring", "posix", NULL };
    const char *scan_dir = getenv("PHP_INI_SCAN_DIR");
    free(lean_scan_dir);
    lean_scan_dir = scan_dir != NULL ? strdup(scan_dir) : NULL;
    lean_scan_dir_set = true;
    setenv("PHP_INI_SCAN_DIR", "", 1);
    const char *directory = getenv("PAM_EXTENSION_DIR");
    const char *current = getenv("PAM_INI_ENTRIES");
    size_t length = (current == NULL ? 0 : strlen(current)) + 1;
    char *entries = malloc(length + 3 * (PATH_MAX + 32));
    if (directory == NULL || entries == NULL) {
        free(entries);
        return;
    }
    size_t used = (size_t) snprintf(entries, length + 1, "%s", current == NULL ? "" : current);
    for (size_t i = 0; extensions[i] != NULL; i++) {
        char path[PATH_MAX];
        snprintf(path, sizeof path, "%s/%s.so", directory, extensions[i]);
        if (is_file(path)) {
            used += (size_t) snprintf(entries + used, PATH_MAX + 32, "\nextension=%s\n", path);
        }
    }
    setenv("PAM_INI_ENTRIES", entries, 1);
    free(entries);
}

static void restore_lean_tooling(void)
{
    if (!lean_scan_dir_set) {
        return;
    }
    if (lean_scan_dir != NULL) {
        setenv("PHP_INI_SCAN_DIR", lean_scan_dir, 1);
    } else {
        unsetenv("PHP_INI_SCAN_DIR");
    }
    free(lean_scan_dir);
    lean_scan_dir = NULL;
    lean_scan_dir_set = false;
}

/* <root>/bin first on PATH, as bin/pam-run did: `php` there is pam, so Composer
 * scripts and tools that run `php` stay on this runtime. */
static void prepend_path(const char *root)
{
    char directory[PATH_MAX];
    snprintf(directory, sizeof directory, "%s/bin", root);
    const char *current = getenv("PATH");
    size_t length = strlen(directory);
    if (current != NULL && strncmp(current, directory, length) == 0 && (current[length] == ':' || current[length] == '\0')) {
        return;
    }
    if (current == NULL || current[0] == '\0') {
        setenv("PATH", directory, 1);
        return;
    }
    size_t size = length + strlen(current) + 2;
    char *path = malloc(size);
    if (path == NULL) {
        return;
    }
    snprintf(path, size, "%s:%s", directory, current);
    setenv("PATH", path, 1);
    free(path);
}

/* The variables bin/pam-run exported for the Rust binary. */
static void prepare_environment(bool shared_opcache)
{
    if (!shared_opcache) {
        prepare_opcache(pamc_tooling_lean);
    }
    const char *root = pamc_install_root();
    if (root == NULL) {
        return;
    }
    char path[PATH_MAX];
    prepend_path(root);
    snprintf(path, sizeof path, "%s/share/pam", root);
    set_default_env("PAM_HOME", path);
    snprintf(path, sizeof path, "%s/lib/php/extensions", root);
    set_default_env("PAM_EXTENSION_DIR", path);
    /* An install with every extension built in (the static Linux x86_64
     * build) ships no module, and the extension_dir PHP was built with is
     * the distro's /usr/lib/php/<api>: `extension=NAME` would load a module
     * built for another PHP. The default stays inside the install; php.ini
     * and -d can still set one. The shared bundle's modules are that distro
     * build's, so its extension_dir is unchanged. */
    if (pamc_install_modules(NULL) == 0 && pamc_extension_directory(path, sizeof path)) {
        pam_php_set_default_extension_dir(path);
    }
    const char *ignore = getenv("PAM_INI_IGNORE");
    if (ignore == NULL || strcmp(ignore, "1") != 0) {
        snprintf(path, sizeof path, "%s/etc/php.ini", root);
        if (getenv("PHPRC") == NULL && is_file(path)) {
            setenv("PHPRC", path, 1);
        }
        if (getenv("PHP_INI_SCAN_DIR") == NULL) {
            snprintf(path, sizeof path, "%s/etc/conf.d", root);
            setenv("PHP_INI_SCAN_DIR", path, 1);
        }
    }
    if (pamc_tooling_lean && pamc_static_extensions[0] == NULL) {
        prepare_lean_tooling();
    }
}

/*
 * Why pamc_trusted_by_owner() refused `path`, on stderr. The script then runs
 * without the preload, as with `php`, and one that counts on it (the pam init
 * templates do) would otherwise fail later with a class not found.
 */
static void report_untrusted(const char *project, const char *path, const struct stat *info)
{
    char reason[96];
    pamc_untrusted_reason(info, reason, sizeof reason);
    char line[2 * PATH_MAX + 256];
    int length = snprintf(line, sizeof line,
                          "pam: not preloading the Composer autoload of %s: %s %s (require vendor/autoload.php in the "
                          "script; or fix the owner or permissions, or add it to PAM_TRUSTED_DIRS)\n",
                          project[0] == '\0' ? "/" : project, path[0] == '\0' ? "/" : path, reason);
    if (length > 0) {
        /* one write: workers starting together do not interleave their lines */
        ssize_t written = write(STDERR_FILENO, line, (size_t) length < sizeof line ? (size_t) length : sizeof line - 1);
        (void) written;
    }
}

/*
 * The walk stopped at `directory`: say so if it, or a directory above it,
 * holds a composer.json, which is only looked at, never read.
 */
static void report_stopped_walk(const char *directory, const struct stat *info)
{
    char project[PATH_MAX];
    snprintf(project, sizeof project, "%s", directory);
    for (;;) {
        char manifest[PATH_MAX];
        snprintf(manifest, sizeof manifest, "%s/composer.json", project);
        if (is_file(manifest)) {
            report_untrusted(project, directory, info);
            return;
        }
        char *slash = strrchr(project, '/');
        if (slash == NULL || project[0] == '\0') {
            return;
        }
        *slash = '\0';
    }
}

/*
 * A directory of the upward composer.json lookup, opened only to stat it and
 * to look into it: like stat(), it needs search permission on the path, not
 * read permission on the directory.
 */
#if defined(O_PATH)
#define PAMC_DIRECTORY_LOOKUP (O_PATH | O_DIRECTORY | O_CLOEXEC)
#elif defined(O_SEARCH)
#define PAMC_DIRECTORY_LOOKUP (O_SEARCH | O_DIRECTORY | O_CLOEXEC)
#else
#define PAMC_DIRECTORY_LOOKUP (O_RDONLY | O_DIRECTORY | O_CLOEXEC)
#endif

/*
 * The autoload file and every directory above it pass pamc_trusted_path(),
 * followed through symlinks, up to the first one that holds the project
 * `directory` as well: whoever can rename that one or its parents swaps the
 * script too.
 */
static bool trusted_autoload(const char *directory, const char *autoload, bool report)
{
    struct stat info;
    char project[PATH_MAX];
    char resolved[PATH_MAX];
    if (realpath(directory[0] == '\0' ? "/" : directory, project) == NULL || realpath(autoload, resolved) == NULL ||
        stat(resolved, &info) != 0 || !S_ISREG(info.st_mode)) {
        return false;
    }
    if (!pamc_trusted_path(resolved, &info, true)) {
        if (report) {
            report_untrusted(directory, resolved, &info);
        }
        return false;
    }
    size_t project_length = strlen(project);
    for (char *slash = strrchr(resolved, '/'); slash != NULL; slash = strrchr(resolved, '/')) {
        *(slash == resolved ? slash + 1 : slash) = '\0';
        size_t length = strlen(resolved);
        if (strncmp(project, resolved, length) == 0 &&
            (length == project_length || project[length] == '/' || length == 1)) {
            return true;
        }
        if (stat(resolved, &info) != 0) {
            return false;
        }
        if (!pamc_trusted_path(resolved, &info, false)) {
            if (report) {
                report_untrusted(directory, resolved, &info);
            }
            return false;
        }
    }
    return false;
}

/*
 * Nearest composer.json above the script whose vendor/autoload.php exists.
 * The walk stops at the first directory someone else could have written
 * (pamc_trusted_path(), owner_trust.h): a script under /tmp, /var/tmp, /dev/shm or a shared
 * checkout never runs an autoload another user planted above it. An autoload
 * found there but not trusted, or a composer.json not trusted, is not
 * preloaded either; the script still requires its own. `report` says why on
 * stderr; a probe that only looks at the script passes false, so the line is
 * written once, by the preload.
 */
static bool find_composer_autoload(const char *script, char *autoload, size_t size, bool report)
{
    char directory[PATH_MAX];
    struct stat info;
    snprintf(directory, sizeof directory, "%s", script);
    if (stat(directory, &info) != 0 || !S_ISDIR(info.st_mode)) {
        char *slash = strrchr(directory, '/');
        if (slash == NULL) {
            return false;
        }
        *slash = '\0';
    }
    for (;;) {
        /* The composer.json read is the one checked, in the directory checked: the same descriptors */
        int level = openat(AT_FDCWD, directory[0] == '\0' ? "/" : directory, PAMC_DIRECTORY_LOOKUP);
        if (level < 0) {
            return false;
        }
        bool examined = fstat(level, &info) == 0;
        if (!examined || !pamc_trusted_path(directory, &info, true)) {
            if (examined && report) {
                report_stopped_walk(directory, &info);
            }
            close(level);
            return false;
        }
        struct stat manifest_info;
        bool manifest_found = fstatat(level, "composer.json", &manifest_info, 0) == 0 && S_ISREG(manifest_info.st_mode);
        int manifest_descriptor = manifest_found ? openat(level, "composer.json", O_RDONLY | O_CLOEXEC) : -1;
        close(level);
        if (manifest_found) {
            char manifest[PATH_MAX];
            char vendor[PATH_MAX] = "vendor";
            snprintf(manifest, sizeof manifest, "%s/composer.json", directory[0] == '\0' ? "" : directory);
            FILE *file = manifest_descriptor < 0 ? NULL : fdopen(manifest_descriptor, "rb");
            if (file == NULL) {
                if (manifest_descriptor >= 0) {
                    close(manifest_descriptor);
                }
                return false;
            }
            examined = fstat(fileno(file), &info) == 0;
            if (!examined || !pamc_trusted_path(manifest, &info, true)) {
                if (examined && report) {
                    report_untrusted(directory, manifest, &info);
                }
                fclose(file);
                return false;
            }
            char buffer[64 * 1024];
            size_t length = fread(buffer, 1, sizeof buffer, file);
            fclose(file);
            char configured[PATH_MAX];
            if (pamc_json_string(buffer, length, "vendor-dir", configured, sizeof configured)) {
                snprintf(vendor, sizeof vendor, "%s", configured);
            }
            if (vendor[0] == '/') {
                snprintf(autoload, size, "%s/autoload.php", vendor);
            } else {
                snprintf(autoload, size, "%s/%s/autoload.php", directory, vendor);
            }
            if (is_file(autoload)) {
                return trusted_autoload(directory, autoload, report);
            }
        }
        char *slash = strrchr(directory, '/');
        if (slash == NULL || slash == directory) {
            return false;
        }
        *slash = '\0';
    }
}

bool pamc_project_has_autoload_runtime(const char *script)
{
    char autoload[PATH_MAX];
    if (script == NULL || !find_composer_autoload(script, autoload, sizeof autoload, false)) {
        return false;
    }
    char runtime[PATH_MAX];
    size_t directory = strlen(autoload) - strlen("autoload.php");
    return (size_t) snprintf(runtime, sizeof runtime, "%.*s%s", (int) directory, autoload, "autoload_runtime.php")
               < sizeof runtime
           && is_file(runtime);
}

bool pamc_script_uses_autoload_runtime(const char *script)
{
    if (!pamc_project_has_autoload_runtime(script)) {
        return false;
    }
    /* openat() like the composer.json lookup above: CodeQL reads open() of a
     * path from argv as path injection, and the script is the one the user
     * runs */
    int fd = openat(AT_FDCWD, script, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        return false;
    }
    char head[8192];
    size_t used = 0;
    while (used < sizeof head) {
        ssize_t got = read(fd, head + used, sizeof head - used);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got <= 0) {
            break;
        }
        used += (size_t) got;
    }
    close(fd);
    return memmem(head, used, "autoload_runtime.php", strlen("autoload_runtime.php")) != NULL;
}

/* A phar: the .phar extension, or the stub token ext/phar itself looks for
 * (phar_open_from_fp), so an extensionless phar (`composer`, a Box-built
 * tool) counts too. */
static bool is_phar(const char *path)
{
    const char *base = strrchr(path, '/');
    base = base == NULL ? path : base + 1;
    size_t name_length = strlen(base);
    if (name_length > 5 && strcasecmp(base + name_length - 5, ".phar") == 0) {
        return true;
    }
    int fd = open(path, O_RDONLY | O_CLOEXEC);
    if (fd < 0) {
        return false;
    }
    static const char token[] = "__HALT_COMPILER();";
    const size_t token_length = sizeof token - 1;
    char buffer[64 * 1024];
    size_t kept = 0;
    bool found = false;
    for (;;) {
        /* kept <= token_length - 1, so this fixed length always fits; a
         * length of `sizeof buffer - kept` trips GCC 13's fortified read()
         * check (-Wstringop-overflow) on a path it cannot rule out */
        ssize_t got = read(fd, buffer + kept, sizeof buffer - (token_length - 1));
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got <= 0) {
            break;
        }
        size_t used = kept + (size_t) got;
        if (memmem(buffer, used, token, token_length) != NULL) {
            found = true;
            break;
        }
        /* keep a token's worth minus one byte: a token split across reads */
        kept = used < token_length - 1 ? used : token_length - 1;
        memmove(buffer, buffer + used - kept, kept);
    }
    close(fd);
    return found;
}

bool pamc_runtime_script_is_tool(const char *script)
{
    char autoload[PATH_MAX];
    /* silent: the preload itself says why it refused an autoload, once */
    if (script == NULL || !find_composer_autoload(script, autoload, sizeof autoload, false)) {
        return false; /* nothing would be preloaded */
    }
    char *slash = strrchr(autoload, '/');
    if (slash == NULL) {
        return false;
    }
    *slash = '\0';
    char vendor[PATH_MAX];
    char real[PATH_MAX];
    if (realpath(autoload, vendor) != NULL && realpath(script, real) != NULL) {
        size_t length = strlen(vendor);
        if (strncmp(real, vendor, length) == 0 && real[length] == '/') {
            return true;
        }
    }
    return is_phar(script);
}

/* `require` of a file through the engine, so OPcache can cache it. */
static int require_file(const char *path, const char *label)
{
    char source[PATH_MAX + 64];
    size_t length = 0;
    source[length++] = ' ';
    length += (size_t) snprintf(source + length, sizeof source - length, "require '");
    for (const char *p = path; *p != '\0' && length + 4 < sizeof source; p++) {
        if (*p == '\'' || *p == '\\') {
            source[length++] = '\\';
        }
        source[length++] = *p;
    }
    length += (size_t) snprintf(source + length, sizeof source - length, "';");
    return pam_php_eval(source, length, label);
}

int pamc_runtime_start_engine(const pamc_runtime_options *options)
{
    if (started) {
        return PAMC_EX_SOFTWARE;
    }
    if (pam_native_abi_version() != PAM_NATIVE_ABI_VERSION) {
        return PAMC_EX_SOFTWARE;
    }
    prepare_environment(options->shared_opcache);

    char executable[PATH_MAX];
    ssize_t length = readlink("/proc/self/exe", executable, sizeof executable - 1);
    if (length <= 0) {
        return PAMC_EX_SOFTWARE;
    }
    executable[length] = '\0';
    /* PHP_BINARY is bin/pam, also behind the static bundle's small front */
    static const char engine_suffix[] = "/libexec/pam-engine";
    size_t suffix_length = sizeof engine_suffix - 1;
    if ((size_t) length > suffix_length && strcmp(executable + length - suffix_length, engine_suffix) == 0) {
        snprintf(executable + length - suffix_length, sizeof executable - ((size_t) length - suffix_length), "/bin/pam");
        if (access(executable, X_OK) != 0) {
            snprintf(executable + length - suffix_length, sizeof executable - ((size_t) length - suffix_length), "%s",
                     engine_suffix);
        }
    }

    int argc = options->argument_count + 2;
    native_argv = calloc((size_t) argc + 1, sizeof(char *));
    if (native_argv == NULL) {
        return PAMC_EX_SOFTWARE;
    }
    native_argv[0] = strdup(executable);
    native_argv[1] = strdup(options->argv0 != NULL ? options->argv0 : options->script);
    snprintf(composer_search, sizeof composer_search, "%s", options->script);
    for (int i = 0; i < options->argument_count; i++) {
        native_argv[i + 2] = options->arguments[i];
    }

    pamc_hook_before_php_init();
    int status = pam_php_init(argc, native_argv);
    /* PHP copied the ini entries: children see only the user's -d flags */
    if (user_ini_entries_set && user_ini_entries != NULL) {
        setenv("PAM_INI_ENTRIES", user_ini_entries, 1);
    } else {
        unsetenv("PAM_INI_ENTRIES");
    }
    restore_lean_tooling();
    if (status != 0) {
        pam_php_shutdown();
        return status;
    }
    started = true;
    load_composer = options->preload_composer;
    return 0;
}

uint64_t pamc_runtime_composer_ready_ms;

static int load_runtime(void);

int pamc_runtime_load(void)
{
    if (!started || loaded) {
        return PAMC_EX_SOFTWARE;
    }
    loaded = true;
    /* What runs from here on is the application's, Composer's autoload
     * "files" included: a cluster or the post-boot zygote closes before
     * forking the sockets and pipes it opens (pamc_fork_disconnect_sockets). */
    pamc_fork_snapshot_boot();
    return load_runtime();
}

/*
 * A new PHP request for the same worker (pam_php_restart()), with Composer's
 * autoload and the runtime loaded again; the caller runs the entrypoint. The
 * boot snapshot of pamc_runtime_load() is not taken again: it is the boot's,
 * and the worker's listener and connections are open now.
 */
int pamc_runtime_reload(void)
{
    if (!started || !loaded) {
        return PAMC_EX_SOFTWARE;
    }
    int status = pam_php_restart();
    if (status != 0) {
        return status;
    }
    return load_runtime();
}

static int load_runtime(void)
{
    int status;
    if (load_composer) {
        char autoload[PATH_MAX];
        if (find_composer_autoload(composer_search, autoload, sizeof autoload, true)) {
            status = require_file(autoload, "Composer autoload");
            if (status != 0) {
                fprintf(stderr, "pam: Composer autoload failed with status %d: %s\n", status, autoload);
                return status;
            }
        }
    }
    struct timespec composer_ready;
    clock_gettime(CLOCK_REALTIME, &composer_ready);
    pamc_runtime_composer_ready_ms = (uint64_t) composer_ready.tv_sec * 1000u + (uint64_t) composer_ready.tv_nsec / 1000000u;

    const char *runtime_directory = getenv("PAM_RUNTIME_DIR");
    char directory[PATH_MAX];
    if (runtime_directory == NULL || runtime_directory[0] == '\0') {
        const char *root = pamc_install_root();
        snprintf(directory, sizeof directory, "%s/share/pam/runtime", root == NULL ? "." : root);
        runtime_directory = directory;
    }
    for (size_t i = 0; runtime_files[i] != NULL; i++) {
        char path[PATH_MAX];
        snprintf(path, sizeof path, "%s/%s", runtime_directory, runtime_files[i]);
        status = require_file(path, "Pam runtime bootstrap");
        if (status != 0) {
            fprintf(stderr, "pam: runtime bootstrap %s failed with status %d\n", runtime_files[i], status);
            return status;
        }
        pam_php_forget_included_file(path); /* runtime, not application code (src/php.rs eval'd it) */
    }
    return 0;
}

int pamc_runtime_start(const pamc_runtime_options *options)
{
    int status = pamc_runtime_start_engine(options);
    return status != 0 ? status : pamc_runtime_load();
}

static int normalize_status(int status)
{
    return status >= 0 && status <= 255 ? status : PAMC_EX_SOFTWARE;
}

int pamc_runtime_execute(const char *script)
{
    return normalize_status(pam_php_execute_file(script, 1));
}

int pamc_runtime_eval(const char *code, size_t length)
{
    return normalize_status(pam_php_eval(code, length, "Command line code"));
}

int pamc_runtime_eval_main(const char *code, size_t length)
{
    return normalize_status(pam_php_eval_main(code, length, "Command line code"));
}

char *pamc_runtime_server_config(size_t *length)
{
    char *output = NULL;
    size_t output_length = 0;
    if (pam_php_server_config(&output, &output_length) != 0 || output == NULL) {
        return NULL;
    }
    if (output_length == 4 && memcmp(output, "null", 4) == 0) {
        pam_php_string_free(output);
        return NULL;
    }
    *length = output_length;
    return output;
}

void php_request_shutdown(void *dummy);

void pamc_runtime_finish(void)
{
#if defined(__SANITIZE_ADDRESS__)
    pamc_runtime_stop(); /* full teardown, so LeakSanitizer sees what is really lost */
#else
    if (started) {
        php_request_shutdown(NULL);
        started = false;
        loaded = false;
    }
#endif
}

void pamc_runtime_stop(void)
{
    if (started) {
        pam_php_shutdown();
        started = false;
        loaded = false;
    }
}
