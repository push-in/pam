/* Unit tests of the admin plane renderers, ported from src/control_plane.rs (mod tests). */
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "control.h"

static int failures;

#define CHECK(condition)                                                                                                      \
    do {                                                                                                                      \
        if (!(condition)) {                                                                                                   \
            fprintf(stderr, "%s:%d: check failed: %s\n", __FILE__, __LINE__, #condition);                                    \
            failures++;                                                                                                       \
        }                                                                                                                     \
    } while (0)

static pamc_cp_record worker(unsigned id, const char *pool, uint64_t lag, uint64_t max, uint64_t total, uint64_t samples)
{
    pamc_cp_record r;
    memset(&r, 0, sizeof r);
    r.id = id;
    r.generation = 1;
    r.pid = 1000 + id;
    r.pool = pool;
    r.state = CP_READY;
    r.metrics.v[CPM_LAG_US] = lag;
    r.metrics.v[CPM_LAG_MAX_US] = max;
    r.metrics.v[CPM_LAG_TOTAL_US] = total;
    r.metrics.v[CPM_LAG_SAMPLES] = samples;
    return r;
}

static bool contains(const char *haystack, const char *needle)
{
    return haystack != NULL && strstr(haystack, needle) != NULL;
}

static void aggregates_event_loop_lag_as_a_maximum(void)
{
    pamc_cp_record workers[3] = {worker(1, "web", 1250, 8000, 4000, 2), worker(2, "web", 4500, 9000, 12000, 4),
                                 worker(3, "jobs", 2000, 7000, 5000, 2)};
    workers[0].metrics.v[CPM_DISCONNECTS] = 2;
    workers[1].metrics.v[CPM_DISCONNECTS] = 3;
    workers[2].metrics.v[CPM_DISCONNECTS] = 1;
    pamc_cp_snapshot s = {true, true, 3, 1, 3, workers};
    size_t length;
    char *metrics = pamc_cp_metrics_text(&s, &length);
    CHECK(contains(metrics, "pam_http_client_disconnect_cancellations_total 6\n"));
    CHECK(contains(metrics, "pam_event_loop_lag_seconds 0.004500\n"));
    CHECK(contains(metrics, "pam_event_loop_lag_max_seconds 0.009000\n"));
    CHECK(contains(metrics, "pam_event_loop_lag_average_seconds 0.002625\n"));
    CHECK(contains(metrics, "pam_pool_event_loop_lag_seconds{pool=\"web\"} 0.004500\n"));
    CHECK(contains(metrics, "pam_pool_event_loop_lag_max_seconds{pool=\"web\"} 0.009000\n"));
    CHECK(contains(metrics, "pam_pool_event_loop_lag_average_seconds{pool=\"web\"} 0.002667\n"));
    CHECK(contains(metrics, "pam_pool_event_loop_lag_seconds{pool=\"jobs\"} 0.002000\n"));
    CHECK(contains(metrics,
                   "pam_worker_event_loop_lag_average_seconds{worker=\"1\",generation=\"1\",pid=\"1001\",pool=\"web\"} 0.002000\n"));
    CHECK(contains(metrics, "pam_cluster_ready 1\npam_cluster_workers 3\n"));
    /* pools sorted: jobs before web */
    CHECK(metrics != NULL && strstr(metrics, "pam_pool_workers{pool=\"jobs\"} 1") < strstr(metrics, "pam_pool_workers{pool=\"web\"} 2"));
    free(metrics);
}

static void hostile_worker_pool_labels_cannot_inject_prometheus_series(void)
{
    pamc_cp_record workers[1] = {worker(1, "web\\blue\"}\npam_injected 1\n#", 1000, 2000, 3000, 2)};
    pamc_cp_snapshot s = {true, true, 1, 1, 1, workers};
    size_t length;
    char *metrics = pamc_cp_metrics_text(&s, &length);
    CHECK(!contains(metrics, "\npam_injected"));
    CHECK(contains(metrics, "pool=\"web\\\\blue\\\"}\\npam_injected 1\\n#\""));
    free(metrics);
    char out[64];
    pamc_cp_label("web\\blue\"}\npam_injected 1", out, sizeof out);
    CHECK(strcmp(out, "web\\\\blue\\\"}\\npam_injected 1") == 0);
}

static void route(const char *method, const char *path, const pamc_cp_snapshot *s, const uint8_t *digest, const char *bearer,
                  pamc_cp_response *out)
{
    pamc_cp_route(method, path, s, digest, bearer, bearer != NULL ? strlen(bearer) : 0, out);
}

static void emits_versioned_bounded_worker_diagnostics(void)
{
    pamc_cp_record workers[2] = {worker(1, "web", 12500, 20000, 30000, 2), worker(2, "jobs", 500, 4000, 9000, 3)};
    pamc_cp_snapshot s = {true, true, 2, 7, 2, workers};
    pamc_cp_response r;
    route("GET", "/diagnostics", &s, NULL, NULL, &r);
    CHECK(r.status == 200);
    CHECK(contains(r.body, "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":1,\"generation\":7,\"desiredWorkers\":2,"
                           "\"readyWorkers\":2,\"workers\":[{\"workerId\":1,\"generation\":1,\"pid\":1001,\"pool\":\"web\","
                           "\"lifecycleCode\":2,\"resultCode\":1,\"currentLagMicros\":12500,\"maxLagMicros\":20000,"
                           "\"averageLagMicros\":15000,\"lagSampleCount\":2}"));
    free(r.body);
}

static void rejects_unknown_worker_lifecycle_in_diagnostics(void)
{
    pamc_cp_record workers[1] = {worker(1, "web", 0, 0, 0, 0)};
    workers[0].state = 9;
    pamc_cp_snapshot s = {false, false, 1, 0, 1, workers};
    pamc_cp_response r;
    route("GET", "/diagnostics", &s, NULL, NULL, &r);
    CHECK(r.status == 503);
    CHECK(r.body != NULL && strcmp(r.body, "{\"resultCode\":2,\"schemaVersion\":1,\"surfaceCode\":1}") == 0);
    free(r.body);
}

static void routes_diagnostics_as_a_versioned_json_contract(void)
{
    pamc_cp_record workers[1] = {worker(1, "web", 2000, 4000, 6000, 2)};
    pamc_cp_snapshot s = {true, true, 1, 3, 1, workers};
    pamc_cp_response r;
    route("GET", "/diagnostics", &s, NULL, NULL, &r);
    CHECK(r.status == 200 && strcmp(r.content_type, "application/json") == 0);
    free(r.body);
    route("POST", "/diagnostics", &s, NULL, NULL, &r);
    CHECK(r.status == 405);
    CHECK(strcmp(r.body, "{\"error\":\"Method Not Allowed\"}") == 0);
    free(r.body);
    route("GET", "/nope", &s, NULL, NULL, &r);
    CHECK(r.status == 404 && strcmp(r.body, "{\"error\":\"Not Found\"}") == 0);
    free(r.body);
    route("GET", "/metrics", &s, NULL, NULL, &r);
    CHECK(r.status == 200 && strcmp(r.content_type, "text/plain; version=0.0.4") == 0);
    free(r.body);
}

static void preserves_health_fields_inside_a_versioned_integer_contract(void)
{
    pamc_cp_record workers[1] = {worker(1, "web", 0, 0, 0, 0)};
    pamc_cp_snapshot s = {true, true, 1, 9, 1, workers};
    pamc_cp_response r;
    route("GET", "/ready", &s, NULL, NULL, &r);
    CHECK(r.status == 200);
    CHECK(r.body != NULL
          && strcmp(r.body, "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":1,\"healthy\":true,\"generation\":9,"
                            "\"desiredWorkers\":1,\"readyWorkers\":1,\"workers\":[{\"id\":1,\"generation\":1,\"pid\":1001,"
                            "\"pool\":\"web\",\"state\":2}]}")
                 == 0);
    free(r.body);
    /* not ready: desired workers missing -> 503 with healthy false */
    s.desired_workers = 2;
    route("GET", "/ready", &s, NULL, NULL, &r);
    CHECK(r.status == 503 && contains(r.body, "\"resultCode\":2,\"healthy\":false"));
    free(r.body);
    route("GET", "/live", &s, NULL, NULL, &r);
    CHECK(r.status == 200);
    free(r.body);
    s.startup_complete = false;
    route("GET", "/startup", &s, NULL, NULL, &r);
    CHECK(r.status == 503);
    free(r.body);
    /* null pool */
    workers[0].pool = NULL;
    s.desired_workers = 1;
    s.startup_complete = true;
    route("GET", "/ready", &s, NULL, NULL, &r);
    CHECK(contains(r.body, "\"pool\":null"));
    free(r.body);
    /* a busy worker past its deadline is not ready */
    workers[0].state = CP_BUSY;
    workers[0].deadline_exceeded = true;
    route("GET", "/ready", &s, NULL, NULL, &r);
    CHECK(r.status == 503 && contains(r.body, "\"readyWorkers\":0"));
    free(r.body);
}

static void invalid_worker_state_fails_health_closed_with_a_valid_envelope(void)
{
    pamc_cp_record workers[1] = {worker(1, "web", 0, 0, 0, 0)};
    workers[0].state = 9;
    pamc_cp_snapshot s = {true, true, 1, 4, 1, workers};
    pamc_cp_response r;
    route("GET", "/live", &s, NULL, NULL, &r);
    CHECK(r.status == 503);
    CHECK(r.body != NULL
          && strcmp(r.body, "{\"schemaVersion\":1,\"surfaceCode\":1,\"resultCode\":2,\"healthy\":false,\"generation\":4,"
                            "\"desiredWorkers\":1,\"readyWorkers\":0,\"workers\":[]}")
                 == 0);
    free(r.body);
}

static void authenticates_control_plane_tokens_without_storing_plaintext(void)
{
    pamc_cp_snapshot s = {0};
    uint8_t digest[32];
    pamc_admin_sha256("0123456789abcdef0123456789abcdef", 32, digest);
    pamc_cp_response r;
    route("GET", "/diagnostics", &s, digest, NULL, &r);
    CHECK(r.status == 401 && strcmp(r.body, "{\"error\":\"Unauthorized\"}") == 0);
    free(r.body);
    route("GET", "/diagnostics", &s, digest, "wrong-token", &r);
    CHECK(r.status == 401);
    free(r.body);
    route("POST", "/diagnostics", &s, digest, "wrong-token", &r);
    CHECK(r.status == 401); /* 401 before 405 */
    free(r.body);
    route("GET", "/diagnostics", &s, digest, "0123456789abcdef0123456789abcdef", &r);
    CHECK(r.status == 200);
    free(r.body);
}

static void deadline_follows_the_busy_record(void)
{
    CHECK(!pamc_cp_deadline_exceeded(CP_BUSY, 0, 5000));     /* no deadline */
    CHECK(!pamc_cp_deadline_exceeded(CP_BUSY, 5001, 5000));  /* not yet */
    CHECK(pamc_cp_deadline_exceeded(CP_BUSY, 5000, 5000));   /* now >= deadline */
    CHECK(!pamc_cp_deadline_exceeded(CP_READY, 4000, 5000)); /* only a Busy record */
    CHECK(!pamc_cp_deadline_exceeded(CP_DRAINING, 4000, 5000));
}

static void sha256_known_answer(void)
{
    uint8_t digest[32];
    pamc_admin_sha256("abc", 3, digest);
    static const uint8_t expected[32] = {0xba, 0x78, 0x16, 0xbf, 0x8f, 0x01, 0xcf, 0xea, 0x41, 0x41, 0x40,
                                         0xde, 0x5d, 0xae, 0x22, 0x23, 0xb0, 0x03, 0x61, 0xa3, 0x96, 0x17,
                                         0x7a, 0x9c, 0xb4, 0x10, 0xff, 0x61, 0xf2, 0x00, 0x15, 0xad};
    CHECK(memcmp(digest, expected, 32) == 0);
}

int main(void)
{
    aggregates_event_loop_lag_as_a_maximum();
    hostile_worker_pool_labels_cannot_inject_prometheus_series();
    emits_versioned_bounded_worker_diagnostics();
    rejects_unknown_worker_lifecycle_in_diagnostics();
    routes_diagnostics_as_a_versioned_json_contract();
    preserves_health_fields_inside_a_versioned_integer_contract();
    invalid_worker_state_fails_health_closed_with_a_valid_envelope();
    authenticates_control_plane_tokens_without_storing_plaintext();
    sha256_known_answer();
    deadline_follows_the_busy_record();
    if (failures != 0) {
        fprintf(stderr, "control_plane_test: %d failure(s)\n", failures);
        return 1;
    }
    puts("control_plane_test: 10 groups passed");
    return 0;
}
