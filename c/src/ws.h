/*
 * WebSocket transport (RFC 6455 + permessage-deflate, RFC 7692) for the C core.
 *
 * Upgrades on `/ws` are taken from the HTTP/1.1 transport through
 * pamc_hook_upgrade; every connection then lives on the worker loop with its
 * own watch and timer. Events go to PHP through pam_php_dispatch_ws() and the
 * commands PHP returns (emit, ack, binary, close, broadcast, rooms) are
 * applied to the connections of this worker.
 *
 * The strong hook definitions live in ws_hooks.c and only forward here, so a
 * build that merges several modules can chain these entry points.
 */
#ifndef PAMC_WS_H
#define PAMC_WS_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "hooks.h"

/* Reads the websocket* options. Exits with PAM-E008 on an invalid option. */
void pamc_ws_configure(const char *config_json, size_t length, const pamc_server_config *config);
/* Takes a valid `/ws` upgrade; false leaves the request to HTTP (pamc_ws_before_dispatch rejects it). */
bool pamc_ws_upgrade(const pamc_upgrade *upgrade);
/* Answers plain requests to `/ws` and rejected upgrades (400/401/403/503) like the reference. */
bool pamc_ws_before_dispatch(const pamc_request_input *input, const pamc_responder *responder, void *transport);
/* Closes every WebSocket of this worker and releases the module's memory. */
void pamc_ws_worker_stopping(void);
/*
 * PHP returned from an HTTP call (pamc_hook_after_php): applies the commands
 * it queued for this worker's sockets (Server::to($room)->emit() in a
 * controller), as the commands of an event are applied after the event.
 */
void pamc_ws_after_php(void);

typedef struct pamc_ws_stats {
    size_t connections;    /* live sessions of this worker */
    uint64_t messages;     /* text + binary messages received */
    uint64_t backpressure; /* messages dropped on a full send queue */
} pamc_ws_stats;
pamc_ws_stats pamc_ws_get_stats(void);
/* Open WebSocket connections of this worker (each holds a websocketMaxConnections slot). */
size_t pamc_ws_connections(void);

#endif
