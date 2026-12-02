/*
 * Streams multipart/form-data request bodies to temporary files (port of
 * src/upload.rs), like PHP's own rfc1867 handler: file parts go to disk as the
 * body arrives, upload_max_filesize / post_max_size / max_file_uploads /
 * max_multipart_body_parts and the MAX_FILE_SIZE field are applied, and PHP
 * receives the form fields plus a manifest of the files (multipartJson in the
 * request context) instead of the body. Memory stays bounded whatever the
 * upload size.
 *
 * Temporary files are named php-pam-<pid namespace>-<pid>-<random> and are
 * deleted when the request ends (unless the application moved them), when the
 * connection is lost mid-upload, when the worker exits, and by the next worker
 * when a worker died.
 */
#ifndef PAMC_UPLOAD_H
#define PAMC_UPLOAD_H

#include <stdbool.h>
#include <stddef.h>
#include <stdint.h>

#include "request.h"

typedef struct pamc_upload_limits {
    bool enabled;            /* file_uploads */
    uint64_t max_file_bytes; /* upload_max_filesize; 0 = unlimited */
    uint64_t max_post_bytes; /* post_max_size; 0 = unlimited */
    size_t max_files;        /* max_file_uploads */
    size_t max_parts;        /* max_multipart_body_parts; 0 = unlimited */
    char directory[512];     /* upload_tmp_dir or the system temporary directory */
} pamc_upload_limits;

typedef struct pamc_upload pamc_upload;

/* Reads the "uploads" object of the server configuration (defaults otherwise). */
void pamc_upload_configure(const char *config_json, size_t length);
void pamc_upload_set_limits(const pamc_upload_limits *limits);
const pamc_upload_limits *pamc_upload_get_limits(void);

/* Whether this request body is streamed as an upload (POST multipart/form-data). */
bool pamc_upload_applies(const pamc_request_input *head);

/*
 * Starts an upload for a parsed request head (copied: the transport may reuse
 * its buffer). Body framing: content_length when has_length, chunked, or no
 * body. NULL on allocation failure.
 */
pamc_upload *pamc_upload_begin(const pamc_request_input *head, bool has_length, uint64_t content_length, bool chunked);

typedef enum pamc_upload_state {
    PAMC_UPLOAD_MORE = 0,  /* consumed what it could; wants more bytes */
    PAMC_UPLOAD_DONE = 1,  /* body complete: dispatch pamc_upload_input() */
    PAMC_UPLOAD_ERROR = -1 /* answer pamc_upload_error() and close */
} pamc_upload_state;

/* Feeds body bytes; *consumed bytes were used (the rest belongs to the next request). */
pamc_upload_state pamc_upload_feed(pamc_upload *upload, const char *data, size_t length, size_t *consumed);
/* The client closed its side before the body ended. */
pamc_upload_state pamc_upload_eof(pamc_upload *upload);

/* Error to answer with after PAMC_UPLOAD_ERROR. */
int pamc_upload_error(const pamc_upload *upload, const char **message);
/* DONE with part of the body left unread (oversized body): close after the response. */
bool pamc_upload_must_close(const pamc_upload *upload);

/* The request to dispatch: the copied head, an empty body and multipart_json. */
const pamc_request_input *pamc_upload_input(pamc_upload *upload);

/* Registers the temporary files with PHP (is_uploaded_file()). false: refused. */
bool pamc_upload_register(pamc_upload *upload);

/*
 * The request is over (or the connection is gone): files PHP did not move
 * are deleted and the upload is freed. NULL is a no-op.
 */
void pamc_upload_end(pamc_upload *upload);

/* Deletes temporary uploads of dead processes of this PID namespace (worker start). */
size_t pamc_upload_sweep_orphans(void);
/* Deletes this process's temporary uploads (worker exit). */
size_t pamc_upload_sweep_own(void);

/* Live temporary files and uploads (tests). */
size_t pamc_upload_live(void);

#endif
