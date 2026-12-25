/*
 * Native process operation (port of run_native_process in src/server.rs).
 *
 * The child starts with posix_spawnp in its own process group, with stdin,
 * stdout and stderr on non-blocking pipes watched by the loop. Its exit is
 * watched through a pidfd (a short polling timer where pidfds are missing).
 * On timeout the group gets SIGTERM, then SIGKILL after the termination grace
 * (100 ms unless the operation sets terminationGraceMs); on exit the group
 * gets SIGKILL so leftovers cannot hold the pipes open. The child is always
 * reaped, also when the request is cancelled first.
 *
 * Output past maxOutputBytes is dropped and reported as truncated. By default
 * the pipe is then closed (the child gets EPIPE, like Rust's take());
 * drainOverflow keeps reading and discarding instead, so a chatty child still
 * exits normally (Pam\Task\ProcessPool).
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <signal.h>
#include <spawn.h>
#include <stdlib.h>
#include <string.h>
#include <sys/syscall.h>
#include <sys/wait.h>
#include <unistd.h>

#include "jsondom.h"
#include "ops_internal.h"

#ifndef SYS_pidfd_open
#define SYS_pidfd_open 434
#endif

#define OUTPUT_LIMIT (64u << 20)
#define STDIN_LIMIT (64u << 20)
#define MAX_ARGUMENTS 4096
#define MAX_LIVE_PROCESSES 128
#define READ_CHUNK (64u * 1024)
#define READS_PER_EVENT 16
#define TERMINATE_GRACE_MS 100
#define MAX_TERMINATE_GRACE_MS 600000u
#define REAP_POLL_MS 5

extern char **environ;

typedef struct proc proc;

typedef struct output {
    proc *owner;
    int fd;
    pamc_watch watch;
    sbuf buffer;
} output;

struct proc {
    ops_head head;
    pid_t pid;
    int pidfd;
    pamc_watch pid_watch;
    pamc_timer timer;      /* timeout phases */
    pamc_timer reap_timer; /* polling fallback without pidfd */
    int phase;             /* 0 running, 1 SIGTERM sent, 2 SIGKILL sent */
    bool reaped, timed_out, released;
    bool drain_overflow;   /* keep reading past the limit, discarding */
    int status;
    size_t limit;
    uint64_t grace_ms;     /* SIGTERM -> SIGKILL on timeout */
    output out[2];         /* stdout, stderr */
    int in_fd;
    pamc_watch in_watch;
    unsigned char *input;
    size_t input_length, input_offset;
};

static size_t live_processes;

static void close_input(proc *p)
{
    if (p->in_fd >= 0) {
        pamc_watch_stop(&p->in_watch);
        close(p->in_fd);
        p->in_fd = -1;
    }
    free(p->input);
    p->input = NULL;
}

static void close_output(output *o)
{
    if (o->fd >= 0) {
        pamc_watch_stop(&o->watch);
        close(o->fd);
        o->fd = -1;
    }
}

static void free_proc(void *data)
{
    proc *p = data;
    free(p->out[0].buffer.data);
    free(p->out[1].buffer.data);
    free(p);
}

/* Drops every resource but the pid; frees the object once reaped. */
static void release(proc *p)
{
    pamc_timer_stop(&p->timer);
    close_input(p);
    close_output(&p->out[0]);
    close_output(&p->out[1]);
    if (!p->reaped || p->released) {
        return;
    }
    p->released = true;
    pamc_timer_stop(&p->reap_timer);
    if (p->pidfd >= 0) {
        pamc_watch_stop(&p->pid_watch);
        close(p->pidfd);
        p->pidfd = -1;
    }
    live_processes--;
    if (!pamc_release_later(free_proc, p)) {
        /* watches are stopped: the loop skips their pending events */
        free_proc(p);
    }
}

