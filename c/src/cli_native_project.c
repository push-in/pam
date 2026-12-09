/*
 * Native `pam info`, `pam clean --dry-run`, `pam commands`, `pam packages`
 * (Command/Info.php, Clean.php, Commands.php, Packages.php, Artifacts.php).
 */
#define _GNU_SOURCE
#include <dirent.h>
#include <errno.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>

#include "cli_native.h"
#include "cli_native_data.h"

#define MAX_ENTRIES 100000
#define DEFAULT_DEV_BUDGET_BYTES (8LL * 1024 * 1024 * 1024)

/* Artifacts::measure: 1 complete, 0 stopped early, CN_FALLBACK on errors. */
static int measure(const char *root, long long *bytes, long long *files)
{
    DIR *directory = opendir(root);
    if (directory == NULL) {
        return CN_FALLBACK;
    }
    int status = 1;
    struct dirent *entry;
    while ((entry = readdir(directory)) != NULL) {
        if (strcmp(entry->d_name, ".") == 0 || strcmp(entry->d_name, "..") == 0) {
            continue;
        }
        if (*files >= MAX_ENTRIES) {
            status = 0;
            break;
        }
        char path[4096];
        if ((size_t) snprintf(path, sizeof path, "%s/%s", root, entry->d_name) >= sizeof path) {
            status = CN_FALLBACK;
            break;
        }
        struct stat info;
        if (lstat(path, &info) != 0) {
            status = CN_FALLBACK;
            break;
        }
        if (S_ISDIR(info.st_mode)) {
            int nested = measure(path, bytes, files);
            if (nested != 1) {
                status = nested;
                break;
            }
        } else if (S_ISREG(info.st_mode)) {
            (*files)++;
            *bytes += (long long) info.st_size;
        } else {
            status = 0;
            break;
        }
    }
    closedir(directory);
    return status;
}

static const cnd_artifact *cleanup_target_list(int kind, bool all)
{
    if (kind == 6) {
        return all ? cnd_artifacts_product_all : cnd_artifacts_product_dev;
    }
    return all ? cnd_artifacts_all : cnd_artifacts_dev;
}

/* Artifacts::cleanupTargets: the kind's list, then the workspace tooling. */
typedef struct { const char *path; int kind; } target;

static int cleanup_targets(int kind, bool all, target *targets)
{
    int count = 0;
    for (const cnd_artifact *a = cleanup_target_list(kind, all); a->path != NULL; a++) {
        targets[count++] = (target) {a->path, a->kind};
    }
    for (const cnd_artifact *a = cnd_artifacts_workspace_tooling; a->path != NULL; a++) {
        targets[count++] = (target) {a->path, a->kind};
    }
    return count;
}

/* Artifacts::isDirect: 1, 0 or CN_FALLBACK (PHP fails). */
static int is_direct(const char *root, const char *path)
{
    char resolved[4096];
    if (!cn_plain_path(path) || !cn_realpath(path, resolved)) {
        return CN_FALLBACK;
    }
    return cn_starts_with_path(resolved, root) && strcmp(resolved, path) == 0;
}

/* Artifacts::footprint (sorted keys) */
static jn *footprint(const cn_project *project, long long *total_bytes, bool *total_complete)
{
    char root[4096];
    if (!cn_realpath(project->root, root)) {
        return NULL;
    }
    target targets[64];
    int count = cleanup_targets(project->kind, true, targets);
    jn *entries = jn_new(JN_ARRAY);
    long long bytes_sum = 0;
    long long files_sum = 0;
    bool complete = true;
    for (int i = 0; i < count; i++) {
        char path[4096];
        cn_join(path, root, targets[i].path);
        struct stat info;
        bool exists = true;
        long long bytes = 0;
        long long files = 0;
        bool entry_complete = true;
        if (lstat(path, &info) != 0) {
            if (cn_exists(path) || cn_is_link(path)) {
                return NULL;
            }
            exists = false;
        } else {
            int direct = S_ISDIR(info.st_mode) ? is_direct(root, path) : 0;
            if (direct == CN_FALLBACK) {
                return NULL;
            }
            if (!direct) {
                complete = false;
                entry_complete = false;
            } else {
                int measured = measure(path, &bytes, &files);
                if (measured == CN_FALLBACK) {
                    return NULL;
                }
                entry_complete = measured == 1;
                bytes_sum += bytes;
                files_sum += files;
                complete = complete && entry_complete;
            }
        }
        jn *entry = jn_new(JN_OBJECT);
        jn_set(entry, "bytes", jn_int(bytes));
        jn_set(entry, "complete", jn_bool(entry_complete));
        jn_set(entry, "exists", jn_bool(exists));
        jn_set(entry, "files", jn_int(files));
        jn_set(entry, "kindCode", jn_int(targets[i].kind));
        jn_set(entry, "path", jn_str(targets[i].path));
        jn_push(entries, entry);
    }
    jn *result = jn_new(JN_OBJECT);
    jn_set(result, "bytes", jn_int(bytes_sum));
    jn_set(result, "complete", jn_bool(complete));
    jn_set(result, "entries", entries);
    jn_set(result, "files", jn_int(files_sum));
    *total_bytes = bytes_sum;
    *total_complete = complete;
    return result;
}

