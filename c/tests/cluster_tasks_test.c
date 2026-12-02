/*
 * Unit test of the task client (src/tasks.c) against a fake task pool: a
 * loopback HTTP server that answers each task with its payload reversed.
 * Payload "sleep:<ms>:<text>" waits first, "fail:" answers 500, "chunk:"
 * answers with chunked encoding.
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <netinet/in.h>
#include <pthread.h>
#include <signal.h>
#include <stdatomic.h>
#include <stdbool.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/wait.h>
#include <time.h>
#include <unistd.h>

#include "../../native/pam_shared.h"

int pamc_tasks_available(void);
int pamc_tasks_resolve(const pam_shared_bytes *payloads, size_t count, uint64_t wait_ms, pam_shared_bytes *results,
                       char **error);
int pamc_tasks_dispatch(const pam_shared_bytes *payloads, size_t count, char **error);
size_t pamc_tasks_flush(uint64_t timeout_ms);

static const char token[] = "0123456789abcdef0123456789abcdef";
static atomic_int dispatched;
static atomic_int bad_tokens;
static int failures;

#define CHECK(condition)                                                                 \
    do {                                                                                 \
        if (!(condition)) {                                                              \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition); \
            failures++;                                                                  \
        }                                                                                \
    } while (0)

static uint64_t now_ms(void)
{
    struct timespec now;
    clock_gettime(CLOCK_MONOTONIC, &now);
    return (uint64_t) now.tv_sec * 1000u + (uint64_t) now.tv_nsec / 1000000u;
}

static void *serve_connection(void *argument)
{
    int fd = (int) (intptr_t) argument;
    char request[65536];
    size_t length = 0;
    char *body = NULL;
    size_t content_length = 0;
    for (;;) {
        ssize_t got = recv(fd, request + length, sizeof request - 1 - length, 0);
        if (got <= 0) {
            close(fd);
            return NULL;
        }
        length += (size_t) got;
        request[length] = '\0';
        char *end = strstr(request, "\r\n\r\n");
        if (end != NULL) {
            char *header = strcasestr(request, "content-length:");
            content_length = header != NULL ? strtoul(header + 15, NULL, 10) : 0;
            body = end + 4;
            if ((size_t) (request + length - body) >= content_length) {
                break;
            }
        }
    }
    char expected[128];
    snprintf(expected, sizeof expected, "x-pam-task-token: %s\r\n", token);
    if (strstr(request, expected) == NULL) {
        atomic_fetch_add(&bad_tokens, 1);
    }
    if (strstr(request, "x-pam-task: dispatch\r\n") != NULL) {
        atomic_fetch_add(&dispatched, 1);
    }
    body[content_length] = '\0';
    char *text = body;
    if (strncmp(text, "sleep:", 6) == 0) {
        long ms = strtol(text + 6, &text, 10);
        text++;
        struct timespec pause = {ms / 1000, (ms % 1000) * 1000000L};
        nanosleep(&pause, NULL);
    }
    char response[70000];
    int n;
    if (strncmp(text, "fail:", 5) == 0) {
        n = snprintf(response, sizeof response,
                     "HTTP/1.1 500 Internal Server Error\r\ncontent-length: 4\r\nconnection: close\r\n\r\nnope");
    } else {
        size_t size = strlen(text);
        char reversed[65536];
        for (size_t i = 0; i < size; i++) {
            reversed[i] = text[size - 1 - i];
        }
        reversed[size] = '\0';
        if (strncmp(text, "chunk:", 6) == 0) {
            size_t half = size / 2;
            n = snprintf(response, sizeof response,
                         "HTTP/1.1 200 OK\r\ntransfer-encoding: chunked\r\n\r\n%zx\r\n%.*s\r\n%zx\r\n%s\r\n0\r\n\r\n", half,
                         (int) half, reversed, size - half, reversed + half);
        } else {
            n = snprintf(response, sizeof response, "HTTP/1.1 200 OK\r\ncontent-length: %zu\r\n\r\n%s", size, reversed);
        }
    }
    send(fd, response, (size_t) n, MSG_NOSIGNAL);
    close(fd);
    return NULL;
}

static void *serve(void *argument)
{
    int listener = (int) (intptr_t) argument;
    for (;;) {
        int fd = accept(listener, NULL, NULL);
        if (fd < 0) {
            continue;
        }
        pthread_t thread;
        pthread_create(&thread, NULL, serve_connection, (void *) (intptr_t) fd);
        pthread_detach(thread);
    }
    return NULL;
}

static int start_pool(uint16_t *port)
{
    int fd = socket(AF_INET, SOCK_STREAM, 0);
    struct sockaddr_in address = {.sin_family = AF_INET, .sin_addr.s_addr = htonl(INADDR_LOOPBACK)};
    socklen_t length = sizeof address;
    if (fd < 0 || bind(fd, (struct sockaddr *) &address, sizeof address) != 0 || listen(fd, 64) != 0
        || getsockname(fd, (struct sockaddr *) &address, &length) != 0) {
        return -1;
    }
    *port = ntohs(address.sin_port);
    return fd;
}

static pam_shared_bytes bytes(const char *text)
{
    return (pam_shared_bytes){(const unsigned char *) text, strlen(text)};
}

static bool equals(const pam_shared_bytes *value, const char *text)
{
    return value->data != NULL && value->length == strlen(text) && memcmp(value->data, text, value->length) == 0;
}

/* Runs `test` in a child (the client caches its endpoint per process). */
static void in_child(void (*test)(void))
{
    pid_t pid = fork();
    if (pid == 0) {
        test();
        _exit(failures == 0 ? 0 : 1);
    }
    int status = 0;
    waitpid(pid, &status, 0);
    CHECK(WIFEXITED(status) && WEXITSTATUS(status) == 0);
}

