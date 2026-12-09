/*
 * Native argument handling and pure-data work of `pam doctor`, `support`,
 * `catalog`, `benchmark`, `top`, `dev` and `timeline` (c/cli/src/Command,
 * Doctor/Contract.php, Doctor/CatalogDocument.php). The real work that
 * needs PHP (audits, HTTP, the dev session) falls back.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <limits.h>
#include <stdarg.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

#include "pamc.h"
#include "cli_native.h"
#include "cli_native_data.h"

static bool newer_or_equal(const struct stat *a, const struct stat *b)
{
    return a->st_mtim.tv_sec > b->st_mtim.tv_sec
        || (a->st_mtim.tv_sec == b->st_mtim.tv_sec && a->st_mtim.tv_nsec >= b->st_mtim.tv_nsec);
}

/* share/pam/cli-text/<name> into stdout when newer than its sources. */
static int generated_text(const char *name, const char *const *sources)
{
    const char *root = pamc_install_root();
    if (root == NULL) {
        return CN_FALLBACK;
    }
    char path[PATH_MAX];
    snprintf(path, sizeof path, "%s/share/pam/cli-text/%s", root, name);
    struct stat text;
    if (stat(path, &text) != 0 || !S_ISREG(text.st_mode)) {
        return CN_FALLBACK;
    }
    for (size_t i = 0; sources[i] != NULL; i++) {
        char source[PATH_MAX];
        struct stat info;
        snprintf(source, sizeof source, "%s/share/pam/cli/%s", root, sources[i]);
        if (stat(source, &info) != 0 || !newer_or_equal(&text, &info)) {
            return CN_FALLBACK;
        }
    }
    size_t length;
    char *data = cn_read_file(path, &length, SIZE_MAX / 2);
    if (data == NULL) {
        return CN_FALLBACK;
    }
    cn_put(&cn_out, data, length);
    free(data);
    return 0;
}

/* Rust `str::parse::<u64>()` as Args::unsigned: -1 when invalid. */
static long long parse_unsigned(const char *value, bool trailing_newline)
{
    const char *p = value;
    if (*p == '+') {
        p++;
    }
    size_t digits = strspn(p, "0123456789");
    if (digits == 0) {
        return -1;
    }
    if (p[digits] != '\0' && !(trailing_newline && p[digits] == '\n' && p[digits + 1] == '\0')) {
        return -1;
    }
    while (digits > 1 && *p == '0') {
        p++;
        digits--;
    }
    if (digits > 19 || (digits == 19 && strncmp(p, "9223372036854775807", 19) > 0)) {
        return -1;
    }
    long long result = 0;
    for (size_t i = 0; i < digits; i++) {
        result = result * 10 + (p[i] - '0');
    }
    return result;
}

/* PHP dirname() of a plain relative or absolute path. */
static void php_dirname(const char *path, char *out)
{
    snprintf(out, 4096, "%s", path);
    char *slash = strrchr(out, '/');
    if (slash == NULL) {
        snprintf(out, 4096, ".");
    } else if (slash == out) {
        out[1] = '\0';
    } else {
        *slash = '\0';
    }
}

/* Doctor\Fs::statError after a failed lstat; NULL when only PHP knows. */
static const char *stat_error(const char *path, int error)
{
    if (error != ENOENT) {
        return NULL;
    }
    char parent[4096];
    php_dirname(path, parent);
    if (strcmp(parent, path) != 0 && cn_exists(parent) && !cn_is_dir(parent)) {
        return "Not a directory (os error 20)";
    }
    return "No such file or directory (os error 2)";
}

/* ---- doctor --validate (Doctor/Contract.php) ----------------------------- */

static char *contract_message;

static bool contract_fail(const char *format, ...) __attribute__((format(printf, 1, 2)));
static bool contract_fail(const char *format, ...)
{
    cn_buf message = {0};
    va_list arguments;
    va_start(arguments, format);
    char small[1024];
    vsnprintf(small, sizeof small, format, arguments);
    va_end(arguments);
    cn_puts(&message, small);
    contract_message = message.data;
    return false;
}

static int key_order(const void *a, const void *b)
{
    return strcmp(*(char *const *) a, *(char *const *) b);
}

static bool exact_keys(const jn *object, const char *const *expected, size_t count, const char *name)
{
    if (object->length != count) {
        return contract_fail("%s fields do not match schema version 1", name);
    }
    const char *actual[32];
    const char *wanted[32];
    for (size_t i = 0; i < count; i++) {
        if (strlen(object->keys[i]) != object->key_lengths[i]) {
            return contract_fail("%s fields do not match schema version 1", name);
        }
        actual[i] = object->keys[i];
        wanted[i] = expected[i];
    }
    qsort(actual, count, sizeof *actual, key_order);
    qsort(wanted, count, sizeof *wanted, key_order);
    for (size_t i = 0; i < count; i++) {
        if (strcmp(actual[i], wanted[i]) != 0) {
            return contract_fail("%s fields do not match schema version 1", name);
        }
    }
    return true;
}

static const jn *member(const jn *object, const char *key)
{
    const jn *value = jn_get(object, key);
    return value != NULL && value->type != JN_NULL ? value : NULL;
}

static bool c_object(const jn *value, const char *name)
{
    return value != NULL && value->type == JN_OBJECT ? true : contract_fail("%s must be an object", name);
}

static bool c_array(const jn *value, const char *name)
{
    return value != NULL && value->type == JN_ARRAY ? true : contract_fail("%s must be an array", name);
}

static bool c_integer(const jn *value, const char *name, long long *out)
{
    *out = 0;
    if (value == NULL || value->type != JN_INT || value->integer < 0) {
        return contract_fail("%s must be a non-negative integer", name);
    }
    *out = value->integer;
    return true;
}

static bool c_boolean(const jn *value, const char *name, bool *out)
{
    if (value == NULL || (value->type != JN_TRUE && value->type != JN_FALSE)) {
        return contract_fail("%s must be a boolean", name);
    }
    *out = value->type == JN_TRUE;
    return true;
}

static bool c_string(const jn *value, const char *name)
{
    return value != NULL && value->type == JN_STRING ? true : contract_fail("%s must be a string", name);
}

static bool c_nonempty(const jn *value, const char *name)
{
    if (!c_string(value, name)) {
        return false;
    }
    return value->length > 0 ? true : contract_fail("%s must not be empty", name);
}

static long long saturating_add(long long left, long long right)
{
    return left > LLONG_MAX - right ? LLONG_MAX : left + right;
}

static bool validate_artifacts(const jn *value)
{
    static const char *const keys[] = {"bytes", "complete", "entries", "files"};
    static const char *const entry_keys[] = {"bytes", "complete", "exists", "files", "kindCode", "path"};
    long long total_bytes;
    long long total_files;
    bool flag;
    if (!c_object(value, "project.developmentArtifacts") || !exact_keys(value, keys, 4, "project.developmentArtifacts")
        || !c_integer(member(value, "bytes"), "project.developmentArtifacts.bytes", &total_bytes)
        || !c_integer(member(value, "files"), "project.developmentArtifacts.files", &total_files)
        || !c_boolean(member(value, "complete"), "project.developmentArtifacts.complete", &flag)) {
        return false;
    }
    const jn *entries = member(value, "entries");
    if (!c_array(entries, "project.developmentArtifacts.entries")) {
        return false;
    }
    if (entries->length > 64) {
        return contract_fail("project.developmentArtifacts.entries exceeds 64 items");
    }
    long long bytes = 0;
    long long files = 0;
    for (size_t i = 0; i < entries->length; i++) {
        char name[96];
        char field[128];
        snprintf(name, sizeof name, "project.developmentArtifacts.entries[%zu]", i);
        const jn *entry = entries->items[i];
        long long kind;
        long long number;
        if (!c_object(entry, name) || !exact_keys(entry, entry_keys, 6, name)) {
            return false;
        }
        snprintf(field, sizeof field, "%s.path", name);
        if (!c_nonempty(member(entry, "path"), field)) {
            return false;
        }
        snprintf(field, sizeof field, "%s.kindCode", name);
        if (!c_integer(member(entry, "kindCode"), field, &kind)) {
            return false;
        }
        if (kind != 1 && kind != 2) {
            return contract_fail("%s.kindCode must be 1 or 2", name);
        }
        snprintf(field, sizeof field, "%s.exists", name);
        if (!c_boolean(member(entry, "exists"), field, &flag)) {
            return false;
        }
        snprintf(field, sizeof field, "%s.complete", name);
        if (!c_boolean(member(entry, "complete"), field, &flag)) {
            return false;
        }
        snprintf(field, sizeof field, "%s.bytes", name);
        if (!c_integer(member(entry, "bytes"), field, &number)) {
            return false;
        }
        bytes = saturating_add(bytes, number);
        snprintf(field, sizeof field, "%s.files", name);
        if (!c_integer(member(entry, "files"), field, &number)) {
            return false;
        }
        files = saturating_add(files, number);
    }
    if (bytes != total_bytes || files != total_files) {
        return contract_fail("artifact entry totals do not match the report totals");
    }
    return true;
}

