# How run.sh and profile/start.sh start each server of benchmarks/core, over
# http or https ($SCHEME), and what the clients need for https.
# shellcheck shell=bash

: "${SCHEME:=http}"
case $SCHEME in http | https) ;; *) echo "core: SCHEME must be http or https, not '$SCHEME'" >&2; exit 2 ;; esac
TLS_DIR=${CORE_TLS_DIR:-$BUILD/tls}
OPENSSL_BIN=${OPENSSL_BIN:-openssl}
CADDY_BIN=${CADDY_BIN:-}
# the clients' OpenSSL settings: TLS 1.3, one cipher, one group (conf/client-openssl.cnf)
CLIENT_OPENSSL_CONF=$CORE/conf/client-openssl.cnf
# curl's options for the servers' answers (the certificate is self-signed)
# shellcheck disable=SC2034 # used by run.sh and profile/start.sh
if [ "$SCHEME" = https ]; then CURL_TLS=(-k); else CURL_TLS=(); fi

# the servers with an https listener (the Rust servers have none yet)
tls_server() {
    case $1 in pam | pam-cache | nginx | caddy) return 0 ;; *) return 1 ;; esac
}

core_url() { echo "$SCHEME://127.0.0.1:$1$2"; }

# a client command with the clients' OpenSSL settings
client() { OPENSSL_CONF=$CLIENT_OPENSSL_CONF "$@"; }

# the ECDSA P-256 certificate every https server presents, made once in $TLS_DIR
tls_setup() {
    [ -s "$TLS_DIR/cert.pem" ] && [ -s "$TLS_DIR/key.pem" ] && return 0
    mkdir -p "$TLS_DIR"
    "$OPENSSL_BIN" req -x509 -newkey ec -pkeyopt ec_paramgen_curve:P-256 -nodes -days 3650 \
        -subj /CN=127.0.0.1 -addext subjectAltName=IP:127.0.0.1 \
        -keyout "$TLS_DIR/key.pem" -out "$TLS_DIR/cert.pem" 2>/dev/null
}

# the nginx.conf of a server with <workers> workers on <port>, written to <run>/nginx.conf
render_nginx() {
    local workers=$1 run=$2 port=$3 ssl="" tls=""
    if [ "$SCHEME" = https ]; then
        sed -e "s#@TLSDIR@#$TLS_DIR#g" "$CORE/conf/nginx-tls.conf" >"$run/nginx-tls.conf"
        ssl=" ssl"
        tls="include $run/nginx-tls.conf;"
    fi
    sed -e "s#@WORKERS@#$workers#g" -e "s#@RUN@#$run#g" -e "s#@PORT@#$port#g" -e "s#@ROOT@#$BUILD#g" \
        -e "s#@SSL@#$ssl#g" -e "s#@TLS@#$tls#g" "$CORE/conf/nginx.conf" >"$run/nginx.conf"
}

# the command of a server, in CMD: core_command <server> <port> <workers> <run> [prefix...]
# (the prefix, taskset or valgrind, runs the server binary; pam and pam-cache
# run apps/pam, the others their binaries; nginx gets its nginx.conf in <run>)
# shellcheck disable=SC2034 # CMD is the result
core_command() {
    local server=$1 port=$2 workers=$3 run=$4
    shift 4
    case $server in
        pam | pam-cache)
            local cache=0
            [ "$server" = pam-cache ] && cache=1
            local tls=()
            [ "$SCHEME" = https ] && tls=(CORE_TLS_CERT="$TLS_DIR/cert.pem" CORE_TLS_KEY="$TLS_DIR/key.pem")
            CMD=(env -C "$CORE/apps/pam" PAM_PORT="$port" PAM_HOST=127.0.0.1 CORE_STATIC_DIR="$BUILD/static" CORE_CACHE="$cache" "${tls[@]}"
                "$@" "$PAM_BIN" start server.php --workers "$workers")
            ;;
        nginx)
            render_nginx "$workers" "$run" "$port"
            CMD=("$@" "$NGINX_BIN" -c "$run/nginx.conf" -p "$run")
            ;;
        caddy)
            # GOMAXPROCS: as many threads running Go code as the others have workers
            CMD=(env -C "$run" HOME="$run" XDG_DATA_HOME="$run" XDG_CONFIG_HOME="$run" GOMAXPROCS="$workers"
                CORE_SITE="$SCHEME://127.0.0.1:$port" CORE_ROOT="$BUILD" CORE_TLS_DIR="$TLS_DIR"
                CORE_TLS_CONF="$CORE/conf/caddy-$SCHEME.conf"
                "$@" "$CADDY_BIN" run --config "$CORE/conf/Caddyfile" --adapter caddyfile)
            ;;
        *)
            CMD=("$@" "$BUILD/target/release/core-$server" "$port" "$workers" "$BUILD/static")
            ;;
    esac
}
