#!/usr/bin/env bash
# Black-box end-to-end conformance suite for the `pam` CLI.
#
# Runs the same cases against a reference binary (the Rust build, `pam` on
# PATH) and a candidate binary ($PAM_BIN), comparing stdout, exit code and,
# for cases that opt in, stderr. See tests/e2e/README.md.
#
# Usage: tests/e2e/run.sh [--record] [--filter PATTERN] [--bench]

set -uo pipefail

E2E_DIR=$(cd "$(dirname "$0")" && pwd -P)
CASES_DIR="$E2E_DIR/cases"
HTTP_DIR="$E2E_DIR/http"

REF_BIN=${PAM_REF_BIN:-$(command -v pam || true)}
PAM_BIN=${PAM_BIN:-$REF_BIN}

MODE=check
FILTER=""

usage() {
    sed -n '2,9p' "$0" | sed 's/^# \{0,1\}//'
}

while [ $# -gt 0 ]; do
    case $1 in
        --record) MODE=record ;;
        --bench) MODE=bench ;;
        --filter)
            [ $# -ge 2 ] || { echo "--filter needs a pattern" >&2; exit 2; }
            FILTER=$2
            shift
            ;;
        --filter=*) FILTER=${1#--filter=} ;;
        -h | --help) usage; exit 0 ;;
        *) echo "unknown option: $1" >&2; usage >&2; exit 2 ;;
    esac
    shift
done

require_bin() {
    if [ -z "$1" ] || [ ! -x "$1" ]; then
        echo "error: $2 binary not found or not executable: '${1}'" >&2
        exit 2
    fi
}

case $MODE in
    record) require_bin "$REF_BIN" reference; BIN=$REF_BIN ;;
    check) require_bin "$PAM_BIN" candidate; BIN=$PAM_BIN ;;
    bench)
        require_bin "$REF_BIN" reference
        require_bin "$PAM_BIN" candidate
        BIN=$PAM_BIN
        ;;
esac

# Deterministic, colorless environment for every run.
export NO_COLOR=1 PAM_COLOR=never
# Shared helpers of HTTP cases (servers and SCRIPT blocks), e.g. the WebSocket client.
export PAM_E2E_LIB="$E2E_DIR/lib"
unset PAM_PORT

WORK=$(mktemp -d "${TMPDIR:-/tmp}/pam-e2e.XXXXXX")
WORK=$(cd "$WORK" && pwd -P)
SERVER_PID=""
SERVER_STATUS=""

# Stop only the server PID this script started; never a group or a parent.
# Sets SERVER_STATUS to the server's wait status (128+N: killed by signal N).
stop_server() {
    local pid=$SERVER_PID
    SERVER_STATUS=""
    [ -n "$pid" ] || return 0
    SERVER_PID=""
    if kill -0 "$pid" 2>/dev/null; then
        kill -TERM "$pid" 2>/dev/null
        local i
        for i in $(seq 1 50); do
            kill -0 "$pid" 2>/dev/null || break
            sleep 0.1
        done
        if kill -0 "$pid" 2>/dev/null; then
            kill -KILL "$pid" 2>/dev/null
        fi
    fi
    wait "$pid" 2>/dev/null
    SERVER_STATUS=$?
    return 0
}

# A server that crashes (SIGSEGV, SIGABRT, ...) fails its case, even when the
# crash comes after the last check, while it shuts down: no case sends these.
server_crash() {
    case $SERVER_STATUS in
        132 | 134 | 135 | 136 | 139)
            printf 'server died with SIG%s (wait status %s)' "$(kill -l "$SERVER_STATUS")" "$SERVER_STATUS"
            ;;
        *) return 1 ;;
    esac
}

