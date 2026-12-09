/*
 * Shared-memory tables: fixed-size hash tables that several PHP worker
 * processes read and write concurrently, with Swoole\Table semantics (port of
 * src/shared_table.rs and src/shared_memory_server.rs).
 *
 * Segment layout: a 128-byte header, up to 256 lock stripes of 64 bytes,
 * one 4-byte head per bucket and a fixed pool of rows. An all-zero segment is
 * a valid empty table: nothing is initialized up front and pages are only
 * committed as rows are written.
 *
 * Concurrency: each bucket belongs to one stripe. A stripe lock is a word
 * holding its owner's thread id (process id on Darwin); an operation holds at
 * most one stripe and never calls back into PHP while holding it. Free rows
 * form a tagged lock-free stack.
 *
 * Crash safety: a worker can die at any instruction (SIGKILL, OOM). A waiter
 * that finds a stripe owned by a dead owner takes it over and repairs it:
 * rows whose write was interrupted are dropped, broken chains are cut and the
 * stripe count is recomputed. A row allocated but never linked by a dead
 * writer is reclaimed by a full collection when the table runs out of rows.
 * No interrupted write is ever visible to a reader, and no lock is ever lost.
 *
 * Named tables: in a cluster, the master runs a tiny segment server thread on
 * an abstract Unix socket (peer uid checked). Workers ask it for a memfd by
 * name and receive it over SCM_RIGHTS, so every worker maps the same pages,
 * rows survive worker restarts, and the kernel frees everything when the
 * master and its workers exit, even after SIGKILL.
 */
#define _GNU_SOURCE
#include "shared.h"

#include <errno.h>
#include <poll.h>
#include <pthread.h>
#include <sched.h>
#include <signal.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/mman.h>
#include <sys/random.h>
#include <sys/socket.h>
#include <sys/syscall.h>
#include <sys/un.h>
#include <time.h>
#include <unistd.h>

#include "../../native/pam_shared.h"

#define MAGIC 0x50414d5f54424c31ull /* "PAM_TBL1" */
#define HEADER_BYTES 128u
#define STRIPE_BYTES 64u
#define MAX_STRIPES 256u
#define ROW_HEADER_BYTES 24u
#define MAX_SEGMENT_BYTES (1ull << 40)

#define STATE_FREE 0u
#define STATE_LIVE 1u
#define STATE_WRITING 2u

typedef struct header {
    uint64_t magic;
    uint64_t layout;
    uint64_t seed;
    uint32_t bump; /* rows ever handed out; rows at and above it are untouched */
    uint32_t gc_lock;
    uint64_t free_head; /* (tag << 32) | (row + 1); 0 = empty */
    uint64_t recoveries;
    uint64_t leak_suspected;
} header;

typedef struct stripe {
    uint32_t lock;
    uint32_t count;
} stripe;

typedef struct row_header {
    uint32_t state;
    uint32_t next; /* row + 1 in the bucket chain or free stack; 0 = end */
    uint64_t hash;
    uint32_t key_length;
    uint32_t reserved;
} row_header;

_Static_assert(sizeof(header) <= HEADER_BYTES, "header");
_Static_assert(sizeof(row_header) == ROW_HEADER_BYTES, "row header");

typedef struct layout {
    uint32_t capacity, key_size, value_size, stripes;
    uint64_t schema;
    size_t row_stride, buckets_offset, rows_offset, segment_bytes;
} layout;

typedef struct mapping {
    unsigned char *base;
    size_t length;
} mapping;

struct pamc_table {
    mapping map;
    bool owns_map; /* anonymous tables unmap on close; named ones live in the registry */
    layout layout;
    uint64_t seed;
};

#define LOAD(p) __atomic_load_n((p), __ATOMIC_ACQUIRE)
#define LOAD_RELAXED(p) __atomic_load_n((p), __ATOMIC_RELAXED)
#define STORE(p, v) __atomic_store_n((p), (v), __ATOMIC_RELEASE)
#define STORE_RELAXED(p, v) __atomic_store_n((p), (v), __ATOMIC_RELAXED)

static char *error_text(const char *format, ...) __attribute__((format(printf, 1, 2)));
static char *error_text(const char *format, ...)
{
    char buffer[256];
    va_list arguments;
    va_start(arguments, format);
    vsnprintf(buffer, sizeof buffer, format, arguments);
    va_end(arguments);
    return strdup(buffer);
}

static void report(char **error, char *message)
{
    if (error != NULL) {
        *error = message;
    } else {
        free(message);
    }
}

/* ---- layout ---- */

static size_t align8(size_t value) { return (value + 7) & ~(size_t) 7; }
static size_t align64(size_t value) { return (value + 63) & ~(size_t) 63; }
static size_t align_page(size_t value) { return (value + 4095) & ~(size_t) 4095; }

static bool layout_new(uint64_t rows, uint32_t key_size, uint32_t value_size, uint64_t schema, layout *out, char **error)
{
    if (rows == 0 || rows > PAMC_TABLE_MAX_ROWS) {
        report(error, error_text("table size must be between 1 and %llu rows", (unsigned long long) PAMC_TABLE_MAX_ROWS));
        return false;
    }
    if (key_size == 0 || key_size > PAMC_TABLE_MAX_KEY) {
        report(error, error_text("table key size must be between 1 and %u bytes", PAMC_TABLE_MAX_KEY));
        return false;
    }
    if (value_size > PAMC_TABLE_MAX_VALUE) {
        report(error, error_text("table rows cannot exceed %u bytes", PAMC_TABLE_MAX_VALUE));
        return false;
    }
    uint64_t capacity = 1;
    while (capacity < rows) {
        capacity <<= 1;
    }
    uint64_t stripes = capacity < MAX_STRIPES ? capacity : MAX_STRIPES;
    size_t row_stride = ROW_HEADER_BYTES + align8(key_size) + align8(value_size);
    size_t buckets_offset = HEADER_BYTES + (size_t) stripes * STRIPE_BYTES;
    size_t rows_offset = align64(buckets_offset + (size_t) capacity * 4);
    unsigned __int128 total = (unsigned __int128) capacity * row_stride + rows_offset;
    if (total > MAX_SEGMENT_BYTES) {
        report(error, error_text("table would need %llu bytes of shared memory", (unsigned long long) total));
        return false;
    }
    *out = (layout) {
        .capacity = (uint32_t) capacity,
        .key_size = key_size,
        .value_size = value_size,
        .stripes = (uint32_t) stripes,
        .schema = schema,
        .row_stride = row_stride,
        .buckets_offset = buckets_offset,
        .rows_offset = rows_offset,
        .segment_bytes = align_page((size_t) total),
    };
    return true;
}

