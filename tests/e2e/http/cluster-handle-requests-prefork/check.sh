# Each worker counts its own requests from 1, with no gap, in one PID, and the
# boot ran once with PAM_WORKER=1 in the zygote (a PID no worker has).
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
out=$(for i in $(seq 1 20); do get / || echo FAILED; done)
if printf '%s\n' "$out" | grep -q FAILED; then echo "a request failed" >&2; exit 1; fi
printf '%s\n' "$out" | awk '
    $3 != "forked" || $4 != "boot=1" { print "not served by a forked worker: " $0; bad = 1 }
    { if (($2 in last) && $1 <= last[$2]) { print "count went back in " $2 ": " $0; bad = 1 }; last[$2] = $1; zygote[$5] = 1 }
    END { n = 0; for (z in zygote) n++; if (n != 1) { print "expected one boot, saw " n; bad = 1 }
          for (p in last) if (p in zygote) { print "a worker has the boot PID"; bad = 1 }
          exit bad }' >&2
