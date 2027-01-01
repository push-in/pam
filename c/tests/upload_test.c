/* Unit tests for streamed multipart uploads (c/src/upload.c). Run: make data-test */
#define _GNU_SOURCE
#include <dirent.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <sys/wait.h>
#include <unistd.h>

#include "upload.h"

#define CHECK(condition)                                                                                               \
    do {                                                                                                               \
        if (!(condition)) {                                                                                            \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition);                             \
            exit(1);                                                                                                   \
        }                                                                                                              \
    } while (0)

/* PHP stand-ins: a tiny registry of uploaded files. */
static char registered[32][512];
static int registered_count;
static bool refuse_registration;

int pam_php_register_upload(const char *path, size_t path_length)
{
    if (refuse_registration || registered_count >= 32) {
        return -1;
    }
    snprintf(registered[registered_count++], 512, "%.*s", (int) path_length, path);
    return 0;
}

int pam_php_release_upload(const char *path, size_t path_length)
{
    for (int i = 0; i < registered_count; i++) {
        if (strlen(registered[i]) == path_length && memcmp(registered[i], path, path_length) == 0) {
            registered[i][0] = '\0';
            return 1;
        }
    }
    return 0;
}

static char directory[256];

static size_t temporary_files(void)
{
    DIR *dir = opendir(directory);
    size_t count = 0;
    struct dirent *entry;
    while ((entry = readdir(dir)) != NULL) {
        count += strncmp(entry->d_name, "php-pam-", 8) == 0;
    }
    closedir(dir);
    return count;
}

static pamc_upload *begin(const char *content_type, bool has_length, uint64_t length, bool chunked)
{
    pamc_header_view headers[1] = {{"content-type", 12, content_type, strlen(content_type)}};
    pamc_request_input head = {.method = "POST", .method_length = 4, .target = "/u", .target_length = 2, .headers = headers,
                               .header_count = 1, .protocol_version = "1.1", .scheme = "http", .remote_address = "127.0.0.1"};
    CHECK(pamc_upload_applies(&head));
    pamc_upload *u = pamc_upload_begin(&head, has_length, length, chunked);
    CHECK(u != NULL);
    return u;
}

/* Feeds `body` in slices of `step` bytes; returns the final state. */
static pamc_upload_state feed(pamc_upload *u, const char *body, size_t length, size_t step)
{
    size_t at = 0;
    pamc_upload_state state = PAMC_UPLOAD_MORE;
    while (at < length && state == PAMC_UPLOAD_MORE) {
        size_t slice = length - at < step ? length - at : step, consumed = 0;
        state = pamc_upload_feed(u, body + at, slice, &consumed);
        at += consumed;
        if (state == PAMC_UPLOAD_MORE) {
            CHECK(consumed == slice);
        }
    }
    if (state == PAMC_UPLOAD_MORE) {
        size_t consumed = 0;
        state = pamc_upload_feed(u, "", 0, &consumed);
    }
    return state;
}

static const char *json(pamc_upload *u) { return pamc_upload_input(u)->multipart_json; }

static char *build_body(size_t file_bytes, size_t *length)
{
    const char *head = "preamble ignored\r\n--B\r\nContent-Disposition: form-data; name=\"title\"\r\n\r\nhello world & more\r\n"
                       "--B\r\nContent-Disposition: form-data; name=\"doc\"; filename=\"dir/a \\\"q\\\".txt\"\r\n"
                       "Content-Type: text/plain\r\n\r\n";
    const char *tail = "\r\n--B\r\nContent-Disposition: form-data; name=\"empty\"; filename=\"\"\r\n\r\n\r\n--B--\r\nepilogue";
    size_t total = strlen(head) + file_bytes + strlen(tail);
    char *body = malloc(total);
    memcpy(body, head, strlen(head));
    for (size_t i = 0; i < file_bytes; i++) {
        body[strlen(head) + i] = (char) ('a' + i % 26);
    }
    memcpy(body + strlen(head) + file_bytes, tail, strlen(tail));
    *length = total;
    return body;
}

