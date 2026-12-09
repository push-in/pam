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
 * The same applies to the libraries that stay shared because Ubuntu has no
 * usable archive of them: Kerberos GSS-API (libcurl and libssh, for
 * Negotiate/GSSAPI authentication), p11-kit (GnuTLS, for PKCS#11 tokens) and
 * SASL (libldap). Linked eagerly they and their dependencies (krb5,
 * k5crypto, com_err, krb5support, keyutils, resolv, ffi) cost ~0.6 ms of
 * every start, for calls a run almost never makes.
 *
 * Only functions may be listed (no data symbols): the two GSS-API name-type
 * OIDs libcurl and libssh read are defined below with their RFC values.
 * c/tools/build-static-php.sh checks that this list covers every avif/heif
 * import of libgd.a and every GSS-API, p11-kit and SASL import of the SDK's
 * archives.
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

enum { LAZY_AVIF, LAZY_HEIF, LAZY_GSSAPI, LAZY_P11KIT, LAZY_SASL, LAZY_LIBRARY_COUNT };

static const char *const lazy_library_names[LAZY_LIBRARY_COUNT] = {
    [LAZY_AVIF] = "libavif.so.13",
    [LAZY_HEIF] = "libheif.so.1",
    [LAZY_GSSAPI] = "libgssapi_krb5.so.2",
    [LAZY_P11KIT] = "libp11-kit.so.0",
    [LAZY_SASL] = "libsasl2.so.2",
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
    X(LAZY_HEIF, heif_image_release)                                                                                 \
    X(LAZY_GSSAPI, gss_accept_sec_context)                                                                           \
    X(LAZY_GSSAPI, gss_acquire_cred)                                                                                 \
    X(LAZY_GSSAPI, gss_add_oid_set_member)                                                                           \
    X(LAZY_GSSAPI, gss_create_empty_oid_set)                                                                         \
    X(LAZY_GSSAPI, gss_delete_sec_context)                                                                           \
    X(LAZY_GSSAPI, gss_display_name)                                                                                 \
    X(LAZY_GSSAPI, gss_display_status)                                                                               \
    X(LAZY_GSSAPI, gss_get_mic)                                                                                      \
    X(LAZY_GSSAPI, gss_import_name)                                                                                  \
    X(LAZY_GSSAPI, gss_indicate_mechs)                                                                               \
    X(LAZY_GSSAPI, gss_init_sec_context)                                                                             \
    X(LAZY_GSSAPI, gss_inquire_context)                                                                              \
    X(LAZY_GSSAPI, gss_inquire_cred)                                                                                 \
    X(LAZY_GSSAPI, gss_inquire_cred_by_mech)                                                                         \
    X(LAZY_GSSAPI, gss_release_buffer)                                                                               \
    X(LAZY_GSSAPI, gss_release_cred)                                                                                 \
    X(LAZY_GSSAPI, gss_release_name)                                                                                 \
    X(LAZY_GSSAPI, gss_release_oid_set)                                                                              \
    X(LAZY_GSSAPI, gss_test_oid_set_member)                                                                          \
    X(LAZY_GSSAPI, gss_unwrap)                                                                                       \
    X(LAZY_GSSAPI, gss_verify_mic)                                                                                   \
    X(LAZY_GSSAPI, gss_wrap)                                                                                         \
    X(LAZY_GSSAPI, gss_wrap_size_limit)                                                                              \
    X(LAZY_P11KIT, p11_kit_config_option)                                                                            \
    X(LAZY_P11KIT, p11_kit_message)                                                                                  \
    X(LAZY_P11KIT, p11_kit_module_finalize)                                                                          \
    X(LAZY_P11KIT, p11_kit_module_get_flags)                                                                         \
    X(LAZY_P11KIT, p11_kit_module_get_name)                                                                          \
    X(LAZY_P11KIT, p11_kit_module_initialize)                                                                        \
    X(LAZY_P11KIT, p11_kit_module_load)                                                                              \
    X(LAZY_P11KIT, p11_kit_module_release)                                                                           \
    X(LAZY_P11KIT, p11_kit_modules_load_and_initialize)                                                              \
    X(LAZY_P11KIT, p11_kit_pin_file_callback)                                                                        \
    X(LAZY_P11KIT, p11_kit_pin_get_length)                                                                           \
    X(LAZY_P11KIT, p11_kit_pin_get_value)                                                                            \
    X(LAZY_P11KIT, p11_kit_pin_new_for_string)                                                                       \
    X(LAZY_P11KIT, p11_kit_pin_register_callback)                                                                    \
    X(LAZY_P11KIT, p11_kit_pin_request)                                                                              \
    X(LAZY_P11KIT, p11_kit_pin_unref)                                                                                \
    X(LAZY_P11KIT, p11_kit_pin_unregister_callback)                                                                  \
    X(LAZY_P11KIT, p11_kit_space_strdup)                                                                             \
    X(LAZY_P11KIT, p11_kit_space_strlen)                                                                             \
    X(LAZY_P11KIT, p11_kit_strerror)                                                                                 \
    X(LAZY_P11KIT, p11_kit_uri_format)                                                                               \
    X(LAZY_P11KIT, p11_kit_uri_free)                                                                                 \
    X(LAZY_P11KIT, p11_kit_uri_get_attribute)                                                                        \
    X(LAZY_P11KIT, p11_kit_uri_get_attributes)                                                                       \
    X(LAZY_P11KIT, p11_kit_uri_get_module_info)                                                                      \
    X(LAZY_P11KIT, p11_kit_uri_get_pin_source)                                                                       \
    X(LAZY_P11KIT, p11_kit_uri_get_pin_value)                                                                        \
    X(LAZY_P11KIT, p11_kit_uri_get_token_info)                                                                       \
    X(LAZY_P11KIT, p11_kit_uri_match_module_info)                                                                    \
    X(LAZY_P11KIT, p11_kit_uri_match_token_info)                                                                     \
    X(LAZY_P11KIT, p11_kit_uri_new)                                                                                  \
    X(LAZY_P11KIT, p11_kit_uri_parse)                                                                                \
    X(LAZY_P11KIT, p11_kit_uri_set_attribute)                                                                        \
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
    X(LAZY_SASL, sasl_setprop)

/*
 * GSS_C_NT_HOSTBASED_SERVICE and GSS_C_NT_USER_NAME (RFC 2743 4.1, 4.4), the
 * only data libcurl and libssh import from GSS-API. MIT krb5 compares name
 * types by value (g_OID_equal), so these copies stand for the library's own.
 * Hidden, so a dlopen()ed GSS-API keeps binding to its own definitions.
 */
typedef struct pamc_gss_oid {
    unsigned int length;
    void *elements;
} pamc_gss_oid;

static pamc_gss_oid gss_nt_hostbased_service = {10, (void *) "\x2a\x86\x48\x86\xf7\x12\x01\x02\x01\x04"};
static pamc_gss_oid gss_nt_user_name = {10, (void *) "\x2a\x86\x48\x86\xf7\x12\x01\x02\x01\x01"};
__attribute__((visibility("hidden"))) pamc_gss_oid *GSS_C_NT_HOSTBASED_SERVICE = &gss_nt_hostbased_service;
__attribute__((visibility("hidden"))) pamc_gss_oid *GSS_C_NT_USER_NAME = &gss_nt_user_name;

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
