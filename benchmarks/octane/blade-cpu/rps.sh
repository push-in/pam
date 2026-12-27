#!/bin/bash
# rps.sh <cpus> <rounds> [routes...]: req/s of PAM and FrankenPHP (match *) with the
# server pinned to <cpus> (a taskset list), 1 PHP worker, wrk -t2 -c128 on other
# cores; runtimes alternate every round. Also the server's CPU use (user+sys of
# the process tree over the round, in cores).
set -uo pipefail
. "$(dirname "$(readlink -f "$0")")/env.sh"
SERVER_CPUS=$1; rounds=$2; shift 2
routes=("${@:-/api/blade /api/ping}"); [ $# -eq 0 ] && routes=(/api/blade /api/ping)
LOAD_CPUS=${LOAD_CPUS:-8-9}; DUR=${DUR:-10}
WORK=$(mktemp -d); trap 'stop_server; rm -rf "$WORK"' EXIT
ticks() { local t=0 p; for p in $(tree "$SERVER"); do t=$((t + $(awk '{print $14+$15}' /proc/$p/stat 2>/dev/null || echo 0))); done; echo $t; }
out=$HERE/results/rps-cpus${SERVER_CPUS//,/_}-$(date -u +%H%M%S).tsv
printf 'round\truntime\troute\trps\tserver_cores\n' > "$out"
for r in $(seq "$rounds"); do
  for rt in pam franken; do
    port=$(free_port); start_server "$rt" "$port" || exit 1
    for route in "${routes[@]}"; do
      taskset -c "$LOAD_CPUS" "$WRK" -t2 -c128 -d3s "http://127.0.0.1:$port$route" > /dev/null
      t0=$(ticks); s0=$(date +%s.%N)
      rps=$(taskset -c "$LOAD_CPUS" "$WRK" -t2 -c128 -d${DUR}s "http://127.0.0.1:$port$route" | awk '/Requests\/sec/ {print $2}')
      t1=$(ticks); s1=$(date +%s.%N)
      cores=$(python3 -c "print(round(($t1-$t0)/$(getconf CLK_TCK)/($s1-$s0),3))")
      printf '%s\t%s\t%s\t%s\t%s\n' "$r" "$rt" "$route" "$rps" "$cores" | tee -a "$out"
    done
    stop_server; sleep 1
  done
done
echo "$out"
