/* Unit tests for the pam-pg client (c/src/pg.c). Run: make data-test
 * The session test needs PG_FAKE (path of tests/e2e/http/data-pg/fake_pg.py);
 * it never talks to a real database. */
#define _GNU_SOURCE
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/wait.h>
#include <time.h>
#include <unistd.h>

#include "pg.h"
#include "../../native/pam_pg.h"

#define CHECK(condition)                                                                                               \
    do {                                                                                                               \
        if (!(condition)) {                                                                                            \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition);                             \
            exit(1);                                                                                                   \
        }                                                                                                              \
    } while (0)

static const pam_pg_ops *ops;
void pam_php_register_pg_ops(const pam_pg_ops *registered) { ops = registered; }

static void expect_rewrite(const char *sql, const char *expected, bool named, size_t count)
{
    pamc_pg_placeholders p;
    const char *state = NULL, *message = NULL;
    char *out = pamc_pg_rewrite(sql, strlen(sql), &p, &state, &message);
    if (out == NULL || strcmp(out, expected) != 0 || p.named != named || p.count != count) {
        fprintf(stderr, "rewrite(%s) = %s (named %d count %zu)\n", sql, out != NULL ? out : message, p.named, p.count);
        exit(1);
    }
    free(out);
    pamc_pg_placeholders_free(&p);
}

static void test_rewrite(void)
{
    expect_rewrite("SELECT * FROM t WHERE a = ? AND b = ?", "SELECT * FROM t WHERE a = $1 AND b = $2", false, 2);
    expect_rewrite("SELECT '?', \"a?\", ? -- ?\n, /* ? /* ? */ ? */ ?", "SELECT '?', \"a?\", $1 -- ?\n, /* ? /* ? */ ? */ $2",
                   false, 2);
    expect_rewrite("SELECT 'it''s ?', E'a\\' ?', ?", "SELECT 'it''s ?', E'a\\' ?', $1", false, 1);
    expect_rewrite("SELECT $$ ? $$, $tag$ ?$x$ $tag$, ?", "SELECT $$ ? $$, $tag$ ?$x$ $tag$, $1", false, 1);
    expect_rewrite("SELECT 1", "SELECT 1", false, 0);
    expect_rewrite("SELECT data ?? 'k', id::text FROM t WHERE id = ?", "SELECT data ? 'k', id::text FROM t WHERE id = $1", false,
                   1);
    pamc_pg_placeholders p;
    const char *state = NULL, *message = NULL;
    char *out = pamc_pg_rewrite("SELECT :a, :b_2, :a, x::int, ':c'", 33, &p, &state, &message);
    CHECK(out != NULL && strcmp(out, "SELECT $1, $2, $1, x::int, ':c'") == 0 && p.named && p.count == 2);
    CHECK(strcmp(p.names[0], "a") == 0 && strcmp(p.names[1], "b_2") == 0);
    free(out);
    pamc_pg_placeholders_free(&p);
    CHECK(pamc_pg_rewrite("SELECT ?, :a", 12, &p, &state, &message) == NULL && strcmp(state, "HY093") == 0);
    CHECK(pamc_pg_rewrite("SELECT :a, ?", 12, &p, &state, &message) == NULL && strcmp(state, "HY093") == 0);
}

/* RFC 7677 test vector (SCRAM-SHA-256). */
static void test_scram_vector(void)
{
    const char *auth = "n=user,r=rOprNGfwEbeRWgbNEkqO,"
                       "r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0,s=W22ZaJ0SNY7soEsUEjb6gQ==,i=4096,"
                       "c=biws,r=rOprNGfwEbeRWgbNEkqO%hvYDpWUa2RaTCAfuxFIlj)hNlF$k0";
    const unsigned char salt[] = {0x5b, 0x6d, 0x99, 0x68, 0x9d, 0x12, 0x35, 0x8e, 0xec, 0xa0, 0x4b, 0x14, 0x12, 0x36, 0xfa, 0x81};
    char proof[64], signature[64];
    CHECK(pamc_pg_scram_proof("pencil", salt, sizeof salt, 4096, auth, proof, sizeof proof, signature, sizeof signature));
    CHECK(strcmp(proof, "dHzbZapWIk4jUhN+Ute9ytag9zjfMHgsqmmiz7AndVQ=") == 0);
    CHECK(strcmp(signature, "6rriTRBi23WpRR/wtup+mMhUZUn/dB5nLTJRsjl95G4=") == 0);
}

