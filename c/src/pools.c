/*
 * `--pool name=workers@prefix[,prefix]` (cluster.rs parse_pool,
 * prepare_pools, worker_environment): the pool table of the master and the
 * worker side of a pool member. The table is filled before the first fork,
 * so zygotes and workers inherit it; a worker finds its pool from its id
 * (ids are handed out in pool order, like Rust's spawn_generation).
 */
#define _GNU_SOURCE
#include <arpa/inet.h>
#include <errno.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <unistd.h>

#include "control.h"

static pamc_pool pools[PAMC_POOL_MAX];
static size_t pool_count;

bool pamc_pool_record(const char *value)
{
    if (pool_count == PAMC_POOL_MAX) {
        return false;
    }
    const char *equals = strchr(value, '=');
    const char *at = equals != NULL ? strchr(equals + 1, '@') : NULL;
    if (equals == NULL || at == NULL || (size_t) (equals - value) >= sizeof pools[0].name) {
        return false;
    }
    pamc_pool *pool = &pools[pool_count];
    memset(pool, 0, sizeof *pool);
    memcpy(pool->name, value, (size_t) (equals - value));
    pool->workers = (unsigned) strtoul(equals + 1, NULL, 10);
    size_t commas = 1;
    for (const char *p = at + 1; *p != '\0'; p++) {
        commas += *p == ',';
    }
    pool->prefixes = calloc(commas, sizeof(char *));
    if (pool->prefixes == NULL) {
        return false;
    }
    const char *prefix = at + 1;
    for (;;) {
        const char *comma = strchr(prefix, ',');
        size_t length = comma == NULL ? strlen(prefix) : (size_t) (comma - prefix);
        pool->prefixes[pool->prefix_count] = strndup(prefix, length);
        if (pool->prefixes[pool->prefix_count] == NULL) {
            return false;
        }
        pool->prefix_count++;
        if (comma == NULL) {
            break;
        }
        prefix = comma + 1;
    }
    pool_count++;
    return true;
}

size_t pamc_pool_count(void)
{
    return pool_count;
}

const pamc_pool *pamc_pool_get(size_t index)
{
    return index < pool_count ? &pools[index] : NULL;
}

int pamc_private_address_reserve(struct sockaddr_in *address)
{
    int fd = socket(AF_INET, SOCK_STREAM | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return -1;
    }
    int one = 1;
    *address = (struct sockaddr_in){.sin_family = AF_INET, .sin_addr.s_addr = htonl(INADDR_LOOPBACK)};
    socklen_t length = sizeof *address;
    if (setsockopt(fd, SOL_SOCKET, SO_REUSEPORT, &one, sizeof one) != 0
        || bind(fd, (struct sockaddr *) address, sizeof *address) != 0
        || getsockname(fd, (struct sockaddr *) address, &length) != 0) {
        int code = errno;
        close(fd);
        errno = code;
        return -1;
    }
    return fd;
}

/* Each pool keeps its reservation open: start.c holds the port for the life
 * of the cluster (#239). */
bool pamc_pools_prepare(char *error, size_t size)
{
    for (size_t i = 0; i < pool_count; i++) {
        pamc_pool *pool = &pools[i];
        struct sockaddr_in address;
        int fd = pamc_private_address_reserve(&address);
        if (fd < 0) {
            int code = errno;
            snprintf(error, size, "cannot reserve address for pool %s: %s (os error %d)", pool->name, strerror(code), code);
            return false;
        }
        pool->address = address;
        pool->reservation = fd;
        snprintf(pool->address_text, sizeof pool->address_text, "127.0.0.1:%u", ntohs(address.sin_port));
    }
    return true;
}

unsigned pamc_pool_for_worker(unsigned id)
{
    unsigned first = 1;
    for (size_t i = 0; i < pool_count; i++) {
        if (id >= first && id < first + pools[i].workers) {
            return (unsigned) i + 1;
        }
        first += pools[i].workers;
    }
    return 0;
}

const char *pamc_pool_name(int pool)
{
    if (pool < 0) {
        return "tasks";
    }
    return pool > 0 && (size_t) pool <= pool_count ? pools[pool - 1].name : NULL;
}

/* ---- worker side ---- */

void pamc_control_worker_metrics_slot(uint32_t slot); /* control_plane.c */

void pamc_control_worker_enter(const pamc_worker_spec *spec)
{
    pamc_control_worker_metrics_slot(spec->slot);
    if (spec->task) {
        return;
    }
    unsigned pool = pamc_pool_for_worker(spec->id);
    if (pool == 0) {
        return;
    }
    setenv("PAM_WORKER_POOL", pools[pool - 1].name, 1);
    setenv("PAM_INTERNAL_LISTEN_ADDRESS", pools[pool - 1].address_text, 1);
}

void pamc_control_worker_listen(const pamc_worker_spec *spec, pamc_server_config *config)
{
    unsigned pool = spec->task ? 0 : pamc_pool_for_worker(spec->id);
    if (pool == 0) {
        return;
    }
    snprintf(config->host, sizeof config->host, "127.0.0.1");
    config->port = ntohs(pools[pool - 1].address.sin_port);
}
