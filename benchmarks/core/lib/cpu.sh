# The server CPU time of a measurement of run.sh, and the helpers it needs
# (tests/results_test.sh tests the ones that need no process).
# shellcheck shell=bash
# tree() is benchmarks/matrix/lib/common.sh's.

# seconds of a wrk duration (15s, 2m)
seconds_of() {
    case $1 in *m) echo $((${1%m} * 60)) ;; *s) echo "${1%s}" ;; *) echo "$1" ;; esac
}

# CPU time of a process tree, in clock ticks (utime + stime of every thread)
cpu_ticks() {
    local pid task total=0 stat
    for pid in $(tree "$1"); do
        for task in /proc/"$pid"/task/*/stat; do
            stat=$(<"$task") 2>/dev/null || continue
            # shellcheck disable=SC2086 # the fields after the name, which ends with the last ")":
            # utime and stime are the 12th and 13th of them
            set -- ${stat##*)}
            total=$((total + ${12} + ${13}))
        done
    done
    echo "$total"
}

# moves every thread of a process tree to the CPUs of a taskset list
pin_tree() {
    local pid
    for pid in $(tree "$1"); do
        taskset -a -cp "$2" "$pid" >/dev/null 2>&1 || true
    done
}

# CPUs in a taskset list (0-3,8)
cpu_count() {
    local part n=0 IFS=,
    for part in $1; do
        case $part in *-*) n=$((n + ${part#*-} - ${part%-*} + 1)) ;; *) n=$((n + 1)) ;; esac
    done
    echo "$n"
}
CLK_TCK=${CLK_TCK:-$(getconf CLK_TCK)}

# "<server µs of CPU per request> <share of the server CPUs busy>" from the ticks
# a timed run took, its req/s, its seconds and the server's CPUs
server_cpu() {
    awk -v t="$1" -v rps="$2" -v s="$3" -v hz="$CLK_TCK" -v cpus="$4" \
        'BEGIN { n = rps * s; printf "%.1f %.2f\n", (n > 0 ? t * 1e6 / hz / n : 0), t / hz / s / cpus }'
}