static uint64_t layout_fingerprint(const layout *l)
{
    uint64_t hash = 0xcbf29ce484222325ull;
    uint64_t parts[4] = {l->capacity, l->key_size, l->value_size, l->schema};
    for (int i = 0; i < 4; i++) {
        for (int b = 0; b < 8; b++) {
            hash = (hash ^ ((parts[i] >> (8 * b)) & 0xff)) * 0x100000001b3ull;
        }
    }
    return hash | 1;
}

/* ---- accessors ---- */

static header *hdr(const pamc_table *t) { return (header *) t->map.base; }
static stripe *stripe_at(const pamc_table *t, uint32_t index)
{
    return (stripe *) (t->map.base + HEADER_BYTES + (size_t) index * STRIPE_BYTES);
}
static uint32_t *bucket_at(const pamc_table *t, uint32_t index)
{
    return (uint32_t *) (t->map.base + t->layout.buckets_offset + (size_t) index * 4);
}
static unsigned char *row_base(const pamc_table *t, uint32_t row)
{
    return t->map.base + t->layout.rows_offset + (size_t) row * t->layout.row_stride;
}
static row_header *row_at(const pamc_table *t, uint32_t row) { return (row_header *) row_base(t, row); }
static unsigned char *key_ptr(const pamc_table *t, uint32_t row) { return row_base(t, row) + ROW_HEADER_BYTES; }
static unsigned char *value_ptr(const pamc_table *t, uint32_t row) { return key_ptr(t, row) + align8(t->layout.key_size); }

/* ---- SipHash-1-3 keyed by the segment seed ---- */

#define ROTL(x, b) (uint64_t)(((x) << (b)) | ((x) >> (64 - (b))))
#define SIPROUND                                                                                                       \
    do {                                                                                                               \
        v0 += v1; v1 = ROTL(v1, 13); v1 ^= v0; v0 = ROTL(v0, 32);                                                     \
        v2 += v3; v3 = ROTL(v3, 16); v3 ^= v2;                                                                         \
        v0 += v3; v3 = ROTL(v3, 21); v3 ^= v0;                                                                         \
        v2 += v1; v1 = ROTL(v1, 17); v1 ^= v2; v2 = ROTL(v2, 32);                                                     \
    } while (0)

static uint64_t siphash13(uint64_t seed, const unsigned char *data, size_t length)
{
    uint64_t k0 = seed, k1 = ROTL(seed, 32) ^ 0x9e3779b97f4a7c15ull;
    uint64_t v0 = k0 ^ 0x736f6d6570736575ull, v1 = k1 ^ 0x646f72616e646f6dull;
    uint64_t v2 = k0 ^ 0x6c7967656e657261ull, v3 = k1 ^ 0x7465646279746573ull;
    size_t blocks = length / 8;
    for (size_t i = 0; i < blocks; i++) {
        uint64_t m;
        memcpy(&m, data + i * 8, 8); /* little endian (x86_64, aarch64) */
        v3 ^= m;
        SIPROUND;
        v0 ^= m;
    }
    uint64_t tail = (uint64_t) (length & 0xff) << 56;
    for (size_t i = 0; i < (length & 7); i++) {
        tail |= (uint64_t) data[blocks * 8 + i] << (8 * i);
    }
    v3 ^= tail;
    SIPROUND;
    v0 ^= tail;
    v2 ^= 0xff;
    SIPROUND;
    SIPROUND;
    SIPROUND;
    return v0 ^ v1 ^ v2 ^ v3;
}

static uint64_t table_hash(const pamc_table *t, const char *key, size_t length)
{
    return siphash13(t->seed, (const unsigned char *) key, length);
}

uint64_t pamc_table_hash(pamc_table *table, const char *key, size_t key_length)
{
    return table_hash(table, key, key_length);
}

/* ---- owner-tracking locks ---- */

static uint32_t fork_generation;
static __thread uint32_t owner_generation = UINT32_MAX;
static __thread uint32_t owner_id;
static pthread_once_t atfork_once = PTHREAD_ONCE_INIT;

static void on_fork_child(void) { __atomic_add_fetch(&fork_generation, 1, __ATOMIC_RELAXED); }
static void register_atfork(void) { pthread_atfork(NULL, NULL, on_fork_child); }

/* Kernel thread id: unique system-wide, so threads of one process exclude
 * each other and a dead owner is detectable. Refreshed after fork.
 * Darwin has no thread id that kill() accepts (pthread_threadid_np is not a
 * pid), so there the owner is the process id. */
static uint32_t current_owner(void)
{
    pthread_once(&atfork_once, register_atfork);
    uint32_t generation = __atomic_load_n(&fork_generation, __ATOMIC_RELAXED);
    if (owner_generation != generation || owner_id == 0) {
#ifdef __APPLE__
        owner_id = (uint32_t) getpid();
#else
        owner_id = (uint32_t) syscall(SYS_gettid);
#endif
        owner_generation = generation;
    }
    return owner_id;
}

static bool process_alive(uint32_t id)
{
    if (kill((pid_t) id, 0) == 0) {
        return true;
    }
    return errno != ESRCH;
}

#ifdef __APPLE__
/* A lock held by `owner` can be taken over when its process is gone. Held
 * under this process's own id, it belongs to another of its threads, which is
 * alive: wait for it like any other waiter. (Only a dead holder whose pid this
 * process got again would look alive; Darwin hands pids out in increasing
 * order up to 99999 before reusing one.) */
static bool owner_lost(uint32_t owner, uint32_t me) { return owner != me && !process_alive(owner); }
#else
/* A lock held by `owner` can be taken over when its owner is gone, or when it
 * is this very thread (a lock leaked by a crash of a previous holder of this id). */
static bool owner_lost(uint32_t owner, uint32_t me) { return owner == me || !process_alive(owner); }
#endif

static void cpu_relax(void)
{
#if defined(__x86_64__) || defined(__i386__)
    __builtin_ia32_pause();
#elif defined(__aarch64__)
    __asm__ __volatile__("yield");
#endif
}

typedef void (*repair_fn)(pamc_table *table, uint32_t stripe_index);

