/*
 * ICU's data outside the executable (static bundle, c/mk/static.mk).
 *
 * The static SDK's libicudata.a is one 29.5 MB array, icudt<N>_dat, that
 * libicuuc looks up first. The engine links this empty package under that
 * name instead (the layout of ICU's own stubdata library), so ICU finds no
 * item in it and opens share/pam/icu/icudt<N>l.dat, the same bytes, from the
 * data directory set below. ICU maps the file on its first data lookup, so
 * programs that never use intl never open it. An ICU_DATA environment
 * variable still wins, as with a shared ICU.
 */
#define _GNU_SOURCE
#include <limits.h>
#include <stdio.h>
#include <stdlib.h>

#include <unicode/putil.h>
#include <unicode/udata.h>
#include <unicode/uvernum.h>

#include "pamc.h"

typedef struct {
    uint16_t header_size;
    uint8_t magic1, magic2;
    UDataInfo info;
    char padding[8];
    uint32_t count, reserved;
    int fake_name_and_data[4];
} empty_package;

#define ICU_ENTRY_NAME_(major) icudt##major##_dat
#define ICU_ENTRY_NAME(major) ICU_ENTRY_NAME_(major)

/* "CmnD" common data, format 1, no items (icu4c/source/stubdata/stubdata.cpp) */
extern const empty_package ICU_ENTRY_NAME(U_ICU_VERSION_MAJOR_NUM);
const empty_package ICU_ENTRY_NAME(U_ICU_VERSION_MAJOR_NUM) __attribute__((aligned(16))) = {
    32, 0xda, 0x27,
    {sizeof(UDataInfo), 0, U_IS_BIG_ENDIAN, U_CHARSET_FAMILY, sizeof(UChar), 0, {0x43, 0x6d, 0x6e, 0x44}, {1, 0, 0, 0},
     {0, 0, 0, 0}},
    {0}, 0, 0, {0, 0, 0, 0},
};

__attribute__((constructor)) static void icu_data_directory(void)
{
    const char *current = getenv("ICU_DATA");
    if (current != NULL && current[0] != '\0') {
        return;
    }
    const char *root = pamc_install_root();
    if (root == NULL) {
        return;
    }
    static char directory[PATH_MAX];
    snprintf(directory, sizeof directory, "%s/share/pam/icu", root);
    u_setDataDirectory(directory);
}
