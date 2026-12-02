/*
 * Postgres sessions for the pam-pg driver (port of src/pg_client.rs and
 * src/native_pg.rs), behind the pam_pg_ops table of native/pam_pg.h.
 *
 * Like the Rust client, sessions are blocking: PHP calls them synchronously
 * (PDO semantics) and the worker thread sleeps in poll(2) on the session
 * socket while Postgres works. The wire protocol is spoken directly:
 * startup, cleartext/MD5/SCRAM-SHA-256 authentication, optional TLS
 * (libssl), the extended query protocol with a per-session statement cache
 * and BEGIN pipelined with the first statement of a transaction.
 */
#ifndef PAMC_PG_H
#define PAMC_PG_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

/* Registers the ops with the PHP glue (before pam_php_init). */
void pamc_pg_register(void);
/* Closes every session of this process (worker exit). */
void pamc_pg_close_all(void);

/* ---- internals exposed for unit tests ---- */

typedef struct pamc_pg_placeholders {
    bool named;
    size_t count;  /* positional count, or number of distinct names */
    char **names;  /* named: one malloc'd name per $n */
} pamc_pg_placeholders;

/*
 * Rewrites PDO placeholders (`?`, `:name`) into `$n` with pdo_pgsql's rules.
 * Returns the new SQL (malloc'd) or NULL with sqlstate and message set
 * (message is static text).
 */
char *pamc_pg_rewrite(const char *sql, size_t length, pamc_pg_placeholders *out, const char **sqlstate,
                      const char **message);
void pamc_pg_placeholders_free(pamc_pg_placeholders *placeholders);

/* SCRAM-SHA-256 client proof for tests (RFC 7677 vectors). */
bool pamc_pg_scram_proof(const char *password, const unsigned char *salt, size_t salt_length, unsigned iterations,
                         const char *auth_message, char *proof_b64, size_t proof_size, char *server_signature_b64,
                         size_t server_signature_size);

#endif
