#!/usr/bin/env bash
# What one request costs a server of benchmarks/core, with one worker:
#
#   benchmarks/core/profile/cost.sh ir <server> <route> [pipeline]
#   benchmarks/core/profile/cost.sh syscalls <server> <route> [pipeline]
#
# `ir` runs the server under callgrind, `syscalls` under strace -f -c. Each loads
# it twice (wrk -t1 -c8, SHORT and LONG seconds) and prints the difference over
# the difference in requests: the cost of a request without the boot. Neither
# count depends on the load of the machine. `ir` is user-space instructions only
# (the kernel's share is in `syscalls`), grouped into PHP, PAM's core, libc and
# the rest by cgself.py. Run benchmarks/core/run.sh once first: it builds the Rust
# servers and the 16 KiB file.
# shellcheck source-path=SCRIPTDIR
set -uo pipefail
PROFILE=$(cd "$(dirname "$0")" && pwd)
CORE=$(dirname "$PROFILE")
BUILD=${CORE_BUILD:-$CORE/.build}
PAM_BIN=${PAM_BIN:-pam}
NGINX_BIN=${NGINX_BIN:-}
WRK_BIN=${WRK_BIN:-wrk}
VALGRIND_BIN=${VALGRIND_BIN:-valgrind}
SHORT=${SHORT:-3}
LONG=${LONG:-12}
PORT=${PORT:-18697}
PYTHON=${PYTHON:-python3}
# shellcheck source=start.sh
. "$PROFILE/start.sh"

[ $# -ge 3 ] || { echo "usage: $0 <ir|syscalls> <server> <route> [pipeline]" >&2; exit 2; }
mode=$1 server=$2 ROUTE=$3 pipeline=${4:-1}
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

# one loaded run: prints "<requests> <report file>"
one() {
    local seconds=$1 run="$WORK/$1" report n
    mkdir -p "$run/logs"
    case $mode in
        ir) WRAP=("$VALGRIND_BIN" --tool=callgrind --trace-children=yes --callgrind-out-file="$run/cg.%p") ;;
        syscalls) WRAP=(strace -f -c -o "$run/strace.txt") ;;
        *) echo "unknown mode $mode" >&2; exit 2 ;;
    esac
    local mark=""
    [ "$mode" = ir ] && mark="--callgrind-out-file=$run/"
    (start_one "$server" "$run"; wait_one; n=$(load_one "$seconds" "$pipeline"); stop_one "$mark"; echo "$n") >"$run/n"
    n=$(tail -1 "$run/n")
    if [ "$mode" = ir ]; then
        # the process that served the requests (a master boots PHP too, so not the biggest file)
        report=$("$PYTHON" -I "$PROFILE/cgself.py" --pick "$run"/cg.*)
    else
        report=$run/strace.txt
    fi
    echo "$n $report"
}

read -r n1 r1 < <(one "$SHORT")
read -r n2 r2 < <(one "$LONG")
echo "$server $ROUTE pipeline $pipeline: $n1 and $n2 requests"
if [ "$mode" = ir ]; then
    "$PYTHON" -I "$PROFILE/cgself.py" --per $((n2 - n1)) "$r1" "$r2" 25
else
    "$PYTHON" -I "$PROFILE/sysdiff.py" "$n1" "$r1" "$n2" "$r2"
fi