static void lock_word(uint32_t *word, pamc_table *table, uint32_t stripe_index, repair_fn repair)
{
    uint32_t me = current_owner();
    uint32_t spins = 0;
    for (;;) {
        uint32_t expected = 0;
        if (__atomic_compare_exchange_n(word, &expected, me, true, __ATOMIC_ACQUIRE, __ATOMIC_RELAXED)) {
            return;
        }
        if (expected == 0) {
            continue;
        }
        spins++;
        if (spins < 128) {
            cpu_relax();
            continue;
        }
        if (spins < 160) {
            sched_yield();
            continue;
        }
        /* Critical sections are microseconds: check the owner about every millisecond. */
        uint32_t owner = expected;
        if (owner_lost(owner, me)
            && __atomic_compare_exchange_n(word, &owner, me, false, __ATOMIC_ACQUIRE, __ATOMIC_RELAXED)) {
            if (repair != NULL) {
                repair(table, stripe_index);
            }
            return;
        }
        struct timespec pause = {0, 50 * 1000};
        nanosleep(&pause, NULL);
        spins = 140;
    }
}

static void unlock_word(uint32_t *word) { STORE(word, 0); }

static void repair_stripe(pamc_table *t, uint32_t stripe_index);

static void lock_stripe(pamc_table *t, uint32_t stripe_index)
{
    lock_word(&stripe_at(t, stripe_index)->lock, t, stripe_index, repair_stripe);
}

static void unlock_stripe(pamc_table *t, uint32_t stripe_index) { unlock_word(&stripe_at(t, stripe_index)->lock); }

static uint32_t bucket_of(const pamc_table *t, uint64_t hash) { return (uint32_t) (hash & (t->layout.capacity - 1)); }
static uint32_t stripe_of(const pamc_table *t, uint32_t bucket) { return bucket & (t->layout.stripes - 1); }

/* ---- rows ---- */

static bool key_matches(const pamc_table *t, uint32_t row, const char *key, size_t length)
{
    return LOAD_RELAXED(&row_at(t, row)->key_length) == length && memcmp(key_ptr(t, row), key, length) == 0;
}

static bool find(const pamc_table *t, uint32_t bucket, uint64_t hash, const char *key, size_t length, uint32_t *found)
{
    uint32_t link = LOAD(bucket_at(t, bucket));
    uint32_t steps = 0;
    while (link != 0 && steps <= t->layout.capacity) {
        uint32_t row = link - 1;
        if (row >= t->layout.capacity) {
            return false;
        }
        row_header *h = row_at(t, row);
        if (LOAD_RELAXED(&h->hash) == hash && key_matches(t, row, key, length)) {
            *found = row;
            return true;
        }
        link = LOAD(&h->next);
        steps++;
    }
    return false;
}

static bool allocate(pamc_table *t, uint32_t *out)
{
    header *h = hdr(t);
    for (;;) {
        uint64_t head = LOAD(&h->free_head);
        uint32_t link = (uint32_t) head;
        if (link == 0) {
            break;
        }
        uint32_t row = link - 1;
        if (row >= t->layout.capacity) {
            /* only a corrupted stack can get here: abandon it */
            STORE(&h->leak_suspected, 1);
            __atomic_compare_exchange_n(&h->free_head, &head, 0, false, __ATOMIC_ACQ_REL, __ATOMIC_RELAXED);
            break;
        }
        uint32_t next = LOAD(&row_at(t, row)->next);
        uint64_t tagged = (((head >> 32) + 1) << 32) | next;
        if (__atomic_compare_exchange_n(&h->free_head, &head, tagged, true, __ATOMIC_ACQ_REL, __ATOMIC_RELAXED)) {
            *out = row;
            return true;
        }
    }
    uint32_t bump = LOAD_RELAXED(&h->bump);
    while (bump < t->layout.capacity) {
        if (__atomic_compare_exchange_n(&h->bump, &bump, bump + 1, true, __ATOMIC_ACQ_REL, __ATOMIC_RELAXED)) {
            *out = bump;
            return true;
        }
    }
    return false;
}

static void release_row(pamc_table *t, uint32_t row)
{
    header *h = hdr(t);
    row_header *r = row_at(t, row);
    STORE_RELAXED(&r->state, STATE_FREE);
    for (;;) {
        uint64_t head = LOAD(&h->free_head);
        STORE_RELAXED(&r->next, (uint32_t) head);
        uint64_t tagged = (((head >> 32) + 1) << 32) | (uint64_t) (row + 1);
        if (__atomic_compare_exchange_n(&h->free_head, &head, tagged, true, __ATOMIC_ACQ_REL, __ATOMIC_RELAXED)) {
            return;
        }
    }
}

static void apply(pamc_table *t, uint32_t row, const pamc_table_patch *patches, size_t count)
{
    unsigned char *value = value_ptr(t, row);
    for (size_t i = 0; i < count; i++) {
        memcpy(value + patches[i].offset, patches[i].bytes, patches[i].length);
    }
}

/* Links a freshly allocated row into `bucket` (its stripe is held). */
static void insert(pamc_table *t, uint32_t stripe_index, uint32_t bucket, uint32_t row, uint64_t hash, const char *key,
                   size_t length, const pamc_table_patch *patches, size_t count)
{
    row_header *r = row_at(t, row);
    STORE_RELAXED(&r->state, STATE_WRITING);
    STORE_RELAXED(&r->hash, hash);
    STORE_RELAXED(&r->key_length, (uint32_t) length);
    memcpy(key_ptr(t, row), key, length);
    memset(value_ptr(t, row), 0, t->layout.value_size);
    apply(t, row, patches, count);
    uint32_t *head = bucket_at(t, bucket);
    STORE_RELAXED(&r->next, LOAD_RELAXED(head));
    STORE(&r->state, STATE_LIVE);
    STORE(head, row + 1); /* linking is the commit point */
    __atomic_add_fetch(&stripe_at(t, stripe_index)->count, 1, __ATOMIC_RELAXED);
}

static void repair_stripe(pamc_table *t, uint32_t stripe_index)
{
    header *h = hdr(t);
    __atomic_add_fetch(&h->recoveries, 1, __ATOMIC_RELAXED);
    STORE(&h->leak_suspected, 1);
    uint32_t bump = LOAD(&h->bump);
    if (bump > t->layout.capacity) {
        bump = t->layout.capacity;
    }
    uint32_t count = 0;
    for (uint32_t bucket = stripe_index; bucket < t->layout.capacity; bucket += t->layout.stripes) {
        uint32_t *head = bucket_at(t, bucket);
        uint32_t *link_slot = head;
        uint32_t link = LOAD(head);
        uint32_t steps = 0;
        while (link != 0) {
            uint32_t row = link - 1;
            if (!(row < bump && steps < bump)) {
                STORE(link_slot, 0);
                break;
            }
            row_header *r = row_at(t, row);
            uint32_t next = LOAD(&r->next);
            if (LOAD(&r->state) == STATE_LIVE && (LOAD_RELAXED(&r->hash) & (t->layout.capacity - 1)) == bucket) {
                count++;
                link_slot = &r->next;
            } else {
                /* interrupted write (or a stray row): unlink it; the collector frees it */
                STORE(link_slot, next);
            }
            link = next;
            steps++;
        }
    }
    STORE_RELAXED(&stripe_at(t, stripe_index)->count, count);
}

