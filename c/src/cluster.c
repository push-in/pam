/*
 * Worker supervision for a booted process (post-boot zygote): the
 * application is already loaded, so every worker starts serving at once and
 * shares the parent's memory pages copy-on-write.
 */
#define _GNU_SOURCE
#include <errno.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/wait.h>
#include <time.h>
#include <unistd.h>

#include "pamc.h"

static volatile sig_atomic_t supervisor_stop;

static void on_supervisor_signal(int number)
{
    (void) number;
    supervisor_stop = 1;
}

int pamc_cluster_run_workers(const pamc_server_config *config)
{
    unsigned workers = config->workers;
    pid_t *children = calloc(workers, sizeof(pid_t));
    if (children == NULL) {
        return PAMC_EX_SOFTWARE;
    }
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
        free(children);
        return PAMC_EX_SOFTWARE;
    }
#endif
    while (!supervisor_stop) {
        for (unsigned i = 0; i < workers && !supervisor_stop; i++) {
            if (children[i] > 0) {
                continue;
            }
            pid_t pid = fork();
            if (pid == 0) {
                free(children);
                pamc_worker_index = i;
                pam_php_after_fork();
                int status = pamc_server_serve(config, shared_listener);
                fflush(NULL);
                _exit(status);
            }
            if (pid > 0) {
                children[i] = pid;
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
        for (unsigned i = 0; i < workers; i++) {
            if (children[i] == done) {
                children[i] = 0;
                if (!supervisor_stop) {
                    struct timespec pause = {0, 50 * 1000 * 1000}; /* crash-loop damping */
                    nanosleep(&pause, NULL);
                }
            }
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
    free(children);
    fflush(NULL);
    _exit(0); /* the supervisor never served: skip PHP shutdown hooks */
}
