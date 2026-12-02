/*
 * Hook definitions of the data-plane module (shared tables, pam-pg, uploads).
 * Kept in one file so a merge with other modules' hooks is one place.
 */
#include "hooks.h"
#include "pg.h"
#include "shared.h"
#include "upload.h"

void pamc_hook_before_php_init(void)
{
    pamc_shared_register();
    pamc_pg_register();
}

void pamc_hook_configure(const char *config_json, size_t length, const pamc_server_config *config)
{
    pamc_upload_configure(config_json, length);
    /* named shared tables: the process that forks the workers serves their segments */
    if (config->workers > 1) {
        pamc_shared_cluster_prepare(config->workers);
    }
}

void pamc_hook_worker_started(unsigned worker_index)
{
    (void) worker_index;
    pamc_upload_sweep_orphans(); /* uploads left by a worker that died */
}

void pamc_hook_worker_stopping(void)
{
    pamc_upload_sweep_own();
}