cleanup() {
    stop_server
    rm -rf "$WORK"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

matches_filter() {
    [ -z "$FILTER" ] || printf '%s\n' "$1" | grep -Eq -- "$FILTER"
}

# Strip run-specific noise: temp paths, PIDs, timings, and the build identity
# (version and implementation language in the banner), which legitimately
# differ between the Rust reference and the C core.
# Word boundaries: GNU sed's \b; BSD sed (macOS) spells them [[:<:]] / [[:>:]].
if [ "$(uname -s)" = Darwin ]; then
    WB_START='[[:<:]]' WB_END='[[:>:]]'
else
    WB_START='\b' WB_END='\b'
fi
normalize() {
    local case_dir=$1
    sed -E \
        -e "s#${case_dir}#<CASE>#g" \
        -e "s#${WORK}#<TMP>#g" \
        -e 's/^pam [0-9]+\.[0-9]+\.[0-9]+(-[a-z0-9.]+)?$/pam <VERSION>/' \
        -e 's/^(│  PAM  \/  PHP ALWAYS IN MEMORY) +v[0-9]+\.[0-9]+\.[0-9]+(-[a-z0-9.]+)?│$/\1 <VERSION>│/' \
        -e 's/^│  Persistent PHP runtime, powered by .* Embed SAPI +│$/│  Persistent PHP runtime <IMPLEMENTATION>│/' \
        -e "s/${WB_START}(pid|PID)([ =:]+)[0-9]+/\\1\\2<PID>/g" \
        -e 's/(cannot listen on [^ ]+):[0-9]+:/\1:<PORT>:/' \
        -e "s/${WB_START}[0-9]+(\\.[0-9]+)? ?(ms|us|µs|ns)${WB_END}/<TIME>/g"
}

FAILURES=0
PASSES=0
SKIPPED=0
# Platform-specific expectations: a case may hold expected.<file>.<uname -s>
# (used instead of expected.<file> on that system) and a `platforms` file
# listing the systems it runs on (skipped elsewhere). On Linux only the plain
# expected files exist, so Linux checks are the recorded ones.
OS=$(uname -s)
FAIL_DETAILS="$WORK/fail-details.txt"
: > "$FAIL_DETAILS"

report() {
    # report STATUS NAME [DETAIL]
    printf '%-5s %-34s %s\n' "$1" "$2" "${3:-}"
    case $1 in
        PASS | REC) PASSES=$((PASSES + 1)) ;;
        SKIP) SKIPPED=$((SKIPPED + 1)) ;;
        *) FAILURES=$((FAILURES + 1)) ;;
    esac
}

# expected SRC FILE -> the expectation for this system (FILE.$OS when present)
expected() {
    if [ -f "$1/$2.$OS" ]; then
        echo "$1/$2.$OS"
    elif [ "$MODE" = record ] && [ "$OS" != Linux ]; then
        echo "$1/$2.$OS" # recordings off Linux never overwrite Linux's
    else
        echo "$1/$2"
    fi
}

# ---------------------------------------------------------------------------
# CLI cases
# ---------------------------------------------------------------------------

# run_cli_case NAME BIN -> sets RUN_DIR, RUN_CODE; writes $RUN_DIR.{out,err}
run_cli_case() {
    local name=$1 bin=$2 src="$CASES_DIR/$1"
    RUN_DIR="$WORK/cases/$name"
    rm -rf "$RUN_DIR"
    mkdir -p "$RUN_DIR"
    cp -a "$src/." "$RUN_DIR/"
    rm -f "$RUN_DIR"/expected.* "$RUN_DIR/cmd" "$RUN_DIR/env" "$RUN_DIR/stdin" "$RUN_DIR/platforms"

    local cmdline stdin_file=/dev/null
    cmdline=$(head -n 1 "$src/cmd")
    [ -f "$src/stdin" ] && stdin_file="$src/stdin"

    (
        cd "$RUN_DIR" || exit 97
        if [ -f "$src/env" ]; then
            while IFS= read -r line || [ -n "$line" ]; do
                case $line in '' | '#'*) continue ;; esac
                export "$line"
            done < "$src/env"
        fi
        eval "set -- $cmdline"
        exec timeout -k 5 30 "$bin" "$@" < "$stdin_file" > "$RUN_DIR.out" 2> "$RUN_DIR.err"
    )
    RUN_CODE=$?
}

