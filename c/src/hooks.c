/* Weak defaults: a feature module overrides any of these with a strong definition. */
#include "hooks.h"

#define WEAK __attribute__((weak))

WEAK void pamc_hook_before_php_init(void) {}
WEAK void pamc_hook_worker_started(unsigned worker_index) { (void) worker_index; }
WEAK void pamc_hook_worker_stopping(void) {}
WEAK void pamc_hook_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    (void) config_json;
    (void) length;
    (void) config;
}

WEAK bool pamc_hook_accept(int fd, const struct sockaddr *address, socklen_t address_length)
{
    (void) fd;
    (void) address;
    (void) address_length;
    return false;
}

WEAK bool pamc_hook_upgrade(const pamc_upgrade *upgrade)
{
    (void) upgrade;
    return false;
}

WEAK bool pamc_hook_before_dispatch(pamc_request_input *input, const pamc_responder *responder, void *transport)
{
    (void) input;
    (void) responder;
    (void) transport;
    return false;
}

WEAK void pamc_hook_after_response(const pamc_request_input *input, const pamc_response_head *head, const struct iovec *parts,
                                   int part_count, size_t body_length, uint64_t duration_us)
{
    (void) input;
    (void) head;
    (void) parts;
    (void) part_count;
    (void) body_length;
    (void) duration_us;
}

WEAK const pamc_response_head *pamc_hook_response_head(const pamc_request_input *input, const pamc_response_head *head,
                                                       bool streamed, uint64_t duration_us)
{
    (void) input;
    (void) streamed;
    (void) duration_us;
    return head;
}

WEAK void pamc_hook_response_failed(const pamc_request_input *input, int status, uint64_t duration_us)
{
    (void) input;
    (void) status;
    (void) duration_us;
}

WEAK void pamc_hook_request_finished(void) {}
