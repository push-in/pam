# Starting and stopping each server of the matrix (sourced by run.sh).
# start_server <server> <app dir> <port>: serves the app on 127.0.0.1:<port> with
# $WORKERS workers on $SERVER_CPUS, sets SERVER_PID, returns non-zero if it does
# not start (2: the app has no entry for this server).
# shellcheck shell=bash

SERVER_PID=""

# the PHP settings the other servers get: those of a `pam start` worker
# (pamc_enable_server_opcache in PAM's c/src/start.c)
php_ini_lines() {
    cat "$MATRIX/conf/php.ini"
}

# the KEY=VALUE lines of the app's server.env, the environment every server of
# that app starts with (Leaf's LEAF_WORKER, for one, must be set before
# Composer's autoloader runs), then those of its server.<server>.env, for one
# server only (what that server's own launcher sets, like Octane's commands)
app_env() {
    local file
    for file in "$1/server.env" "$1/server.$2.env"; do
        [ -f "$file" ] && grep -E '^[A-Za-z_][A-Za-z0-9_]*=' "$file"
    done
    return 0
}

server_binary() {
    case $1 in
        pam) echo "$PAM_BIN" ;;
        frankenphp) echo "$FRANKENPHP_BIN" ;;
        fpm) echo "$PHP_FPM_BIN" ;;
        *) return 1 ;;
    esac
}

server_version() {
    case $1 in
        pam) "$PAM_BIN" --version 2>&1 | head -1 ;;
        frankenphp) "$FRANKENPHP_BIN" version 2>&1 | head -1 ;;
        fpm) echo "$("$PHP_FPM_BIN" -v 2>&1 | head -1); $("$NGINX_BIN" -v 2>&1 | head -1)" ;;
    esac
}

start_server() {
    local server=$1 app=$2 port=$3 run="$WORK/run/$1"
    rm -rf "$run"
    mkdir -p "$run"
    port_free "$port" || die "port $port is taken (another run?): set PORT"
    local app_vars=()
    mapfile -t app_vars < <(app_env "$app" "$server")
    case $server in
        pam)
            [ -f "$app/pam.php" ] || return 2
            spawn env -C "$app" "${app_vars[@]}" PAM_PORT="$port" PAM_HOST=127.0.0.1 BENCH_DSN="$BENCH_DSN" \
                taskset -c "$SERVER_CPUS" "$PAM_BIN" start pam.php --workers "$WORKERS" >"$run/server.log" 2>&1
            ;;
        frankenphp)
            [ -f "$app/worker.php" ] || return 2
            sed -e "s#@WORKERS@#$WORKERS#g" -e "s#@PORT@#$port#g" -e "s#@APP@#$app#g" \
                "$MATRIX/conf/Caddyfile" >"$run/Caddyfile"
            spawn env -C "$app" "${app_vars[@]}" BENCH_DSN="$BENCH_DSN" \
                taskset -c "$SERVER_CPUS" "$FRANKENPHP_BIN" run --config "$run/Caddyfile" --adapter caddyfile >"$run/server.log" 2>&1
            ;;
        fpm)
            [ -f "$app/public/index.php" ] || return 2
            local ext extensions=()
            for ext in $PHP_FPM_EXTENSIONS; do extensions+=(-d "extension=$ext"); done
            sed -e "s#@WORKERS@#$WORKERS#g" -e "s#@RUN@#$run#g" "$MATRIX/conf/php-fpm.conf" >"$run/php-fpm.conf"
            sed -e "s#@WORKERS@#$WORKERS#g" -e "s#@RUN@#$run#g" -e "s#@PORT@#$port#g" -e "s#@APP@#$app#g" \
                "$MATRIX/conf/nginx.conf" >"$run/nginx.conf"
            # one session for both: stop_tree stops nginx and PHP-FPM through its process group
            spawn env "${app_vars[@]}" bash -c '
                BENCH_DSN=$1 taskset -c "$2" "$3" --nodaemonize --fpm-config "$4/php-fpm.conf" -c "$5/conf/php.ini" "${@:8}" &
                taskset -c "$2" "$6" -c "$4/nginx.conf" -p "$4" &
                wait' _ "$BENCH_DSN" "$SERVER_CPUS" "$PHP_FPM_BIN" "$run" "$MATRIX" "$NGINX_BIN" _ "${extensions[@]}" >"$run/server.log" 2>&1
            ;;
        *)
            return 1
            ;;
    esac
    SERVER_PID=$!
    if ! wait_port "$port" "$SERVER_PID"; then
        note "$server did not start: $(tail -5 "$run/server.log" 2>/dev/null)"
        stop_tree "$SERVER_PID"
        SERVER_PID=""
        return 1
    fi
    # FPM: the port is nginx's; wait for a PHP answer too
    local _
    for _ in $(seq 1 50); do
        curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:$port/_runtime" | grep -q 200 && return 0
        sleep 0.1
    done
    note "$server answers no 200 on /_runtime: $(tail -5 "$run/server.log" 2>/dev/null)"
    stop_tree "$SERVER_PID"
    SERVER_PID=""
    return 1
}
