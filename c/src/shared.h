/*
 * Shared tables (Swoole\Table semantics) for PHP workers, behind the
 * pam_shared_ops table of native/pam_shared.h.
 *
 * A table is one memory segment: header, lock stripes, bucket heads and a
 * fixed pool of rows. Anonymous tables are an anonymous MAP_SHARED mapping
 * (shared with processes forked afterwards). Named tables are memfd segments
 * owned by the cluster master, which hands them to workers over a Unix socket
 * (SCM_RIGHTS), so rows survive worker restarts and every worker sees the same
 * rows. See shared.c for the lock and crash-recovery design.
 */
#ifndef PAMC_SHARED_H
#define PAMC_SHARED_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#define PAMC_TABLE_MAX_ROWS (1ull << 26)
#define PAMC_TABLE_MAX_KEY 1024u
#define PAMC_TABLE_MAX_VALUE (16u * 1024u * 1024u)

typedef struct pamc_table pamc_table;

typedef struct pamc_table_patch {
    uint32_t offset;
    uint32_t length;
    const unsigned char *bytes;
} pamc_table_patch;

/* Registers the ops with the PHP glue (before pam_php_init). */
void pamc_shared_register(void);
/* In the process that will fork the cluster workers: start the segment server. */
void pamc_shared_cluster_prepare(unsigned workers);

/* Direct API (also used by the unit tests). Errors are malloc'd strings. */
pamc_table *pamc_table_open(const char *name, size_t name_length, uint64_t rows, uint32_t key_size, uint32_t value_size,
                            uint64_t schema, char **error);
void pamc_table_close(pamc_table *table);
/* 1 stored, 0 full, -1 error */
int pamc_table_set(pamc_table *table, const char *key, size_t key_length, const pamc_table_patch *patches, size_t count,
                   char **error);
bool pamc_table_get(pamc_table *table, const char *key, size_t key_length, unsigned char *output, size_t output_length);
bool pamc_table_exists(pamc_table *table, const char *key, size_t key_length);
bool pamc_table_del(pamc_table *table, const char *key, size_t key_length);
uint64_t pamc_table_count(pamc_table *table);
/* 1 updated, 0 full, -1 error */
int pamc_table_incr(pamc_table *table, const char *key, size_t key_length, uint32_t offset, bool is_float, int64_t int_delta,
                    double float_delta, int64_t *int_result, double *float_result, char **error);
/* Appends [u32 key length][key][value] records to *output (malloc'd, grown as needed). */
size_t pamc_table_scan(pamc_table *table, uint64_t *cursor, size_t limit, unsigned char **output, size_t *output_length);
void pamc_table_info(pamc_table *table, uint64_t *capacity, uint64_t *memory, uint64_t *recoveries);
/* Reclaims rows leaked by writers that died between allocating and linking. */
void pamc_table_collect(pamc_table *table);

/* Test helpers. */
uint64_t pamc_table_hash(pamc_table *table, const char *key, size_t key_length);
/* Simulates a writer that died holding the stripe of `key` (its lock word = dead_owner). */
void pamc_table_test_wedge(pamc_table *table, const char *key, size_t key_length, uint32_t dead_owner);
/* Takes and releases the stripe of `key` as an operation does, so a test can hold it. */
void pamc_table_test_lock(pamc_table *table, const char *key, size_t key_length);
void pamc_table_test_unlock(pamc_table *table, const char *key, size_t key_length);

#endif
