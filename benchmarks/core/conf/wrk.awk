# wrk --latency output -> "<req/s> <p50 ms> <p99 ms> <socket errors> <non-2xx>" (run.sh measure)
function ms(v) { if (v ~ /us$/) return v / 1000; if (v ~ /ms$/) return v + 0; if (v ~ /s$/) return v * 1000; return v }
/^Requests\/sec:/ { rps = $2 }
/^ +50%/ { p50 = ms($2) }
/^ +99%/ { p99 = ms($2) }
/Socket errors:/ { gsub(/,/, ""); errors = $4 + $6 + $8 + $10 }
/Non-2xx or 3xx responses:/ { non2xx = $5 }
# wrk 4.1 sometimes prints a percentile of 0.00us under pipelining
# (its histogram misses the batches): "-", no percentile, not a 0 ms one.
function pct(v) { return v > 0 ? sprintf("%.3f", v) : "-" }
END { printf "%s %s %s %d %d\n", rps, pct(p50), pct(p99), errors, non2xx }