static void complete(proc *p)
{
    pamc_request *request = p->head.request;
    if (request == NULL) {
        release(p);
        return;
    }
    int kind = 1, exit_code = -1;
    if (p->timed_out) {
        kind = 2;
    } else if (p->status != -1 && WIFSIGNALED(p->status)) {
        kind = 3;
    }
    if (p->status != -1 && WIFEXITED(p->status)) {
        exit_code = WEXITSTATUS(p->status);
    }
    size_t stdout_length = p->out[0].buffer.length < p->limit ? p->out[0].buffer.length : p->limit;
    size_t stderr_length = p->out[1].buffer.length < p->limit ? p->out[1].buffer.length : p->limit;
    sbuf b = {0};
    sbuf_reserve(&b, (stdout_length + stderr_length) / 3 * 4 + 96);
    sbuf_printf(&b, "{\"kind\":%d,\"exitCode\":%d,\"stdoutTruncated\":%s,\"stderrTruncated\":%s,\"stdout\":\"",
                kind, exit_code, p->out[0].buffer.length > p->limit ? "true" : "false",
                p->out[1].buffer.length > p->limit ? "true" : "false");
    sbuf_base64(&b, (const unsigned char *) p->out[0].buffer.data, stdout_length);
    sbuf_puts(&b, "\",\"stderr\":\"");
    sbuf_base64(&b, (const unsigned char *) p->out[1].buffer.data, stderr_length);
    sbuf_puts(&b, "\"}");
    char *json = sbuf_finish(&b);
    p->head.request = NULL;
    release(p);
    ops_deliver(request, json);
}

static void maybe_complete(proc *p)
{
    if (p->reaped && p->out[0].fd < 0 && p->out[1].fd < 0) {
        complete(p);
    }
}

/* Reaps the child if it exited. Returns true once reaped. */
static bool try_reap(proc *p)
{
    siginfo_t info;
    memset(&info, 0, sizeof info);
    if (waitid(P_PID, (id_t) p->pid, &info, WEXITED | WNOHANG | WNOWAIT) != 0) {
        if (errno == EINTR) {
            return false;
        }
        /* ECHILD: somebody else reaped it (SIGCHLD ignored); nothing to wait for */
        p->status = -1;
    } else if (info.si_pid != p->pid) {
        return false;
    } else {
        /* the zombie still pins the group id: kill leftovers holding the pipes */
        kill(-p->pid, SIGKILL);
        int status = 0;
        while (waitpid(p->pid, &status, 0) < 0 && errno == EINTR) {
        }
        p->status = status;
    }
    p->reaped = true;
    pamc_timer_stop(&p->reap_timer);
    if (p->pidfd >= 0) {
        pamc_watch_stop(&p->pid_watch);
        close(p->pidfd);
        p->pidfd = -1;
    }
    close_input(p);
    return true;
}

static void after_reap(proc *p)
{
    if (p->head.request == NULL) {
        release(p);
    } else {
        maybe_complete(p);
    }
}

static void on_pidfd(pamc_watch *watch, uint32_t events)
{
    proc *p = watch->data;
    if (!p->reaped && try_reap(p)) {
        after_reap(p);
    }
}

static void on_reap_poll(pamc_timer *timer)
{
    proc *p = timer->data;
    if (p->reaped) {
        return;
    }
    if (try_reap(p)) {
        after_reap(p);
        return;
    }
    pamc_timer_start(timer, pamc_now_ms() + REAP_POLL_MS);
}

static void on_timeout(pamc_timer *timer)
{
    proc *p = timer->data;
    if (p->reaped) {
        /* exited, but an escaped descendant still holds a pipe: answer with what we have */
        close_output(&p->out[0]);
        close_output(&p->out[1]);
        maybe_complete(p);
        return;
    }
    if (p->phase == 0) {
        p->timed_out = true;
        p->phase = 1;
        kill(-p->pid, SIGTERM);
        pamc_timer_start(timer, pamc_now_ms() + p->grace_ms);
        return;
    }
    p->phase = 2;
    kill(-p->pid, SIGKILL);
    pamc_timer_start(timer, pamc_now_ms() + TERMINATE_GRACE_MS);
}