cli_case() {
    local name=$1 src="$CASES_DIR/$1"
    if [ -f "$src/platforms" ] && ! grep -qw "$OS" "$src/platforms"; then
        report SKIP "$name" "($(tr '\n' ' ' < "$src/platforms" | sed 's/ *$//') only)"
        return
    fi
    local expected_stdout expected_code_file expected_stderr
    expected_stdout=$(expected "$src" expected.stdout)
    expected_code_file=$(expected "$src" expected.code)
    expected_stderr=$(expected "$src" expected.stderr)
    run_cli_case "$name" "$BIN"
    local out err
    out=$(normalize "$RUN_DIR" < "$RUN_DIR.out"; printf x)
    err=$(normalize "$RUN_DIR" < "$RUN_DIR.err"; printf x)

    if [ "$MODE" = record ]; then
        printf '%s' "${out%x}" > "$expected_stdout"
        printf '%s\n' "$RUN_CODE" > "$expected_code_file"
        [ -f "$src/expected.stderr" ] && printf '%s' "${err%x}" > "$expected_stderr"
        report REC "$name" "code=$RUN_CODE"
        return
    fi

    if [ ! -f "$expected_code_file" ] || [ ! -f "$expected_stdout" ]; then
        report FAIL "$name" "not recorded (run --record)"
        return
    fi

    local diffs=()
    local expected_code
    expected_code=$(tr -d '[:space:]' < "$expected_code_file")
    [ "$RUN_CODE" = "$expected_code" ] || diffs+=("code $RUN_CODE!=$expected_code")
    if [ "$out" != "$(cat "$expected_stdout"; printf x)" ]; then
        diffs+=(stdout)
        {
            echo "=== $name: stdout (expected vs actual)"
            printf '%s' "${out%x}" | diff -u "$expected_stdout" - | head -n 40
        } >> "$FAIL_DETAILS"
    fi
    if [ -f "$src/expected.stderr" ] && [ "$err" != "$(cat "$expected_stderr"; printf x)" ]; then
        diffs+=(stderr)
        {
            echo "=== $name: stderr (expected vs actual)"
            printf '%s' "${err%x}" | diff -u "$expected_stderr" - | head -n 40
        } >> "$FAIL_DETAILS"
    fi

    if [ ${#diffs[@]} -eq 0 ]; then
        report PASS "$name"
    else
        report FAIL "$name" "$(IFS=,; echo "${diffs[*]}")"
    fi
}

# ---------------------------------------------------------------------------
# HTTP cases
# ---------------------------------------------------------------------------

port_in_use() {
    (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null
}

# Ports below the ephemeral ranges (Linux 32768-60999, macOS 49152-65535): an
# outgoing connection can hold an ephemeral port without listening on it, so
# port_in_use misses it and the server's bind fails.
free_port() {
    local port i
    for i in $(seq 1 100); do
        port=$((20000 + RANDOM % 12000)) # 20000-31999, as tests/contracts/lib.py
        port_in_use "$port" || { echo "$port"; return 0; }
    done
    return 1
}

# A case with a `tls` file is served over TLS: a self-signed certificate is
# generated into the case dir (cert.pem, key.pem) for every run.
make_certificate() {
    local dir=$1
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -pkeyopt ec_param_enc:named_curve -nodes -days 1 \
        -subj /CN=localhost -addext subjectAltName=DNS:localhost,IP:127.0.0.1 \
        -keyout "$dir/key.pem" -out "$dir/cert.pem" > /dev/null 2>&1
}

# start_server DIR BIN [NICE] -> sets SERVER_PID, SERVER_PORT, SERVER_SCHEME; returns 1 if not ready.
# A port can be taken between the check and the bind (other test runs on the
# same machine): a server that exits early is retried on a new port.
# An optional `args` file replaces the default `server.php` argument list.
start_server() {
    local attempt
    for attempt in 1 2 3; do
        start_server_once "$@" && return 0
        if kill -0 "$SERVER_PID" 2>/dev/null; then
            return 1 # alive but not ready: a real failure
        fi
        wait "$SERVER_PID" 2>/dev/null
    done
    return 1
}

start_server_once() {
    local dir=$1 bin=$2 niceness=${3:-}
    local -a args=(server.php)
    [ -f "$dir/args" ] && read -r -a args < "$dir/args"
    SERVER_SCHEME=http
    if [ -f "$dir/tls" ]; then
        SERVER_SCHEME=https
        make_certificate "$dir" || { echo "openssl could not create a certificate" > "$dir/server.log"; return 1; }
    fi
    SERVER_PORT=$(free_port) || { echo "no free port" > "$dir/server.log"; return 1; }
    args=("${args[@]//@PORT@/$SERVER_PORT}") # `args` may name the port (`--ingress-address 127.0.0.1:@PORT@`)
    ADMIN_PORT=
    case " ${args[*]} " in
        *@ADMIN_PORT@*) # a second free port, for `--admin-address 127.0.0.1:@ADMIN_PORT@`
            ADMIN_PORT=$(free_port) || { echo "no free admin port" > "$dir/server.log"; return 1; }
            args=("${args[@]//@ADMIN_PORT@/$ADMIN_PORT}") ;;
    esac
    # optional `env` file: KEY=VALUE lines; @DIR@ expands to the case work dir
    local -a case_env=()
    if [ -f "$dir/env" ]; then
        local env_line
        while IFS= read -r env_line || [ -n "$env_line" ]; do
            case $env_line in '' | '#'*) continue ;; esac
            case_env+=("${env_line//@DIR@/$dir}")
        done < "$dir/env"
    fi
    if [ -n "$niceness" ]; then
        (cd "$dir" && exec env ${case_env[@]+"${case_env[@]}"} PAM_PORT="$SERVER_PORT" nice -n "$niceness" "$bin" "${args[@]}" > server.log 2>&1 < /dev/null) &
    else
        (cd "$dir" && exec env ${case_env[@]+"${case_env[@]}"} PAM_PORT="$SERVER_PORT" "$bin" "${args[@]}" > server.log 2>&1 < /dev/null) &
    fi
    SERVER_PID=$!
    local i
    for i in $(seq 1 50); do
        kill -0 "$SERVER_PID" 2>/dev/null || return 1
        if curl -sk -o /dev/null --max-time 1 "$SERVER_SCHEME://127.0.0.1:$SERVER_PORT/" 2>/dev/null; then
            return 0
        fi
        sleep 0.2
    done
    return 1
}

HTTP_ERRORS=()

http_fail() {
    HTTP_ERRORS+=("$REQ_LABEL: $*")
}

# check_response BODY_FILE HEADERS_FILE STATUS -- applies the block's checks.
check_response() {
    local body=$1 headers=$2 status=$3 line key value
    for line in "${BLOCK[@]:1}"; do
        key=${line%% *}
        value=${line#* }
        [ "$value" = "$line" ] && value=""
        case $key in
            status)
                [ "$status" = "$value" ] || http_fail "status $status != $value"
                ;;
            body)
                if [ "$(cat "$body"; printf x)" != "$(printf '%b' "$value"; printf x)" ]; then
                    http_fail "body '$(head -c 120 "$body" | tr '\n' '~')' != '$(printf '%s' "$value" | head -c 120)'"
                fi
                ;;
            contains)
                grep -Fq -- "$(printf '%b' "$value")" "$body" || http_fail "body lacks '$value'"
                ;;
            size)
                local actual
                actual=$(wc -c < "$body" | tr -d ' ')
                [ "$actual" = "$value" ] || http_fail "size $actual != $value"
                ;;
            header)
                [ -n "$headers" ] || continue
                local hname hvalue=""
                hname=$(printf '%s' "${value%%:*}" | tr '[:upper:]' '[:lower:]')
                case $value in *:*) hvalue=${value#*:}; hvalue=${hvalue# } ;; esac
                if ! tr -d '\r' < "$headers" | awk -v n="$hname" -v v="$hvalue" '
                    BEGIN { found = 0 }
                    {
                        i = index($0, ":"); if (i == 0) next
                        name = tolower(substr($0, 1, i - 1))
                        val = substr($0, i + 1); sub(/^ +/, "", val)
                        if (name == n && (v == "" || index(val, v) > 0)) found = 1
                    }
                    END { exit found ? 0 : 1 }'; then
                    http_fail "missing header '$value'"
                fi
                ;;
            no-header)
                [ -n "$headers" ] || continue
                if tr -d '\r' < "$headers" | awk -v n="$(printf '%s' "$value" | tr '[:upper:]' '[:lower:]')" '
                    { i = index($0, ":"); if (i > 0 && tolower(substr($0, 1, i - 1)) == n) found = 1 }
                    END { exit found ? 0 : 1 }'; then
                    http_fail "unexpected header '$value'"
                fi
                ;;
            shape)
                # body with every number replaced by N must equal the file (case dir)
                local shape_file="$rdir/../$value"
                if [ ! -f "$shape_file" ]; then
                    http_fail "missing shape file '$value'"
                elif ! diff -q <(sed -E 's/[0-9]+(\.[0-9]+)?(e-?[0-9]+)?/N/g' "$body") \
                    <(sed -E 's/[0-9]+(\.[0-9]+)?(e-?[0-9]+)?/N/g' "$shape_file") > /dev/null; then
                    http_fail "body shape differs from $value: $(diff <(sed -E 's/[0-9]+(\.[0-9]+)?(e-?[0-9]+)?/N/g' "$body") \
                        <(sed -E 's/[0-9]+(\.[0-9]+)?(e-?[0-9]+)?/N/g' "$shape_file") | head -n 6 | tr '\n' '~')"
                fi
                ;;
            request-header | data | data-size | max-total-ms | form | form-file | curl-arg | max-connects | protocol) ;;
            *) http_fail "unknown directive '$key'" ;;
        esac
    done
}