static pid_t start_fake(const char *auth, char *port, size_t port_size)
{
    const char *script = getenv("PG_FAKE");
    char port_file[128];
    snprintf(port_file, sizeof port_file, "/tmp/pamc-pg-test-%d-%s.port", (int) getpid(), auth);
    unlink(port_file);
    pid_t pid = fork();
    if (pid == 0) {
        execlp("python3", "python3", script, auth, port_file, (char *) NULL);
        _exit(127);
    }
    for (int i = 0; i < 100; i++) {
        FILE *file = fopen(port_file, "r");
        if (file != NULL) {
            bool ok = fgets(port, (int) port_size, file) != NULL;
            fclose(file);
            if (ok) {
                unlink(port_file);
                return pid;
            }
        }
        struct timespec pause = {0, 50 * 1000 * 1000};
        nanosleep(&pause, NULL);
    }
    kill(pid, SIGTERM);
    waitpid(pid, NULL, 0);
    fprintf(stderr, "fake postgres did not start\n");
    exit(1);
}

static uint64_t connect_to(const char *port, const char *password, pam_pg_error *error)
{
    const char *keys[] = {"host", "port", "user", "password", "dbname", "sslmode", "connect_timeout"};
    const char *values[] = {"127.0.0.1", port, "pam", password, "x", "prefer", "5"};
    pam_pg_str k[7], v[7];
    for (int i = 0; i < 7; i++) {
        k[i] = (pam_pg_str) {keys[i], strlen(keys[i])};
        v[i] = (pam_pg_str) {values[i], strlen(values[i])};
    }
    return ops->connect(k, v, 7, error);
}

static void free_error(pam_pg_error *error)
{
    ops->free_string(error->message);
    error->message = NULL;
}