static const char *const next_laravel[] = {"pam doctor", "pam dev", "pam test", "pam benchmark <url>", NULL};
static const char *const next_product[] = {"pam info", "pam clean --dry-run", "read README.md", NULL};
static const char *const next_default[] = {"pam doctor", "pam dev", "pam test", "pam build", NULL};

static const char *const *next_commands(int kind)
{
    return kind == 3 ? next_laravel : (kind == 6 ? next_product : next_default);
}

static void row(const char *label, const char *value)
{
    cn_puts(&cn_out, "  ");
    cn_paint(&cn_out, label, CN_HEADING, false);
    cn_printf(&cn_out, "  %s\n", value);
}

static void heading_line(const char *text, const char *code)
{
    cn_paint(&cn_out, text, code, false);
    cn_puts(&cn_out, "\n");
}

int cn_cmd_info(char **arguments, int count)
{
    bool json = false;
    if (count >= 1) {
        if (strcmp(arguments[0], "--json") != 0) {
            return cn_fail(CN_E_COMMAND, "unknown info option: %s", arguments[0]);
        }
        json = true;
    }
    if (count > 1) {
        return cn_fail(CN_E_COMMAND, "info accepts only --json");
    }
    cn_project project;
    int found = cn_project_current(&project);
    if (found == CN_FALLBACK) {
        return CN_FALLBACK;
    }
    if (found == 0) {
        return cn_fail(CN_E_COMMAND, "`pam info` must run inside a PAM project");
    }
    char manifest_path[4096];
    cn_join(manifest_path, project.root, "pam.json");
    bool has_manifest = cn_is_file(manifest_path);
    jn *manifest = NULL;
    if (has_manifest) {
        size_t length;
        char *text = cn_read_file(manifest_path, &length, SIZE_MAX / 2);
        if (text == NULL) {
            return CN_FALLBACK;
        }
        manifest = jn_parse(text, length, 512);
        free(text);
        if (manifest == NULL) {
            return CN_FALLBACK;
        }
    }
    jn *name = manifest != NULL ? jn_get(manifest, "name") : NULL;
    jn *version = manifest != NULL ? jn_get(manifest, "version") : NULL;
    jn *native = manifest != NULL ? jn_get(manifest, "native") : NULL;

    /* Artifacts::developmentArtifacts */
    char development_root[4096];
    cn_join(development_root, project.root, ".pam-native");
    long long development_bytes = 0;
    long long development_files = 0;
    bool development_exists = cn_is_dir(development_root);
    bool development_complete = true;
    if (development_exists) {
        int measured = measure(development_root, &development_bytes, &development_files);
        if (measured == CN_FALLBACK) {
            return CN_FALLBACK;
        }
        development_complete = measured == 1;
    }
    long long footprint_bytes;
    bool footprint_complete;
    jn *artifacts = footprint(&project, &footprint_bytes, &footprint_complete);
    if (artifacts == NULL || getenv("PAM_DEV_ARTIFACT_BUDGET_BYTES") != NULL) {
        return CN_FALLBACK;
    }
    long long limit = DEFAULT_DEV_BUDGET_BYTES;
    int state = !footprint_complete ? 3 : (footprint_bytes > limit ? 2 : 1);
    const char *const *next = next_commands(project.kind);

    if (json) {
        jn *document = jn_new(JN_OBJECT);
        jn_set(document, "root", jn_str(project.root));
        jn_set(document, "type", jn_int(project.kind));
        jn_set(document, "typeLabel", jn_str(cn_project_label(project.kind)));
        jn_set(document, "manifest", jn_bool(has_manifest));
        char path[4096];
        cn_join(path, project.root, "composer.json");
        jn_set(document, "composer", jn_bool(cn_is_file(path)));
        cn_join(path, project.root, "pam-native.json");
        jn_set(document, "nativeManifest", jn_bool(cn_is_file(path)));
        jn_set(document, "pamVersion", jn_str(cn_version()));
        jn_set(document, "name", name != NULL ? name : jn_new(JN_NULL));
        jn_set(document, "version", version != NULL ? version : jn_new(JN_NULL));
        jn_set(document, "native", native != NULL ? native : jn_new(JN_NULL));
        jn *development = jn_new(JN_OBJECT);
        jn_set(development, "root", jn_str(development_root));
        jn_set(development, "exists", jn_bool(development_exists));
        jn_set(development, "bytes", jn_int(development_bytes));
        jn_set(development, "files", jn_int(development_files));
        jn_set(development, "complete", jn_bool(development_complete));
        jn_set(document, "developmentArtifacts", development);
        jn_set(document, "artifactFootprint", artifacts);
        jn *budget = jn_new(JN_OBJECT);
        jn_set(budget, "cleanupCommand", jn_str("pam clean --all"));
        jn_set(budget, "limitBytes", jn_int(limit));
        jn_set(budget, "stateCode", jn_int(state));
        jn_set(document, "artifactBudget", budget);
        jn *commands = jn_new(JN_ARRAY);
        for (size_t i = 0; next[i] != NULL; i++) {
            jn_push(commands, jn_str(next[i]));
        }
        jn_set(document, "nextCommands", commands);
        jn_sort(document);
        if (!jn_encode(&cn_out, document, true)) {
            return CN_FALLBACK;
        }
        cn_puts(&cn_out, "\n");
        return 0;
    }
    char size[64];
    char limit_text[64];
    heading_line("PAM / PROJECT", CN_BRAND);
    heading_line(CN_RULE, CN_MUTED);
    cn_puts(&cn_out, "\n");
    row("Type", cn_project_label(project.kind));
    row("Root", project.root);
    row("Manifest", has_manifest ? "pam.json" : "legacy discovery");
    row("PAM", cn_version());
    if (name != NULL && name->type == JN_STRING) {
        row("Name", name->string);
        if (strlen(name->string) != name->length) {
            return CN_FALLBACK;
        }
    }
    if (version != NULL && version->type == JN_STRING) {
        row("Version", version->string);
        if (strlen(version->string) != version->length) {
            return CN_FALLBACK;
        }
    }
    cn_puts(&cn_out, "\n");
    heading_line("DEVELOPMENT", CN_HEADING);
    cn_bytes(size, sizeof size, footprint_bytes);
    char *line = cn_strdup_printf("%s across %lld files%s", size, jn_get(artifacts, "files")->integer, footprint_complete ? "" : " (partial scan)");
    row("Artifacts", line);
    free(line);
    cn_bytes(limit_text, sizeof limit_text, limit);
    line = cn_strdup_printf("%s · state code %d", limit_text, state);
    row("Dev budget", line);
    free(line);
    row("Location", project.root);
    cn_puts(&cn_out, "\n");
    heading_line("NEXT", CN_HEADING);
    for (size_t i = 0; next[i] != NULL; i++) {
        cn_puts(&cn_out, "  ");
        heading_line(next[i], CN_COMMAND);
    }
    return 0;
}

