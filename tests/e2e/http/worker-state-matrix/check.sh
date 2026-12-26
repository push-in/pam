# The oracle: under `php -S`, one PHP request per HTTP request, every probe
# but the `process` ones reads its boot value again. It needs a PHP CLI with
# the probes' extensions; without one it is skipped. PAM's own `bin/php` is
# the embed SAPI (no `-S`), so it does not count even when it comes first in
# PATH.
php=${PAM_E2E_ORACLE_PHP:-$(command -v php || true)}
if [ -z "$php" ] || ! "$php" -r 'exit(PHP_SAPI === "cli" && PHP_VERSION_ID >= 80400 && extension_loaded("mbstring") ? 0 : 1);' 2>/dev/null; then
    echo "oracle skipped: no PHP 8.4+ CLI (SAPI cli) with mbstring"
    exit 0
fi
port=$(python3 -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])')
# Markers from an earlier run would make the set-at-shutdown probes look unchanged.
rm -rf oracle-state
mkdir oracle-state
MATRIX_DIR="$PWD/oracle-state" "$php" -S "127.0.0.1:$port" oracle.php > oracle.log 2>&1 &
oracle=$!
trap 'kill "$oracle" 2>/dev/null' EXIT
for _ in $(seq 1 100); do
    curl -s -o /dev/null "http://127.0.0.1:$port/probes" && break
    sleep 0.1
done
python3 -I -B matrix.py 127.0.0.1 "$port" --oracle
