/* Unit tests of the C runtime's JSON log records (c/src/log_line.c). Run: make edge-test */
#define _GNU_SOURCE
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <unistd.h>

#include "jsondom.h"
#include "log_line.h"

#define CHECK(condition)                                                                                               \
    do {                                                                                                               \
        if (!(condition)) {                                                                                            \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition);                             \
            exit(1);                                                                                                   \
        }                                                                                                              \
    } while (0)

static char out[PAMC_LOG_LINE_MAX];

/* The formatted line has no terminating NUL: it goes to write(2) as is. */
static bool contains(const char *line, size_t length, const char *needle)
{
    return memmem(line, length, needle, strlen(needle)) != NULL;
}

/* One line: ends with the only newline, parses as JSON, is valid UTF-8. */
static void check_line(const char *line, size_t length, size_t cap)
{
    CHECK(length > 0 && length <= cap);
    CHECK(line[length - 1] == '\n');
    CHECK(memchr(line, '\n', length - 1) == NULL);
    jdoc doc;
    CHECK(jdoc_parse(&doc, line, length - 1));
    jdoc_free(&doc);
    for (size_t i = 0; i < length;) {
        unsigned char c = (unsigned char) line[i];
        size_t sequence = c < 0x80                ? 1
                          : c >= 0xC2 && c <= 0xDF ? 2
                          : c >= 0xE0 && c <= 0xEF ? 3
                          : c >= 0xF0 && c <= 0xF4 ? 4
                                                   : 0;
        CHECK(sequence > 0 && i + sequence <= length);
        for (size_t k = 1; k < sequence; k++) {
            CHECK(((unsigned char) line[i + k] & 0xC0) == 0x80);
        }
        i += sequence;
    }
}

static void test_watchdog_record_is_unchanged(void)
{
    pamc_log_field fields[] = {PAMC_LOG_TEXT("requestId", "8-33573-1"), PAMC_LOG_NUMBER("timeoutMs", 1000)};
    size_t length =
        pamc_log_line_format(out, sizeof out, "error", "php_request_timeout", fields, 2,
                             "a request exceeded its hard deadline; answered 504 and recycling this worker");
    const char *expected = "{\"level\":\"error\",\"event\":\"php_request_timeout\",\"requestId\":\"8-33573-1\","
                           "\"timeoutMs\":1000,\"message\":\"a request exceeded its hard deadline; answered 504 and "
                           "recycling this worker\"}\n";
    CHECK(length == strlen(expected));
    CHECK(memcmp(out, expected, length) == 0);
}

static void test_strings_are_escaped(void)
{
    const char *message = "quote \" backslash \\ tab \t newline \n bell \a vt \v del \x7f é \xff\xc3";
    size_t length = pamc_log_line_format(out, sizeof out, "warning", "e\"vent", NULL, 0, message);
    const char *expected = "{\"level\":\"warning\",\"event\":\"e\\\"vent\",\"message\":\"quote \\\" backslash \\\\ "
                           "tab \\t newline \\n bell \\u0007 vt \\u000b del \x7f \xc3\xa9 "
                           "\xef\xbf\xbd\xef\xbf\xbd\"}\n";
    CHECK(length == strlen(expected));
    CHECK(memcmp(out, expected, length) == 0);
    check_line(out, length, sizeof out);

    /* overlong, surrogate and above U+10FFFF forms are not UTF-8 */
    length = pamc_log_line_format(out, sizeof out, "error", "x", NULL, 0, "\xc0\xaf \xed\xa0\x80 \xf4\x90\x80\x80");
    CHECK(!contains(out, length, "\xc0") && !contains(out, length, "\xed\xa0") && !contains(out, length, "\xf4\x90"));
    check_line(out, length, sizeof out);
}