static void on_output(pamc_watch *watch, uint32_t events)
{
    output *o = watch->data;
    proc *p = o->owner;
    for (int i = 0; i < READS_PER_EVENT; i++) {
        size_t want = p->limit + 1 - o->buffer.length;
        if (want == 0) {
            if (!p->drain_overflow) {
                break; /* over the limit: stop reading, the child gets EPIPE like Rust's take() */
            }
            char discard[READ_CHUNK];
            ssize_t dropped = read(o->fd, discard, sizeof discard);
            if (dropped > 0) {
                if (i + 1 == READS_PER_EVENT) {
                    return;
                }
                continue;
            }
            if (dropped < 0 && errno == EINTR) {
                continue;
            }
            if (dropped < 0 && errno == EAGAIN) {
                return;
            }
            break; /* EOF or error */
        }
        if (want > READ_CHUNK) {
            want = READ_CHUNK;
        }
        sbuf_reserve(&o->buffer, want);
        if (o->buffer.failed) {
            o->buffer.length = 0; /* out of memory: report no output */
            break;
        }
        ssize_t got = read(o->fd, o->buffer.data + o->buffer.length, want);
        if (got > 0) {
            o->buffer.length += (size_t) got;
            if (i + 1 == READS_PER_EVENT) {
                return; /* fairness: the level-triggered watch fires again */
            }
            continue;
        }
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got < 0 && errno == EAGAIN) {
            return;
        }
        break; /* EOF or error */
    }
    close_output(o);
    maybe_complete(p);
}

static void on_input(pamc_watch *watch, uint32_t events)
{
    proc *p = watch->data;
    while (p->input_offset < p->input_length) {
        size_t left = p->input_length - p->input_offset;
        ssize_t wrote = write(p->in_fd, p->input + p->input_offset, left > (1u << 20) ? (1u << 20) : left);
        if (wrote > 0) {
            p->input_offset += (size_t) wrote;
            continue;
        }
        if (wrote < 0 && errno == EINTR) {
            continue;
        }
        if (wrote < 0 && errno == EAGAIN) {
            return;
        }
        break; /* EPIPE: the child closed stdin */
    }
    close_input(p);
}

static void cancel_proc(ops_head *head)
{
    proc *p = (proc *) head;
    if (!p->reaped) {
        kill(-p->pid, SIGKILL); /* not reaped yet: the group id is still ours */
    }
    release(p); /* frees once the pid watch reaps the child */
}

static char *spawn_error(const char *program, int error)
{
    char reason[160];
    ops_os_error(reason, sizeof reason, error);
    return ops_error_json("cannot start %s: %s", program, reason);
}

static bool set_nonblocking(int fd)
{
    int flags = fcntl(fd, F_GETFL);
    return flags >= 0 && fcntl(fd, F_SETFL, flags | O_NONBLOCK) == 0;
}

static void close_pair(int pair[2])
{
    for (int i = 0; i < 2; i++) {
        if (pair[i] >= 0) {
            close(pair[i]);
            pair[i] = -1;
        }
    }
}

uint64_t pamc_ops_process_grace_ms(const struct jnode *operation)
{
    const jnode *grace = jobj_get(operation, "terminationGraceMs");
    if (grace == NULL || grace->type != J_NUMBER) {
        return TERMINATE_GRACE_MS;
    }
    if (grace->integer < 0) {
        return 0;
    }
    return (uint64_t) grace->integer > MAX_TERMINATE_GRACE_MS ? MAX_TERMINATE_GRACE_MS : (uint64_t) grace->integer;
}

