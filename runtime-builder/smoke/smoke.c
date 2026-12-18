/*
 * Runs one PHP file in a PHP Embed runtime that runtime-builder just built:
 * smoke <file> [args]. runtime-builder/android/build.sh links it statically
 * against the NDK's libc, to execute it on the build host (x86 and x86_64) or
 * under qemu-user (ARM); runtime-builder/ios/build.sh links it against the
 * macOS libphp.dylib. The exit status is the script's: exit()'s argument, 255
 * after a fatal error.
 */
#include <sapi/embed/php_embed.h>

#include <unistd.h>

#if defined(__ANDROID__) && (defined(__arm__) || defined(__aarch64__))
/* Bionic refuses an ARM executable whose TLS segment is aligned to less than
 * 32 (arm) or 64 (arm64) bytes; the runtime's own TLS is 8-byte aligned. */
static __thread char tls_alignment __attribute__((aligned(64), used));
#endif

int main(int argc, char **argv)
{
    int status = 70;

    if (argc < 2) {
        return 64;
    }
    if (access(argv[1], R_OK) != 0) {
        return 66;
    }
    PHP_EMBED_START_BLOCK(argc, argv)
        zend_file_handle script;

        zend_stream_init_filename(&script, argv[1]);
        /* exit() unwinds the script, so the return value says nothing; the
         * exit status is set by exit() and by a fatal error alike. */
        php_execute_script(&script);
        status = EG(exit_status);
        zend_destroy_file_handle(&script);
    PHP_EMBED_END_BLOCK()
    return status;
}