/* A message longer than a pipe write keeps the fields, is cut on a character, and says so. */
static void test_a_long_message_is_cut_to_one_pipe_write(void)
{
    static const char *const units[] = {"m", "\xc3\xa7", "\xe2\x80\xa6", "\xf0\x9f\x90\x98", "\"", "\n"};
    for (size_t u = 0; u < sizeof units / sizeof units[0]; u++) {
        for (size_t extra = 0; extra < 8; extra++) {
            static char message[3 * PAMC_LOG_LINE_MAX];
            size_t unit = strlen(units[u]), used = 0;
            for (size_t i = 0; i < extra; i++) {
                message[used++] = 'x'; /* shift the cut point across escapes and sequences */
            }
            while (used + unit < sizeof message) {
                memcpy(message + used, units[u], unit);
                used += unit;
            }
            message[used] = '\0';
            pamc_log_field fields[] = {PAMC_LOG_TEXT("requestId", "1-2-3"), PAMC_LOG_NUMBER("timeoutMs", 30000)};
            size_t length = pamc_log_line_format(out, sizeof out, "error", "php_request_timeout", fields, 2, message);
            check_line(out, length, sizeof out);
            CHECK(length > sizeof out - 8); /* cut close to the limit, not far below it */
            CHECK(contains(out, length, "\"requestId\":\"1-2-3\",\"timeoutMs\":30000,\"message\":\""));
            CHECK(memcmp(out + length - 20, "\",\"truncated\":true}\n", 20) == 0);
        }
    }
}

/* A field that does not fit whole is left out, never cut; the record says it was cut. */
static void test_a_field_that_does_not_fit_is_left_out(void)
{
    static char wide[PAMC_LOG_LINE_MAX];
    memset(wide, 'w', sizeof wide - 1);
    wide[sizeof wide - 1] = '\0';
    pamc_log_field fields[] = {PAMC_LOG_TEXT("wide", wide), PAMC_LOG_NUMBER("timeoutMs", 7)};
    size_t length = pamc_log_line_format(out, sizeof out, "error", "event", fields, 2, "short");
    check_line(out, length, sizeof out);
    CHECK(!contains(out, length, "\"wide\""));
    CHECK(contains(out, length, "\"timeoutMs\":7,\"message\":\"short\",\"truncated\":true}\n"));

    /* the smallest buffer still gives one valid line */
    char small[64];
    length = pamc_log_line_format(small, sizeof small, "error", "php_request_timeout", fields, 2, wide);
    check_line(small, length, sizeof small);
}

/*
 * pamc_log_line() hands the whole record to one write(2). On Linux a
 * SOCK_SEQPACKET socket keeps each write's boundary, so every read is one
 * write; elsewhere a pipe only shows the bytes.
 */
static void test_the_record_is_one_write(void)
{
    int fds[2];
#ifdef __linux__
    CHECK(socketpair(AF_UNIX, SOCK_SEQPACKET, 0, fds) == 0);
#else
    CHECK(pipe(fds) == 0);
#endif
    int saved = dup(STDERR_FILENO);
    CHECK(saved >= 0 && dup2(fds[1], STDERR_FILENO) == STDERR_FILENO);
    static char message[2 * PAMC_LOG_LINE_MAX];
    memset(message, 'a', sizeof message - 1);
    message[sizeof message - 1] = '\0';
    pamc_log_line("error", "first", NULL, 0, message);
    pamc_log_line("error", "second", NULL, 0, "done");
    CHECK(dup2(saved, STDERR_FILENO) == STDERR_FILENO);
    close(saved);
    close(fds[1]);

    static char got[4 * PAMC_LOG_LINE_MAX];
    const char *expected = "{\"level\":\"error\",\"event\":\"second\",\"message\":\"done\"}\n";
#ifdef __linux__
    ssize_t first = read(fds[0], got, sizeof got);
    CHECK(first > 0 && first <= PAMC_LOG_LINE_MAX);
    check_line(got, (size_t) first, PAMC_LOG_LINE_MAX);
    CHECK(contains(got, (size_t) first, "\"event\":\"first\""));
    ssize_t second = read(fds[0], got, sizeof got);
    CHECK(second == (ssize_t) strlen(expected) && memcmp(got, expected, (size_t) second) == 0);
#else
    size_t total = 0;
    for (ssize_t n; (n = read(fds[0], got + total, sizeof got - total)) > 0;) {
        total += (size_t) n;
    }
    const char *newline = memchr(got, '\n', total);
    CHECK(newline != NULL);
    size_t first = (size_t) (newline - got) + 1;
    check_line(got, first, PAMC_LOG_LINE_MAX);
    CHECK(total - first == strlen(expected) && memcmp(got + first, expected, total - first) == 0);
#endif
    close(fds[0]);
}

int main(void)
{
    test_watchdog_record_is_unchanged();
    test_strings_are_escaped();
    test_a_long_message_is_cut_to_one_pipe_write();
    test_a_field_that_does_not_fit_is_left_out();
    test_the_record_is_one_write();
    puts("log_line tests passed");
    return 0;
}
