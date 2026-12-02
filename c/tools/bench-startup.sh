#!/usr/bin/env bash
# One-shot startup benchmark: --version, a hello script, -r and a script that
# uses intl, mbstring, gd and pdo_sqlite, for each binary given.
#
#   c/tools/bench-startup.sh c/build/bin/pam c/build-static/bin/pam pam
#   RUNS=40 WARMUP=5 (defaults)
set -euo pipefail
RUNS=${RUNS:-40}
WARMUP=${WARMUP:-5}
[ $# -gt 0 ] || { echo "usage: $0 pam-binary..." >&2; exit 2; }
command -v hyperfine >/dev/null || { echo "hyperfine is required" >&2; exit 1; }

dir=$(mktemp -d "${TMPDIR:-/tmp}/pam-bench.XXXXXX")
trap 'rm -rf "$dir"' EXIT
printf '<?php\necho "hello\\n";\n' > "$dir/hello.php"
cat > "$dir/extensions.php" <<'EOF'
<?php
$currency = (new NumberFormatter('pt_BR', NumberFormatter::CURRENCY))->formatCurrency(1234.5, 'BRL');
$upper = mb_strtoupper('ação');
$image = imagecreatetruecolor(16, 16);
imagefilledrectangle($image, 0, 0, 15, 15, imagecolorallocate($image, 200, 10, 20));
ob_start();
imagepng($image);
$png = strlen(ob_get_clean());
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE t (v TEXT)');
$pdo->exec("INSERT INTO t VALUES ('pam')");
echo $currency, ' ', $upper, ' ', $png > 0 ? 'png' : '-', ' ', $pdo->query('SELECT v FROM t')->fetchColumn(), "\n";
EOF

for binary in "$@"; do
    path=$(command -v "$binary" || true)
    [ -n "$path" ] || { echo "not found: $binary" >&2; exit 1; }
    echo "== $binary"
    # Prime the OPcache file cache and check every command works.
    for args in "--version" "$dir/hello.php" "-r 'echo 1;'" "$dir/extensions.php"; do
        eval "\"$path\" $args" >/dev/null
    done
    hyperfine -w "$WARMUP" -r "$RUNS" -N 2>/dev/null >/dev/null && shell=(-N) || shell=()
    hyperfine "${shell[@]}" -w "$WARMUP" -r "$RUNS" \
        -n version "$path --version" \
        -n hello "$path $dir/hello.php" \
        -n eval "$path -r 'echo 1;'" \
        -n extensions "$path $dir/extensions.php" 2>&1 | grep -E '^Benchmark|Time \(mean|Range'
done