static void test_fields_and_files(size_t step)
{
    size_t length;
    char *body = build_body(100000, &length);
    pamc_upload *u = begin("multipart/form-data; boundary=B", true, length, false);
    CHECK(feed(u, body, length, step) == PAMC_UPLOAD_DONE);
    const char *text = json(u);
    CHECK(strstr(text, "\"fields\":\"title=hello%20world%20%26%20more\"") != NULL);
    CHECK(strstr(text, "\"field\":\"doc\",\"name\":\"a \\\"q\\\".txt\",\"fullPath\":\"dir/a \\\"q\\\".txt\",\"type\":\"text/plain\"") != NULL);
    CHECK(strstr(text, "\"error\":0,\"size\":100000}") != NULL);
    CHECK(strstr(text, "\"field\":\"empty\",\"name\":\"\",\"fullPath\":\"\",\"type\":\"\",\"tmpName\":\"\",\"error\":4,\"size\":0}") != NULL);
    CHECK(strstr(text, "\"postLimitExceeded\":false}") != NULL);
    CHECK(temporary_files() == 1);
    /* the file holds exactly the part's bytes */
    const char *tmp = strstr(text, "\"tmpName\":\"") + 11;
    char path[512];
    snprintf(path, sizeof path, "%.*s", (int) (strchr(tmp, '"') - tmp), tmp);
    struct stat info;
    CHECK(stat(path, &info) == 0 && info.st_size == 100000 && (info.st_mode & 0777) == 0600);
    CHECK(pamc_upload_register(u));
    pamc_upload_end(u);
    CHECK(temporary_files() == 0);
    free(body);
}

static void test_limits(void)
{
    pamc_upload_limits limits = *pamc_upload_get_limits();
    pamc_upload_limits strict = limits;
    strict.max_file_bytes = 1000;
    strict.max_files = 1;
    pamc_upload_set_limits(&strict);
    const char *body = "--B\r\nContent-Disposition: form-data; name=\"a\"; filename=\"a\"\r\n\r\n"
                       "xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx" /* 100 */
                       "\r\n--B\r\nContent-Disposition: form-data; name=\"b\"; filename=\"b\"\r\n\r\nskipped\r\n--B--\r\n";
    pamc_upload *u = begin("multipart/form-data; boundary=\"B\"", true, strlen(body), false);
    CHECK(feed(u, body, strlen(body), 7) == PAMC_UPLOAD_DONE);
    CHECK(strstr(json(u), "\"field\":\"b\"") == NULL); /* beyond max_file_uploads */
    CHECK(strstr(json(u), "\"error\":0,\"size\":100}") != NULL);
    pamc_upload_end(u);

    /* upload_max_filesize, then MAX_FILE_SIZE (only when smaller) */
    char big[4000];
    int n = snprintf(big, sizeof big,
                     "--B\r\nContent-Disposition: form-data; name=\"MAX_FILE_SIZE\"\r\n\r\n10\r\n"
                     "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"f\"\r\n\r\n%0500d\r\n--B--\r\n", 0);
    u = begin("multipart/form-data; boundary=B", true, (uint64_t) n, false);
    CHECK(feed(u, big, (size_t) n, 64) == PAMC_UPLOAD_DONE);
    CHECK(strstr(json(u), "\"tmpName\":\"\",\"error\":2,\"size\":0}") != NULL);
    CHECK(temporary_files() == 0);
    pamc_upload_end(u);
    /* PHP reads MAX_FILE_SIZE with strcasecmp() and strtoll() */
    static const struct {
        const char *name, *value;
        int error;
    } form_max[] = {{"MAX_FILE_SIZE", "10x", 2}, {"MAX_FILE_SIZE", " \t+10", 2}, {"MAX_FILE_SIZE", "-1", 2},
                    {"max_file_size", "10", 2},  {"MAX_FILE_SIZE", "x10", 0},     {"MAX_FILE_SIZE", "0", 0},
                    {"MAX_FILE_SIZE", "99999999999999999999999", 0}};
    for (size_t i = 0; i < sizeof form_max / sizeof *form_max; i++) {
        n = snprintf(big, sizeof big,
                     "--B\r\nContent-Disposition: form-data; name=\"%s\"\r\n\r\n%s\r\n"
                     "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"f\"\r\n\r\n%0500d\r\n--B--\r\n",
                     form_max[i].name, form_max[i].value, 0);
        u = begin("multipart/form-data; boundary=B", true, (uint64_t) n, false);
        CHECK(feed(u, big, (size_t) n, 64) == PAMC_UPLOAD_DONE);
        char expected[64];
        snprintf(expected, sizeof expected, "\"error\":%d,\"size\":%d}", form_max[i].error, form_max[i].error ? 0 : 500);
        CHECK(strstr(json(u), expected) != NULL);
        pamc_upload_end(u);
        CHECK(temporary_files() == 0);
    }
    n = snprintf(big, sizeof big,
                 "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"f\"\r\n\r\n%02000d\r\n--B--\r\n", 0);
    u = begin("multipart/form-data; boundary=B", true, (uint64_t) n, false);
    CHECK(feed(u, big, (size_t) n, 64) == PAMC_UPLOAD_DONE);
    CHECK(strstr(json(u), "\"error\":1,\"size\":0}") != NULL);
    pamc_upload_end(u);

    /* max parts */
    strict.max_parts = 2;
    pamc_upload_set_limits(&strict);
    const char *parts = "--B\r\nContent-Disposition: form-data; name=\"a\"\r\n\r\n1\r\n"
                        "--B\r\nContent-Disposition: form-data; name=\"b\"\r\n\r\n2\r\n"
                        "--B\r\nContent-Disposition: form-data; name=\"c\"\r\n\r\n3\r\n--B--\r\n";
    u = begin("multipart/form-data; boundary=B", true, strlen(parts), false);
    CHECK(feed(u, parts, strlen(parts), 5) == PAMC_UPLOAD_ERROR);
    const char *message;
    CHECK(pamc_upload_error(u, &message) == 400 && strstr(message, "too many parts") != NULL);
    pamc_upload_end(u);

    /* post_max_size by Content-Length: nothing parsed, body discarded */
    strict.max_parts = 0;
    strict.max_post_bytes = 50;
    pamc_upload_set_limits(&strict);
    u = begin("multipart/form-data; boundary=B", true, strlen(parts), false);
    CHECK(feed(u, parts, strlen(parts), 9) == PAMC_UPLOAD_DONE);
    CHECK(strcmp(json(u), "{\"fields\":\"\",\"files\":[],\"postLimitExceeded\":true}") == 0);
    pamc_upload_end(u);

    /* post_max_size while streaming (chunked): files written so far are deleted */
    strict.max_post_bytes = 3000;
    pamc_upload_set_limits(&strict);
    char chunked[8000];
    size_t used = 0;
    const char *head = "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"f\"\r\n\r\n";
    used += (size_t) sprintf(chunked + used, "%zx\r\n%s\r\n", strlen(head), head);
    for (int i = 0; i < 10; i++) {
        used += (size_t) sprintf(chunked + used, "1f4;ext=1\r\n%0500d\r\n", 0);
    }
    used += (size_t) sprintf(chunked + used, "0\r\nTrailer: x\r\n\r\nNEXT");
    strict.max_file_bytes = 0;
    pamc_upload_set_limits(&strict);
    u = begin("multipart/form-data; boundary=B", false, 0, true);
    size_t consumed = 0;
    CHECK(pamc_upload_feed(u, chunked, used, &consumed) == PAMC_UPLOAD_DONE);
    CHECK(consumed == used - 4); /* NEXT belongs to the next request */
    CHECK(strstr(json(u), "\"postLimitExceeded\":true") != NULL && temporary_files() == 0);
    pamc_upload_end(u);
    pamc_upload_set_limits(&limits);
}

