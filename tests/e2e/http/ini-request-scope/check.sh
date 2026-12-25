# No request ran out of time: the timer set_time_limit(2) armed did not leak.
if grep -Fq 'Maximum execution time' server.log; then
    grep -F 'Maximum execution time' server.log | head -n 3
    exit 1
fi