void pamc_table_collect(pamc_table *t)
{
    header *h = hdr(t);
    lock_word(&h->gc_lock, t, 0, NULL);
    for (uint32_t s = 0; s < t->layout.stripes; s++) {
        lock_stripe(t, s);
    }
    uint32_t bump = LOAD(&h->bump);
    if (bump > t->layout.capacity) {
        bump = t->layout.capacity;
    }
    unsigned char *reachable = calloc(bump > 0 ? bump : 1, 1);
    if (reachable != NULL) {
        for (uint32_t bucket = 0; bucket < t->layout.capacity; bucket++) {
            uint32_t link = LOAD(bucket_at(t, bucket));
            while (link != 0) {
                uint32_t row = link - 1;
                if (row >= bump || reachable[row]) {
                    break;
                }
                reachable[row] = 1;
                link = LOAD(&row_at(t, row)->next);
            }
        }
        uint32_t head = 0;
        for (uint32_t row = bump; row-- > 0;) {
            if (!reachable[row]) {
                row_header *r = row_at(t, row);
                STORE_RELAXED(&r->state, STATE_FREE);
                STORE_RELAXED(&r->next, head);
                head = row + 1;
            }
        }
        uint64_t tag = (LOAD(&h->free_head) >> 32) + 1;
        STORE(&h->free_head, (tag << 32) | head);
        STORE(&h->leak_suspected, 0);
        free(reachable);
    }
    for (uint32_t s = t->layout.stripes; s-- > 0;) {
        unlock_stripe(t, s);
    }
    unlock_word(&h->gc_lock);
}

/* ---- operations ---- */

static bool check_key(const pamc_table *t, size_t length, char **error)
{
    if (length > t->layout.key_size) {
        report(error, error_text("table keys cannot exceed %u bytes", t->layout.key_size));
        return false;
    }
    return true;
}

int pamc_table_set(pamc_table *t, const char *key, size_t length, const pamc_table_patch *patches, size_t count,
                   char **error)
{
    if (!check_key(t, length, error)) {
        return -1;
    }
    for (size_t i = 0; i < count; i++) {
        if ((uint64_t) patches[i].offset + patches[i].length > t->layout.value_size) {
            report(error, strdup("column write outside the row"));
            return -1;
        }
    }
    uint64_t hash = table_hash(t, key, length);
    uint32_t bucket = bucket_of(t, hash), s = stripe_of(t, bucket);
    for (int attempt = 0; attempt < 2; attempt++) {
        lock_stripe(t, s);
        uint32_t row;
        if (find(t, bucket, hash, key, length, &row)) {
            row_header *r = row_at(t, row);
            STORE_RELAXED(&r->state, STATE_WRITING);
            __atomic_thread_fence(__ATOMIC_RELEASE);
            apply(t, row, patches, count);
            STORE(&r->state, STATE_LIVE);
            unlock_stripe(t, s);
            return 1;
        }
        if (!allocate(t, &row)) {
            unlock_stripe(t, s);
            if (attempt == 0 && LOAD(&hdr(t)->leak_suspected) != 0) {
                pamc_table_collect(t);
                continue;
            }
            return 0;
        }
        insert(t, s, bucket, row, hash, key, length, patches, count);
        unlock_stripe(t, s);
        return 1;
    }
    return 0;
}

bool pamc_table_get(pamc_table *t, const char *key, size_t length, unsigned char *output, size_t output_length)
{
    if (length > t->layout.key_size || output_length < t->layout.value_size) {
        return false;
    }
    uint64_t hash = table_hash(t, key, length);
    uint32_t bucket = bucket_of(t, hash), s = stripe_of(t, bucket);
    lock_stripe(t, s);
    uint32_t row;
    bool found = find(t, bucket, hash, key, length, &row);
    if (found) {
        memcpy(output, value_ptr(t, row), t->layout.value_size);
    }
    unlock_stripe(t, s);
    return found;
}

bool pamc_table_exists(pamc_table *t, const char *key, size_t length)
{
    if (length > t->layout.key_size) {
        return false;
    }
    uint64_t hash = table_hash(t, key, length);
    uint32_t bucket = bucket_of(t, hash), s = stripe_of(t, bucket);
    lock_stripe(t, s);
    uint32_t row;
    bool found = find(t, bucket, hash, key, length, &row);
    unlock_stripe(t, s);
    return found;
}

bool pamc_table_del(pamc_table *t, const char *key, size_t length)
{
    if (length > t->layout.key_size) {
        return false;
    }
    uint64_t hash = table_hash(t, key, length);
    uint32_t bucket = bucket_of(t, hash), s = stripe_of(t, bucket);
    lock_stripe(t, s);
    uint32_t *slot = bucket_at(t, bucket);
    uint32_t link = LOAD(slot);
    uint32_t steps = 0;
    bool deleted = false;
    while (link != 0 && steps <= t->layout.capacity) {
        uint32_t row = link - 1;
        if (row >= t->layout.capacity) {
            break;
        }
        row_header *r = row_at(t, row);
        uint32_t next = LOAD(&r->next);
        if (LOAD_RELAXED(&r->hash) == hash && key_matches(t, row, key, length)) {
            STORE(slot, next);
            __atomic_sub_fetch(&stripe_at(t, s)->count, 1, __ATOMIC_RELAXED);
            release_row(t, row);
            deleted = true;
            break;
        }
        slot = &r->next;
        link = next;
        steps++;
    }
    unlock_stripe(t, s);
    return deleted;
}

uint64_t pamc_table_count(pamc_table *t)
{
    uint64_t total = 0;
    for (uint32_t s = 0; s < t->layout.stripes; s++) {
        total += LOAD_RELAXED(&stripe_at(t, s)->count);
    }
    return total;
}

