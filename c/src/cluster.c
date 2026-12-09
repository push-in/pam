/*
 * Worker supervision for a booted process (post-boot zygote): the
 * application is already loaded, so every worker starts serving at once and
 * shares the parent's memory pages copy-on-write.
 *
 * The supervisor is the booted application, so the fork gets the care of the
 * post-boot zygote of `pam start` (prefork.c). Right after the script, before
 * the modules configure (pamc_cluster_prepare_fork, from main.c), the
 * `Pam\Fork` prepare hooks run and every socket the application left open is
 * disconnected: a worker reconnects instead of sharing a connection with its
 * siblings, while the sockets the modules open afterwards (the shared tables
 * server) stay. Each worker reopens its inherited files and runs the forked
 * hooks, which also give it its own WebSocket node id.
 *
 * A worker reports that it is ready, once its listener is up, by writing its
 * pid to a pipe. A worker that exits before it was ready (it could not listen
 * on the port, for example) stops the cluster with PAM-E004, as `pam start`
 * does: forking it again cannot free a busy port, and that loop never ended.
 * A worker that was ready is replaced, with crash-loop damping.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <signal.h>
#include <stdbool.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/wait.h>
#include <time.h>
#include <unistd.h>

#include "cluster.h"
#include "pamc.h"

static volatile sig_atomic_t supervisor_stop;

int pamc_cluster_ready_fd = -1;

static void on_supervisor_signal(int number)
{
    (void) number;
    supervisor_stop = 1;
}

void pamc_cluster_report_ready(void)
{
    if (pamc_cluster_ready_fd < 0) {
        return;
    }
    pid_t self = getpid();
    ssize_t written;
    do {
        /* sizeof(pid_t) <= PIPE_BUF: the write is atomic */
        written = write(pamc_cluster_ready_fd, &self, sizeof self);
    } while (written < 0 && errno == EINTR);
    close(pamc_cluster_ready_fd);
    pamc_cluster_ready_fd = -1;
}

/* Marks the workers whose readiness is in the pipe. A worker writes before it
 * can exit, so after waitpid() returns, its message is already readable. */
static void drain_ready(int fd, const pid_t *children, bool *ready, unsigned workers)
{
    for (;;) {
        pid_t pid;
        ssize_t got = read(fd, &pid, sizeof pid);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got != (ssize_t) sizeof pid) {
            return; /* EAGAIN: drained */
        }
        for (unsigned i = 0; i < workers; i++) {
            if (children[i] == pid) {
                ready[i] = true;
            }
        }
    }
}

int pamc_cluster_prepare_fork(void)
{
    int status = pamc_fork_run_phase("prepare", "before-fork");
    if (status != 0) {
        return pamc_fail(PAMC_E_CLUSTER, "before-fork hooks failed with status %d", status);
    }
    pamc_fork_disconnect_sockets(-1);
    return 0;
}

int pamc_cluster_run_workers(const pamc_server_config *config)
{
    unsigned workers = config->workers;
    pid_t *children = calloc(workers, sizeof(pid_t));
    bool *ready = calloc(workers, sizeof(bool));
    int ready_pipe[2] = {-1, -1};
    if (children == NULL || ready == NULL) {
        free(children);
        free(ready);
        return PAMC_EX_SOFTWARE;
    }
    if (pipe(ready_pipe) != 0) {
        free(children);
        free(ready);
        return pamc_fail(PAMC_E_CLUSTER, "cannot create the worker readiness pipe: %s", strerror(errno));
    }
    fcntl(ready_pipe[0], F_SETFL, fcntl(ready_pipe[0], F_GETFL) | O_NONBLOCK);
    fcntl(ready_pipe[0], F_SETFD, FD_CLOEXEC);
    fcntl(ready_pipe[1], F_SETFD, FD_CLOEXEC);
    struct sigaction action = {.sa_handler = on_supervisor_signal};
    sigemptyset(&action.sa_mask);
    sigaction(SIGINT, &action, NULL);
    sigaction(SIGTERM, &action, NULL);
    int shared_listener = -1;
#ifdef __APPLE__
    /* Darwin's SO_REUSEPORT does not balance a port between sockets (the
     * newest one gets every connection): the workers share one listener. */
    shared_listener = pamc_server_listen_socket(config);
    if (shared_listener < 0) {
        close(ready_pipe[0]);
        close(ready_pipe[1]);
        free(children);
        free(ready);
        return PAMC_EX_SOFTWARE;
    }
#endif
    int failed = 0;
    while (!supervisor_stop) {
        for (unsigned i = 0; i < workers && !supervisor_stop; i++) {
            if (children[i] > 0) {
                continue;
            }
            pid_t pid = fork();
            if (pid == 0) {
                free(children);
                free(ready);
                close(ready_pipe[0]);
                pamc_cluster_ready_fd = ready_pipe[1];
                pamc_worker_index = i;
                pamc_fork_reopen_files();
                pam_php_after_fork();
                int forked = pamc_fork_run_phase("forked", "after-fork");
                if (forked != 0) {
                    /* before readiness: the supervisor stops the cluster (PAM-E004) */
                    fprintf(stderr, "pam: worker initialization after fork failed: after-fork hooks failed with status %d\n",
                            forked);
                    fflush(NULL);
                    _exit(PAMC_EX_SOFTWARE);
                }
                int status = pamc_server_serve(config, shared_listener);
                fflush(NULL);
                _exit(status);
            }
            if (pid > 0) {
                children[i] = pid;
                ready[i] = false;
            }
        }
        int status;
        pid_t done = waitpid(-1, &status, 0);
        if (done < 0) {
            if (errno == EINTR) {
                continue;
            }
            break;
        }
        drain_ready(ready_pipe[0], children, ready, workers);
        for (unsigned i = 0; i < workers; i++) {
            if (children[i] != done) {
                continue;
            }
            children[i] = 0;
            if (supervisor_stop) {
                break;
            }
            if (!ready[i]) {
                char described[64];
                pamc_cluster_describe_status(status, described, sizeof described);
                failed = pamc_fail(PAMC_E_CLUSTER, "worker %u exited before readiness with %s", i + 1, described);
                supervisor_stop = 1;
                break;
            }
            struct timespec pause = {0, 50 * 1000 * 1000}; /* crash-loop damping */
            nanosleep(&pause, NULL);
        }
    }
    for (unsigned i = 0; i < workers; i++) {
        if (children[i] > 0) {
            kill(children[i], SIGTERM);
        }
    }
    for (unsigned i = 0; i < workers; i++) {
        if (children[i] > 0) {
            waitpid(children[i], NULL, 0);
        }
    }
    close(ready_pipe[0]);
    close(ready_pipe[1]);
    free(children);
    free(ready);
    fflush(NULL);
    _exit(failed); /* the supervisor never served: skip PHP shutdown hooks */
}
