/* Module registry and the hook dispatchers the core calls. */
#include <stdlib.h>

#include "hooks.h"

#define MAX_MODULES 32

static const pamc_module *modules[MAX_MODULES];
static size_t module_count;

/* Called from constructors before main(): keep the table sorted by order. */
void pamc_module_register(const pamc_module *module)
{
    if (module_count == MAX_MODULES) {
        abort(); /* a build with more modules than slots is a programming error */
    }
    size_t i = module_count++;
    while (i > 0 && modules[i - 1]->order > module->order) {
        modules[i] = modules[i - 1];
        i--;
    }
    modules[i] = module;
}

#define EACH(member) for (size_t i_ = 0; i_ < module_count; i_++) if (modules[i_]->member != NULL)
#define M modules[i_]

void pamc_hook_before_php_init(void)
{
    EACH(before_php_init) M->before_php_init();
}

void pamc_hook_worker_started(unsigned worker_index)
{
    EACH(worker_started) M->worker_started(worker_index);
}

void pamc_hook_worker_stopping(void)
{
    /* reverse order: the last module started is the first to stop */
    for (size_t i = module_count; i-- > 0;) {
        if (modules[i]->worker_stopping != NULL) {
            modules[i]->worker_stopping();
        }
    }
}

void pamc_hook_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    EACH(configure) M->configure(config_json, length, config);
}

bool pamc_hook_accept(int fd, const struct sockaddr *address, socklen_t address_length)
{
    EACH(accept) if (M->accept(fd, address, address_length)) return true;
    return false;
}

size_t pamc_hook_connections(void)
{
    size_t total = 0;
    EACH(connections) total += M->connections();
    return total;
}

size_t pamc_hook_upgraded_connections(void)
{
    size_t total = 0;
    EACH(upgraded_connections) total += M->upgraded_connections();
    return total;
}

void pamc_hook_drain(void)
{
    EACH(drain) M->drain();
}

bool pamc_hook_upgrade(const pamc_upgrade *upgrade)
{
    EACH(upgrade) if (M->upgrade(upgrade)) return true;
    return false;
}

bool pamc_hook_before_dispatch(pamc_request_input *input, const pamc_responder *responder, void *transport)
{
    EACH(before_dispatch) if (M->before_dispatch(input, responder, transport)) return true;
    return false;
}

bool pamc_hook_hold(const pamc_request_input *input, pamc_request *request)
{
    EACH(hold) if (M->hold(input, request)) return true;
    return false;
}

void pamc_hook_after_response(const pamc_request_input *input, const pamc_response_head *head, const struct iovec *parts,
                              int part_count, size_t body_length, uint64_t duration_us)
{
    EACH(after_response) M->after_response(input, head, parts, part_count, body_length, duration_us);
}

const pamc_response_head *pamc_hook_response_head(const pamc_request_input *input, const pamc_response_head *head,
                                                  bool streamed, uint64_t duration_us)
{
    /* each module may rewrite the head the previous one returned */
    EACH(response_head) head = M->response_head(input, head, streamed, duration_us);
    return head;
}

void pamc_hook_response_failed(const pamc_request_input *input, int status, uint64_t duration_us)
{
    EACH(response_failed) M->response_failed(input, status, duration_us);
}

void pamc_hook_request_finished(void)
{
    EACH(request_finished) M->request_finished();
}

void pamc_hook_after_php(void)
{
    EACH(after_php) M->after_php();
}

void pamc_hook_idle(bool idle)
{
    EACH(idle) M->idle(idle);
}
