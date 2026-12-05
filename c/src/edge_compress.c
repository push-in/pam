/*
 * gzip / brotli copies of stored pages, built on one helper thread.
 *
 * One compression at a time per worker (Rust: a semaphore of one): when the
 * helper is busy the entry is simply served uncompressed, so a cache-busting
 * load cannot pile up CPU work or memory. The helper only reads the entry's
 * immutable body (the job holds a reference) and hands the result back to
 * the loop thread with pamc_loop_post().
 */
#define _GNU_SOURCE
#include <brotli/encode.h>
#include <pthread.h>
#include <stdlib.h>
#include <string.h>
#include <zlib.h>

#include "edge.h"
#include "loop.h"

enum { JOB_IDLE, JOB_QUEUED, JOB_RUNNING, JOB_DONE };

static pthread_mutex_t lock = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t wake = PTHREAD_COND_INITIALIZER;
static pthread_cond_t finished = PTHREAD_COND_INITIALIZER;
static pthread_t helper;
static bool started;
static bool stopping;
static int state = JOB_IDLE;
static struct {
    edge_cache *cache;
    edge_entry *entry;
    const void *body;
    size_t length;
    char *gzip;
    size_t gzip_length;
    char *brotli;
    size_t brotli_length;
} job;

bool edge_gzip(const void *data, size_t length, char **out, size_t *out_length)
{
    *out = NULL;
    z_stream stream;
    memset(&stream, 0, sizeof stream);
    if (deflateInit2(&stream, 6, Z_DEFLATED, 15 + 16, 8, Z_DEFAULT_STRATEGY) != Z_OK) {
        return false;
    }
    size_t bound = deflateBound(&stream, (uLong) length);
    char *buffer = malloc(bound);
    if (buffer == NULL) {
        deflateEnd(&stream);
        return false;
    }
    stream.next_in = (Bytef *) data;
    stream.avail_in = (uInt) length;
    stream.next_out = (Bytef *) buffer;
    stream.avail_out = (uInt) bound;
    int status = deflate(&stream, Z_FINISH);
    size_t produced = stream.total_out;
    deflateEnd(&stream);
    if (status != Z_STREAM_END || produced >= length) {
        free(buffer);
        return false;
    }
    char *shrunk = realloc(buffer, produced);
    *out = shrunk != NULL ? shrunk : buffer;
    *out_length = produced;
    return true;
}

bool edge_brotli(const void *data, size_t length, char **out, size_t *out_length)
{
    *out = NULL;
    size_t bound = BrotliEncoderMaxCompressedSize(length);
    if (bound == 0) {
        return false;
    }
    char *buffer = malloc(bound);
    if (buffer == NULL) {
        return false;
    }
    size_t produced = bound;
    if (!BrotliEncoderCompress(5, 22, BROTLI_MODE_GENERIC, length, data, &produced, (uint8_t *) buffer)
        || produced >= length) {
        free(buffer);
        return false;
    }
    char *shrunk = realloc(buffer, produced);
    *out = shrunk != NULL ? shrunk : buffer;
    *out_length = produced;
    return true;
}

static void collect(void *unused)
{
    (void) unused;
    pthread_mutex_lock(&lock);
    if (state != JOB_DONE) {
        pthread_mutex_unlock(&lock);
        return;
    }
    edge_cache *cache = job.cache;
    edge_entry *entry = job.entry;
    char *gzip = job.gzip, *brotli = job.brotli;
    size_t gzip_length = job.gzip_length, brotli_length = job.brotli_length;
    memset(&job, 0, sizeof job);
    state = JOB_IDLE;
    pthread_mutex_unlock(&lock);
    edge_cache_attach_encoded(cache, entry, gzip, gzip_length, brotli, brotli_length);
    edge_entry_release(entry);
}

static void *run(void *unused)
{
    (void) unused;
    pthread_mutex_lock(&lock);
    for (;;) {
        while (state != JOB_QUEUED && !stopping) {
            pthread_cond_wait(&wake, &lock);
        }
        if (stopping) {
            break;
        }
        state = JOB_RUNNING;
        const void *body = job.body;
        size_t length = job.length;
        pthread_mutex_unlock(&lock);
        char *gzip = NULL, *brotli = NULL;
        size_t gzip_length = 0, brotli_length = 0;
        edge_gzip(body, length, &gzip, &gzip_length);
        edge_brotli(body, length, &brotli, &brotli_length);
        pthread_mutex_lock(&lock);
        job.gzip = gzip;
        job.gzip_length = gzip_length;
        job.brotli = brotli;
        job.brotli_length = brotli_length;
        state = JOB_DONE;
        pthread_cond_broadcast(&finished);
        if (!stopping) {
            pthread_mutex_unlock(&lock);
            pamc_loop_post(collect, NULL);
            pthread_mutex_lock(&lock);
        }
    }
    pthread_mutex_unlock(&lock);
    return NULL;
}

bool edge_compress_submit(edge_cache *cache, edge_entry *entry, const void *body, size_t length)
{
    pthread_mutex_lock(&lock);
    if (state != JOB_IDLE || stopping) {
        pthread_mutex_unlock(&lock);
        return false;
    }
    if (!started) {
        pthread_attr_t attributes;
        pthread_attr_init(&attributes);
        pthread_attr_setstacksize(&attributes, 256 * 1024);
        bool ok = pthread_create(&helper, &attributes, run, NULL) == 0;
        pthread_attr_destroy(&attributes);
        if (!ok) {
            pthread_mutex_unlock(&lock);
            return false;
        }
        started = true;
    }
    job.cache = cache;
    job.entry = entry;
    job.body = body;
    job.length = length;
    state = JOB_QUEUED;
    pthread_cond_signal(&wake);
    pthread_mutex_unlock(&lock);
    return true;
}

void edge_compress_wait(void)
{
    pthread_mutex_lock(&lock);
    while (state == JOB_QUEUED || state == JOB_RUNNING) {
        pthread_cond_wait(&finished, &lock);
    }
    pthread_mutex_unlock(&lock);
    collect(NULL);
}

void edge_compress_shutdown(void)
{
    pthread_mutex_lock(&lock);
    if (!started) {
        pthread_mutex_unlock(&lock);
        return;
    }
    stopping = true;
    pthread_cond_broadcast(&wake);
    pthread_mutex_unlock(&lock);
    pthread_join(helper, NULL);
    pthread_mutex_lock(&lock);
    started = false;
    stopping = false;
    edge_entry *entry = state != JOB_IDLE ? job.entry : NULL;
    free(job.gzip);
    free(job.brotli);
    memset(&job, 0, sizeof job);
    state = JOB_IDLE;
    pthread_mutex_unlock(&lock);
    edge_entry_release(entry);
}
