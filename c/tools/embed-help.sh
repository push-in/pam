#!/bin/sh
# Generates a C table of the focused help texts in c/help/*.txt
# (file names use "__" for ":", which make cannot handle), and the table of
# catalog summaries (c/cli/src/Catalog.php) behind the generic help page of
# every other catalog command.
set -eu
dir=$1
catalog=$2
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
echo 'typedef struct { const char *name; const char *summary; } pamc_help_summary;'
echo 'const pamc_help_summary pamc_help_summaries[] = {'
commands=$(awk '/public const COMMANDS = \[/ { inside = 1; next } inside && /^    \];/ { exit } inside' "$catalog")
summaries=$(printf '%s\n' "$commands" \
    | sed -n -e "s/^        '\([a-z:-]*\)' => \['\([^'\"\\]*\)', '[A-Za-z]*'\],\$/    {\"\1\", \"\2\"},/p" \
             -e "s/^        '\([a-z:-]*\)' => \[\"\([^'\"\\\$]*'[^\"\\\$]*\)\", '[A-Za-z]*'\],\$/    {\"\1\", \"\2\"},/p")
# every catalog line must have become an entry
if [ "$(printf '%s\n' "$commands" | grep -c ' => ')" != "$(printf '%s\n' "$summaries" | grep -c '^    {')" ]; then
    echo "embed-help.sh: unparsed command line in $catalog" >&2
    exit 1
fi
printf '%s\n' "$summaries"
echo '    {NULL, NULL},'
echo '};'
