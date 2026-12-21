# Nothing the handlers wrote may end up in the worker's stdout (server.log).
for marker in flushed-body after-clean 'one;' 'before;' pre-wait got= A-start B-start gone- open-one open-two dropped-on-error; do
    if grep -Fq -- "$marker" server.log; then
        echo "server.log has '$marker':"
        grep -F -- "$marker" server.log | head -n 3
        exit 1
    fi
done