block_value() {
    local line
    for line in "${BLOCK[@]:1}"; do
        if [ "${line%% *}" = "$1" ]; then
            printf '%s' "${line#* }"
            return 0
        fi
    done
    return 1
}

# check_protocol VERSION -- `protocol` directive against curl's %{http_version}
check_protocol() {
    local expected
    if expected=$(block_value protocol); then
        [ "$1" = "$expected" ] || http_fail "protocol $1 != $expected"
    fi
}

run_request_block() {
    local base="$SERVER_SCHEME://127.0.0.1:$SERVER_PORT" rdir=$1
    local -a first
    read -r -a first <<< "${BLOCK[0]}"
    REQ_LABEL=${BLOCK[0]}
    local -a curl_base=(curl -sS --max-time 15)
    # TLS cases use a throwaway self-signed certificate
    [ "$SERVER_SCHEME" = https ] && curl_base+=(-k)
    # curl options: the case's `curl-args` file, then the block's `curl-arg` lines
    local line
    if [ -f "$HTTP_DIR/$CASE_NAME/curl-args" ]; then
        while IFS= read -r line || [ -n "$line" ]; do
            case $line in '' | '#'*) continue ;; esac
            curl_base+=("$line")
        done < "$HTTP_DIR/$CASE_NAME/curl-args"
    fi
    for line in "${BLOCK[@]:1}"; do
        [ "${line%% *}" = curl-arg ] && curl_base+=("${line#* }")
    done

    case ${first[0]} in
        SCRIPT)
            # SCRIPT file.py [args]: a python3 (stdlib) client run as
            # `file.py 127.0.0.1 PORT [args]`; never through bash.
            # SCRIPT file.sh: runs `bash file.sh` with BASE, PORT and CASE_DIR.
            # Both run from the case dir; exit 0 passes, output explains a failure.
            local script=${first[1]} out
            if [[ $script == *.py ]]; then
                out=$(cd "$rdir/.." && PAM_E2E_REFERENCE=$([ "$BIN" = "$REF_BIN" ] && echo 1 || echo 0) \
                    timeout 120 python3 -I -B "$script" 127.0.0.1 "$SERVER_PORT" "${first[@]:2}" 2>&1) \
                    || http_fail "$(printf '%s' "$out" | tail -n 5 | tr '\n' '|')"
            else
                out=$(cd "$rdir/.." && BASE="$base" PORT="$SERVER_PORT" CASE_DIR="$rdir/.." \
                    timeout 60 bash "$script" "${first[@]:2}" 2>&1) \
                    || http_fail "script failed: $(printf '%s' "$out" | tail -n 5 | tr '\n' '|')"
            fi
            ;;
        SLEEP)
            sleep "$(LC_ALL=C awk -v ms="${first[1]}" 'BEGIN { printf "%.3f", ms / 1000 }')"
            ;;
        LOG)
            # server.log checks: `contains TEXT` (substring), `matches REGEX` (grep -E, one line)
            # and `lacks TEXT` (no line has the substring, checked once, without waiting)
            local log="$rdir/../server.log" line i
            for line in "${BLOCK[@]:1}"; do
                local key=${line%% *} value=${line#* }
                if [ "$key" = lacks ]; then
                    ! grep -Fq -- "$value" "$log" \
                        || http_fail "server.log has '$(grep -Fm1 -- "$value" "$log" | cut -c1-200)'"
                    continue
                fi
                for i in $(seq 1 20); do
                    case $key in
                        contains) grep -Fq -- "$value" "$log" && break ;;
                        matches) grep -Eq -- "$value" "$log" && break ;;
                        *) break ;;
                    esac
                    sleep 0.1
                done
                case $key in
                    contains) grep -Fq -- "$value" "$log" || http_fail "server.log lacks '$value'" ;;
                    matches) grep -Eq -- "$value" "$log" || http_fail "server.log has no line matching '$value'" ;;
                    *) http_fail "unknown LOG directive '$key'" ;;
                esac
            done
            ;;
        KEEPALIVE)
            local out expected_status
            expected_status=$(block_value status || echo 200)
            out=$("${curl_base[@]}" -o /dev/null -o /dev/null \
                -w '%{http_code} %{num_connects}\n' \
                "$base${first[1]}" "$base${first[2]}" 2>&1)
            [ "$out" = "$expected_status 1"$'\n'"$expected_status 0" ] \
                || http_fail "expected one reused connection, got '$(printf '%s' "$out" | tr '\n' '|')'"
            ;;
        PARALLEL)
            local n=${first[1]} path=${first[2]} i
            local -a args=(-Z --parallel-max "$n")
            for i in $(seq 1 "$n"); do
                args+=(-o "$rdir/par-$i.body" "$base$path")
            done
            local start end statuses max
            local report
            start=$(date +%s%N)
            report=$("${curl_base[@]}" "${args[@]}" -w '%{http_code} %{num_connects} %{http_version}\n' 2>&1)
            end=$(date +%s%N)
            local elapsed=$(((end - start) / 1000000))
            statuses=$(printf '%s\n' "$report" | awk '/^[0-9][0-9][0-9] [0-9]+ / { print $1 }')
            local count
            count=$(printf '%s\n' "$statuses" | grep -c '^[0-9][0-9][0-9]$')
            [ "$count" = "$n" ] || http_fail "only $count/$n responses: $(printf '%s' "$report" | tr '\n' ' ')"
            for i in $(seq 1 "$n"); do
                local st
                st=$(printf '%s\n' "$statuses" | sed -n "${i}p")
                [ -f "$rdir/par-$i.body" ] || : > "$rdir/par-$i.body"
                check_response "$rdir/par-$i.body" "" "$st"
            done
            local version
            for version in $(printf '%s\n' "$report" | awk '/^[0-9][0-9][0-9] [0-9]+ / { print $3 }' | sort -u); do
                check_protocol "$version"
            done
            if max=$(block_value max-connects); then
                local connects
                connects=$(printf '%s\n' "$report" | awk '/^[0-9][0-9][0-9] [0-9]+ / { n += $2 } END { print n + 0 }')
                [ "$connects" -le "$max" ] || http_fail "$connects connections > $max (not multiplexed)"
            fi
            if max=$(block_value max-total-ms); then
                [ "$elapsed" -le "$max" ] || http_fail "took ${elapsed}ms > ${max}ms"
            fi
            ;;
        RAW)
            # Raw bytes to the port (no TLS), then close: the server must survive.
            local text=${BLOCK[0]#RAW}
            text=${text# }
            (
                exec 3<> "/dev/tcp/127.0.0.1/$SERVER_PORT" || exit 0
                printf '%b' "$text" >&3
                timeout 2 cat <&3 > "$rdir/raw.out" 2>/dev/null
                exec 3>&-
            ) 2>/dev/null
            [ -f "$rdir/raw.out" ] || : > "$rdir/raw.out"
            kill -0 "$SERVER_PID" 2>/dev/null || http_fail "server exited after raw bytes"
            check_response "$rdir/raw.out" "" ""
            ;;
        *)
            local method=${first[0]} path=${first[1]} status line has_ctype=0
            local -a args=(-o "$rdir/body" -D "$rdir/headers" -w '%{http_code} %{http_version}')
            if [ "$method" = HEAD ]; then
                args+=(--head)
            else
                args+=(-X "$method")
            fi
            for line in "${BLOCK[@]:1}"; do
                case ${line%% *} in
                    request-header)
                        args+=(-H "${line#* }")
                        case $(printf '%s' "${line#* }" | tr '[:upper:]' '[:lower:]') in
                            content-type:*) has_ctype=1 ;;
                        esac
                        ;;
                    data)
                        printf '%b' "${line#* }" > "$rdir/data"
                        args+=(--data-binary "@$rdir/data")
                        ;;
                    data-size)
                        head -c "${line#* }" /dev/zero | tr '\0' a > "$rdir/data"
                        args+=(--data-binary "@$rdir/data")
                        ;;
                    form)
                        # form NAME=VALUE: a multipart text field
                        args+=(--form-string "${line#* }")
                        has_ctype=1
                        ;;
                    form-file)
                        # form-file FIELD SIZE FILENAME: a multipart file part of SIZE 'b' bytes
                        local -a spec
                        read -r -a spec <<< "${line#* }"
                        head -c "${spec[1]}" /dev/zero | tr '\0' b > "$rdir/file-${#args[@]}"
                        args+=(-F "${spec[0]}=@$rdir/file-${#args[@]};filename=${spec[2]}")
                        has_ctype=1
                        ;;
                esac
            done
            if [ -f "$rdir/data" ] && [ $has_ctype = 0 ]; then
                args+=(-H 'Content-Type: application/octet-stream')
            fi
            rm -f "$rdir/body" "$rdir/headers"
            local version
            read -r status version < <("${curl_base[@]}" "${args[@]}" "$base$path" 2>"$rdir/curl.err")
            # no response at all (unless expected): curl's own error explains the failure
            [ "${status:-000}" != 000 ] || [ "$(block_value status || true)" = 000 ] || http_fail "curl: $(tail -c 300 "$rdir/curl.err" | tr '\n' ' ')"
            check_protocol "${version:-}"
            [ -f "$rdir/body" ] || : > "$rdir/body"
            [ -f "$rdir/headers" ] || : > "$rdir/headers"
            if [ "$method" = HEAD ]; then
                # --head writes headers to the body output; only status matters.
                : > "$rdir/body"
            fi
            check_response "$rdir/body" "$rdir/headers" "$status"
            rm -f "$rdir/data" "$rdir"/file-*
            ;;
    esac
}