static void test_chunked_and_eof(void)
{
    size_t length;
    char *body = build_body(5000, &length);
    char *chunked = malloc(length * 2 + 64);
    size_t used = 0;
    for (size_t at = 0; at < length; at += 777) {
        size_t slice = length - at < 777 ? length - at : 777;
        used += (size_t) sprintf(chunked + used, "%zX\r\n", slice);
        memcpy(chunked + used, body + at, slice);
        used += slice;
        memcpy(chunked + used, "\r\n", 2);
        used += 2;
    }
    memcpy(chunked + used, "0\r\n\r\n", 5);
    used += 5;
    for (size_t step = 1; step <= 4096; step *= 8) {
        pamc_upload *u = begin("multipart/form-data; boundary=B", false, 0, true);
        CHECK(feed(u, chunked, used, step) == PAMC_UPLOAD_DONE);
        CHECK(strstr(json(u), "\"error\":0,\"size\":5000}") != NULL);
        pamc_upload_end(u);
    }
    /* a client gone mid-upload: error and no temporary file */
    pamc_upload *u = begin("multipart/form-data; boundary=B", true, length, false);
    size_t consumed;
    CHECK(pamc_upload_feed(u, body, length / 2, &consumed) == PAMC_UPLOAD_MORE);
    CHECK(temporary_files() == 1);
    CHECK(pamc_upload_eof(u) == PAMC_UPLOAD_ERROR);
    CHECK(temporary_files() == 0);
    pamc_upload_end(u);
    /* the connection dropped without EOF handling: end() alone cleans up */
    u = begin("multipart/form-data; boundary=B", true, length, false);
    CHECK(pamc_upload_feed(u, body, length / 2, &consumed) == PAMC_UPLOAD_MORE);
    pamc_upload_end(u);
    CHECK(temporary_files() == 0);
    /* body ending inside a part (no closing delimiter): partial file */
    const char *cut = "--B\r\nContent-Disposition: form-data; name=\"f\"; filename=\"f\"\r\n\r\nabcdef";
    u = begin("multipart/form-data; boundary=B", true, strlen(cut), false);
    CHECK(feed(u, cut, strlen(cut), 3) == PAMC_UPLOAD_DONE);
    CHECK(strstr(json(u), "\"tmpName\":\"\",\"error\":3,\"size\":0}") != NULL && temporary_files() == 0);
    pamc_upload_end(u);
    /* malformed chunk */
    u = begin("multipart/form-data; boundary=B", false, 0, true);
    CHECK(pamc_upload_feed(u, "zz\r\n", 4, &consumed) == PAMC_UPLOAD_ERROR);
    pamc_upload_end(u);
    /* missing boundary: nothing parsed */
    u = begin("multipart/form-data", true, length, false);
    CHECK(feed(u, body, length, 1000) == PAMC_UPLOAD_DONE);
    CHECK(strcmp(json(u), "{\"fields\":\"\",\"files\":[],\"postLimitExceeded\":false}") == 0);
    pamc_upload_end(u);
    /* PHP refuses registration: files are deleted */
    u = begin("multipart/form-data; boundary=B", true, length, false);
    CHECK(feed(u, body, length, length) == PAMC_UPLOAD_DONE);
    refuse_registration = true;
    CHECK(!pamc_upload_register(u));
    refuse_registration = false;
    CHECK(temporary_files() == 0);
    pamc_upload_end(u);
    free(chunked);
    free(body);
}

