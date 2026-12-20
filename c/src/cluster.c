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
 * A worker reports on a pipe once its listener is up, or the errno of the
 * listener it could not open. The supervisor prints "pam: serving" when the
 * first worker is ready, not before (Darwin: once the shared listener opens),
 * and PAM-E008 when every worker could not listen, as PAM 2.2.28 did for a
 * busy port. Before forking, the supervisor checks the port with a bind
 * without SO_REUSEPORT: the workers' SO_REUSEPORT listeners would otherwise
 * join another pam already serving it and split its traffic. Any other worker that exits before it was ready stops the
 * cluster with PAM-E004, as `pam start` does: forking it again cannot free a
 * busy port, and that loop never ended. A worker that was ready is replaced,
 * with crash-loop damping.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <poll.h>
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

/* A worker's report on the readiness pipe: listen_error is 0 once it is
 * ready, or the errno of the listener it could not open. */
typedef struct {
    pid_t pid;
    int listen_error;
} worker_report;

static bool write_report(int listen_error)
{
    if (pamc_cluster_ready_fd < 0) {
        return false;
    }
    worker_report report = {.pid = getpid(), .listen_error = listen_error};
    ssize_t written;
    do {
        /* sizeof(worker_report) <= PIPE_BUF: the write is atomic */
        written = write(pamc_cluster_ready_fd, &report, sizeof report);
    } while (written < 0 && errno == EINTR);
    close(pamc_cluster_ready_fd);
    pamc_cluster_ready_fd = -1;
    return written == (ssize_t) sizeof report;
}

void pamc_cluster_report_ready(void)
{
    (void) write_report(0);
}

bool pamc_cluster_report_listen_error(int os_error)
{
    return write_report(os_error);
}

/* Reads the reports in the pipe. A worker writes before it can exit, so after
 * waitpid() returns, its report is already readable. */
static void drain_reports(int fd, const pid_t *children, bool *ready, int *listen_errors, unsigned workers)
{
    for (;;) {
        worker_report report;
        ssize_t got = read(fd, &report, sizeof report);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got != (ssize_t) sizeof report) {
            return; /* EAGAIN: drained */
        }
        for (unsigned i = 0; i < workers; i++) {
            if (children[i] == report.pid) {
                if (report.listen_error == 0) {
                    ready[i] = true;
                } else {
                    listen_errors[i] = report.listen_error;
                }
            }
        }
    }
}

static bool all_could_not_listen(const pid_t *children, unsigned workers)
{
    for (unsigned i = 0; i < workers; i++) {
        if (children[i] >= 0) {
            return false;
        }
    }
    return true;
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
    /* > 0: running; 0: to fork; -1: could not listen, and not forked again */
    pid_t *children = calloc(workers, sizeof(pid_t));
    bool *ready = calloc(workers, sizeof(bool));
    int *listen_errors = calloc(workers, sizeof(int));
    int ready_pipe[2] = {-1, -1};
    if (children == NULL || ready == NULL || listen_errors == NULL) {
        free(children);
        free(ready);
        free(listen_errors);
        return PAMC_EX_SOFTWARE;
    }
    if (pipe(ready_pipe) != 0) {
        free(children);
        free(ready);
        free(listen_errors);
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
    bool announced = false;
#ifdef __APPLE__
    /* Darwin's SO_REUSEPORT does not balance a port between sockets (the
     * newest one gets every connection): the workers share one listener,
     * which needs no SO_REUSEPORT, so no other pam can join it either. */
    int listen_error = 0;
    shared_listener = pamc_server_open_exclusive_listener(config, &listen_error);
    if (shared_listener < 0) {
        close(ready_pipe[0]);
        close(ready_pipe[1]);
        free(children);
        free(ready);
        free(listen_errors);
        return listen_error != 0 ? pamc_server_fail_listen(config, listen_error) : PAMC_EX_SOFTWARE;
    }
    pamc_server_announce(config);
    announced = true;
#else
    /* Each worker opens its own SO_REUSEPORT listener, which would join a pam
     * already on the port: the port must be free before the first one, and
     * the lock keeps a pam started at the same instant from passing the probe
     * too. The supervisor and its workers hold it until they exit. */
    int port_lock = -1;
    int listen_error = pamc_server_lock_port(config, &port_lock);
    if (listen_error == 0) {
        listen_error = pamc_server_probe_port(config);
    }
    if (listen_error != 0) {
        if (port_lock >= 0) {
            close(port_lock);
        }
        close(ready_pipe[0]);
        close(ready_pipe[1]);
        free(children);
        free(ready);
        free(listen_errors);
        return pamc_server_fail_listen(config, listen_error);
    }
#endif
    int failed = 0;
    while (!supervisor_stop) {
        for (unsigned i = 0; i < workers && !supervisor_stop; i++) {
            if (children[i] != 0) {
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
                listen_errors[i] = 0;
            }
        }
        int status;
        pid_t done;
        if (announced) {
            done = waitpid(-1, &status, 0);
        } else {
            /* Until a worker is ready, watch its reports too: the first one
             * announces the server. Then the supervisor only waits. */
            struct pollfd report = {.fd = ready_pipe[0], .events = POLLIN};
            (void) poll(&report, 1, 100);
            done = waitpid(-1, &status, WNOHANG);
        }
        if (done < 0 && errno != EINTR) {
            break;
        }
        drain_reports(ready_pipe[0], children, ready, listen_errors, workers);
        for (unsigned i = 0; i < workers && !announced; i++) {
            if (children[i] > 0 && ready[i]) {
                pamc_server_announce(config);
                announced = true;
            }
        }
        for (unsigned i = 0; i < workers && announced && !supervisor_stop; i++) {
            if (children[i] < 0) {
                /* it could not listen while a sibling could: the race #278 stops */
                failed = pamc_fail(PAMC_E_CLUSTER, "worker %u could not listen on %s:%u while another worker could: %s", i + 1,
                                   config->host, config->port, strerror(listen_errors[i]));
                supervisor_stop = 1;
            }
        }
        if (done <= 0) {
            continue;
        }
        for (unsigned i = 0; i < workers; i++) {
            if (children[i] != done) {
                continue;
            }
            children[i] = 0;
            if (supervisor_stop) {
                break;
            }
            if (!ready[i] && listen_errors[i] != 0 && !announced) {
                /* a busy port: wait for the siblings, which try the same bind */
                children[i] = -1;
                if (all_could_not_listen(children, workers)) {
                    failed = pamc_server_fail_listen(config, listen_errors[i]);
                    supervisor_stop = 1;
                }
                break;
            }
            if (!ready[i]) {
                char described[64];
                pamc_cluster_describe_status(status, described, sizeof described);
                if (WIFEXITED(status) && WEXITSTATUS(status) == PAMC_PHP_FAILURE_STATUS) {
                    failed = pamc_fail_with(PAMC_E_CLUSTER, PAMC_APPLICATION_BOOT_REMEDIATION,
                                            "worker %u exited before readiness with %s; the application failed while "
                                            "booting, see the error above",
                                            i + 1, described);
                } else {
                    failed = pamc_fail(PAMC_E_CLUSTER, "worker %u exited before readiness with %s", i + 1, described);
                }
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
    free(listen_errors);
    fflush(NULL);
    _exit(failed); /* the supervisor never served: skip PHP shutdown hooks */
}
