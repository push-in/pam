/*
 * Lazy binding for the static build (make STATIC_PHP=...), x86_64 only.
 *
 * libgd links libavif and libheif, whose codec chain (aom, dav1d, gav1,
 * x265, de265, abseil, libstdc++) costs about 4 ms of startup when loaded
 * eagerly, for AVIF/HEIF calls that almost no script makes. Each function
 * libgd imports from them is defined here as a small trampoline: the first
 * call dlopen()s the library from <install root>/lib (falling back to the
 * default search path), resolves the symbol and caches it; later calls are
 * one indirect jump. Behaviour is the same as the shared bundle, minus the
 * startup cost.
 *
 * Only functions may be listed (no data symbols). c/tools/build-static-php.sh
 * checks that this list covers every avif/heif import of libgd.a.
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

enum { LAZY_AVIF, LAZY_HEIF, LAZY_LIBRARY_COUNT };

static const char *const lazy_library_names[LAZY_LIBRARY_COUNT] = {
    [LAZY_AVIF] = "libavif.so.13",
    [LAZY_HEIF] = "libheif.so.1",
};

#define PAMC_LAZY_SYMBOLS(X)                                                                                         \
    X(LAZY_AVIF, avifAlloc)                                                                                          \
    X(LAZY_AVIF, avifDecoderCreate)                                                                                  \
    X(LAZY_AVIF, avifDecoderDestroy)                                                                                 \
    X(LAZY_AVIF, avifDecoderNextImage)                                                                               \
    X(LAZY_AVIF, avifDecoderParse)                                                                                   \
    X(LAZY_AVIF, avifDecoderSetIO)                                                                                   \
    X(LAZY_AVIF, avifEncoderAddImage)                                                                                \
    X(LAZY_AVIF, avifEncoderCreate)                                                                                  \
    X(LAZY_AVIF, avifEncoderDestroy)                                                                                 \
    X(LAZY_AVIF, avifEncoderFinish)                                                                                  \
    X(LAZY_AVIF, avifFree)                                                                                           \
    X(LAZY_AVIF, avifImageCreate)                                                                                    \
    X(LAZY_AVIF, avifImageRGBToYUV)                                                                                  \
    X(LAZY_AVIF, avifImageYUVToRGB)                                                                                  \
    X(LAZY_AVIF, avifResultToString)                                                                                 \
    X(LAZY_AVIF, avifRGBImageAllocatePixels)                                                                         \
    X(LAZY_AVIF, avifRGBImageFreePixels)                                                                             \
    X(LAZY_AVIF, avifRGBImageSetDefaults)                                                                            \
    X(LAZY_AVIF, avifRWDataFree)                                                                                     \
    X(LAZY_HEIF, heif_context_alloc)                                                                                 \
    X(LAZY_HEIF, heif_context_encode_image)                                                                          \
    X(LAZY_HEIF, heif_context_free)                                                                                  \
    X(LAZY_HEIF, heif_context_get_encoder_for_format)                                                                \
    X(LAZY_HEIF, heif_context_get_primary_image_handle)                                                              \
    X(LAZY_HEIF, heif_context_read_from_memory_without_copy)                                                         \
    X(LAZY_HEIF, heif_context_write)                                                                                 \
    X(LAZY_HEIF, heif_decode_image)                                                                                  \
    X(LAZY_HEIF, heif_decoding_options_alloc)                                                                        \
    X(LAZY_HEIF, heif_decoding_options_free)                                                                         \
    X(LAZY_HEIF, heif_encoder_release)                                                                               \
    X(LAZY_HEIF, heif_encoder_set_lossless)                                                                          \
    X(LAZY_HEIF, heif_encoder_set_lossy_quality)                                                                     \
    X(LAZY_HEIF, heif_encoder_set_parameter_string)                                                                  \
    X(LAZY_HEIF, heif_get_version_number_major)                                                                      \
    X(LAZY_HEIF, heif_get_version_number_minor)                                                                      \
    X(LAZY_HEIF, heif_image_add_plane)                                                                               \
    X(LAZY_HEIF, heif_image_create)                                                                                  \
    X(LAZY_HEIF, heif_image_get_height)                                                                              \
    X(LAZY_HEIF, heif_image_get_plane_readonly)                                                                      \
    X(LAZY_HEIF, heif_image_get_width)                                                                               \
    X(LAZY_HEIF, heif_image_handle_release)                                                                          \
    X(LAZY_HEIF, heif_image_release)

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
