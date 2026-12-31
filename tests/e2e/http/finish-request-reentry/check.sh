# A fatal error after fastcgi_finish_request() drains the worker (exit status
# 0), as without the early response: a metrics scrape pipelined behind it and
# the cancellation of the reset connection's other stream did not enter PHP
# inside the call. Before the fix, both left the worker to die with 255.
set -u
python3 -I -B "$(dirname "$0")/client.py" "$SERVER_PORT" || exit 1
deadline=$(( $(date +%s) + 10 ))
while [ "$(grep -c 'exited with exit status' server.log)" -lt 2 ] && [ "$(date +%s)" -lt "$deadline" ]; do
    sleep 0.1
done
exits=$(grep 'exited with exit status' server.log)
if [ "$(printf '%s\n' "$exits" | grep -c 'exit status: 0;')" -ne 2 ] || printf '%s\n' "$exits" | grep -qv 'exit status: 0;'; then
    printf 'worker exits:\n%s\n' "$exits" >&2
    exit 1
fi