void ops_process_start(pamc_request *request, const struct jnode *operation, uint64_t timeout_ms)
{
    const jnode *list = jobj_get(operation, "arguments");
    size_t count = list != NULL && list->type == J_ARRAY ? list->length : 0;
    if (count == 0) {
        ops_answer_later(request, ops_error_json("native process requires a command"));
        return;
    }
    if (count > MAX_ARGUMENTS) {
        ops_answer_later(request, ops_error_json("native process has too many arguments"));
        return;
    }
    for (const jnode *a = list->first; a != NULL; a = a->next) {
        if (a->type != J_STRING) {
            ops_answer_later(request, ops_error_json("native process arguments must be strings"));
            return;
        }
        if (memchr(a->string, '\0', a->length) != NULL) {
            ops_answer_later(request, ops_error_json("native process arguments cannot contain NUL bytes"));
            return;
        }
    }
    const char *program = list->first->string;

    size_t limit = OUTPUT_LIMIT;
    const jnode *max = jobj_get(operation, "maxOutputBytes");
    if (max != NULL && max->type == J_NUMBER) {
        limit = max->integer < 1 ? 1 : (uint64_t) max->integer > OUTPUT_LIMIT ? OUTPUT_LIMIT : (size_t) max->integer;
    } else {
        limit = 8u << 20;
    }
    uint64_t timeout = timeout_ms;
    const jnode *delay = jobj_get(operation, "delayMicros");
    if (delay != NULL && delay->type == J_NUMBER) {
        uint64_t micros = delay->integer < 0 ? 0 : (uint64_t) delay->integer;
        uint64_t delay_ms = micros / 1000 + (micros % 1000 != 0);
        if (delay_ms < timeout) {
            timeout = delay_ms;
        }
    }
    if (live_processes >= MAX_LIVE_PROCESSES) {
        ops_answer_later(request, ops_error_json("too many native processes are running"));
        return;
    }

    proc *p = calloc(1, sizeof *p);
    char **argv = calloc(count + 1, sizeof *argv);
    if (p == NULL || argv == NULL) {
        free(p);
        free(argv);
        return; /* the operation timer answers */
    }
    p->pid = -1;
    p->pidfd = -1;
    p->in_fd = -1;
    p->out[0].fd = p->out[1].fd = -1;
    p->limit = limit;
    p->grace_ms = pamc_ops_process_grace_ms(operation);
    const jnode *drain = jobj_get(operation, "drainOverflow");
    p->drain_overflow = drain != NULL && drain->type == J_TRUE;

    size_t stdin_length = 0;
    const char *stdin_text = ops_json_string(operation, "stdin", &stdin_length);
    if (stdin_text != NULL && stdin_length > 0) {
        p->input = malloc(stdin_length / 4 * 3 + 1);
        if (p->input == NULL) {
            free(argv);
            free(p);
            return;
        }
        if (!ops_base64_decode(stdin_text, stdin_length, p->input, &p->input_length)) {
            free(p->input);
            free(argv);
            free(p);
            ops_answer_later(request, ops_error_json("native process stdin is invalid: Invalid input"));
            return;
        }
        if (p->input_length > STDIN_LIMIT) {
            free(p->input);
            free(argv);
            free(p);
            ops_answer_later(request, ops_error_json("native process stdin exceeds the 64 MiB limit"));
            return;
        }
    }
    size_t index = 0;
    for (const jnode *a = list->first; a != NULL; a = a->next) {
        argv[index++] = (char *) a->string;
    }

    int in_pipe[2] = {-1, -1}, out_pipe[2] = {-1, -1}, err_pipe[2] = {-1, -1};
    int error = 0;
    if (pipe2(in_pipe, O_CLOEXEC) != 0 || pipe2(out_pipe, O_CLOEXEC) != 0 || pipe2(err_pipe, O_CLOEXEC) != 0) {
        error = errno;
    } else if (!set_nonblocking(in_pipe[1]) || !set_nonblocking(out_pipe[0]) || !set_nonblocking(err_pipe[0])) {
        error = errno;
    }
    posix_spawn_file_actions_t actions;
    posix_spawnattr_t attributes;
    bool have_actions = false, have_attributes = false;
    if (error == 0) {
        error = posix_spawn_file_actions_init(&actions);
        have_actions = error == 0;
    }
    if (error == 0) {
        error = posix_spawnattr_init(&attributes);
        have_attributes = error == 0;
    }
    if (error == 0) {
        /* dup2 clears close-on-exec on the child's copies; everything else closes */
        error = posix_spawn_file_actions_adddup2(&actions, in_pipe[0], 0);
        if (error == 0) error = posix_spawn_file_actions_adddup2(&actions, out_pipe[1], 1);
        if (error == 0) error = posix_spawn_file_actions_adddup2(&actions, err_pipe[1], 2);
#ifdef __APPLE__
        /* POSIX_SPAWN_CLOEXEC_DEFAULT below closes everything else */
#else
        if (error == 0) error = posix_spawn_file_actions_addclosefrom_np(&actions, 3);
#endif
    }
    if (error == 0) {
        sigset_t none, all;
        sigemptyset(&none);
        sigfillset(&all);
        /* own process group (timeout kills only this child and its descendants),
         * clean signal mask and default dispositions (the worker ignores SIGPIPE) */
        short spawn_flags = POSIX_SPAWN_SETPGROUP | POSIX_SPAWN_SETSIGMASK | POSIX_SPAWN_SETSIGDEF;
#ifdef __APPLE__
        spawn_flags |= POSIX_SPAWN_CLOEXEC_DEFAULT;
#endif
        error = posix_spawnattr_setflags(&attributes, spawn_flags);
        if (error == 0) error = posix_spawnattr_setpgroup(&attributes, 0);
        if (error == 0) error = posix_spawnattr_setsigmask(&attributes, &none);
        if (error == 0) error = posix_spawnattr_setsigdefault(&attributes, &all);
    }
    pid_t pid = -1;
    if (error == 0) {
        error = posix_spawnp(&pid, program, &actions, &attributes, argv, environ);
    }
    if (have_actions) {
        posix_spawn_file_actions_destroy(&actions);
    }
    if (have_attributes) {
        posix_spawnattr_destroy(&attributes);
    }
    free(argv);
    if (error != 0) {
        close_pair(in_pipe);
        close_pair(out_pipe);
        close_pair(err_pipe);
        free(p->input);
        free(p);
        ops_answer_later(request, spawn_error(program, error));
        return;
    }
    close(in_pipe[0]);
    close(out_pipe[1]);
    close(err_pipe[1]);
    live_processes++;
    p->pid = pid;
    p->head = (ops_head) {.request = request, .cancel = cancel_proc};
    *pamc_request_ops_slot(request) = &p->head;

    pamc_timer_init(&p->timer, on_timeout, p);
    pamc_timer_init(&p->reap_timer, on_reap_poll, p);
    p->pidfd = (int) syscall(SYS_pidfd_open, pid, 0);
    if (p->pidfd >= 0) {
        fcntl(p->pidfd, F_SETFD, FD_CLOEXEC);
        pamc_watch_init(&p->pid_watch, p->pidfd, on_pidfd, p);
        if (pamc_watch_set(&p->pid_watch, PAMC_READ) != 0) {
            close(p->pidfd);
            p->pidfd = -1;
        }
    }
    if (p->pidfd < 0) {
        pamc_timer_start(&p->reap_timer, pamc_now_ms() + REAP_POLL_MS);
    }

    for (int i = 0; i < 2; i++) {
        output *o = &p->out[i];
        o->owner = p;
        o->fd = i == 0 ? out_pipe[0] : err_pipe[0];
        pamc_watch_init(&o->watch, o->fd, on_output, o);
        if (pamc_watch_set(&o->watch, PAMC_READ) != 0) {
            close_output(o); /* reported as empty output */
        }
    }
    p->in_fd = in_pipe[1];
    if (p->input_length == 0) {
        close_input(p);
    } else {
        pamc_watch_init(&p->in_watch, p->in_fd, on_input, p);
        if (pamc_watch_set(&p->in_watch, PAMC_WRITE) != 0) {
            close_input(p);
        }
    }
    /* the timeout counts from now, not from the loop's last clock reading */
    pamc_timer_start(&p->timer, timeout >= UINT64_MAX / 1000u ? UINT64_MAX : pamc_clock_after_us(timeout * 1000u));
}
