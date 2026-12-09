# Starts the fake Postgres once per authentication method and compares the
# session report with expected-<auth>.json (recorded from the Rust reference).
status=0
for auth in trust cleartext md5 scram; do
    rm -f "fake-$auth.port"
    python3 fake_pg.py "$auth" "fake-$auth.port" > /dev/null 2>&1 &
    fake=$!
    for _ in $(seq 1 50); do [ -s "fake-$auth.port" ] && break; sleep 0.1; done
    got=$(curl -sS --max-time 15 "$BASE/pg?port=$(cat "fake-$auth.port")")
    kill "$fake" 2> /dev/null
    wait "$fake" 2> /dev/null
    if [ -n "$RECORD_PG" ]; then
        printf '%s\n' "$got" > "$RECORD_PG/expected-$auth.json"
    elif [ "$got" != "$(cat "expected-$auth.json")" ]; then
        echo "$auth: $got"
        status=1
    fi
done
exit $status
