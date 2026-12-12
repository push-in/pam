/*
 * Lazy binding for the static build (make STATIC_PHP=...), x86_64 only.
 *
 * libgd links libavif (built by c/tools/build-static-php.sh with libaom and
 * dav1d inside), which costs startup time when loaded eagerly, for AVIF calls
 * that almost no script makes. Each function libgd's AVIF code imports from
 * it is defined here as a small trampoline: the first
 * call dlopen()s the library from <install root>/lib (falling back to the
 * default search path), resolves the symbol and caches it; later calls are
 * one indirect jump. Behaviour is the same as the shared bundle, minus the
 * startup cost.
 *
 * The same applies to the libraries that stay shared because Ubuntu has no
 * usable archive of them: Kerberos GSS-API (libcurl and libpq, for
 * Negotiate/GSSAPI authentication) and SASL (libldap). Linked eagerly they
 * and their dependencies (krb5, k5crypto, com_err, krb5support, keyutils,
 * resolv) cost ~0.6 ms of every start, for calls a run almost never makes.
 *
 * Only functions may be listed (no data symbols): the GSS-API name-type OID
 * libcurl and libpq read is defined below with its RFC value.
 * c/tools/build-static-php.sh checks that this list is exactly the avif
 * imports of libgd.a and the GSS-API and SASL imports of the SDK's archives:
 * nothing missing, nothing left over.
 *
 * libheif has no trampolines and is not shipped: PHP has no HEIF function,
 * so libgd's gd_heif.o is never linked. Should a PHP release start calling
 * it, the link fails on the undefined heif_* symbols instead of `pam`
 * aborting at run time on a library the bundle lacks.
 */
#define _GNU_SOURCE
#include <dlfcn.h>
#include <limits.h>
#include <pthread.h>
#include <stdio.h>
#include <stdlib.h>

#include "pamc.h"

#if !defined(__x86_64__) || !defined(__linux__)
#error "static_lazy.c supports Linux x86_64 only"
#endif

enum { LAZY_AVIF, LAZY_GSSAPI, LAZY_SASL, LAZY_LIBRARY_COUNT };

static const char *const lazy_library_names[LAZY_LIBRARY_COUNT] = {
    [LAZY_AVIF] = "libavif.so.16",
    [LAZY_GSSAPI] = "libgssapi_krb5.so.2",
    [LAZY_SASL] = "libsasl2.so.2",
};

