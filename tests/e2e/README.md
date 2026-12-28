# PAM CLI end-to-end conformance suite

Black-box tests for the `pam` binary. Every case runs against a binary and is
compared with output recorded from the reference binary (a pinned, released
`pam` download, not a source build), so the C candidate (`c/build/pam-run`) can
be checked against it.

- Reference: the pinned released `pam` on `PATH` (override with `PAM_REF_BIN`).
- Candidate: `$PAM_BIN` (defaults to the reference, so the suite is green today).

Requirements: bash, coreutils, curl. `--bench` also needs `hyperfine` and `wrk`.

## Run

```sh
tests/e2e/run.sh                                   # check the reference against itself
PAM_BIN=c/build/pam-run tests/e2e/run.sh           # check the candidate
PAM_BIN=c/build/pam-run tests/e2e/run.sh --filter '^script-|^http:basic$'
```

`--filter` is an extended regex matched against case names (HTTP cases are
named `http:<dir>`). The runner prints one `PASS`/`FAIL` line per case, then
diffs and server logs for failures, and exits non-zero on any failure.

## Record

```sh
tests/e2e/run.sh --record [--filter PATTERN]
```

Runs the CLI cases with the reference binary and rewrites `expected.stdout`,
`expected.code` and (only where it already exists) `expected.stderr`. HTTP
expectations live in the `requests` files; `--record` just runs them against
the reference as a sanity check.

## Add a CLI case

Create `cases/<name>/` with:

| File | Purpose |
|---|---|
| `cmd` | One shell-quoted line: the argv after the binary (may be empty). |
| `stdin` | Optional. Fed to the binary's stdin (default `/dev/null`). |
| `env` | Optional. `KEY=VALUE` lines exported for the run (no quoting). |
| `*.php`, dirs | Any files the case needs. |
| `expected.stderr` | Optional. Create it empty to opt in to stderr comparison. |

The case directory is copied to a temp dir and the binary runs from there. Then
run `tests/e2e/run.sh --record --filter '^<name>$'` and review the expected files.

Before comparison stdout and stderr are normalized: the case temp dir becomes
`<CASE>`, the temp root `<TMP>`, `pid=123` becomes `pid=<PID>` and durations
like `12.5ms` become `<TIME>`. Print paths with `JSON_UNESCAPED_SLASHES` so they
normalize. The environment always has `NO_COLOR=1 PAM_COLOR=never`.

## Add an HTTP case

Create `http/<name>/server.php` (it must listen on `getenv('PAM_PORT')`) and
`http/<name>/requests`. An optional `http/<name>/env` holds `KEY=VALUE` lines
for the server (`@DIR@` expands to the case work dir), e.g. `PAM_WORKERS=2`. The runner starts `<binary> server.php` on a free port,
polls it with curl for up to 10 s, runs the requests, then stops only the PID it
started (TERM, then KILL after 5 s).

Optional files: `args` replaces the `server.php` argument list (for example
`start server.php --workers 2`; `@PORT@` becomes the case port and `@ADMIN_PORT@` a second free
port), and `check.sh` runs after the requests from
the case directory with `SERVER_PID`, `SERVER_PORT`, `ADMIN_PORT` and `PAM_E2E_BIN` (the binary
under test) set, for scenarios the
request blocks cannot express (signals, reloads). A non-zero exit fails the
case; the script may stop the server itself.

`requests` holds blocks separated by blank lines; `#` lines are comments. The
first line of a block selects the request:

| First line | Meaning |
|---|---|
| `METHOD /path?query` | One request (`HEAD` uses `curl --head`). |
| `KEEPALIVE /a /b` | Both URLs in one curl call; passes if the second reuses the connection. |
| `PARALLEL N /path` | N concurrent requests (`curl -Z`); checks apply to every response. |
| `SCRIPT file.sh` | Runs `bash file.sh` from the case dir with `BASE`, `PORT` and `CASE_DIR`; passes on exit 0. |
| `SCRIPT file.py [args]` | Runs `python3 -I -B file.py 127.0.0.1 PORT [args]` from the case dir (never through bash); passes on exit 0. |
| `SLEEP MS` | Waits MS milliseconds (cache freshness, rate limit refill). |
| `LOG` | Checks the server log: `contains TEXT` / `matches REGEX` lines (waits up to 2 s), `lacks TEXT` (no line has it, checked at once). |

Directives (values understand `\n` escapes):

| Directive | Meaning |
|---|---|
| `request-header Name: value` | Send a header. |
| `data TEXT` | Request body (default `Content-Type: application/octet-stream`). |
| `data-size N` | Request body of N `a` bytes. |
| `form NAME=VALUE` | A `multipart/form-data` text field (`curl --form-string`). |
| `form-file FIELD SIZE NAME` | A `multipart/form-data` file part of SIZE `b` bytes named NAME. |
| `status N` | Expected status code. |
| `body TEXT` | Exact expected body. |
| `contains TEXT` | Body substring (single line). |
| `size N` | Exact body size in bytes. |
| `header name` / `header name: part` | Response header present (value contains `part`). |
| `no-header name` | Response header absent. |
| `shape FILE` | Body equals FILE (in the case dir) once every number becomes `N`. |
| `max-total-ms N` | `PARALLEL` only: whole batch must finish within N ms. |

## Bench

```sh
PAM_BIN=c/build/pam-run tests/e2e/run.sh --bench
```

Runs `hyperfine --warmup 3 --runs 30` on `script-hello`, `inline-code` and
`cli-version` for both binaries, and `wrk -t2 -c64 -d5s --latency` against
`http/basic` (`/text`, `/json`) served by each binary in turn. Everything runs
under `nice -n 10`, one job at a time. Results are printed and written to
`tests/e2e/bench-results.md`.

## Known reference quirks pinned by the cases

- An unknown command is treated as a script path: `PAM-E001`, exit 66.
- `--json-errors` prints the JSON error on stdout, nothing on stderr.
- `$argv[0]` is the absolute script path; for `-r` it is `<cwd>/Command line code`.
- `php_sapi_name()` is `embed`.
- `-n` drops the bundled `php.ini` and the `conf.d` extensions.
- `Response::streamOutput()` on a response with no headers returns 500 on the
  reference, so `http/streaming` sets a header first.
- Over HTTP/3 the reference joins repeated `cookie` fields with `, ` and gives
  PHP no `Host` (RFC 9114: `; ` and `:authority`); `http/tls-h3` accepts both.

## HTTP/3

`http/tls-h3` checks Alt-Svc on HTTP/1.1 and HTTP/2 and runs its requests over
QUIC with a curl that has HTTP/3: `$CURL_H3`, the host's curl, or the
`pam-curl-h3:local` image (`docker build -t pam-curl-h3:local -f
tests/e2e/docker/curl-h3.Dockerfile tests/e2e/docker`). A C build without
QUIC (`make H3=0`) runs it with `PAM_E2E_EXPECT_H3=0`,
which checks that no Alt-Svc is advertised.