int pamc_table_incr(pamc_table *t, const char *key, size_t length, uint32_t offset, bool is_float, int64_t int_delta,
                    double float_delta, int64_t *int_result, double *float_result, char **error)
{
    if (!check_key(t, length, error)) {
        return -1;
    }
    if (offset % 8 != 0 || (uint64_t) offset + 8 > t->layout.value_size) {
        report(error, strdup("numeric column outside the row"));
        return -1;
    }
    uint64_t hash = table_hash(t, key, length);
    uint32_t bucket = bucket_of(t, hash), s = stripe_of(t, bucket);
    for (int attempt = 0; attempt < 2; attempt++) {
        lock_stripe(t, s);
        uint32_t row;
        if (!find(t, bucket, hash, key, length, &row)) {
            if (!allocate(t, &row)) {
                unlock_stripe(t, s);
                if (attempt == 0 && LOAD(&hdr(t)->leak_suspected) != 0) {
                    pamc_table_collect(t);
                    continue;
                }
                return 0;
            }
            insert(t, s, bucket, row, hash, key, length, NULL, 0);
        }
        /* a single aligned 8-byte store: never a torn value */
        uint64_t *cell = (uint64_t *) (value_ptr(t, row) + offset);
        uint64_t bits = LOAD_RELAXED(cell);
        if (is_float) {
            double value;
            memcpy(&value, &bits, 8);
            value += float_delta;
            memcpy(&bits, &value, 8);
            if (float_result != NULL) {
                *float_result = value;
            }
        } else {
            int64_t value = (int64_t) (bits + (uint64_t) int_delta); /* wrapping */
            bits = (uint64_t) value;
            if (int_result != NULL) {
                *int_result = value;
            }
        }
        STORE(cell, bits);
        unlock_stripe(t, s);
        return 1;
    }
    return 0;
}

typedef struct growable {
    unsigned char *data;
    size_t length, capacity;
} growable;

static bool grow_append(growable *g, const void *bytes, size_t length)
{
    if (g->length + length > g->capacity) {
        size_t next = g->capacity == 0 ? 4096 : g->capacity;
        while (next < g->length + length) {
            next *= 2;
        }
        unsigned char *grown = realloc(g->data, next);
        if (grown == NULL) {
            return false;
        }
        g->data = grown;
        g->capacity = next;
    }
    memcpy(g->data + g->length, bytes, length);
    g->length += length;
    return true;
}

size_t pamc_table_scan(pamc_table *t, uint64_t *cursor, size_t limit, unsigned char **output, size_t *output_length)
{
    growable g = {0};
    size_t rows = 0;
    size_t value_size = t->layout.value_size;
    while (*cursor < t->layout.capacity && rows < limit) {
        uint32_t bucket = (uint32_t) *cursor;
        size_t bucket_start = g.length, bucket_rows = 0;
        bool failed = false;
        uint32_t s = stripe_of(t, bucket);
        lock_stripe(t, s);
        uint32_t link = LOAD(bucket_at(t, bucket));
        uint32_t steps = 0;
        while (link != 0 && steps <= t->layout.capacity) {
            uint32_t row = link - 1;
            if (row >= t->layout.capacity) {
                break;
            }
            uint32_t length = LOAD_RELAXED(&row_at(t, row)->key_length);
            if (length > t->layout.key_size) {
                length = t->layout.key_size;
            }
            if (!grow_append(&g, &length, 4) || !grow_append(&g, key_ptr(t, row), length)
                || !grow_append(&g, value_ptr(t, row), value_size)) {
                failed = true;
                break;
            }
            bucket_rows++;
            link = LOAD(&row_at(t, row)->next);
            steps++;
        }
        unlock_stripe(t, s);
        if (failed) {
            g.length = bucket_start; /* retry this bucket on the next call */
            break;
        }
        rows += bucket_rows;
        *cursor += 1;
    }
    *output = g.data;
    *output_length = g.length;
    return rows;
}

void pamc_table_info(pamc_table *t, uint64_t *capacity, uint64_t *memory, uint64_t *recoveries)
{
    *capacity = t->layout.capacity;
    *memory = t->layout.segment_bytes;
    *recoveries = LOAD_RELAXED(&hdr(t)->recoveries);
}

void pamc_table_test_wedge(pamc_table *t, const char *key, size_t key_length, uint32_t dead_owner)
{
    uint32_t bucket = bucket_of(t, table_hash(t, key, key_length));
    STORE(&stripe_at(t, stripe_of(t, bucket))->lock, dead_owner);
}

void pamc_table_test_lock(pamc_table *t, const char *key, size_t key_length)
{
    lock_stripe(t, stripe_of(t, bucket_of(t, table_hash(t, key, key_length))));
}

void pamc_table_test_unlock(pamc_table *t, const char *key, size_t key_length)
{
    unlock_stripe(t, stripe_of(t, bucket_of(t, table_hash(t, key, key_length))));
}

/* ---- mappings ---- */

static bool map_anonymous(size_t length, mapping *out, char **error)
{
    void *base = mmap(NULL, length, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_ANONYMOUS, -1, 0);
    if (base == MAP_FAILED) {
        report(error, error_text("cannot map %zu bytes of shared memory: %s", length, strerror(errno)));
        return false;
    }
    *out = (mapping) {base, length};
    return true;
}

static bool map_fd(int fd, size_t length, mapping *out, char **error)
{
    void *base = mmap(NULL, length, PROT_READ | PROT_WRITE, MAP_SHARED, fd, 0);
    if (base == MAP_FAILED) {
        report(error, error_text("cannot map shared table segment: %s", strerror(errno)));
        return false;
    }
    *out = (mapping) {base, length};
    return true;
}

static uint64_t random_seed(void)
{
    uint64_t seed = 0;
    if (getrandom(&seed, sizeof seed, 0) != (ssize_t) sizeof seed) {
        struct timespec now;
        clock_gettime(CLOCK_REALTIME, &now);
        seed = ((uint64_t) now.tv_nsec << 20) ^ (uint64_t) now.tv_sec ^ ((uint64_t) getpid() << 40);
    }
    return seed;
}

static pamc_table *table_attach(mapping map, bool owns_map, const layout *l, char **error)
{
    if (map.length < l->segment_bytes) {
        report(error, strdup("shared table segment is smaller than its layout"));
        return NULL;
    }
    header *h = (header *) map.base;
    uint64_t fingerprint = layout_fingerprint(l);
    uint64_t expected = 0;
    if (!__atomic_compare_exchange_n(&h->layout, &expected, fingerprint, false, __ATOMIC_ACQ_REL, __ATOMIC_ACQUIRE)
        && expected != fingerprint) {
        report(error, strdup("shared table segment has a different layout"));
        return NULL;
    }
    uint64_t candidate = random_seed() | 1;
    uint64_t seed = 0;
    if (__atomic_compare_exchange_n(&h->seed, &seed, candidate, false, __ATOMIC_ACQ_REL, __ATOMIC_ACQUIRE)) {
        seed = candidate;
    }
    STORE(&h->magic, MAGIC);
    pamc_table *t = malloc(sizeof *t);
    if (t == NULL) {
        report(error, strdup("out of memory"));
        return NULL;
    }
    *t = (pamc_table) {.map = map, .owns_map = owns_map, .layout = *l, .seed = seed};
    current_owner();
    return t;
}