static bool validate_project(const jn *value, long long expected_type, const jn *expected_root)
{
    static const char *const keys[] = {"developmentArtifacts", "nextCommands", "paths", "root", "typeCode", "typeLabel"};
    static const char *const path_keys[] = {"composerManifest", "manifest", "nativeManifest"};
    long long type;
    if (!c_object(value, "project") || !exact_keys(value, keys, 6, "project")
        || !c_integer(member(value, "typeCode"), "project.typeCode", &type)) {
        return false;
    }
    if (type != expected_type) {
        return contract_fail("project.typeCode does not match projectType");
    }
    const jn *root = member(value, "root");
    if (!c_nonempty(root, "project.root")) {
        return false;
    }
    if (root->length != expected_root->length || memcmp(root->string, expected_root->string, root->length) != 0) {
        return contract_fail("project.root does not match root");
    }
    if (!c_nonempty(member(value, "typeLabel"), "project.typeLabel")) {
        return false;
    }
    const jn *paths = member(value, "paths");
    if (!c_object(paths, "project.paths") || !exact_keys(paths, path_keys, 3, "project.paths")) {
        return false;
    }
    for (size_t i = 0; i < 3; i++) {
        char name[64];
        snprintf(name, sizeof name, "project.paths.%s", path_keys[i]);
        if (!c_nonempty(member(paths, path_keys[i]), name)) {
            return false;
        }
    }
    if (!validate_artifacts(member(value, "developmentArtifacts"))) {
        return false;
    }
    const jn *commands = member(value, "nextCommands");
    if (!c_array(commands, "project.nextCommands")) {
        return false;
    }
    if (commands->length == 0 || commands->length > 16) {
        return contract_fail("project.nextCommands must contain 1 to 16 commands");
    }
    for (size_t i = 0; i < commands->length; i++) {
        char name[64];
        snprintf(name, sizeof name, "project.nextCommands[%zu]", i);
        if (!c_nonempty(commands->items[i]->type == JN_NULL ? NULL : commands->items[i], name)) {
            return false;
        }
    }
    return true;
}

static bool validate_actions(const jn *value)
{
    static const char *const keys[] = {"actionCode", "arguments", "command", "summary", "verificationCommand"};
    if (!c_array(value, "nextActions")) {
        return false;
    }
    if (value->length == 0 || value->length > 8) {
        return contract_fail("nextActions must contain 1 to 8 actions");
    }
    for (size_t i = 0; i < value->length; i++) {
        char name[64];
        char field[128];
        snprintf(name, sizeof name, "nextActions[%zu]", i);
        const jn *action = value->items[i];
        long long code;
        if (!c_object(action, name) || !exact_keys(action, keys, 5, name)) {
            return false;
        }
        snprintf(field, sizeof field, "%s.actionCode", name);
        if (!c_integer(member(action, "actionCode"), field, &code)) {
            return false;
        }
        if (code < 1 || code > 3) {
            return contract_fail("%s.actionCode must be between 1 and 3", name);
        }
        static const char *const texts[] = {"summary", "command", "verificationCommand"};
        for (size_t t = 0; t < 3; t++) {
            snprintf(field, sizeof field, "%s.%s", name, texts[t]);
            if (!c_nonempty(member(action, texts[t]), field)) {
                return false;
            }
        }
        const jn *arguments = member(action, "arguments");
        snprintf(field, sizeof field, "%s.arguments", name);
        if (!c_array(arguments, field)) {
            return false;
        }
        if (arguments->length == 0 || arguments->length > 32) {
            return contract_fail("%s.arguments must contain 1 to 32 strings", name);
        }
        for (size_t j = 0; j < arguments->length; j++) {
            snprintf(field, sizeof field, "%s.arguments[%zu]", name, j);
            if (!c_string(arguments->items[j]->type == JN_NULL ? NULL : arguments->items[j], field)) {
                return false;
            }
        }
    }
    return true;
}

static bool string_is(const jn *value, const char *expected)
{
    return value->length == strlen(expected) && memcmp(value->string, expected, value->length) == 0;
}

/* Contract::validateComposer: the Composer `pam composer` would run (2.2.31). */
static bool validate_composer(const jn *value)
{
    static const char *const keys[] = {"path", "source", "status", "version"};
    if (value == NULL) {
        return true;
    }
    if (!c_object(value, "composer") || !exact_keys(value, keys, 4, "composer")) {
        return false;
    }
    const jn *source = member(value, "source");
    const jn *status = member(value, "status");
    const jn *path = member(value, "path");
    const jn *version = member(value, "version");
    if (!c_string(source, "composer.source") || !c_string(status, "composer.status")
        || (path != NULL && !c_string(path, "composer.path")) || (version != NULL && !c_string(version, "composer.version"))) {
        return false;
    }
    bool none = string_is(source, "none");
    if (!none && !string_is(source, "PAM_COMPOSER") && !string_is(source, "cache") && !string_is(source, "PATH")) {
        return contract_fail("composer.source must be PAM_COMPOSER, cache, PATH or none");
    }
    bool missing = string_is(status, "missing");
    if (!missing && !string_is(status, "ok") && !string_is(status, "warn")) {
        return contract_fail("composer.status must be ok, warn or missing");
    }
    if (none != missing || none != (path == NULL)) {
        return contract_fail("composer.source, composer.status and composer.path are inconsistent");
    }
    return true;
}

static bool validate_report(const jn *root)
{
    static const char *const keys[] = {"diagnostics", "errors", "exitCode", "healthy", "nextActions", "project", "projectType", "resultCode", "root", "schema", "schemaVersion", "target"};
    /* Since 2.2.31; a report of an earlier pam has no composer field. */
    static const char *const keys_with_composer[] = {"composer", "diagnostics", "errors", "exitCode", "healthy", "nextActions", "project", "projectType", "resultCode", "root", "schema", "schemaVersion", "target"};
    long long number;
    long long result;
    long long exit_code;
    bool healthy = false;
    if (!c_object(root, "report")) {
        return false;
    }
    bool has_composer = jn_get(root, "composer") != NULL;
    if (has_composer ? !exact_keys(root, keys_with_composer, 13, "report") : !exact_keys(root, keys, 12, "report")) {
        return false;
    }
    if (has_composer && !validate_composer(member(root, "composer"))) {
        return false;
    }
    if (!c_integer(member(root, "schema"), "schema", &number)) {
        return false;
    }
    if (number != 1) {
        return contract_fail("schema must be 1");
    }
    if (!c_integer(member(root, "schemaVersion"), "schemaVersion", &number)) {
        return false;
    }
    if (number != 1) {
        return contract_fail("schemaVersion must be 1");
    }
    if (!c_boolean(member(root, "healthy"), "healthy", &healthy) || !c_integer(member(root, "resultCode"), "resultCode", &result)
        || !c_integer(member(root, "exitCode"), "exitCode", &exit_code)) {
        return false;
    }
    if (exit_code > 255) {
        return contract_fail("exitCode must be between 0 and 255");
    }
    if ((healthy && (result != 1 || exit_code != 0)) || (!healthy && (result != 2 || exit_code == 0))) {
        return contract_fail("healthy, resultCode, and exitCode are inconsistent");
    }
    if (!c_nonempty(member(root, "target"), "target") || !c_string(member(root, "diagnostics"), "diagnostics")
        || !c_string(member(root, "errors"), "errors")) {
        return false;
    }
    const jn *type = member(root, "projectType");
    long long project_type = 0;
    if (type != NULL) {
        if (!c_integer(type, "projectType", &project_type)) {
            return false;
        }
        if (project_type < 1 || project_type > 6) {
            return contract_fail("projectType must be between 1 and 6");
        }
    }
    const jn *project_root = member(root, "root");
    if (project_root != NULL && !c_string(project_root, "root")) {
        return false;
    }
    const jn *project = member(root, "project");
    if (!(project == NULL && type == NULL && project_root == NULL)) {
        if (type == NULL || project_root == NULL) {
            return contract_fail("projectType and root must be present when project is present");
        }
        if (!validate_project(project, project_type, project_root)) {
            return false;
        }
    }
    return validate_actions(member(root, "nextActions"));
}