int cn_cmd_clean(char **arguments, int count)
{
    bool all = false;
    bool dry_run = false;
    bool json = false;
    const char *requested = NULL;
    for (int i = 0; i < count; i++) {
        const char *argument = arguments[i];
        if (strcmp(argument, "--all") == 0) {
            all = true;
        } else if (strcmp(argument, "--dry-run") == 0) {
            dry_run = true;
        } else if (strcmp(argument, "--json") == 0) {
            json = true;
        } else if (argument[0] == '-') {
            return cn_fail(CN_E_COMMAND, "unknown clean option: %s", argument);
        } else if (requested == NULL) {
            requested = argument;
        } else {
            return cn_fail(CN_E_COMMAND, "clean accepts at most one project path");
        }
    }
    if (requested == NULL) {
        requested = ".";
    }
    if (!dry_run || !cn_plain_path(requested)) {
        return CN_FALLBACK;
    }
    char resolved[4096];
    if (!cn_realpath(requested, resolved)) {
        return cn_fail(CN_E_SCRIPT_UNAVAILABLE, "cannot open %s: No such file or directory (os error 2)", requested);
    }
    /* Project::discoverCleanable */
    cn_project project;
    int found = cn_project_discover(resolved, &project);
    if (found == CN_FALLBACK) {
        return CN_FALLBACK;
    }
    if (found == 0) {
        char cargo[4096];
        cn_join(cargo, resolved, "Cargo.toml");
        if (cn_is_dir(resolved) && cn_is_file(cargo)) {
            snprintf(project.root, sizeof project.root, "%s", resolved);
            project.kind = 5;
        } else {
            return cn_fail(CN_E_COMMAND, "`pam clean` must target a PAM project or Rust workspace");
        }
    }
    /* Artifacts::clean, dry run */
    char root[4096];
    if (!cn_realpath(project.root, root)) {
        return CN_FALLBACK;
    }
    target targets[64];
    int target_count = cleanup_targets(project.kind, all, targets);
    jn *entries = jn_new(JN_ARRAY);
    long long bytes_sum = 0;
    long long files_sum = 0;
    for (int i = 0; i < target_count; i++) {
        char path[4096];
        cn_join(path, root, targets[i].path);
        struct stat info;
        bool existed = true;
        long long bytes = 0;
        long long files = 0;
        bool complete = true;
        if (lstat(path, &info) != 0) {
            if (cn_exists(path)) {
                return CN_FALLBACK;
            }
            existed = false;
        } else {
            if (!S_ISDIR(info.st_mode) || is_direct(root, path) != 1) {
                return CN_FALLBACK; /* refusals: PHP reports them */
            }
            int measured = measure(path, &bytes, &files);
            if (measured == CN_FALLBACK) {
                return CN_FALLBACK;
            }
            complete = measured == 1;
        }
        bytes_sum += bytes;
        files_sum += files;
        jn *entry = jn_new(JN_OBJECT);
        jn_set(entry, "path", jn_str(targets[i].path));
        jn_set(entry, "kindCode", jn_int(targets[i].kind));
        jn_set(entry, "existed", jn_bool(existed));
        jn_set(entry, "bytes", jn_int(bytes));
        jn_set(entry, "files", jn_int(files));
        jn_set(entry, "complete", jn_bool(complete));
        jn_set(entry, "removed", jn_bool(false));
        jn_push(entries, entry);
    }
    if (json) {
        jn *document = jn_new(JN_OBJECT);
        jn_set(document, "schemaVersion", jn_int(1));
        jn_set(document, "resultCode", jn_int(1));
        jn_set(document, "operationCode", jn_int(1));
        jn_set(document, "projectTypeCode", jn_int(project.kind));
        jn_set(document, "root", jn_str(root));
        jn_set(document, "bytes", jn_int(bytes_sum));
        jn_set(document, "files", jn_int(files_sum));
        jn_set(document, "entries", entries);
        if (!jn_encode(&cn_out, document, true)) {
            return CN_FALLBACK;
        }
        cn_puts(&cn_out, "\n");
        return 0;
    }
    char size[64];
    heading_line("PAM / CLEAN", CN_BRAND);
    cn_paint(&cn_out, CN_RULE, CN_MUTED, false);
    cn_puts(&cn_out, "\n\n");
    row("Project", root);
    cn_bytes(size, sizeof size, bytes_sum);
    cn_puts(&cn_out, "  ");
    cn_paint(&cn_out, "Reclaimable", CN_HEADING, false);
    cn_printf(&cn_out, "  %s across %lld files\n", size, files_sum);
    for (size_t i = 0; i < entries->length; i++) {
        jn *entry = entries->items[i];
        if (jn_get(entry, "existed")->type == JN_TRUE) {
            cn_bytes(size, sizeof size, jn_get(entry, "bytes")->integer);
            cn_printf(&cn_out, "  ·  %s (%s)\n", jn_get(entry, "path")->string, size);
        }
    }
    cn_printf(&cn_out, "\n  Preview only. Run `pam clean%s` to remove these artifacts.\n", all ? " --all" : "");
    return 0;
}