static void test_moved_file_is_kept(void)
{
    size_t length;
    char *body = build_body(10, &length);
    registered_count = 0;
    pamc_upload *u = begin("multipart/form-data; boundary=B", true, length, false);
    CHECK(feed(u, body, length, length) == PAMC_UPLOAD_DONE && pamc_upload_register(u));
    CHECK(registered_count == 1);
    char moved[512];
    snprintf(moved, sizeof moved, "%s/moved.bin", directory);
    CHECK(rename(registered[0], moved) == 0);
    registered[0][0] = '\0'; /* move_uploaded_file() forgets it */
    pamc_upload_end(u);
    struct stat info;
    CHECK(stat(moved, &info) == 0 && info.st_size == 10);
    unlink(moved);
    free(body);
}

static void test_sweep(void)
{
    /* a file of a dead process of this namespace is swept; ours only on exit */
    pid_t dead = fork();
    if (dead == 0) {
        _exit(0);
    }
    waitpid(dead, NULL, 0);
    char ns[64] = "0";
    char link[64];
    ssize_t n = readlink("/proc/self/ns/pid", link, sizeof link - 1);
    size_t used = 0;
    for (ssize_t i = 0; i < n; i++) {
        if (link[i] >= '0' && link[i] <= '9') {
            ns[used++] = link[i];
        }
    }
    ns[used > 0 ? used : 1] = '\0';
    char path[512];
    snprintf(path, sizeof path, "%s/php-pam-%s-%d-orphan", directory, ns, (int) dead);
    FILE *file = fopen(path, "w");
    fclose(file);
    snprintf(path, sizeof path, "%s/php-pam-%s-%d-mine", directory, ns, (int) getpid());
    file = fopen(path, "w");
    fclose(file);
    CHECK(pamc_upload_sweep_orphans() == 1);
    CHECK(temporary_files() == 1);
    CHECK(pamc_upload_sweep_own() == 1);
    CHECK(temporary_files() == 0);
}

/* PHP's rfc1867 handler skips a file part whose name has brackets that do
 * not balance, or anything but "[" after a "]", and then every later file
 * part; text parts still go to treat_data. A name that only PHP's
 * php_register_variable_ex() drops ("[a]") is still stored and counted. */
