# A deploy switches the `current` symlink atomically, then reloads: the new
# generation boots the new release (the entry is kept unresolved).
set -u
. "$(dirname "$0")/../cluster-workers/lib.sh"
ln -sfn release-b current.next
mv -T current.next current
kill -HUP "$SERVER_PID"
wait_log 'Pam master activated worker generation 2' 10 || exit 1
for _ in $(seq 1 50); do
    [ "$(get /)" = release-b ] && exit 0
    sleep 0.1
done
echo "after the reload / answers '$(get /)', expected release-b" >&2
exit 1