int cn_cmd_commands(char **arguments, int count)
{
    bool json = false;
    bool names = false;
    if (count >= 1) {
        if (strcmp(arguments[0], "--json") == 0) {
            json = true;
        } else if (strcmp(arguments[0], "--names") == 0) {
            names = true;
        } else {
            return cn_fail(CN_E_COMMAND, "unknown commands option: %s", arguments[0]);
        }
    }
    if (count > 1) {
        return cn_fail(CN_E_COMMAND, "commands accepts only --json or --names");
    }
    cn_project project;
    int found = cn_project_current(&project);
    if (found == CN_FALLBACK) {
        return CN_FALLBACK;
    }
    if (found == 0) {
        return cn_fail(CN_E_COMMAND, "`pam commands` must run inside a PAM project");
    }
    cn_command *commands = NULL;
    int total = cn_registered_commands(&project, &commands);
    if (total == CN_FALLBACK) {
        return CN_FALLBACK;
    }
    for (int i = 0; i < total; i++) {
        if (!cn_utf8_valid(commands[i].description, strlen(commands[i].description))) {
            return CN_FALLBACK;
        }
    }
    if (names) {
        for (int i = 0; i < total; i++) {
            cn_printf(&cn_out, "%s\n", commands[i].name);
        }
    } else if (json) {
        jn *list = jn_new(JN_ARRAY);
        for (int i = 0; i < total; i++) {
            jn *entry = jn_new(JN_OBJECT);
            jn_set(entry, "description", jn_str(commands[i].description));
            jn_set(entry, "name", jn_str(commands[i].name));
            jn_push(list, entry);
        }
        jn *document = jn_new(JN_OBJECT);
        jn_set(document, "commands", list);
        jn_set(document, "schema", jn_int(1));
        if (!jn_encode(&cn_out, document, true)) {
            return CN_FALLBACK;
        }
        cn_puts(&cn_out, "\n");
    } else if (total == 0) {
        cn_puts(&cn_out, "No application or package commands are registered.\n");
    } else {
        for (int i = 0; i < total; i++) {
            cn_printf(&cn_out, "%-28s %s\n", commands[i].name, commands[i].description);
        }
    }
    return 0;
}