#define PAMC_LAZY_SYMBOLS(X)                                                                                         \
    X(LAZY_AVIF, avifDecoderCreate)                                                                                  \
    X(LAZY_AVIF, avifDecoderDestroy)                                                                                 \
    X(LAZY_AVIF, avifDecoderNextImage)                                                                               \
    X(LAZY_AVIF, avifDecoderParse)                                                                                   \
    X(LAZY_AVIF, avifDecoderSetIO)                                                                                   \
    X(LAZY_AVIF, avifEncoderAddImage)                                                                                \
    X(LAZY_AVIF, avifEncoderCreate)                                                                                  \
    X(LAZY_AVIF, avifEncoderDestroy)                                                                                 \
    X(LAZY_AVIF, avifEncoderFinish)                                                                                  \
    X(LAZY_AVIF, avifImageCreate)                                                                                    \
    X(LAZY_AVIF, avifImageDestroy)                                                                                   \
    X(LAZY_AVIF, avifImageRGBToYUV)                                                                                  \
    X(LAZY_AVIF, avifImageYUVToRGB)                                                                                  \
    X(LAZY_AVIF, avifResultToString)                                                                                 \
    X(LAZY_AVIF, avifRGBImageAllocatePixels)                                                                         \
    X(LAZY_AVIF, avifRGBImageFreePixels)                                                                             \
    X(LAZY_AVIF, avifRGBImageSetDefaults)                                                                            \
    X(LAZY_AVIF, avifRWDataFree)                                                                                     \
    X(LAZY_GSSAPI, gss_acquire_cred)                                                                                 \
    X(LAZY_GSSAPI, gss_delete_sec_context)                                                                           \
    X(LAZY_GSSAPI, gss_display_name)                                                                                 \
    X(LAZY_GSSAPI, gss_display_status)                                                                               \
    X(LAZY_GSSAPI, gss_import_name)                                                                                  \
    X(LAZY_GSSAPI, gss_init_sec_context)                                                                             \
    X(LAZY_GSSAPI, gss_inquire_context)                                                                              \
    X(LAZY_GSSAPI, gss_release_buffer)                                                                               \
    X(LAZY_GSSAPI, gss_release_cred)                                                                                 \
    X(LAZY_GSSAPI, gss_release_name)                                                                                 \
    X(LAZY_GSSAPI, gss_unwrap)                                                                                       \
    X(LAZY_GSSAPI, gss_wrap)                                                                                         \
    X(LAZY_GSSAPI, gss_wrap_size_limit)                                                                              \
    X(LAZY_SASL, sasl_client_init)                                                                                   \
    X(LAZY_SASL, sasl_client_new)                                                                                    \
    X(LAZY_SASL, sasl_client_start)                                                                                  \
    X(LAZY_SASL, sasl_client_step)                                                                                   \
    X(LAZY_SASL, sasl_decode)                                                                                        \
    X(LAZY_SASL, sasl_dispose)                                                                                       \
    X(LAZY_SASL, sasl_encode)                                                                                        \
    X(LAZY_SASL, sasl_errdetail)                                                                                     \
    X(LAZY_SASL, sasl_errstring)                                                                                     \
    X(LAZY_SASL, sasl_getprop)                                                                                       \
    X(LAZY_SASL, sasl_global_listmech)                                                                               \
    X(LAZY_SASL, sasl_set_mutex)                                                                                     \
    X(LAZY_SASL, sasl_setprop)                                                                                       \
    X(LAZY_SASL, sasl_version)

/*
 * GSS_C_NT_HOSTBASED_SERVICE (RFC 2743 4.1), the only data libcurl and libpq
 * import from GSS-API. MIT krb5 compares name types by value (g_OID_equal),
 * so this copy stands for the library's own. Hidden, so a dlopen()ed GSS-API
 * keeps binding to its own definitions.
 */
typedef struct pamc_gss_oid {
    unsigned int length;
    void *elements;
} pamc_gss_oid;

static pamc_gss_oid gss_nt_hostbased_service = {10, (void *) "\x2a\x86\x48\x86\xf7\x12\x01\x02\x01\x04"};
__attribute__((visibility("hidden"))) pamc_gss_oid *GSS_C_NT_HOSTBASED_SERVICE = &gss_nt_hostbased_service;

/* `target` must stay the first field: the trampolines load it at offset 0. */
typedef struct pamc_lazy_symbol {
    void *target;
    const char *name;
    int library;
} pamc_lazy_symbol;

/* `used`: only the trampolines' assembly references them, which LTO cannot see. */
#define PAMC_LAZY_DESCRIPTOR(lib, sym)                                                                               \
    __attribute__((visibility("hidden"), used)) pamc_lazy_symbol pamc_lazy_##sym = {NULL, #sym, lib};
PAMC_LAZY_SYMBOLS(PAMC_LAZY_DESCRIPTOR)

static void *lazy_handles[LAZY_LIBRARY_COUNT];
static pthread_mutex_t lazy_lock = PTHREAD_MUTEX_INITIALIZER;

static void *lazy_open(int library)
{
    const char *name = lazy_library_names[library];
    const char *root = pamc_install_root();
    void *handle = NULL;
    if (root != NULL) {
        char path[PATH_MAX];
        snprintf(path, sizeof path, "%s/lib/%s", root, name);
        handle = dlopen(path, RTLD_NOW | RTLD_LOCAL);
    }
    if (handle == NULL) {
        handle = dlopen(name, RTLD_NOW | RTLD_LOCAL);
    }
    if (handle == NULL) {
        fprintf(stderr, "pam: cannot load %s: %s\n", name, dlerror());
        abort();
    }
    return handle;
}

