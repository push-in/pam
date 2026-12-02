/*
 * Strong hook definitions of the WebSocket module. They only forward to ws.c
 * so that merging with another module that needs the same hook means chaining
 * calls here, never touching ws.c.
 */
#include "hooks.h"
#include "ws.h"

void pamc_hook_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    pamc_ws_configure(config_json, length, config);
}

bool pamc_hook_upgrade(const pamc_upgrade *upgrade)
{
    return pamc_ws_upgrade(upgrade);
}

bool pamc_hook_before_dispatch(const pamc_request_input *input, const pamc_responder *responder, void *transport)
{
    return pamc_ws_before_dispatch(input, responder, transport);
}

void pamc_hook_worker_stopping(void)
{
    pamc_ws_worker_stopping();
}