static int name_order(const void *a, const void *b)
{
    return strcmp(*(char *const *) a, *(char *const *) b);
}

int cn_cmd_packages(char **arguments, int count)
{
    bool json = false;
    if (count >= 1) {
        if (strcmp(arguments[0], "--json") != 0) {
            return cn_fail(CN_E_COMMAND, "unknown packages option: %s", arguments[0]);
        }
        json = true;
    }
    if (count > 1) {
        return cn_fail(CN_E_COMMAND, "packages accepts only --json");
    }
    cn_project project;
    int found = cn_project_current(&project);
    if (found == CN_FALLBACK) {
        return CN_FALLBACK;
    }
    char **names = NULL;
    size_t total = 0;
    char path[4096];
    if (found == 1) {
        cn_join(path, project.root, "composer.json");
    }
    if (found == 1 && cn_is_file(path)) {
        size_t length;
        char *text = cn_read_file(path, &length, SIZE_MAX / 2);
        if (text == NULL) {
            return CN_FALLBACK;
        }
        jn *manifest = jn_parse(text, length, 512);
        free(text);
        if (manifest == NULL) {
            return CN_FALLBACK;
        }
        static const char *const sections[] = {"require", "require-dev"};
        for (size_t s = 0; s < 2; s++) {
            jn *section = jn_get(manifest, sections[s]);
            if (section == NULL || section->type != JN_OBJECT) {
                continue;
            }
            for (size_t i = 0; i < section->length; i++) {
                bool seen = false;
                for (size_t j = 0; j < total; j++) {
                    if (strcmp(names[j], section->keys[i]) == 0) {
                        seen = true;
                    }
                }
                if (!seen) {
                    names = realloc(names, (total + 1) * sizeof *names);
                    if (names == NULL) {
                        return CN_FALLBACK;
                    }
                    names[total++] = section->keys[i];
                }
            }
        }
        if (total > 1) {
            qsort(names, total, sizeof *names, name_order);
        }
    }
    if (json) {
        jn *list = jn_new(JN_ARRAY);
        for (size_t i = 0; i < total; i++) {
            jn *entry = jn_new(JN_OBJECT);
            jn_set(entry, "composer", jn_str(names[i]));
            jn_set(entry, "installed", jn_bool(true));
            jn_push(list, entry);
        }
        jn *document = jn_new(JN_OBJECT);
        jn_set(document, "packages", list);
        jn_set(document, "schema", jn_int(1));
        if (!jn_encode(&cn_out, document, true)) {
            return CN_FALLBACK;
        }
        cn_puts(&cn_out, "\n");
        return 0;
    }
    if (total == 0) {
        cn_puts(&cn_out, "No direct Composer packages are installed in this project.\n");
    }
    for (size_t i = 0; i < total; i++) {
        cn_printf(&cn_out, "%s\n", names[i]);
    }
    return 0;
}