void pamc_table_close(pamc_table *t)
{
    if (t == NULL) {
        return;
    }
    if (t->owns_map) {
        munmap(t->map.base, t->map.length);
    }
    free(t);
}

/* ---- segment server (cluster master) ---- */

#define SEGMENT_REQUEST_LIMIT 512
#define MAX_SEGMENTS 4096

typedef struct segment {
    char *key;
    size_t length;
    int fd;
} segment;

static struct {
    pthread_mutex_t lock;
    segment *items;
    size_t count, capacity;
    uint64_t bytes, budget;
    int listen_fd;
    pid_t pid;  /* process that runs the server thread */
    bool active;
    struct sockaddr_un address;
    socklen_t address_length;
} server = {.lock = PTHREAD_MUTEX_INITIALIZER, .listen_fd = -1};

static bool validate_name(const char *name, size_t length)
{
    if (length == 0 || length > 200) {
        return false;
    }
    for (size_t i = 0; i < length; i++) {
        unsigned char ch = (unsigned char) name[i];
        bool ok = (ch >= 'a' && ch <= 'z') || (ch >= 'A' && ch <= 'Z') || (ch >= '0' && ch <= '9') || ch == '-' || ch == '_'
               || ch == '.' || ch == ':';
        if (!ok) {
            return false;
        }
    }
    return true;
}

static uint64_t default_budget(void)
{
    const char *value = getenv("PAM_SHARED_MEMORY_MAX_BYTES");
    if (value != NULL && *value != '\0') {
        char *end = NULL;
        unsigned long long parsed = strtoull(value, &end, 10);
        if (end != NULL && *end == '\0') {
            return parsed;
        }
    }
    long pages = sysconf(_SC_PHYS_PAGES), page = sysconf(_SC_PAGESIZE);
    if (pages > 0 && page > 0) {
        return (uint64_t) pages * (uint64_t) page / 2;
    }
    return 4ull << 30;
}

/* Returns a descriptor owned by the server registry (do not close), or -1. */
static int segment_lookup(const char *key, size_t length, char **error)
{
    pthread_mutex_lock(&server.lock);
    int fd = -1;
    for (size_t i = 0; i < server.count; i++) {
        if (strcmp(server.items[i].key, key) == 0) {
            if (server.items[i].length != length) {
                report(error, error_text("segment %s already exists with another size", key));
            } else {
                fd = server.items[i].fd;
            }
            pthread_mutex_unlock(&server.lock);
            return fd;
        }
    }
    if (server.bytes + length > server.budget || server.bytes + length < server.bytes) {
        report(error, error_text("shared tables would exceed the %llu byte budget (PAM_SHARED_MEMORY_MAX_BYTES)",
                                 (unsigned long long) server.budget));
        goto done;
    }
    if (server.count >= MAX_SEGMENTS) {
        report(error, strdup("too many shared table segments"));
        goto done;
    }
    if (server.count == server.capacity) {
        size_t next = server.capacity == 0 ? 8 : server.capacity * 2;
        segment *grown = realloc(server.items, next * sizeof *grown);
        if (grown == NULL) {
            report(error, strdup("out of memory"));
            goto done;
        }
        server.items = grown;
        server.capacity = next;
    }
    char name[256];
    snprintf(name, sizeof name, "pam-table:%s", key);
    int created = memfd_create(name, MFD_CLOEXEC);
    if (created < 0) {
        report(error, error_text("memfd_create failed: %s", strerror(errno)));
        goto done;
    }
    if (ftruncate(created, (off_t) length) != 0) {
        report(error, error_text("cannot size shared memory: %s", strerror(errno)));
        close(created);
        goto done;
    }
    char *copy = strdup(key);
    if (copy == NULL) {
        close(created);
        report(error, strdup("out of memory"));
        goto done;
    }
    server.items[server.count++] = (segment) {copy, length, created};
    server.bytes += length;
    fd = created;
done:
    pthread_mutex_unlock(&server.lock);
    return fd;
}

static void send_reply(int fd, const char *text, int pass_fd)
{
    struct iovec iov = {(void *) text, strlen(text)};
    union {
        char buffer[CMSG_SPACE(sizeof(int))];
        struct cmsghdr align;
    } control;
    struct msghdr message = {.msg_iov = &iov, .msg_iovlen = 1};
    if (pass_fd >= 0) {
        memset(&control, 0, sizeof control);
        message.msg_control = control.buffer;
        message.msg_controllen = sizeof control.buffer;
        struct cmsghdr *cmsg = CMSG_FIRSTHDR(&message);
        cmsg->cmsg_level = SOL_SOCKET;
        cmsg->cmsg_type = SCM_RIGHTS;
        cmsg->cmsg_len = CMSG_LEN(sizeof(int));
        memcpy(CMSG_DATA(cmsg), &pass_fd, sizeof(int));
    }
    while (sendmsg(fd, &message, MSG_NOSIGNAL) < 0 && errno == EINTR) {
    }
}

static void serve_client(int fd)
{
    struct ucred credentials;
    socklen_t size = sizeof credentials;
    if (getsockopt(fd, SOL_SOCKET, SO_PEERCRED, &credentials, &size) != 0 || credentials.uid != geteuid()) {
        return;
    }
    struct timeval timeout = {10, 0};
    setsockopt(fd, SOL_SOCKET, SO_RCVTIMEO, &timeout, sizeof timeout);
    setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &timeout, sizeof timeout);
    char line[SEGMENT_REQUEST_LIMIT + 1];
    size_t used = 0;
    while (used < SEGMENT_REQUEST_LIMIT) {
        ssize_t got = recv(fd, line + used, SEGMENT_REQUEST_LIMIT - used, 0);
        if (got < 0 && errno == EINTR) {
            continue;
        }
        if (got <= 0) {
            break;
        }
        used += (size_t) got;
        if (memchr(line, '\n', used) != NULL) {
            break;
        }
    }
    line[used] = '\0';
    char *newline = memchr(line, '\n', used);
    char *error = NULL;
    int segment_fd = -1;
    unsigned long long length = 0;
    char *key = NULL;
    if (newline != NULL) {
        *newline = '\0';
        char *end = NULL;
        if (strncmp(line, "PAMSHM1 ", 8) == 0) {
            length = strtoull(line + 8, &end, 10);
            if (end != NULL && *end == ' ') {
                key = end + 1;
            }
        }
    }
    if (key == NULL || length == 0 || length % 4096 != 0 || length > MAX_SEGMENT_BYTES || !validate_name(key, strlen(key))) {
        send_reply(fd, "ER malformed request\n", -1);
        return;
    }
    segment_fd = segment_lookup(key, (size_t) length, &error);
    if (segment_fd < 0) {
        char reply[300];
        snprintf(reply, sizeof reply, "ER %s\n", error != NULL ? error : "unknown error");
        free(error);
        send_reply(fd, reply, -1);
        return;
    }
    send_reply(fd, "OK\n", segment_fd);
}

