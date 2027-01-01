# The app install and the requests both run.sh and cost.sh send (sourced after
# common.sh; $WORK is the run's directory).
# shellcheck shell=bash

UPLOAD_BODY=""

# installs an app from its composer.lock, or with its setup.sh when it has one
install_app() {
    local app=$1
    note "$(basename "$app"): installing (composer.lock)"
    if [ -x "$app/setup.sh" ]; then
        (cd "$app" && PHP_BIN=$PHP_BIN "$app/setup.sh") >&2
    else
        (cd "$app" && composer_run install --no-dev --no-interaction --no-progress --classmap-authoritative -q) >&2
    fi
}

# writes the 16 KiB JSON document /upload posts to $1 and sets UPLOAD_BODY
make_upload_body() {
    UPLOAD_BODY=$1
    "$PHP_BIN" -r '$rows = []; for ($i = 0; strlen(json_encode($rows)) < 16384 - 64; $i++) { $rows[] = ["id" => $i, "name" => "item $i", "tags" => ["a", "b"]]; } echo json_encode(["items" => $rows]);' >"$UPLOAD_BODY"
}

# opens $SESSIONS sessions on a server for /session and keeps their cookies in
# $WORK/cookies.<server> (conf/sessions.lua sends them): each must be a new one.
# A line holds every cookie the first visit set, as a browser sends them back
# (a framework may set its CSRF cookie before the session one). Returns non-zero,
# with the reason on stderr, when the server does not hand out new sessions.
open_sessions() {
    local server=$1 port=$2 file="$WORK/cookies.$1" i headers cookie
    : >"$file"
    for i in $(seq 1 "$SESSIONS"); do
        headers=$(curl -s -D - -o /dev/null "http://127.0.0.1:$port/session" | tr -d '\r' || true)
        cookie=$(sed -n 's/^[Ss]et-[Cc]ookie: \([^;]*\).*/\1/p' <<<"$headers" | paste -sd ';' - | sed 's/;/; /g')
        if [ -z "$cookie" ]; then
            note "$server answered /session without a session cookie (visit $i: ${headers%%$'\n'*})"
            return 1
        fi
        echo "$cookie" >>"$file"
    done
    if [ "$(sort -u "$file" | wc -l)" -ne "$SESSIONS" ]; then
        note "$server handed out the same session cookie twice"
        return 1
    fi
}

# GET (or POST, for /upload) of a route on a server: writes the body to $4 and
# prints "status content-type"; /session goes with the first cookie of the server
fetch() {
    local server=$1 port=$2 route=$3 out=$4 args=()
    case $route in
        /upload) args=(-H 'Content-Type: application/json' --data-binary "@$UPLOAD_BODY") ;;
        /session) args=(-H "Cookie: $(head -1 "$WORK/cookies.$server")") ;;
    esac
    curl -s -o "$out" -w '%{http_code} %{content_type}' "${args[@]}" "http://127.0.0.1:$port$route"
}

# requests a route once and checks the answer with check.php (the TechEmpower
# rules): prints its fingerprint, or returns non-zero with the reason on stderr
check_route() {
    local server=$1 port=$2 route=$3 answer
    answer=$(fetch "$server" "$port" "$route" "$WORK/body")
    "$PHP_BIN" "$MATRIX/check.php" "$route" "${answer%% *}" "${answer#* }" "$WORK/body" "$UPLOAD_BODY"
}

# the wrk script of a route (none for a plain GET)
route_script() {
    case $1 in
        /upload) echo "$MATRIX/conf/post.lua" ;;
        /session) echo "$MATRIX/conf/sessions.lua" ;;
    esac
}