/* Contract::validateFile: 0 valid, exit status of the failure, or CN_FALLBACK. */
static int validate_report_file(const char *path)
{
    struct stat info;
    if (lstat(path, &info) != 0) {
        const char *reason = stat_error(path, errno);
        return reason == NULL ? CN_FALLBACK : cn_fail(CN_E_COMMAND, "cannot inspect Doctor report %s: %s", path, reason);
    }
    if (S_ISLNK(info.st_mode) || !S_ISREG(info.st_mode)) {
        return cn_fail(CN_E_COMMAND, "Doctor report must be a regular, non-symlink file: %s", path);
    }
    if (info.st_size > 1024 * 1024) {
        return cn_fail(CN_E_COMMAND, "Doctor report exceeds the %d-byte validation limit: %s", 1024 * 1024, path);
    }
    size_t length;
    char *text = cn_read_file(path, &length, SIZE_MAX / 2);
    if (text == NULL) {
        return CN_FALLBACK;
    }
    jn *report = jn_parse(text, length, 512);
    free(text);
    if (report == NULL) {
        return CN_FALLBACK;
    }
    contract_message = NULL;
    if (!validate_report(report)) {
        return cn_fail_message(CN_E_COMMAND, contract_message, strlen(contract_message));
    }
    return 0;
}