static void no_pool(void)
{
    unsetenv("PAM_TASK_ADDRESS");
    CHECK(pamc_tasks_available() == 0);
    char *error = NULL;
    pam_shared_bytes payload = bytes("x"), result;
    CHECK(pamc_tasks_resolve(&payload, 1, 10, &result, &error) == -1);
    CHECK(error != NULL && strcmp(error, "this PAM cluster has no task workers (--task-workers)") == 0);
    free(error);
}

static void task_worker_never_sends_to_itself(void)
{
    setenv("PAM_TASK_WORKER", "1", 1);
    CHECK(pamc_tasks_available() == 0);
}

static void unreachable_pool(void)
{
    uint16_t port;
    int fd = start_pool(&port);
    close(fd); /* nothing listens there any more */
    char address[32];
    snprintf(address, sizeof address, "127.0.0.1:%u", port);
    setenv("PAM_TASK_ADDRESS", address, 1);
    CHECK(pamc_tasks_available() == 1);
    char *error = NULL;
    pam_shared_bytes payload = bytes("x"), result;
    uint64_t started = now_ms();
    CHECK(pamc_tasks_resolve(&payload, 1, 5000, &result, &error) == -1);
    CHECK(error != NULL && strstr(error, "cannot reach the task workers: Connection refused") == error);
    CHECK(now_ms() - started < 3000); /* retried for about a second, then failed */
    free(error);
    error = NULL;
    CHECK(pamc_tasks_dispatch(&payload, 1, &error) == -1);
    CHECK(error != NULL && strncmp(error, "cannot reach the task workers", 29) == 0);
    free(error);
    CHECK(pamc_tasks_flush(1000) == 0);
}

int main(void)
{
    signal(SIGPIPE, SIG_IGN);
    setenv("PAM_TASK_TOKEN", token, 1);
    in_child(no_pool);
    in_child(task_worker_never_sends_to_itself);
    in_child(unreachable_pool);

    uint16_t port;
    int listener = start_pool(&port);
    CHECK(listener >= 0);
    char address[32];
    snprintf(address, sizeof address, "127.0.0.1:%u", port);
    setenv("PAM_TASK_ADDRESS", address, 1);
    pthread_t server;
    pthread_create(&server, NULL, serve, (void *) (intptr_t) listener);
    pthread_detach(server);

    CHECK(pamc_tasks_available() == 1);

    /* concurrent resolve: three 200 ms tasks finish together */
    pam_shared_bytes payloads[3] = {bytes("sleep:200:abc"), bytes("sleep:200:hello"), bytes("chunk:xyz")};
    pam_shared_bytes results[3];
    char *error = NULL;
    uint64_t started = now_ms();
    CHECK(pamc_tasks_resolve(payloads, 3, 5000, results, &error) == 0);
    uint64_t elapsed = now_ms() - started;
    CHECK(elapsed < 450);
    CHECK(equals(&results[0], "cba"));
    CHECK(equals(&results[1], "olleh"));
    CHECK(equals(&results[2], "zyx:knuhc"));
    for (int i = 0; i < 3; i++) {
        free((void *) results[i].data);
    }

    /* empty result is a finished task, not a pending one */
    pam_shared_bytes empty = bytes("");
    CHECK(pamc_tasks_resolve(&empty, 1, 5000, results, &error) == 0);
    CHECK(results[0].data != NULL && results[0].length == 0);
    free((void *) results[0].data);

    /* a task still running at the end of the wait is pending (NULL) */
    pam_shared_bytes slow[2] = {bytes("sleep:300:late"), bytes("now")};
    CHECK(pamc_tasks_resolve(slow, 2, 100, results, &error) == 0);
    CHECK(results[0].data == NULL);
    CHECK(equals(&results[1], "won"));
    free((void *) results[1].data);

    /* a failed task fails the whole call */
    pam_shared_bytes failing[2] = {bytes("fine"), bytes("fail:")};
    CHECK(pamc_tasks_resolve(failing, 2, 5000, results, &error) == -1);
    CHECK(error != NULL && strcmp(error, "task worker answered 500 Internal Server Error") == 0);
    free(error);
    error = NULL;

    /* dispatch returns once connected; flush waits for delivery */
    pam_shared_bytes jobs[2] = {bytes("sleep:150:one"), bytes("sleep:150:two")};
    started = now_ms();
    CHECK(pamc_tasks_dispatch(jobs, 2, &error) == 0);
    CHECK(now_ms() - started < 120);
    CHECK(pamc_tasks_flush(5000) == 0);
    CHECK(atomic_load(&dispatched) == 2);
    CHECK(atomic_load(&bad_tokens) == 0);

    /* let the abandoned background task finish (no leak, no late write) */
    struct timespec pause = {0, 400 * 1000 * 1000};
    nanosleep(&pause, NULL);

    if (failures == 0) {
        printf("cluster_tasks_test: ok\n");
    }
    return failures == 0 ? 0 : 1;
}