/* pamc_shared_cluster_prepare returns once the server thread runs its loop:
 * the master forks the zygote right after, and a fork while the new thread is
 * still starting (allocating its thread state) can hand the child an
 * allocator lock nobody will release (seen with ASan's allocator). */
static pthread_mutex_t server_start_lock = PTHREAD_MUTEX_INITIALIZER;
static pthread_cond_t server_start_cond = PTHREAD_COND_INITIALIZER;
static bool server_started;

static void *server_main(void *data)
{
    (void) data;
    sigset_t all;
    sigfillset(&all);
    pthread_sigmask(SIG_BLOCK, &all, NULL); /* signals belong to the supervisor's main thread */
    pthread_mutex_lock(&server_start_lock);
    server_started = true;
    pthread_cond_signal(&server_start_cond);
    pthread_mutex_unlock(&server_start_lock);
    for (;;) {
        int fd = accept4(server.listen_fd, NULL, NULL, SOCK_CLOEXEC);
        if (fd < 0) {
            if (errno == EINTR || errno == ECONNABORTED || errno == EAGAIN) {
                continue;
            }
            struct timespec pause = {0, 50 * 1000 * 1000};
            nanosleep(&pause, NULL);
            continue;
        }
        serve_client(fd);
        close(fd);
    }
    return NULL;
}

static void server_prepare_fork(void) { pthread_mutex_lock(&server.lock); }
static void server_parent_fork(void) { pthread_mutex_unlock(&server.lock); }
static void server_child_fork(void)
{
    /* The server thread does not exist in the child: drop the descriptors it owns. */
    for (size_t i = 0; i < server.count; i++) {
        close(server.items[i].fd);
        server.items[i].fd = -1;
    }
    if (server.listen_fd >= 0) {
        close(server.listen_fd);
        server.listen_fd = -1;
    }
    pthread_mutex_unlock(&server.lock);
}

void pamc_shared_cluster_prepare(unsigned workers)
{
    if (workers < 2 || server.active) {
        return;
    }
    server.budget = default_budget();
    int fd = socket(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        return;
    }
    uint64_t nonce = random_seed();
    memset(&server.address, 0, sizeof server.address);
    server.address.sun_family = AF_UNIX;
    /* abstract namespace: nothing on disk, gone with the process */
    int n = snprintf(server.address.sun_path + 1, sizeof server.address.sun_path - 1, "pam-shm-%d-%016llx", (int) getpid(),
                     (unsigned long long) nonce);
    server.address_length = (socklen_t) (offsetof(struct sockaddr_un, sun_path) + 1 + (size_t) n);
    if (bind(fd, (struct sockaddr *) &server.address, server.address_length) != 0 || listen(fd, 128) != 0) {
        fprintf(stderr, "pam: cannot listen for shared memory: %s\n", strerror(errno));
        close(fd);
        return;
    }
    server.listen_fd = fd;
    server.pid = getpid();
    pthread_t thread;
    pthread_attr_t attributes;
    pthread_attr_init(&attributes);
    pthread_attr_setdetachstate(&attributes, PTHREAD_CREATE_DETACHED);
    pthread_attr_setstacksize(&attributes, 64 * 1024);
    int failed = pthread_create(&thread, &attributes, server_main, NULL);
    pthread_attr_destroy(&attributes);
    if (failed != 0) {
        close(fd);
        server.listen_fd = -1;
        return;
    }
    pthread_mutex_lock(&server_start_lock);
    while (!server_started) {
        pthread_cond_wait(&server_start_cond, &server_start_lock);
    }
    pthread_mutex_unlock(&server_start_lock);
    pthread_atfork(server_prepare_fork, server_parent_fork, server_child_fork);
    server.active = true;
}

/* Worker side: asks the master for the segment `key`. */
static int segment_request(const char *key, size_t length, char **error)
{
    int fd = socket(AF_UNIX, SOCK_STREAM | SOCK_CLOEXEC, 0);
    if (fd < 0) {
        report(error, error_text("cannot reach the PAM master for shared memory: %s", strerror(errno)));
        return -1;
    }
    struct timeval timeout = {10, 0};
    setsockopt(fd, SOL_SOCKET, SO_RCVTIMEO, &timeout, sizeof timeout);
    setsockopt(fd, SOL_SOCKET, SO_SNDTIMEO, &timeout, sizeof timeout);
    if (connect(fd, (struct sockaddr *) &server.address, server.address_length) != 0) {
        report(error, error_text("cannot reach the PAM master for shared memory: %s", strerror(errno)));
        close(fd);
        return -1;
    }
    char request[400];
    int n = snprintf(request, sizeof request, "PAMSHM1 %zu %s\n", length, key);
    if (send(fd, request, (size_t) n, MSG_NOSIGNAL) != n) {
        report(error, error_text("cannot request shared memory: %s", strerror(errno)));
        close(fd);
        return -1;
    }
    char reply[320];
    union {
        char buffer[CMSG_SPACE(sizeof(int))];
        struct cmsghdr align;
    } control;
    struct iovec iov = {reply, sizeof reply - 1};
    struct msghdr message = {.msg_iov = &iov, .msg_iovlen = 1, .msg_control = control.buffer,
                             .msg_controllen = sizeof control.buffer};
    ssize_t got;
    do {
        got = recvmsg(fd, &message, MSG_CMSG_CLOEXEC);
    } while (got < 0 && errno == EINTR);
    close(fd);
    if (got <= 0) {
        report(error, error_text("cannot receive shared memory: %s", got == 0 ? "connection closed" : strerror(errno)));
        return -1;
    }
    reply[got] = '\0';
    int received = -1;
    for (struct cmsghdr *cmsg = CMSG_FIRSTHDR(&message); cmsg != NULL; cmsg = CMSG_NXTHDR(&message, cmsg)) {
        if (cmsg->cmsg_level == SOL_SOCKET && cmsg->cmsg_type == SCM_RIGHTS) {
            memcpy(&received, CMSG_DATA(cmsg), sizeof(int));
        }
    }
    char *newline = strchr(reply, '\n');
    if (newline != NULL) {
        *newline = '\0';
    }
    if (received < 0) {
        report(error, error_text("the PAM master refused shared memory: %s", strncmp(reply, "ER ", 3) == 0 ? reply + 3 : reply));
        return -1;
    }
    if (strncmp(reply, "OK", 2) != 0) {
        close(received);
        report(error, error_text("unexpected shared memory reply: %s", reply));
        return -1;
    }
    return received;
}