static void test_malformed_file_names(size_t step)
{
    static const char *const malformed[] = {"a[b]c[d]", "a[b", "a[[b]]", "a[b][", "a]", "x[y]z"};
    for (size_t i = 0; i < sizeof malformed / sizeof *malformed; i++) {
        char body[1024];
        snprintf(body, sizeof body,
                 "--B\r\nContent-Disposition: form-data; name=\"ok[x]\"; filename=\"ok\"\r\n\r\nkept\r\n"
                 "--B\r\nContent-Disposition: form-data; name=\"%s\"; filename=\"bad\"\r\n\r\nskipped\r\n"
                 "--B\r\nContent-Disposition: form-data; name=\"t[x]\"\r\n\r\nvalue\r\n"
                 "--B\r\nContent-Disposition: form-data; name=\"later\"; filename=\"later\"\r\n\r\nskipped\r\n"
                 "--B\r\nContent-Disposition: form-data; name=\"none\"; filename=\"\"\r\n\r\n\r\n--B--\r\n",
                 malformed[i]);
        pamc_upload *u = begin("multipart/form-data; boundary=B", true, strlen(body), false);
        CHECK(feed(u, body, strlen(body), step) == PAMC_UPLOAD_DONE);
        const char *text = json(u);
        CHECK(strstr(text, "\"field\":\"ok[x]\"") != NULL);
        CHECK(strstr(text, "\"name\":\"bad\"") == NULL);
        CHECK(strstr(text, "\"field\":\"later\"") == NULL);
        CHECK(strstr(text, "\"field\":\"none\"") == NULL);
        CHECK(strstr(text, "=value\"") != NULL);
        CHECK(temporary_files() == 1);
        pamc_upload_end(u);
        CHECK(temporary_files() == 0);
    }

    const char *body = "--B\r\nContent-Disposition: form-data; name=\"[a]\"; filename=\"a\"\r\n\r\nstored\r\n"
                       "--B\r\nContent-Disposition: form-data; name=\"b[c][]\"; filename=\"b\"\r\n\r\nstored\r\n--B--\r\n";
    pamc_upload *u = begin("multipart/form-data; boundary=B", true, strlen(body), false);
    CHECK(feed(u, body, strlen(body), step) == PAMC_UPLOAD_DONE);
    CHECK(strstr(json(u), "\"field\":\"[a]\"") != NULL);
    CHECK(strstr(json(u), "\"field\":\"b[c][]\"") != NULL);
    CHECK(temporary_files() == 2);
    pamc_upload_end(u);
    CHECK(temporary_files() == 0);
}

static void test_part_media_types(size_t step)
{
    /* PHP's rfc1867 keeps the part's Content-Type up to the first ';' and drops only its leading spaces */
    const char *body = "--B\r\nContent-Disposition: form-data; name=\"p\"; filename=\"p\"\r\n"
                       "Content-Type: text/plain; charset=utf-8\r\n\r\nx\r\n"
                       "--B\r\nContent-Disposition: form-data; name=\"s\"; filename=\"s\"\r\n"
                       "Content-Type:   image/png  \r\n\r\nx\r\n"
                       "--B\r\nContent-Disposition: form-data; name=\"e\"; filename=\"e\"\r\n"
                       "Content-Type:\r\n\r\nx\r\n"
                       "--B\r\nContent-Disposition: form-data; name=\"c\"; filename=\"c\"\r\n"
                       "Content-Type:;a=b\r\n\r\nx\r\n--B--\r\n";
    pamc_upload *u = begin("multipart/form-data; boundary=B", true, strlen(body), false);
    CHECK(feed(u, body, strlen(body), step) == PAMC_UPLOAD_DONE);
    const char *text = json(u);
    CHECK(strstr(text, "\"field\":\"p\",\"name\":\"p\",\"fullPath\":\"p\",\"type\":\"text/plain\",") != NULL);
    CHECK(strstr(text, "\"field\":\"s\",\"name\":\"s\",\"fullPath\":\"s\",\"type\":\"image/png  \",") != NULL);
    CHECK(strstr(text, "\"field\":\"e\",\"name\":\"e\",\"fullPath\":\"e\",\"type\":\"\",") != NULL);
    CHECK(strstr(text, "\"field\":\"c\",\"name\":\"c\",\"fullPath\":\"c\",\"type\":\"\",") != NULL);
    pamc_upload_end(u);
    CHECK(temporary_files() == 0);
}

int main(void)
{
    snprintf(directory, sizeof directory, "%s/pamc-upload-test-XXXXXX", getenv("TMPDIR") != NULL ? getenv("TMPDIR") : "/tmp");
    CHECK(mkdtemp(directory) != NULL);
    setenv("TMPDIR", directory, 1);
    const char *config = "{\"port\":1,\"uploads\":{\"enabled\":true,\"maxFileBytes\":2097152,\"maxPostBytes\":8388608,"
                         "\"maxFiles\":20,\"maxParts\":1020,\"temporaryDirectory\":\"\"}}";
    pamc_upload_configure(config, strlen(config));
    test_fields_and_files(100000000);
    test_fields_and_files(1);
    test_fields_and_files(13);
    test_fields_and_files(4096);
    test_limits();
    test_malformed_file_names(1);
    test_malformed_file_names(4096);
    test_part_media_types(1);
    test_part_media_types(4096);
    test_chunked_and_eof();
    test_moved_file_is_kept();
    test_sweep();
    CHECK(pamc_upload_live() == 0);
    rmdir(directory);
    printf("upload_test: ok\n");
    return 0;
}