/* Project::validVersion() */
static bool valid_version(const char *value, size_t length)
{
    const char *dash = memchr(value, '-', length);
    size_t core = dash == NULL ? length : (size_t) (dash - value);
    int parts = 1;
    size_t part = 0;
    for (size_t i = 0; i < core; i++) {
        if (value[i] == '.') {
            if (part == 0) {
                return false;
            }
            parts++;
            part = 0;
        } else if (value[i] >= '0' && value[i] <= '9') {
            part++;
        } else {
            return false;
        }
    }
    if (parts != 3 || part == 0) {
        return false;
    }
    if (dash == NULL) {
        return true;
    }
    /* /^[A-Za-z0-9.\-]+$/: a final newline is allowed */
    const char *pre = dash + 1;
    size_t rest = length - core - 1;
    if (rest > 0 && pre[rest - 1] == '\n') {
        rest--;
    }
    if (rest == 0) {
        return false;
    }
    for (size_t i = 0; i < rest; i++) {
        char c = pre[i];
        if (!((c >= 'A' && c <= 'Z') || (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '.' || c == '-')) {
            return false;
        }
    }
    return true;
}

/* trim($text) === '' */
static bool php_trim_empty(const char *text, size_t length)
{
    for (size_t i = 0; i < length; i++) {
        if (memchr(" \t\n\r\v", text[i], 6) == NULL) {
            return false;
        }
    }
    return true;
}

/* Doctor: resolveTarget(), Project::discover() and Project::validate() up to
 * pam.json; the audit itself (and every later check) runs in PHP. */
static int doctor_validate_project(const char *target)
{
    if (!cn_plain_path(target)) {
        return CN_FALLBACK;
    }
    char resolved[PATH_MAX];
    if (!cn_realpath(target, resolved)) {
        return CN_FALLBACK;
    }
    cn_project project;
    if (cn_project_discover(resolved, &project) != 1) {
        return CN_FALLBACK;
    }
    char path[4096];
    cn_join(path, project.root, "pam.json");
    if (!cn_is_file(path)) {
        return CN_FALLBACK;
    }
    size_t length;
    char *text = cn_read_file(path, &length, (size_t) 64 << 20);
    if (text == NULL) {
        return CN_FALLBACK;
    }
    jn *manifest = jn_parse(text, length, 512);
    if (manifest == NULL) {
        return CN_FALLBACK;
    }
    bool object = manifest->type == JN_OBJECT;
    const jn *schema = object ? jn_get(manifest, "schema") : NULL;
    if (schema == NULL || schema->type != JN_INT || schema->integer < 0) {
        return cn_fail(CN_E_COMMAND, "pam.json schema must be the integer 1");
    }
    if (schema->integer != 1) {
        return cn_fail(CN_E_COMMAND, "unsupported pam.json schema %lld; expected 1", schema->integer);
    }
    const jn *kind = jn_get(manifest, "type");
    if (kind == NULL || kind->type != JN_INT || kind->integer < 0) {
        return cn_fail(CN_E_COMMAND, "pam.json type must be an integer from 1 through 6");
    }
    if (kind->integer != project.kind) {
        return cn_fail(CN_E_COMMAND, "pam.json type %lld does not match the discovered %s project type %d", kind->integer,
            cn_project_label(project.kind), project.kind);
    }
    if (project.kind == 6) {
        const jn *workspace = jn_get(manifest, "workspace");
        bool members = workspace != NULL && workspace->type == JN_OBJECT;
        const jn *surfaces = members ? jn_get(workspace, "surfaceCodes") : NULL;
        bool listed = surfaces != NULL && surfaces->type == JN_ARRAY && surfaces->length == 3;
        for (size_t i = 0; listed && i < 3; i++) {
            listed = surfaces->items[i]->type == JN_INT && surfaces->items[i]->integer == (long long) i + 1;
        }
        if (!listed) {
            return cn_fail(CN_E_COMMAND, "product workspace surfaceCodes must be the integer array [1, 2, 3]");
        }
        const jn *contract = jn_get(workspace, "contractPath");
        if (contract == NULL || contract->type != JN_STRING || contract->length != 18
            || memcmp(contract->string, "packages/contracts", 18) != 0) {
            return cn_fail(CN_E_COMMAND, "product workspace contractPath must be packages/contracts");
        }
        char contracts[4096];
        cn_join(contracts, project.root, "packages/contracts");
        if (!cn_exists(contracts) && !cn_is_link(contracts)) {
            return cn_fail(CN_E_COMMAND, "cannot inspect product workspace contracts %s: No such file or directory (os error 2)", contracts);
        }
        if (cn_is_link(contracts) || !cn_is_dir(contracts)) {
            return cn_fail(CN_E_COMMAND, "product workspace contracts must be a real project-local directory");
        }
    }
    const jn *name = jn_get(manifest, "name");
    if (name == NULL || name->type != JN_STRING || php_trim_empty(name->string, name->length)) {
        return cn_fail(CN_E_COMMAND, "pam.json name must be a non-empty string");
    }
    if (!cn_utf8_valid(name->string, name->length)) {
        return CN_FALLBACK;
    }
    if (cn_utf8_length(name->string, name->length) > 80 || strcspn(name->string, "\n\r") < strlen(name->string)
        || strlen(name->string) != name->length) {
        return cn_fail(CN_E_COMMAND, "pam.json name must be safe and at most 80 characters");
    }
    if (jn_has(manifest, "version")) {
        const jn *version = jn_get(manifest, "version");
        if (version->type != JN_STRING || !valid_version(version->string, version->length)) {
            return cn_fail(CN_E_COMMAND, "pam.json version must use MAJOR.MINOR.PATCH SemVer");
        }
        if (version->length > 64) {
            return cn_fail(CN_E_COMMAND, "pam.json version must be at most 64 bytes");
        }
    }
    return CN_FALLBACK; /* composer.json, the registered commands, the audit */
}

int cn_cmd_doctor(char **arguments, int count)
{
    bool fix = false;
    bool ci = false;
    bool json = false;
    bool schema = false;
    const char *validate = NULL;
    const char *target = NULL;
    for (int i = 0; i < count; i++) {
        const char *argument = arguments[i];
        if (strcmp(argument, "--fix") == 0) {
            fix = true;
        } else if (strcmp(argument, "--ci") == 0) {
            ci = true;
        } else if (strcmp(argument, "--json") == 0) {
            json = true;
        } else if (strcmp(argument, "--schema") == 0) {
            schema = true;
        } else if (strcmp(argument, "--validate") == 0) {
            if (validate != NULL) {
                return cn_fail(CN_E_COMMAND, "doctor --validate accepts exactly one report path");
            }
            if (i + 1 >= count) {
                return cn_fail(CN_E_COMMAND, "doctor --validate requires a report path");
            }
            validate = arguments[++i];
        } else if (argument[0] == '-') {
            return cn_fail(CN_E_COMMAND, "unknown doctor option: %s", argument);
        } else if (target != NULL) {
            return cn_fail(CN_E_COMMAND, "doctor accepts at most one project path");
        } else {
            target = argument;
        }
    }
    if (schema) {
        if (fix || ci || json || validate != NULL || target != NULL) {
            return cn_fail(CN_E_COMMAND, "doctor --schema must be used alone");
        }
        static const char *const sources[] = {"src/Command/Doctor.php", "src/Json.php", "schemas/doctor-report.schema.json", NULL};
        return generated_text("doctor-schema", sources);
    }
    if (validate != NULL) {
        if (fix || ci || json || target != NULL) {
            return cn_fail(CN_E_COMMAND, "doctor --validate must be used with exactly one report path");
        }
        if (!cn_plain_path(validate)) {
            return CN_FALLBACK;
        }
        int status = validate_report_file(validate);
        if (status != 0) {
            return status;
        }
        cn_printf(&cn_out, "Doctor report valid (schema 1): %s\n", validate);
        return 0;
    }
    if (fix || ci || json) {
        return CN_FALLBACK;
    }
    return doctor_validate_project(target == NULL ? "." : target);
}

int cn_cmd_support(char **arguments, int count)
{
    const char *target = ".";
    bool target_seen = false;
    for (int i = 0; i < count; i++) {
        const char *argument = arguments[i];
        if (strcmp(argument, "--output") == 0) {
            if (i + 1 >= count) {
                return cn_fail(CN_E_COMMAND, "--output requires a new JSON file path");
            }
            i++;
        } else if (strcmp(argument, "--manager") == 0) {
            continue;
        } else if (argument[0] == '-') {
            return cn_fail(CN_E_COMMAND, "unknown support option: %s", argument);
        } else if (!target_seen) {
            target = argument;
            target_seen = true;
        } else {
            return cn_fail(CN_E_COMMAND, "support accepts at most one project path");
        }
    }
    char resolved[4096];
    if (!cn_plain_path(target) || cn_realpath(target, resolved)) {
        return CN_FALLBACK; /* the report itself runs `pam doctor --json` */
    }
    return cn_fail(CN_E_COMMAND, "cannot resolve support target: No such file or directory (os error 2)");
}

/* ---- catalog (Doctor/CatalogDocument.php) -------------------------------- */

typedef struct {
    const char *name;
    long long group;
    bool json;
} catalog_command;

/* Text::debug */
static void debug_string(cn_buf *out, const char *text, size_t length)
{
    cn_puts(out, "\"");
    for (size_t i = 0; i < length; i++) {
        unsigned char c = (unsigned char) text[i];
        switch (c) {
        case '"': cn_puts(out, "\\\""); break;
        case '\\': cn_puts(out, "\\\\"); break;
        case '\n': cn_puts(out, "\\n"); break;
        case '\r': cn_puts(out, "\\r"); break;
        case '\t': cn_puts(out, "\\t"); break;
        case '\0': cn_puts(out, "\\0"); break;
        default:
            if (c < 0x20 || c == 0x7f) {
                cn_printf(out, "\\u{%x}", c);
            } else {
                cn_put(out, (const char *) &text[i], 1);
            }
        }
    }
    cn_puts(out, "\"");
}

static bool valid_catalog_name(const char *name, size_t length)
{
    if (length == 0 || length > 96) {
        return false;
    }
    size_t start = 0;
    for (size_t i = 0; i <= length; i++) {
        if (i == length || name[i] == ':') {
            if (i == start || !(name[start] >= 'a' && name[start] <= 'z')) {
                return false;
            }
            for (size_t j = start + 1; j < i; j++) {
                char c = name[j];
                if (!((c >= 'a' && c <= 'z') || (c >= '0' && c <= '9') || c == '-')) {
                    return false;
                }
            }
            start = i + 1;
        }
    }
    return true;
}

static int catalog_debug_fail(const char *before, const jn *name, const char *after)
{
    cn_buf message = {0};
    cn_puts(&message, before);
    debug_string(&message, name->string, name->length);
    cn_puts(&message, after);
    int status = cn_fail_message(CN_E_COMMAND, message.data, message.length);
    free(message.data);
    return status;
}

/* CatalogDocument::read: the command count (>= 1), an exit status through
 * *failed, or CN_FALLBACK. */
static int catalog_read(const char *path, catalog_command **commands, int *failed)
{
    *failed = 0;
    if (!cn_plain_path(path)) {
        return CN_FALLBACK;
    }
    struct stat info;
    if (lstat(path, &info) != 0) {
        const char *reason = stat_error(path, errno);
        if (reason == NULL) {
            return CN_FALLBACK;
        }
        *failed = cn_fail(CN_E_COMMAND, "cannot inspect CLI catalog %s: %s", path, reason);
        return 0;
    }
    if (S_ISLNK(info.st_mode) || !S_ISREG(info.st_mode)) {
        *failed = cn_fail(CN_E_COMMAND, "CLI catalog must be a regular non-symlink file: %s", path);
        return 0;
    }
    if (info.st_size == 0 || info.st_size > 256 * 1024) {
        *failed = cn_fail(CN_E_COMMAND, "CLI catalog must contain 1 to %d bytes", 256 * 1024);
        return 0;
    }
    size_t length;
    char *text = cn_read_file(path, &length, SIZE_MAX / 2);
    if (text == NULL) {
        return CN_FALLBACK;
    }
    jn *document = jn_parse(text, length, 512);
    free(text);
    if (document == NULL) {
        return CN_FALLBACK;
    }
    /* shape(): serde deny_unknown_fields */
    if (document->type != JN_OBJECT) {
        *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: expected struct CatalogDocument");
        return 0;
    }
    for (size_t i = 0; i < document->length; i++) {
        if (strcmp(document->keys[i], "schemaVersion") != 0 && strcmp(document->keys[i], "commands") != 0) {
            *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: unknown field `%s`, expected `schemaVersion` or `commands`", document->keys[i]);
            return 0;
        }
    }
    const jn *version = jn_get(document, "schemaVersion");
    const jn *list = jn_get(document, "commands");
    if (version == NULL) {
        *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: missing field `schemaVersion`");
        return 0;
    }
    if (list == NULL) {
        *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: missing field `commands`");
        return 0;
    }
    if (version->type != JN_INT || version->integer < 0 || version->integer > 255) {
        *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: invalid value for `schemaVersion`, expected u8");
        return 0;
    }
    if (list->type != JN_ARRAY) {
        *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: invalid type for `commands`, expected a sequence");
        return 0;
    }
    static const char *const fields[] = {"name", "summary", "groupCode", "groupLabel", "supportsJson"};
    for (size_t i = 0; i < list->length; i++) {
        const jn *command = list->items[i];
        if (command->type != JN_OBJECT) {
            *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: expected struct CatalogCommand");
            return 0;
        }
        for (size_t k = 0; k < command->length; k++) {
            bool known = false;
            for (size_t f = 0; f < 5; f++) {
                known = known || strcmp(command->keys[k], fields[f]) == 0;
            }
            if (!known) {
                *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: unknown field `%s`, expected one of `name`, `summary`, `groupCode`, `groupLabel`, `supportsJson`", command->keys[k]);
                return 0;
            }
        }
        for (size_t f = 0; f < 5; f++) {
            if (!jn_has(command, fields[f])) {
                *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: missing field `%s`", fields[f]);
                return 0;
            }
        }
        if (jn_get(command, "name")->type != JN_STRING || jn_get(command, "summary")->type != JN_STRING
            || jn_get(command, "groupLabel")->type != JN_STRING) {
            *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: invalid type, expected a string");
            return 0;
        }
        const jn *group = jn_get(command, "groupCode");
        if (group->type != JN_INT || group->integer < 0 || group->integer > 255) {
            *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: invalid value for `groupCode`, expected u8");
            return 0;
        }
        const jn *json = jn_get(command, "supportsJson");
        if (json->type != JN_TRUE && json->type != JN_FALSE) {
            *failed = cn_fail(CN_E_COMMAND, "invalid CLI catalog JSON: invalid type for `supportsJson`, expected a boolean");
            return 0;
        }
    }
    if (version->integer != 1) {
        *failed = cn_fail(CN_E_COMMAND, "CLI catalog schemaVersion must be 1");
        return 0;
    }
    if (list->length > 128 || list->length == 0) {
        *failed = cn_fail(CN_E_COMMAND, "CLI catalog must contain 1 to %d commands", 128);
        return 0;
    }
    catalog_command *result = calloc(list->length, sizeof *result);
    if (result == NULL) {
        return CN_FALLBACK;
    }
    for (size_t i = 0; i < list->length; i++) {
        const jn *command = list->items[i];
        const jn *name = jn_get(command, "name");
        const jn *summary = jn_get(command, "summary");
        const jn *label = jn_get(command, "groupLabel");
        long long group = jn_get(command, "groupCode")->integer;
        if (!valid_catalog_name(name->string, name->length)) {
            *failed = catalog_debug_fail("invalid CLI command name ", name, "");
            return 0;
        }
        for (size_t j = 0; j < i; j++) {
            if (strcmp(result[j].name, name->string) == 0) {
                *failed = catalog_debug_fail("duplicate CLI command name ", name, "");
                return 0;
            }
        }
        size_t characters = cn_utf8_length(summary->string, summary->length);
        if (characters == 0 || characters > 160) {
            *failed = catalog_debug_fail("CLI command ", name, " summary must contain 1 to 160 characters");
            return 0;
        }
        if (group < 1 || group > CND_GROUP_COUNT) {
            *failed = catalog_debug_fail("CLI command ", name, " groupCode must be an integer from 1 to 9");
            return 0;
        }
        const char *expected = cnd_groups[group];
        if (label->length != strlen(expected) || memcmp(label->string, expected, label->length) != 0) {
            char *after = cn_strdup_printf(" groupLabel does not match groupCode %lld", group);
            *failed = catalog_debug_fail("CLI command ", name, after);
            free(after);
            return 0;
        }
        result[i].name = name->string;
        result[i].group = group;
        result[i].json = jn_get(command, "supportsJson")->type == JN_TRUE;
    }
    *commands = result;
    return (int) list->length;
}

int cn_cmd_catalog(char **arguments, int count)
{
    if (count == 1 && (strcmp(arguments[0], "--json") == 0 || strcmp(arguments[0], "--schema") == 0
        || strcmp(arguments[0], "--compat-schema") == 0)) {
        return CN_FALLBACK; /* cli_text.c */
    }
    if (count >= 1 && strcmp(arguments[0], "--validate") == 0
        && (count == 2 || (count == 3 && strcmp(arguments[2], "--json") == 0))) {
        catalog_command *commands;
        int failed;
        int total = catalog_read(arguments[1], &commands, &failed);
        if (total <= 0) {
            return total == 0 ? failed : total;
        }
        if (count == 3) {
            cn_printf(&cn_out, "{\"commandCount\":%d,\"schemaVersion\":1,\"valid\":true}\n", total);
        } else {
            cn_printf(&cn_out, "CLI catalog valid (schema 1, %d commands): %s\n", total, arguments[1]);
        }
        return 0;
    }
    if (count >= 1 && strcmp(arguments[0], "--compat") == 0
        && (count == 3 || (count == 4 && strcmp(arguments[3], "--json") == 0))) {
        catalog_command *baseline;
        catalog_command *candidate;
        int failed;
        int baseline_count = catalog_read(arguments[1], &baseline, &failed);
        if (baseline_count <= 0) {
            return baseline_count == 0 ? failed : baseline_count;
        }
        int candidate_count = catalog_read(arguments[2], &candidate, &failed);
        if (candidate_count <= 0) {
            return candidate_count == 0 ? failed : candidate_count;
        }
        jn *changes = jn_new(JN_ARRAY);
        for (int i = 0; i < baseline_count; i++) {
            const catalog_command *other = NULL;
            for (int j = 0; j < candidate_count; j++) {
                if (strcmp(candidate[j].name, baseline[i].name) == 0) {
                    other = &candidate[j];
                }
            }
            int codes[2];
            int code_count = 0;
            if (other == NULL) {
                codes[code_count++] = 1;
            } else {
                if (other->group != baseline[i].group) {
                    codes[code_count++] = 2;
                }
                if (baseline[i].json && !other->json) {
                    codes[code_count++] = 3;
                }
            }
            for (int c = 0; c < code_count; c++) {
                jn *change = jn_new(JN_OBJECT);
                jn_set(change, "changeCode", jn_int(codes[c]));
                jn_set(change, "command", jn_str(baseline[i].name));
                jn_push(changes, change);
            }
        }
        bool compatible = changes->length == 0;
        if (count == 4) {
            jn *document = jn_new(JN_OBJECT);
            jn_set(document, "baselineCommandCount", jn_int(baseline_count));
            jn_set(document, "candidateCommandCount", jn_int(candidate_count));
            jn_set(document, "changes", changes);
            jn_set(document, "compatible", jn_bool(compatible));
            jn_set(document, "schemaVersion", jn_int(1));
            if (!jn_encode(&cn_out, document, true)) {
                return CN_FALLBACK;
            }
            cn_puts(&cn_out, "\n");
        } else if (compatible) {
            cn_printf(&cn_out, "CLI catalogs compatible (%d baseline, %d candidate commands)\n", baseline_count, candidate_count);
        } else {
            cn_puts(&cn_out, "CLI catalogs incompatible:\n");
            for (size_t i = 0; i < changes->length; i++) {
                cn_printf(&cn_out, "  changeCode=%lld command=%s\n", jn_get(changes->items[i], "changeCode")->integer,
                    jn_get(changes->items[i], "command")->string);
            }
        }
        return compatible ? 0 : 1;
    }
    return cn_fail(CN_E_COMMAND, "catalog requires `--json`, `--schema`, `--compat-schema`, `--validate FILE [--json]`, or `--compat BASELINE CANDIDATE [--json]`");
}

/* ---- benchmark, top, dev -------------------------------------------------- */

int cn_cmd_benchmark(char **arguments, int count)
{
    if (count == 0) {
        return cn_fail(CN_E_COMMAND, "benchmark requires an HTTP URL");
    }
    const char *url = arguments[0];
    for (int i = 1; i < count;) {
        const char *option = arguments[i++];
        if (i >= count) {
            return cn_fail(CN_E_COMMAND, "%s requires a value", option);
        }
        long long value = parse_unsigned(arguments[i++], false);
        if (value <= 0) {
            return cn_fail(CN_E_COMMAND, "%s requires a positive integer", option);
        }
        if (strcmp(option, "--requests") != 0 && strcmp(option, "--concurrency") != 0) {
            return cn_fail(CN_E_COMMAND, "unknown benchmark option: %s", option);
        }
    }
    /* Benchmark::parseUrl */
    if (strncmp(url, "http://", 7) != 0) {
        return cn_fail(CN_E_COMMAND, "benchmark currently requires an http:// URL");
    }
    const char *rest = url + 7;
    const char *slash = strchr(rest, '/');
    size_t authority = slash == NULL ? strlen(rest) : (size_t) (slash - rest);
    const char *colon = NULL;
    for (size_t i = 0; i < authority; i++) {
        if (rest[i] == ':') {
            colon = rest + i;
        }
    }
    size_t host = authority;
    if (colon != NULL) {
        char port[64];
        size_t port_length = authority - (size_t) (colon + 1 - rest);
        if (port_length >= sizeof port) {
            return cn_fail(CN_E_COMMAND, "invalid benchmark URL port");
        }
        memcpy(port, colon + 1, port_length);
        port[port_length] = '\0';
        long long number = parse_unsigned(port, false);
        if (number < 0 || number > 65535) {
            return cn_fail(CN_E_COMMAND, "invalid benchmark URL port");
        }
        host = (size_t) (colon - rest);
    }
    if (host == 0) {
        return cn_fail(CN_E_COMMAND, "benchmark URL host is empty");
    }
    return CN_FALLBACK; /* the benchmark itself */
}

/* HttpEndpoint::parse(): the error message, or NULL when the URL parses. */
static const char *endpoint_error(const char *url)
{
    if (strncmp(url, "http://", 7) != 0) {
        return "benchmark currently requires an http:// URL";
    }
    const char *rest = url + 7;
    size_t authority = strcspn(rest, "/");
    const char *colon = NULL;
    for (size_t i = 0; i < authority; i++) {
        if (rest[i] == ':') {
            colon = rest + i;
        }
    }
    size_t host = authority;
    if (colon != NULL) {
        /* /^\+?\d{1,5}$/ (a final newline allowed), then (int) <= 65535 */
        const char *port = colon + 1;
        size_t length = authority - (size_t) (port - rest);
        /* offsets into port[0, length), not pointer arithmetic compared to its base */
        size_t start = length > 0 && port[0] == '+' ? 1 : 0;
        const char *p = port + start;
        size_t digits = 0;
        while (start + digits < length && p[digits] >= '0' && p[digits] <= '9') {
            digits++;
        }
        size_t tail = length - start - digits;
        long value = 0;
        for (size_t i = 0; i < digits && i < 5; i++) {
            value = value * 10 + (p[i] - '0');
        }
        if (digits < 1 || digits > 5 || !(tail == 0 || (tail == 1 && p[digits] == '\n')) || value > 65535) {
            return "invalid benchmark URL port";
        }
        host = (size_t) (colon - rest);
    }
    return host == 0 ? "benchmark URL host is empty" : NULL;
}

int cn_cmd_top(char **arguments, int count)
{
    const char *address = "http://127.0.0.1:3010";
    bool json = false;
    bool address_set = false;
    long long iterations = 10;
    long long interval = 1000;
    long long lag = 10;
    for (int i = 0; i < count; i++) {
        const char *option = arguments[i];
        if (strcmp(option, "--json") == 0) {
            json = true;
            continue;
        }
        if (option[0] != '-') {
            if (address_set) {
                return cn_fail(CN_E_COMMAND, "top accepts only one admin URL");
            }
            address = option;
            address_set = true;
            continue;
        }
        if (i + 1 >= count) {
            return cn_fail(CN_E_COMMAND, "%s requires a value", option);
        }
        const char *value = arguments[++i];
        long long number = parse_unsigned(value, true);
        if (strcmp(option, "--iterations") == 0) {
            if (number < 0) {
                return cn_fail(CN_E_COMMAND, "--iterations requires a positive integer");
            }
            iterations = number;
        } else if (strcmp(option, "--interval-ms") == 0) {
            if (number < 0) {
                return cn_fail(CN_E_COMMAND, "--interval-ms requires a positive integer");
            }
            interval = number;
        } else if (strcmp(option, "--lag-warn-ms") == 0) {
            if (number < 0) {
                return cn_fail(CN_E_COMMAND, "--lag-warn-ms requires a positive integer");
            }
            lag = number;
            if (lag == 0 || lag > 60000) {
                return cn_fail(CN_E_COMMAND, "--lag-warn-ms must be between 1 and 60000");
            }
        } else {
            return cn_fail(CN_E_COMMAND, "unknown top option: %s", option);
        }
    }
    if (iterations == 0 || interval == 0 || lag == 0) {
        return cn_fail(CN_E_COMMAND, "top iterations, interval, and lag warning must be positive");
    }
    /* HttpEndpoint::parse(rtrim($address, '/') . '/' . ...) */
    size_t length = strlen(address);
    while (length > 0 && address[length - 1] == '/') {
        length--;
    }
    char *url = cn_strdup_printf("%.*s/%s", (int) length, address, json ? "diagnostics" : "metrics");
    const char *error = endpoint_error(url);
    free(url);
    if (error != NULL) {
        return cn_fail(CN_E_COMMAND, "%s", error);
    }
    return CN_FALLBACK; /* the admin endpoint */
}

int cn_cmd_dev(char **arguments, int count)
{
    /* Dev::run: inside a project (or a Cargo workspace) the artifact budget
     * applies first and a PAM Desktop project delegates to its `desktop` command. */
    cn_project project;
    int found = cn_project_current(&project);
    if (found != 0 || cn_is_file("Cargo.toml")) {
        return CN_FALLBACK;
    }
    const char *script = count > 0 ? arguments[0] : "index.php";
    if (strcmp(script, "--help") == 0 || strcmp(script, "-h") == 0) {
        fflush(stderr);
        return pamc_print_command_help("dev") ? 0 : CN_FALLBACK;
    }
    if (!cn_plain_path(script)) {
        return CN_FALLBACK;
    }
    /* Args::resolveScript */
    struct stat info;
    if (stat(script, &info) != 0) {
        return cn_fail(CN_E_SCRIPT_UNAVAILABLE, "cannot open %s: %s", script, cn_os_error(script));
    }
    if (!S_ISREG(info.st_mode)) {
        return cn_fail(CN_E_NOT_A_FILE, "%s is not a file", script);
    }
    return CN_FALLBACK; /* the dev session */
}

/* ---- timeline (Command/Timeline.php) ------------------------------------- */

static char *timeline_error;

static bool timeline_fail(const char *message)
{
    timeline_error = (char *) message;
    return false;
}

/* Timeline::unsigned */
static bool snapshot_unsigned(const jn *value, const char *field, long long *out)
{
    *out = 0;
    const jn *number = value != NULL && value->type == JN_OBJECT && value->length > 0 ? jn_get(value, field) : NULL;
    if (number == NULL || number->type != JN_INT || number->integer < 0) {
        timeline_error = cn_strdup_printf("diagnostic snapshot requires unsigned integer %s", field);
        return false;
    }
    *out = number->integer;
    return true;
}

/* 1 present, 0 absent or null, -1 failed */
static int snapshot_optional(const jn *value, const char *field, long long *out)
{
    const jn *number = value != NULL && value->type == JN_OBJECT ? jn_get(value, field) : NULL;
    if (number == NULL || number->type == JN_NULL) {
        return 0;
    }
    return snapshot_unsigned(value, field, out) ? 1 : -1;
}

static jn *trace_event(const char *name, const char *category, const char *phase, long long ts, int pid)
{
    jn *event = jn_new(JN_OBJECT);
    jn_set(event, "name", jn_str(name));
    jn_set(event, "cat", jn_str(category));
    jn_set(event, "ph", jn_str(phase));
    jn_set(event, "ts", jn_int(ts));
    jn_set(event, "pid", jn_int(pid));
    jn_set(event, "tid", jn_int(1));
    return event;
}

/* NULL with timeline_error set, or NULL with it unset for CN_FALLBACK */
static jn *timeline_export(const jn *snapshot)
{
    long long schema;
    long long surface;
    long long captured;
    if (!snapshot_unsigned(snapshot, "schemaVersion", &schema) || !snapshot_unsigned(snapshot, "surfaceCode", &surface)
        || !snapshot_unsigned(snapshot, "capturedAtUnixMs", &captured)) {
        return NULL;
    }
    if (schema != 1 || surface < 1 || surface > 3) {
        timeline_fail("timeline requires a DevTools snapshot with schemaVersion 1 and surfaceCode 1, 2, or 3");
        return NULL;
    }
    jn *trace = jn_new(JN_ARRAY);
    if (surface == 1) {
        const jn *events = jn_get(snapshot, "events");
        if (!jn_is_list(events)) {
            timeline_fail("Server diagnostic snapshot requires an events array");
            return NULL;
        }
        size_t total = events->type == JN_ARRAY ? events->length : 0;
        if (total > 1024) {
            timeline_fail("Server diagnostic timeline exceeds 1024 events");
            return NULL;
        }
        long long first = -1;
        for (size_t i = 0; i < total; i++) {
            const jn *event = events->items[i];
            const jn *stamp = event->type == JN_OBJECT ? jn_get(event, "timestampNanoseconds") : NULL;
            if (stamp != NULL && stamp->type == JN_INT && stamp->integer >= 0 && (first < 0 || stamp->integer < first)) {
                first = stamp->integer;
            }
        }
        if (first < 0) {
            first = 0;
        }
        static const char *const names[][2] = {
            {"request.start", "pam.server.request"}, {"request.end", "pam.server.request"},
            {"fiber.suspend", "pam.server.fiber"}, {"fiber.resume", "pam.server.fiber"},
            {"io.start", "pam.server.io"}, {"io.end", "pam.server.io"},
            {"request.cleanup", "pam.server.request"}, {"runtime.error", "pam.server.error"},
        };
        for (size_t i = 0; i < total; i++) {
            long long kind;
            long long stamp;
            if (!snapshot_unsigned(events->items[i], "kind", &kind) || !snapshot_unsigned(events->items[i], "timestampNanoseconds", &stamp)) {
                return NULL;
            }
            if (kind < 1 || kind > 8) {
                timeline_fail("Server diagnostic event kind must be between 1 and 8");
                return NULL;
            }
            long long delta = stamp - first;
            jn *event = trace_event(names[kind - 1][0], names[kind - 1][1], "i", (delta > 0 ? delta : 0) / 1000, 1);
            jn_set(event, "s", jn_str("t"));
            jn_push(trace, event);
        }
    } else if (surface == 2) {
        const jn *events = jn_get(snapshot, "timeline");
        if (!jn_is_list(events)) {
            timeline_fail("Native diagnostic snapshot requires a timeline array");
            return NULL;
        }
        size_t total = events->type == JN_ARRAY ? events->length : 0;
        if (total > 8) {
            timeline_fail("Native diagnostic timeline exceeds 8 events");
            return NULL;
        }
        static const char *const names[] = {"native.module_call", "native.event", "native.error", "native.lifecycle", "native.network"};
        long long timestamp = 0;
        for (size_t i = 0; i < total; i++) {
            const jn *event = events->items[i];
            long long kind;
            long long duration;
            if (!snapshot_unsigned(event, "kindCode", &kind) || !snapshot_unsigned(event, "durationMicros", &duration)) {
                return NULL;
            }
            const jn *failed_value = event->type == JN_OBJECT ? jn_get(event, "failed") : NULL;
            bool failed = failed_value != NULL && failed_value->type == JN_TRUE;
            if (kind < 1 || kind > 5) {
                timeline_fail("Native timeline kindCode must be between 1 and 5");
                return NULL;
            }
            jn *args = jn_new(JN_OBJECT);
            jn_set(args, "failed", jn_bool(failed));
            if (kind == 5) {
                long long method;
                if (!snapshot_unsigned(event, "methodCode", &method)) {
                    return NULL;
                }
                if (method < 1 || method > 5) {
                    timeline_fail("Native network methodCode must be between 1 and 5");
                    return NULL;
                }
                jn_set(args, "method_code", jn_int(method));
                long long status;
                int present = snapshot_optional(event, "statusCode", &status);
                if (present < 0) {
                    return NULL;
                }
                if (present) {
                    if (status < 100 || status > 599) {
                        timeline_fail("Native network statusCode must be between 100 and 599");
                        return NULL;
                    }
                    jn_set(args, "status_code", jn_int(status));
                }
                static const struct { const char *source; const char *target; long long maximum; const char *error; } sizes[] = {
                    {"requestBytes", "request_bytes", 1048576, "Native network requestBytes exceeds its limit"},
                    {"responseBytes", "response_bytes", 921600, "Native network responseBytes exceeds its limit"},
                };
                for (size_t s = 0; s < 2; s++) {
                    long long bytes;
                    present = snapshot_optional(event, sizes[s].source, &bytes);
                    if (present < 0) {
                        return NULL;
                    }
                    if (present) {
                        if (bytes > sizes[s].maximum) {
                            timeline_fail(sizes[s].error);
                            return NULL;
                        }
                        jn_set(args, sizes[s].target, jn_int(bytes));
                    }
                }
            }
            jn_sort(args);
            jn *out = trace_event(names[kind - 1], "pam.native", "X", timestamp, 2);
            jn_set(out, "dur", jn_int(duration));
            jn_set(out, "args", args);
            jn_push(trace, out);
            long long step = duration > 1 ? duration : 1;
            if (timestamp > LLONG_MAX - step) {
                return NULL; /* PHP overflows to float here */
            }
            timestamp += step;
        }
    } else {
        static const char *const fields[][2] = {
            {"totalCommands", "total_commands"}, {"failedCommands", "failed_commands"},
            {"activeCommands", "active_commands"}, {"averageCommandMicroseconds", "average_command_microseconds"},
            {"primaryWorkerGeneration", "primary_worker_generation"}, {"parallelWorkers", "parallel_workers"},
            {"eventCursor", "event_cursor"},
        };
        jn *args = jn_new(JN_OBJECT);
        for (size_t i = 0; i < 7; i++) {
            long long value;
            if (!snapshot_unsigned(snapshot, fields[i][0], &value)) {
                return NULL;
            }
            jn_set(args, fields[i][1], jn_int(value));
        }
        jn_sort(args);
        jn *event = trace_event("desktop.runtime", "pam.desktop", "C", 0, 3);
        jn_set(event, "args", args);
        jn_push(trace, event);
    }
    jn *document = jn_new(JN_OBJECT);
    jn_set(document, "schemaVersion", jn_int(1));
    jn_set(document, "sourceSurfaceCode", jn_int(surface));
    jn_set(document, "capturedAtUnixMs", jn_int(captured));
    jn_set(document, "displayTimeUnit", jn_str("ms"));
    jn_set(document, "traceEvents", trace);
    return document;
}

int cn_cmd_timeline(char **arguments, int count)
{
    const char *input = NULL;
    const char *output = NULL;
    for (int i = 0; i < count; i++) {
        const char *argument = arguments[i];
        if (strcmp(argument, "--output") == 0) {
            if (i + 1 >= count) {
                return cn_fail(CN_E_COMMAND, "--output requires a path");
            }
            output = arguments[++i];
        } else if (argument[0] == '-' && strcmp(argument, "-") != 0) {
            return cn_fail(CN_E_COMMAND, "unknown timeline option: %s", argument);
        } else if (input == NULL) {
            input = argument;
        } else {
            return cn_fail(CN_E_COMMAND, "timeline accepts one diagnostic snapshot");
        }
    }
    if (input == NULL) {
        return cn_fail(CN_E_COMMAND, "timeline requires a diagnostic snapshot path or - for standard input");
    }
    if (strcmp(input, "-") == 0 || !cn_plain_path(input) || (output != NULL && !cn_plain_path(output))) {
        return CN_FALLBACK;
    }
    struct stat info;
    if (lstat(input, &info) != 0) {
        return cn_fail(CN_E_COMMAND, "cannot inspect %s: %s", input, cn_os_error(input));
    }
    if (!S_ISREG(info.st_mode) || info.st_size > 1048576) {
        return cn_fail(CN_E_COMMAND, "diagnostic snapshot must be a regular file no larger than 1 MiB");
    }
    size_t length;
    char *text = cn_read_file(input, &length, SIZE_MAX / 2);
    if (text == NULL) {
        return CN_FALLBACK;
    }
    jn *snapshot = jn_parse(text, length, 128);
    free(text);
    if (snapshot == NULL) {
        return CN_FALLBACK;
    }
    timeline_error = NULL;
    jn *trace = timeline_export(snapshot);
    if (trace == NULL) {
        return timeline_error == NULL ? CN_FALLBACK : cn_fail_message(CN_E_COMMAND, timeline_error, strlen(timeline_error));
    }
    cn_buf json = {0};
    if (!jn_encode(&json, trace, true)) {
        return CN_FALLBACK;
    }
    cn_puts(&json, "\n");
    if (output == NULL) {
        cn_put(&cn_out, json.data, json.length);
        return 0;
    }
    int fd = open(output, O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, 0666);
    if (fd < 0) {
        if (cn_exists(output)) {
            return cn_fail(CN_E_COMMAND, "cannot create timeline %s: File exists (os error 17)", output);
        }
        char parent[4096];
        php_dirname(output, parent);
        return cn_fail(CN_E_COMMAND, "cannot create timeline %s: %s", output, cn_os_error(parent));
    }
    bool written = true;
    for (size_t done = 0; done < json.length && written;) {
        ssize_t n = write(fd, json.data + done, json.length - done);
        if (n < 0 && errno == EINTR) {
            continue;
        }
        if (n <= 0) {
            written = false;
        } else {
            done += (size_t) n;
        }
    }
    written = written && fsync(fd) == 0;
    close(fd);
    if (!written) {
        return cn_fail(CN_E_COMMAND, "cannot write timeline %s: write failed", output);
    }
    cn_printf(&cn_out, "Wrote bounded performance timeline to %s.\n", output);
    return 0;
}

/* ---- completion, extensions, logs ------------------------------------------ */

int cn_cmd_completion(char **arguments, int count)
{
    if (count > 1) {
        return cn_fail(CN_E_COMMAND, "completion accepts one shell");
    }
    if (count == 1) {
        static const char *const shells[] = {"bash", "zsh", "fish", "powershell"};
        for (size_t i = 0; i < 4; i++) {
            if (strcmp(arguments[0], shells[i]) == 0) {
                return CN_FALLBACK; /* the scripts: cli_text.c */
            }
        }
    }
    return cn_fail(CN_E_COMMAND, "completion requires bash, zsh, fish, or powershell");
}

int cn_cmd_extensions(char **arguments, int count)
{
    bool json = false;
    bool toml = false;
    bool target = false;
    for (int i = 0; i < count; i++) {
        const char *argument = arguments[i];
        if (strcmp(argument, "--no-dev") == 0) {
            continue;
        } else if (strcmp(argument, "--json") == 0) {
            json = true;
        } else if (strcmp(argument, "--toml") == 0) {
            toml = true;
        } else if (argument[0] == '-') {
            return cn_fail(CN_E_COMMAND, "unknown extensions option: %s", argument);
        } else if (!target) {
            target = true;
        } else {
            return cn_fail(CN_E_COMMAND, "extensions accepts at most one project path");
        }
    }
    if (json && toml) {
        return cn_fail(CN_E_COMMAND, "extensions --json and --toml are mutually exclusive");
    }
    return CN_FALLBACK; /* ExtensionProfile::derive */
}

/* Validate::name(): /^[A-Za-z0-9._-]+$/ (a final newline allowed), 1-64 bytes. */
static bool valid_application_name(const char *name)
{
    size_t length = strlen(name);
    size_t body = length > 0 && name[length - 1] == '\n' ? length - 1 : length;
    if (length == 0 || length > 64 || body == 0 || strcmp(name, ".") == 0 || strcmp(name, "..") == 0) {
        return false;
    }
    return strspn(name, "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-") == body;
}

/* mkdir($path, 0777, true) */
static bool make_directories(const char *path)
{
    char buffer[4096];
    if (snprintf(buffer, sizeof buffer, "%s", path) >= (int) sizeof buffer) {
        return false;
    }
    for (char *p = buffer + 1; *p != '\0'; p++) {
        if (*p == '/') {
            *p = '\0';
            if (mkdir(buffer, 0777) != 0 && errno != EEXIST) {
                return false;
            }
            *p = '/';
        }
    }
    return mkdir(buffer, 0777) == 0;
}

/* Paths::load(): the state directory with its secured subdirectories, or an
 * error message (CN_FALLBACK status for failures PHP words from the OS). */
static int manager_paths(char *base, size_t size)
{
    const char *state = getenv("PAM_MANAGER_STATE_DIR");
    const char *xdg = getenv("XDG_STATE_HOME");
    const char *home = getenv("HOME");
    if (state != NULL && state[0] != '\0') {
        snprintf(base, size, "%s", state);
    } else if (xdg != NULL && xdg[0] != '\0') {
        snprintf(base, size, "%s/pam", xdg);
    } else if (home != NULL && home[0] != '\0') {
        snprintf(base, size, "%s/.local/state/pam", home);
    } else {
        return cn_fail(CN_E_COMMAND, "cannot locate PAM state; set XDG_STATE_HOME");
    }
    static const char *const directories[] = {"applications", "runtime", "logs", "deployments", "traffic", "history"};
    for (size_t i = 0; i < 6; i++) {
        char path[4096];
        if (snprintf(path, sizeof path, "%s/%s", base, directories[i]) >= (int) sizeof path) {
            return CN_FALLBACK;
        }
        if (!cn_is_dir(path) && !make_directories(path) && !cn_is_dir(path)) {
            return CN_FALLBACK;
        }
        if (cn_is_link(path) || chmod(path, 0700) != 0) {
            return CN_FALLBACK;
        }
    }
    return 0;
}

/* Logs::run() and Manager::logs() up to Records::byName(): the errors before
 * an existing record is read. */
int cn_cmd_logs(char **arguments, int count)
{
    if (count == 0 || arguments[0][0] == '-') {
        if (cn_exists("logs") || cn_is_link("logs")) {
            return CN_FALLBACK;
        }
        return cn_fail(CN_E_SCRIPT_UNAVAILABLE, "cannot open logs: No such file or directory (os error 2)");
    }
    const char *name = NULL;
    for (int i = 0; i < count; i++) {
        const char *argument = arguments[i];
        if (strcmp(argument, "--lines") == 0 || strcmp(argument, "--query") == 0) {
            const char *value = i + 1 < count ? arguments[++i] : NULL;
            if (value == NULL) {
                return cn_fail(CN_E_COMMAND, "%s requires a value", argument);
            }
            if (!cn_utf8_valid(value, strlen(value))) {
                return cn_fail(CN_E_COMMAND, "%s requires UTF-8", argument);
            }
            if (argument[2] == 'l') {
                if (strchr(value, '\n') != NULL) {
                    return CN_FALLBACK;
                }
                if (parse_unsigned(value, false) <= 0) {
                    return cn_fail(CN_E_COMMAND, "--lines requires a positive integer");
                }
            }
        } else if (strcmp(argument, "--errors") == 0 || strcmp(argument, "--both") == 0 || strcmp(argument, "--follow") == 0
            || strcmp(argument, "-f") == 0 || strcmp(argument, "--json") == 0 || strcmp(argument, "--include-rotated") == 0) {
            continue;
        } else if (argument[0] == '-') {
            return cn_fail(CN_E_COMMAND, "unknown logs option: %s", argument);
        } else if (name != NULL) {
            return cn_fail(CN_E_COMMAND, "logs accepts one application name");
        } else {
            name = argument;
        }
    }
    if (name == NULL) {
        return cn_fail(CN_E_COMMAND, "logs requires an application name");
    }
    if (!valid_application_name(name)) {
        return cn_fail(CN_E_COMMAND, "application name must contain 1-64 ASCII letters, digits, '.', '-' or '_'");
    }
    char base[4096];
    int status = manager_paths(base, sizeof base);
    if (status != 0) {
        return status;
    }
    char *record = cn_strdup_printf("%s/applications/%s.json", base, name);
    struct stat info;
    if (lstat(record, &info) == 0) {
        free(record);
        return CN_FALLBACK; /* the record and the logs */
    }
    const char *reason = errno == ENOENT ? "No such file or directory (os error 2)"
        : errno == EACCES ? "Permission denied (os error 13)"
        : errno == ENOTDIR ? "Not a directory (os error 20)" : NULL;
    if (reason == NULL) {
        free(record);
        return CN_FALLBACK;
    }
    status = cn_fail(CN_E_COMMAND, "cannot read application record %s: %s", record, reason);
    free(record);
    return status;
}
