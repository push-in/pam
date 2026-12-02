#!/bin/sh
# Generates a C table of the focused help texts in c/help/*.txt
# (file names use "__" for ":", which make cannot handle).
set -eu
dir=$1
echo '#include <stddef.h>'
echo 'typedef struct { const char *name; const char *text; size_t length; } pamc_help_entry;'
i=0
for file in "$dir"/*.txt; do
    printf 'static const char help_%d[] = {' "$i"
    od -An -v -tx1 "$file" | sed 's/ *\([0-9a-f][0-9a-f]\)/0x\1,/g' | tr -d '\n'
    echo '0};'
    i=$((i + 1))
done
echo 'const pamc_help_entry pamc_help_entries[] = {'
i=0
for file in "$dir"/*.txt; do
    name=$(basename "$file" .txt | sed "s/__/:/g")
    printf '    {"%s", help_%d, sizeof help_%d - 1},\n' "$name" "$i" "$i"
    i=$((i + 1))
done
echo '    {NULL, NULL, 0},'
echo '};'