http_case() {
    local name=$1 src="$HTTP_DIR/$1" label="http:$1"
    CASE_NAME=$name
    local dir="$WORK/http/$name"
    rm -rf "$dir"
    mkdir -p "$dir"
    cp -a "$src/." "$dir/"
    HTTP_ERRORS=()

    if ! start_server "$dir" "$BIN"; then
        stop_server
        report FAIL "$label" "server not ready in 10s"
        {
            echo "=== $label: server.log"
            head -n 40 "$dir/server.log" 2>/dev/null
        } >> "$FAIL_DETAILS"
        return
    fi

    local rdir="$dir/.req" line requests=0
    mkdir -p "$rdir"
    BLOCK=()
    while IFS= read -r line || [ -n "$line" ]; do
        case $line in '#'*) continue ;; esac
        if [ -z "$line" ]; then
            if [ ${#BLOCK[@]} -gt 0 ]; then
                run_request_block "$rdir"
                requests=$((requests + 1))
            fi
            BLOCK=()
        else
            BLOCK+=("$line")
        fi
    done < "$src/requests"
    if [ ${#BLOCK[@]} -gt 0 ]; then
        run_request_block "$rdir"
        requests=$((requests + 1))
    fi

    kill -0 "$SERVER_PID" 2>/dev/null || HTTP_ERRORS+=("server exited during the case")
    # An optional `check.sh` drives scenarios the request blocks cannot
    # (signals, reloads); it gets SERVER_PID/SERVER_PORT, the binary under test
    # as PAM_E2E_BIN, and may stop the server.
    if [ -f "$src/check.sh" ] && [ ${#HTTP_ERRORS[@]} -eq 0 ]; then
        local check_output
        if ! check_output=$(cd "$dir" && PAM_E2E_BIN=$BIN SERVER_PID=$SERVER_PID SERVER_PORT=$SERVER_PORT ADMIN_PORT=$ADMIN_PORT bash "$src/check.sh" 2>&1); then
            HTTP_ERRORS+=("check.sh: $(printf '%s' "$check_output" | tail -n 5 | tr '\n' '|')")
        fi
        requests=$((requests + 1))
    fi
    stop_server
    local crash
    if crash=$(server_crash); then
        HTTP_ERRORS+=("$crash")
    fi

    if [ ${#HTTP_ERRORS[@]} -eq 0 ]; then
        report PASS "$label" "$requests requests"
    else
        report FAIL "$label" "${#HTTP_ERRORS[@]}/$requests checks failed"
        {
            echo "=== $label"
            printf '  %s\n' "${HTTP_ERRORS[@]}"
            echo "  --- server.log"
            head -n 20 "$dir/server.log" | sed 's/^/  /'
        } >> "$FAIL_DETAILS"
    fi
}

# ---------------------------------------------------------------------------
# Benchmarks
# ---------------------------------------------------------------------------

BENCH_CLI_CASES=(script-hello inline-code cli-version)
BENCH_HTTP_PATHS=(/text /json)

wrk_measure() {
    # wrk_measure URL -> "REQS P99"
    local out
    out=$(nice -n 10 wrk -t2 -c64 -d5s --latency "$1" 2>&1)
    local rps p99
    rps=$(printf '%s\n' "$out" | awk '/^Requests\/sec:/ { print $2 }')
    p99=$(printf '%s\n' "$out" | awk '$1 == "99%" { print $2 }')
    echo "${rps:-n/a} ${p99:-n/a}"
}

run_bench() {
    command -v hyperfine > /dev/null || { echo "hyperfine not installed" >&2; exit 2; }
    command -v wrk > /dev/null || { echo "wrk not installed" >&2; exit 2; }
    local md="$E2E_DIR/bench-results.md" name
    {
        echo "# PAM e2e benchmark"
        echo
        echo "- Date: $(date -u '+%Y-%m-%d %H:%M UTC')"
        echo "- Reference: \`$REF_BIN\` ($("$REF_BIN" --version 2>/dev/null | head -n 1))"
        echo "- Candidate: \`$PAM_BIN\` ($("$PAM_BIN" --version 2>/dev/null | head -n 1))"
        echo "- CLI: hyperfine --warmup 3 --runs 30 (nice -n 10); HTTP: wrk -t2 -c64 -d5s (nice -n 10)"
        echo
        echo "## CLI startup"
        echo
    } > "$md"

    for name in "${BENCH_CLI_CASES[@]}"; do
        matches_filter "$name" || continue
        local src="$CASES_DIR/$name" dir="$WORK/bench/$name" cmdline
        mkdir -p "$dir"
        cp -a "$src/." "$dir/"
        cmdline=$(head -n 1 "$src/cmd")
        echo "== hyperfine: $name ($cmdline)"
        (
            cd "$dir" || exit 1
            nice -n 10 hyperfine --style basic --warmup 3 --runs 30 \
                --export-markdown "$dir/hf.md" \
                --command-name "reference $name" "$(printf '%q' "$REF_BIN") $cmdline > /dev/null < /dev/null" \
                --command-name "candidate $name" "$(printf '%q' "$PAM_BIN") $cmdline > /dev/null < /dev/null"
        ) || echo "hyperfine failed for $name" >&2
        if [ -f "$dir/hf.md" ]; then
            { cat "$dir/hf.md"; echo; } >> "$md"
        fi
    done

    {
        echo "## HTTP (http/basic)"
        echo
        echo "| Path | Reference req/s | Candidate req/s | Cand/Ref | Reference p99 | Candidate p99 |"
        echo "|---|---:|---:|---:|---:|---:|"
    } >> "$md"
    local table="$WORK/bench-http.txt" path
    : > "$table"
    if matches_filter "http:basic"; then
        local dir="$WORK/bench/http-basic"
        mkdir -p "$dir"
        cp -a "$HTTP_DIR/basic/." "$dir/"
        declare -A rps p99
        local which bin
        for which in reference candidate; do
            bin=$REF_BIN
            [ $which = candidate ] && bin=$PAM_BIN
            if ! start_server "$dir" "$bin" 10; then
                stop_server
                echo "server failed to start for $which" >&2
                continue
            fi
            for path in "${BENCH_HTTP_PATHS[@]}"; do
                curl -s -o /dev/null "http://127.0.0.1:$SERVER_PORT$path"
                echo "== wrk: $which $path"
                read -r rps["$which$path"] p99["$which$path"] \
                    <<< "$(wrk_measure "http://127.0.0.1:$SERVER_PORT$path")"
            done
            stop_server
        done
        for path in "${BENCH_HTTP_PATHS[@]}"; do
            local r=${rps["reference$path"]:-n/a} c=${rps["candidate$path"]:-n/a} ratio
            ratio=$(LC_ALL=C awk -v r="$r" -v c="$c" 'BEGIN { if (r + 0 > 0 && c + 0 > 0) printf "%.2fx", c / r; else print "n/a" }')
            printf '| %s | %s | %s | %s | %s | %s |\n' "$path" "$r" "$c" "$ratio" \
                "${p99["reference$path"]:-n/a}" "${p99["candidate$path"]:-n/a}" >> "$table"
        done
        cat "$table" >> "$md"
    fi

    echo
    echo "Results (also written to $md):"
    echo
    sed -n '/^## CLI startup/,$p' "$md"
}

# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------

if [ "$MODE" = bench ]; then
    run_bench
    exit 0
fi

echo "pam e2e: mode=$MODE binary=$BIN"
echo
for case_path in "$CASES_DIR"/*/; do
    name=$(basename "$case_path")
    [ -f "$case_path/cmd" ] || continue
    matches_filter "$name" || continue
    cli_case "$name"
done
for case_path in "$HTTP_DIR"/*/; do
    name=$(basename "$case_path")
    [ -f "$case_path/server.php" ] && [ -f "$case_path/requests" ] || continue
    matches_filter "http:$name" || continue
    http_case "$name"
done

echo
if [ -s "$FAIL_DETAILS" ]; then
    echo "Failure details:"
    cat "$FAIL_DETAILS"
    echo
fi
if [ "$SKIPPED" -eq 0 ]; then
    echo "Summary: $PASSES passed, $FAILURES failed"
else
    echo "Summary: $PASSES passed, $FAILURES failed, $SKIPPED skipped"
fi
[ "$FAILURES" -eq 0 ]