/* Called by the trampolines with every argument register saved. */
__attribute__((visibility("hidden"), used)) void *pamc_lazy_resolve(pamc_lazy_symbol *symbol)
{
    void *target = __atomic_load_n(&symbol->target, __ATOMIC_ACQUIRE);
    if (target != NULL) {
        return target;
    }
    pthread_mutex_lock(&lazy_lock);
    if (lazy_handles[symbol->library] == NULL) {
        lazy_handles[symbol->library] = lazy_open(symbol->library);
    }
    target = dlsym(lazy_handles[symbol->library], symbol->name);
    pthread_mutex_unlock(&lazy_lock);
    if (target == NULL) {
        fprintf(stderr, "pam: %s: missing symbol %s\n", lazy_library_names[symbol->library], symbol->name);
        abort();
    }
    __atomic_store_n(&symbol->target, target, __ATOMIC_RELEASE);
    return target;
}

/*
 * Slow path, entered by a jump with %r11 = descriptor. Saves the integer and
 * vector argument registers (and %rax, the vararg vector count), resolves,
 * restores them and tail-jumps to the real function with the caller's stack.
 */
__asm__(".text\n"
        ".p2align 4\n"
        ".type pamc_lazy_slow, @function\n"
        "pamc_lazy_slow:\n"
        "    pushq %rbp\n"
        "    movq %rsp, %rbp\n"
        "    pushq %rdi\n"
        "    pushq %rsi\n"
        "    pushq %rdx\n"
        "    pushq %rcx\n"
        "    pushq %r8\n"
        "    pushq %r9\n"
        "    pushq %rax\n"
        "    pushq %r10\n"
        "    subq $128, %rsp\n"
        "    movdqu %xmm0, 0(%rsp)\n"
        "    movdqu %xmm1, 16(%rsp)\n"
        "    movdqu %xmm2, 32(%rsp)\n"
        "    movdqu %xmm3, 48(%rsp)\n"
        "    movdqu %xmm4, 64(%rsp)\n"
        "    movdqu %xmm5, 80(%rsp)\n"
        "    movdqu %xmm6, 96(%rsp)\n"
        "    movdqu %xmm7, 112(%rsp)\n"
        "    movq %r11, %rdi\n"
        "    call pamc_lazy_resolve\n"
        "    movq %rax, %r11\n"
        "    movdqu 0(%rsp), %xmm0\n"
        "    movdqu 16(%rsp), %xmm1\n"
        "    movdqu 32(%rsp), %xmm2\n"
        "    movdqu 48(%rsp), %xmm3\n"
        "    movdqu 64(%rsp), %xmm4\n"
        "    movdqu 80(%rsp), %xmm5\n"
        "    movdqu 96(%rsp), %xmm6\n"
        "    movdqu 112(%rsp), %xmm7\n"
        "    addq $128, %rsp\n"
        "    popq %r10\n"
        "    popq %rax\n"
        "    popq %r9\n"
        "    popq %r8\n"
        "    popq %rcx\n"
        "    popq %rdx\n"
        "    popq %rsi\n"
        "    popq %rdi\n"
        "    popq %rbp\n"
        "    jmp *%r11\n"
        ".size pamc_lazy_slow, .-pamc_lazy_slow\n");

/* Hidden: the stubs must not interpose the real library's own calls. */
#define PAMC_LAZY_TRAMPOLINE(lib, sym)                                                                               \
    __asm__(".text\n"                                                                                                \
            ".p2align 4\n"                                                                                           \
            ".globl " #sym "\n"                                                                                      \
            ".hidden " #sym "\n"                                                                                     \
            ".type " #sym ", @function\n" #sym ":\n"                                                                 \
            "    movq pamc_lazy_" #sym "(%rip), %r11\n"                                                              \
            "    testq %r11, %r11\n"                                                                                 \
            "    jz 1f\n"                                                                                            \
            "    jmp *%r11\n"                                                                                        \
            "1:  leaq pamc_lazy_" #sym "(%rip), %r11\n"                                                              \
            "    jmp pamc_lazy_slow\n"                                                                               \
            ".size " #sym ", .-" #sym "\n");
PAMC_LAZY_SYMBOLS(PAMC_LAZY_TRAMPOLINE)