static void test_session(const char *auth)
{
    char port[16];
    pid_t fake = start_fake(auth, port, sizeof port);
    pam_pg_error error = {{0}, NULL};
    uint64_t handle = connect_to(port, "secret", &error);
    if (handle == 0) {
        fprintf(stderr, "%s: %s %s\n", auth, error.sqlstate, error.message);
        exit(1);
    }
    char *value = NULL;
    CHECK(ops->parameter(handle, "server_version", 14, &value) == 1 && strcmp(value, "16.0 (fake)") == 0);
    ops->free_string(value);
    CHECK(ops->status(handle) == 0);

    for (int round = 0; round < 3; round++) { /* parsed once, then executed by name */
        pam_pg_param params[2] = {{NULL, 0, "40", 2, 1}, {NULL, 0, "2", 1, 1}};
        pam_pg_result result;
        CHECK(ops->execute(handle, "SELECT ?::int + ?::int AS sum", 29, params, 2, 0, &result, &error) == 1);
        CHECK(result.column_count == 1 && result.row_count == 1 && result.columns[0].type_oid == 23);
        CHECK(result.cells[0].length == 2 && memcmp(result.cells[0].data, "42", 2) == 0);
        ops->result_free(result.owner);
    }
    pam_pg_result result;
    CHECK(ops->execute(handle, "SELECT id, name FROM fake_rows", 30, NULL, 0, 0, &result, &error) == 1);
    CHECK(result.row_count == 3 && result.column_count == 2 && result.cells[3].length == -1 && result.affected == 3);
    ops->result_free(result.owner);

    /* named placeholders bind by name */
    pam_pg_param named[1] = {{"v", 1, "x", 1, 1}};
    CHECK(ops->execute(handle, "SELECT :v::text AS echo", 23, named, 1, 0, &result, &error) == 1);
    CHECK(result.row_count == 1 && result.cells[0].length == 1);
    ops->result_free(result.owner);
    CHECK(ops->execute(handle, "SELECT :v::text AS echo", 23, NULL, 0, 0, &result, &error) == 0);
    CHECK(strcmp(error.sqlstate, "HY093") == 0);
    free_error(&error);

    /* BEGIN pipelined with the first statement; an error fails the transaction */
    CHECK(ops->transaction(handle, 0, &error) == 1 && ops->status(handle) == 1);
    CHECK(ops->transaction(handle, 0, &error) == 0 && strcmp(error.sqlstate, "25001") == 0);
    free_error(&error);
    CHECK(ops->execute(handle, "INSERT INTO fake_rows VALUES (1)", 32, NULL, 0, 0, &result, &error) == 1);
    CHECK(result.affected == 1);
    ops->result_free(result.owner);
    CHECK(ops->execute(handle, "SELECT boom", 11, NULL, 0, 0, &result, &error) == 0);
    CHECK(strcmp(error.sqlstate, "42703") == 0 && strstr(error.message, "ERROR:  column") != NULL);
    free_error(&error);
    CHECK(ops->status(handle) == 2);
    CHECK(ops->transaction(handle, 2, &error) == 1 && ops->status(handle) == 0);
    CHECK(ops->transaction(handle, 1, &error) == 0 && strcmp(error.sqlstate, "25P01") == 0);
    free_error(&error);
    /* BEGIN then COMMIT with nothing in between sends nothing */
    CHECK(ops->transaction(handle, 0, &error) == 1 && ops->transaction(handle, 1, &error) == 1);

    /* simple protocol */
    CHECK(ops->execute(handle, "UPDATE fake_rows SET a = 1", 26, NULL, 0, 1, &result, &error) == 1 && result.affected == 2);
    ops->result_free(result.owner);

    /* release closes the server-side statement with the next command */
    ops->release(handle, "SELECT ?::int + ?::int AS sum", 29);
    pam_pg_param params[2] = {{NULL, 0, "1", 1, 1}, {NULL, 0, "1", 1, 1}};
    CHECK(ops->execute(handle, "SELECT ?::int + ?::int AS sum", 29, params, 2, 0, &result, &error) == 1);
    CHECK(result.cells[0].length == 1 && result.cells[0].data[0] == '2');
    ops->result_free(result.owner);

    /* a forked child sees the session as unusable */
    pid_t child = fork();
    if (child == 0) {
        _exit(ops->status(handle) == -1 ? 0 : 1);
    }
    int status = 0;
    waitpid(child, &status, 0);
    CHECK(WIFEXITED(status) && WEXITSTATUS(status) == 0);

    ops->close(handle);
    CHECK(ops->status(handle) == -1);
    CHECK(ops->execute(handle, "SELECT 1", 8, NULL, 0, 0, &result, &error) == 0 && strcmp(error.sqlstate, "08003") == 0);
    free_error(&error);

    if (strcmp(auth, "trust") != 0) {
        CHECK(connect_to(port, "wrong", &error) == 0 && strcmp(error.sqlstate, "28P01") == 0);
        free_error(&error);
    }
    kill(fake, SIGTERM);
    waitpid(fake, NULL, 0);
    /* the server is gone */
    CHECK(connect_to(port, "secret", &error) == 0 && strcmp(error.sqlstate, "08006") == 0);
    CHECK(strstr(error.message, "Connection refused") != NULL);
    free_error(&error);
}

static void test_config_errors(void)
{
    pam_pg_error error = {{0}, NULL};
    pam_pg_str k = {"sslcert", 7}, v = {"x", 1};
    CHECK(ops->connect(&k, &v, 1, &error) == 0 && strcmp(error.sqlstate, "08001") == 0);
    free_error(&error);
    pam_pg_str k2 = {"sslmode", 7}, v2 = {"sometimes", 9};
    CHECK(ops->connect(&k2, &v2, 1, &error) == 0 && strstr(error.message, "invalid sslmode") != NULL);
    free_error(&error);
    pam_pg_str k3[2] = {{"host", 4}, {"port", 4}}, v3[2] = {{"a,b,c", 5}, {"1,2", 3}};
    CHECK(ops->connect(k3, v3, 2, &error) == 0 && strstr(error.message, "number of ports") != NULL);
    free_error(&error);
}

int main(void)
{
    pamc_pg_register();
    CHECK(ops != NULL && ops->version == PAM_PG_OPS_VERSION);
    test_rewrite();
    test_scram_vector();
    test_config_errors();
    if (getenv("PG_FAKE") != NULL) {
        test_session("trust");
        test_session("cleartext");
        test_session("md5");
        test_session("scram");
    } else {
        printf("  (PG_FAKE not set: session tests skipped)\n");
    }
    printf("pg_test: ok\n");
    return 0;
}