/* ---- named table registry (per process; inherited by forked workers) ---- */

typedef struct registered {
    char *key;
    size_t length;
    mapping map;
    struct registered *next;
} registered;

static registered *registry;
static pthread_mutex_t registry_lock = PTHREAD_MUTEX_INITIALIZER;

pamc_table *pamc_table_open(const char *name, size_t name_length, uint64_t rows, uint32_t key_size, uint32_t value_size,
                            uint64_t schema, char **error)
{
    layout l;
    if (!layout_new(rows, key_size, value_size, schema, &l, error)) {
        return NULL;
    }
    if (name_length == 0) {
        mapping map;
        if (!map_anonymous(l.segment_bytes, &map, error)) {
            return NULL;
        }
        pamc_table *t = table_attach(map, true, &l, error);
        if (t == NULL) {
            munmap(map.base, map.length);
        }
        return t;
    }
    if (!validate_name(name, name_length)) {
        report(error, strdup("table names use 1 to 200 characters from [A-Za-z0-9._:-]"));
        return NULL;
    }
    char key[256];
    snprintf(key, sizeof key, "%.*s.%016llx", (int) name_length, name, (unsigned long long) layout_fingerprint(&l));
    pthread_mutex_lock(&registry_lock);
    for (registered *entry = registry; entry != NULL; entry = entry->next) {
        if (entry->length == l.segment_bytes && strcmp(entry->key, key) == 0) {
            mapping map = entry->map;
            pthread_mutex_unlock(&registry_lock);
            return table_attach(map, false, &l, error);
        }
    }
    mapping map;
    bool mapped;
    if (server.active && server.pid == getpid()) {
        int fd = segment_lookup(key, l.segment_bytes, error);
        mapped = fd >= 0 && map_fd(fd, l.segment_bytes, &map, error);
    } else if (server.active) {
        int fd = segment_request(key, l.segment_bytes, error);
        mapped = fd >= 0 && map_fd(fd, l.segment_bytes, &map, error);
        if (fd >= 0) {
            close(fd);
        }
    } else {
        mapped = map_anonymous(l.segment_bytes, &map, error);
    }
    registered *entry = mapped ? malloc(sizeof *entry) : NULL;
    char *copy = entry != NULL ? strdup(key) : NULL;
    if (copy == NULL) {
        if (mapped) {
            munmap(map.base, map.length);
            report(error, strdup("out of memory"));
        }
        free(entry);
        pthread_mutex_unlock(&registry_lock);
        return NULL;
    }
    *entry = (registered) {copy, l.segment_bytes, map, registry};
    registry = entry;
    pthread_mutex_unlock(&registry_lock);
    return table_attach(map, false, &l, error);
}

/* ---- ops for the PHP glue ---- */

/* Task workers live in another module; these weak defaults say "none". */
__attribute__((weak)) int pamc_tasks_available(void) { return 0; }
__attribute__((weak)) int pamc_tasks_resolve(const pam_shared_bytes *payloads, size_t count, uint64_t wait_ms,
                                             pam_shared_bytes *results, char **error)
{
    (void) payloads;
    (void) count;
    (void) wait_ms;
    (void) results;
    report(error, strdup("this PAM cluster has no task workers (--task-workers)"));
    return -1;
}
__attribute__((weak)) int pamc_tasks_dispatch(const pam_shared_bytes *payloads, size_t count, char **error)
{
    (void) payloads;
    (void) count;
    report(error, strdup("this PAM cluster has no task workers (--task-workers)"));
    return -1;
}
__attribute__((weak)) size_t pamc_tasks_flush(uint64_t timeout_ms)
{
    (void) timeout_ms;
    return 0;
}

static void *op_open(const char *name, size_t name_length, uint64_t rows, uint32_t key_size, uint32_t value_size,
                     uint64_t schema, char **error)
{
    return pamc_table_open(name, name_length, rows, key_size, value_size, schema, error);
}
static void op_close(void *table) { pamc_table_close(table); }
static int op_set(void *table, const char *key, size_t key_length, const pam_shared_patch *patches, size_t count, char **error)
{
    _Static_assert(sizeof(pam_shared_patch) == sizeof(pamc_table_patch), "patch layout");
    return pamc_table_set(table, key, key_length, (const pamc_table_patch *) patches, count, error);
}
static int op_get(void *table, const char *key, size_t key_length, unsigned char *output, size_t output_length)
{
    return pamc_table_get(table, key, key_length, output, output_length) ? 1 : 0;
}
static int op_exists(void *table, const char *key, size_t key_length) { return pamc_table_exists(table, key, key_length); }
static int op_del(void *table, const char *key, size_t key_length) { return pamc_table_del(table, key, key_length); }
static uint64_t op_count(void *table) { return pamc_table_count(table); }
static int op_incr(void *table, const char *key, size_t key_length, uint32_t offset, int is_float, int64_t int_delta,
                   double float_delta, int64_t *int_result, double *float_result, char **error)
{
    return pamc_table_incr(table, key, key_length, offset, is_float != 0, int_delta, float_delta, int_result, float_result,
                           error);
}
static size_t op_scan(void *table, uint64_t *cursor, size_t limit, unsigned char **output, size_t *output_length)
{
    return pamc_table_scan(table, cursor, limit, output, output_length);
}
static void op_info(void *table, uint64_t *capacity, uint64_t *memory, uint64_t *recoveries)
{
    pamc_table_info(table, capacity, memory, recoveries);
}
static void op_free_buffer(unsigned char *data, size_t length)
{
    (void) length;
    free(data);
}
static void op_free_string(char *value) { free(value); }

static const pam_shared_ops shared_ops = {
    .version = PAM_SHARED_OPS_VERSION,
    .table_open = op_open,
    .table_close = op_close,
    .table_set = op_set,
    .table_get = op_get,
    .table_exists = op_exists,
    .table_del = op_del,
    .table_count = op_count,
    .table_incr = op_incr,
    .table_scan = op_scan,
    .table_info = op_info,
    .task_available = pamc_tasks_available,
    .task_resolve = pamc_tasks_resolve,
    .task_dispatch = pamc_tasks_dispatch,
    .task_flush = pamc_tasks_flush,
    .free_buffer = op_free_buffer,
    .free_string = op_free_string,
};

void pamc_shared_register(void) { pam_php_register_shared_ops(&shared_ops); }
