/*
 * Stress-build probe (linked only with PAMC_PROBE=1, see mk/stress.mk).
 *
 * On SIGUSR2 the worker appends one line of loop and transport counters to
 * $PAMC_PROBE_FILE:
 *
 *   watches=N timers=N deferred=N releases=N iterations=N connections=N live=N
 *
 * The handler only reads plain counters and calls write(2), which is
 * async-signal-safe; the numbers may be one event batch stale, which is fine
 * for plateau checks. Nothing runs unless the variable is set.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <signal.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

#include "../../src/http1.h"
#include "../../src/loop.h"
#include "../../src/request.h"

static int probe_fd = -1;

static size_t put_u64(char *out, uint64_t value)
{
    char digits[24];
    size_t n = 0;
    do {
        digits[n++] = (char) ('0' + value % 10);
        value /= 10;
    } while (value != 0);
    for (size_t i = 0; i < n; i++) {
        out[i] = digits[n - 1 - i];
    }
    return n;
}

static size_t put_field(char *out, const char *name, uint64_t value)
{
    size_t length = strlen(name);
    memcpy(out, name, length);
    out[length++] = '=';
    length += put_u64(out + length, value);
    out[length++] = ' ';
    return length;
}

static void on_probe(int number)
{
    (void) number;
    int saved = errno;
    pamc_loop_stats stats = pamc_loop_get_stats();
    char line[256];
    size_t n = 0;
    n += put_field(line + n, "watches", stats.watches);
    n += put_field(line + n, "timers", stats.timers);
    n += put_field(line + n, "deferred", stats.deferred);
    n += put_field(line + n, "releases", stats.pending_releases);
    n += put_field(line + n, "iterations", stats.iterations);
    n += put_field(line + n, "connections", pamc_http1_connections());
    n += put_field(line + n, "live", pamc_request_live());
    line[n - 1] = '\n';
    ssize_t ignored = write(probe_fd, line, n);
    (void) ignored;
    errno = saved;
}

__attribute__((constructor)) static void probe_install(void)
{
    const char *path = getenv("PAMC_PROBE_FILE");
    if (path == NULL || path[0] == '\0') {
        return;
    }
    probe_fd = open(path, O_WRONLY | O_CREAT | O_APPEND | O_CLOEXEC, 0600);
    if (probe_fd < 0) {
        return;
    }
    struct sigaction action = {.sa_handler = on_probe, .sa_flags = SA_RESTART};
    sigemptyset(&action.sa_mask);
    sigaction(SIGUSR2, &action, NULL);
}
