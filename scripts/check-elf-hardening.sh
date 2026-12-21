#!/bin/sh
# Refuse a Linux runtime package whose code that runs PHP lacks the loader
# hardening a network-facing process needs:
#
#   - the executable with PHP is position independent (ELF type DYN), so
#     ASLR moves its code: libexec/pam-engine in the static bundle, bin/pam
#     in the shared one (there bin/pam must exist; the static front, which
#     only answers --version and help in C and execs the engine, is not it);
#   - full RELRO on it, on lib/libphp.so when it links one and on every
#     library listed in PAM_ELF_HARDENED_LIBS (the ones this repository
#     builds from source, scripts/build-release-linux.sh): a PT_GNU_RELRO
#     segment and every symbol bound at load (BIND_NOW), so the GOT is
#     read-only once the process runs.
#
#   check-elf-hardening.sh <package-root>
#   PAM_ELF_HARDENED_LIBS="libgd.so.3 libavif.so.16" check-elf-hardening.sh <package-root>
#
# scripts/package-runtime.sh runs it on every archive it builds; the
# libraries copied from Ubuntu as they are (Kerberos, libstdc++...) are not
# checked. Needs readelf (binutils).

set -eu

test "$#" -eq 1 || {
    echo "Usage: check-elf-hardening.sh <package-root>" >&2
    exit 64
}
package_root=$1
command -v readelf >/dev/null 2>&1 || {
    echo "check-elf-hardening: readelf is required." >&2
    exit 69
}

failures=0
fail() {
    echo "check-elf-hardening: $1" >&2
    failures=$((failures + 1))
}

# full RELRO: GNU_RELRO segment + BIND_NOW (DT_BIND_NOW, DF_BIND_NOW in
# DT_FLAGS or DF_1_NOW in DT_FLAGS_1; linkers write different ones)
check_relro() {
    elf=$1
    LC_ALL=C readelf -lW "${package_root}/${elf}" 2>/dev/null | grep -q 'GNU_RELRO' ||
        fail "${elf} has no RELRO segment (link with -Wl,-z,relro,-z,now)"
    LC_ALL=C readelf -dW "${package_root}/${elf}" 2>/dev/null |
        grep -Eq '\(BIND_NOW\)|\(FLAGS\).*BIND_NOW|\(FLAGS_1\).*[[:space:]]NOW([[:space:]]|$)' ||
        fail "${elf} binds symbols lazily: its GOT stays writable (link with -Wl,-z,relro,-z,now)"
}

if test -e "${package_root}/libexec/pam-engine"; then
    engine=libexec/pam-engine
else
    engine=bin/pam
fi
if ! test -f "${package_root}/${engine}"; then
    fail "${engine} is missing from ${package_root}"
else
    type=$(LC_ALL=C readelf -hW "${package_root}/${engine}" 2>/dev/null | sed -n 's/^ *Type: *\([A-Z]*\).*/\1/p')
    test "${type}" = DYN ||
        fail "${engine} is not position independent (ELF type ${type:-unknown}, expected DYN): link it with -pie"
    check_relro "${engine}"
    if LC_ALL=C readelf -dW "${package_root}/${engine}" 2>/dev/null | grep -q 'NEEDED.*\[libphp\.so\]'; then
        if test -f "${package_root}/lib/libphp.so"; then
            check_relro lib/libphp.so
        else
            fail "${engine} needs libphp.so, and lib/libphp.so is missing"
        fi
    fi
fi
for library in ${PAM_ELF_HARDENED_LIBS:-}; do
    if test -f "${package_root}/lib/${library}"; then
        check_relro "lib/${library}"
    else
        fail "lib/${library} is missing (PAM_ELF_HARDENED_LIBS)"
    fi
done

test "${failures}" -eq 0 || exit 70
echo "check-elf-hardening: ${engine} is PIE with full RELRO (also checked: ${PAM_ELF_HARDENED_LIBS:-no extra library})"
