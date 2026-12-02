/*
 * Async native operations (DNS, file read/write, process, signal).
 * Placeholder: answers every operation with an error until the helper-thread
 * implementation lands. The pending answer is a token in the request's ops
 * slot, so a cancelled request is never touched again.
 */
#include <stdlib.h>

#include "jsondom.h"
#include "request.h"

typedef struct pending {
    pamc_request *request; /* NULL once cancelled */
} pending;

static void answer_unsupported(void *data)
{
    pending *p = data;
    pamc_request *request = p->request;
    if (request != NULL) {
        *pamc_request_ops_slot(request) = NULL;
    }
    free(p);
    if (request != NULL) {
        pamc_request_resume_json(request, "{\"error\":\"this async operation is not supported by the C core yet\"}");
    }
}

void pamc_ops_start(pamc_request *request, int kind, const struct jnode *operation, uint64_t timeout_ms)
{
    (void) kind;
    (void) operation;
    (void) timeout_ms;
    pending *p = malloc(sizeof *p);
    if (p == NULL) {
        return; /* the operation timer answers with a timeout */
    }
    p->request = request;
    *pamc_request_ops_slot(request) = p;
    if (!pamc_defer(answer_unsupported, p)) {
        *pamc_request_ops_slot(request) = NULL;
        free(p);
    }
}

void pamc_ops_cancel(pamc_request *request)
{
    pending *p = *pamc_request_ops_slot(request);
    if (p != NULL) {
        p->request = NULL; /* freed when its deferred call runs */
        *pamc_request_ops_slot(request) = NULL;
    }
}
