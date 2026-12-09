/*
 * Native signal wait (port of the tokio::signal branch of
 * execute_php_native_operation in src/server.rs).
 *
 * Like tokio, the first wait on a signal installs a process-wide handler that
 * stays installed for the worker's lifetime and chains to a previously
 * installed handler (so SIGTERM / SIGINT still drain the server). The handler
 * only flags the signal and writes an eventfd; the loop thread wakes every
 * request that was waiting when the signal arrived. Deliveries with no
 * waiter are dropped. A signalfd is not used: it needs the signal blocked in
 * every thread of the worker, which libphp and other modules do not promise.
 */
#define _GNU_SOURCE
#include <dlfcn.h>
#include <errno.h>
#include <signal.h>
#include <stdlib.h>
#include <string.h>
#include <sys/eventfd.h>
#include <unistd.h>

#include "jsondom.h"
#include "ops_internal.h"

#define MAX_SIGNAL 64

typedef struct waiter waiter;
struct waiter {
    ops_head head;
    int signal;
    uint64_t sequence;
    waiter *prev, *next;
};

static int event_fd = -1;
static pamc_watch event_watch;
static int hits[MAX_SIGNAL + 1];               /* set by the handler */
static struct sigaction previous[MAX_SIGNAL + 1];
static bool installed[MAX_SIGNAL + 1];
static bool chain[MAX_SIGNAL + 1];
static waiter *heads[MAX_SIGNAL + 1], *tails[MAX_SIGNAL + 1];
static uint64_t next_sequence;

static void on_signal(int number, siginfo_t *info, void *context)
{
    int saved = errno;
    if (number > 0 && number <= MAX_SIGNAL) {
        __atomic_store_n(&hits[number], 1, __ATOMIC_RELEASE);
        uint64_t one = 1;
        ssize_t ignored = write(event_fd, &one, sizeof one);
        (void) ignored;
        const struct sigaction *old = &previous[number];
        if (chain[number] && old->sa_handler != SIG_DFL && old->sa_handler != SIG_IGN) {
            if (old->sa_flags & SA_SIGINFO) {
                old->sa_sigaction(number, info, context);
            } else {
                old->sa_handler(number);
            }
        }
    }
    errno = saved;
}

static void unlink_waiter(waiter *w)
{
    if (w->prev != NULL) {
        w->prev->next = w->next;
    } else {
        heads[w->signal] = w->next;
    }
    if (w->next != NULL) {
        w->next->prev = w->prev;
    } else {
        tails[w->signal] = w->prev;
    }
    w->prev = w->next = NULL;
}

static void cancel_waiter(ops_head *head)
{
    waiter *w = (waiter *) head;
    unlink_waiter(w);
    free(w);
}

static void wake(int number)
{
    /* only the requests that were waiting when the signal arrived */
    uint64_t limit = next_sequence;
    while (heads[number] != NULL && heads[number]->sequence < limit) {
        waiter *w = heads[number];
        unlink_waiter(w);
        pamc_request *request = w->head.request;
        free(w);
        if (request != NULL) {
            sbuf b = {0};
            sbuf_printf(&b, "{\"signal\":%d}", number);
            ops_deliver(request, sbuf_finish(&b));
        }
    }
}

static void on_event(pamc_watch *watch, uint32_t events)
{
    uint64_t value;
    while (read(event_fd, &value, sizeof value) > 0) {
    }
    for (int number = 1; number <= MAX_SIGNAL; number++) {
        if (installed[number] && __atomic_exchange_n(&hits[number], 0, __ATOMIC_ACQ_REL) != 0) {
            wake(number);
        }
    }
}

static char *register_error(int number, int error)
{
    char reason[160];
    ops_os_error(reason, sizeof reason, error);
    return ops_error_json("cannot register signal %d: %s", number, reason);
}

/*
 * Zend installs a deferring handler for SIGHUP, SIGQUIT, SIGUSR1 and SIGUSR2
 * (among others) that replays the disposition saved at request startup. The
 * core never handles these, so that disposition is the default one and
 * chaining to it would terminate the worker (the Rust reference dies there).
 * A wait on them replaces the default action, like tokio does on its own.
 * SIGINT/SIGTERM keep chaining: the server drains on them.
 */
static bool php_default_handler(int number, const struct sigaction *old)
{
    if (number != SIGHUP && number != SIGQUIT && number != SIGUSR1 && number != SIGUSR2) {
        return false;
    }
    if (old->sa_handler == SIG_DFL || old->sa_handler == SIG_IGN) {
        return false;
    }
    void *zend = dlsym(RTLD_DEFAULT, "zend_signal");
    Dl_info handler_info, zend_info;
    void *handler = (old->sa_flags & SA_SIGINFO) ? (void *) old->sa_sigaction : (void *) old->sa_handler;
    return zend != NULL && dladdr(handler, &handler_info) != 0 && dladdr(zend, &zend_info) != 0
           && handler_info.dli_fbase == zend_info.dli_fbase;
}

static char *install(int number)
{
    if (installed[number]) {
        return NULL;
    }
    if (event_fd < 0) {
        int fd = eventfd(0, EFD_NONBLOCK | EFD_CLOEXEC);
        if (fd < 0) {
            return register_error(number, errno);
        }
        pamc_watch_init(&event_watch, fd, on_event, NULL);
        if (pamc_watch_set(&event_watch, PAMC_READ) != 0) {
            int error = errno;
            close(fd);
            return register_error(number, error);
        }
        event_fd = fd;
    }
    /* read the old action first: the handler may run before sigaction() returns */
    if (sigaction(number, NULL, &previous[number]) != 0) {
        return register_error(number, errno);
    }
    chain[number] = !php_default_handler(number, &previous[number]);
    struct sigaction action;
    memset(&action, 0, sizeof action);
    action.sa_sigaction = on_signal;
    action.sa_flags = SA_SIGINFO | SA_RESTART;
    sigemptyset(&action.sa_mask);
    if (sigaction(number, &action, NULL) != 0) {
        return register_error(number, errno);
    }
    installed[number] = true;
    return NULL;
}

void ops_signal_start(pamc_request *request, const struct jnode *operation)
{
    const jnode *node = jobj_get(operation, "signal");
    int64_t number = node != NULL && node->type == J_NUMBER && node->is_integer ? node->integer : 0;
    if (number < 1 || number > MAX_SIGNAL) {
        ops_answer_later(request, ops_error_json("native signal operation requires a signal from 1 to 64"));
        return;
    }
    if (number == SIGILL || number == SIGFPE || number == SIGKILL || number == SIGSEGV || number == SIGSTOP) {
        ops_answer_later(request, ops_error_json("cannot register signal %d: Refusing to register signal %d",
                                                 (int) number, (int) number));
        return;
    }
    char *error = install((int) number);
    if (error != NULL) {
        ops_answer_later(request, error);
        return;
    }
    waiter *w = calloc(1, sizeof *w);
    if (w == NULL) {
        return; /* the operation timer answers */
    }
    w->head = (ops_head) {.request = request, .cancel = cancel_waiter};
    w->signal = (int) number;
    w->sequence = next_sequence++;
    w->prev = tails[number];
    if (tails[number] != NULL) {
        tails[number]->next = w;
    } else {
        heads[number] = w;
    }
    tails[number] = w;
    *pamc_request_ops_slot(request) = &w->head;
}
