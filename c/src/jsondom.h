/*
 * Small JSON reader for the PHP <-> core envelopes. Every node and string of
 * one document lives in a single arena: parsing is one allocation in the
 * common case, and the whole document is released with one free().
 */
#ifndef PAMC_JSONDOM_H
#define PAMC_JSONDOM_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

typedef enum jnode_type { J_NULL, J_FALSE, J_TRUE, J_NUMBER, J_STRING, J_ARRAY, J_OBJECT } jnode_type;

typedef struct jnode jnode;
struct jnode {
    jnode_type type;
    const char *key;        /* member name when inside an object */
    size_t key_length;
    const char *string;     /* J_STRING (unescaped, NUL terminated) */
    size_t length;          /* J_STRING byte length; J_ARRAY/J_OBJECT child count */
    double number;
    int64_t integer;
    bool is_integer;
    jnode *first;           /* first child */
    jnode *next;            /* next sibling */
};

typedef struct jdoc {
    jnode *root;
    void *arena;
} jdoc;

/* Returns false on malformed input or allocation failure. */
bool jdoc_parse(jdoc *doc, const char *json, size_t length);
void jdoc_free(jdoc *doc);
const jnode *jobj_get(const jnode *object, const char *key);
int64_t jnode_int(const jnode *node, int64_t fallback);

/* Base64 (standard alphabet) decode into out (needs length*3/4 bytes). */
bool base64_decode(const char *in, size_t length, unsigned char *out, size_t *out_length);

#endif
