/* Registers the data-plane module (shared tables, pam-pg, uploads) with the core. */
#include "hooks.h"
#include "pg.h"
#include "shared.h"
#include "upload.h"

static void data_before_php_init(void)
{
    pamc_shared_register();
    pamc_pg_register();
}

static void data_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    pamc_upload_configure(config_json, length);
    /* named shared tables: the process that forks the workers serves their segments */
    if (config->workers > 1) {
        pamc_shared_cluster_prepare(config->workers);
    }
}

static void data_worker_started(unsigned worker_index)
{
    (void) worker_index;
    pamc_upload_sweep_orphans(); /* uploads left by a worker that died */
}

static void data_worker_stopping(void)
{
    pamc_upload_sweep_own();
}

static const pamc_module data_module = {
    .name = "data",
    .order = 50,
    .before_php_init = data_before_php_init,
    .configure = data_configure,
    .worker_started = data_worker_started,
    .worker_stopping = data_worker_stopping,
};

PAMC_MODULE(data_module)
