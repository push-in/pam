/* Registers the WebSocket module with the core (hooks.h). */
#include "hooks.h"
#include "ws.h"

static const pamc_module ws_module = {
    .name = "websocket",
    .order = 10,
    .configure = pamc_ws_configure,
    .upgrade = pamc_ws_upgrade,
    .upgraded_connections = pamc_ws_connections,
    .before_dispatch = pamc_ws_before_dispatch,
    .worker_stopping = pamc_ws_worker_stopping,
    .after_php = pamc_ws_after_php,
};

PAMC_MODULE(ws_module)
