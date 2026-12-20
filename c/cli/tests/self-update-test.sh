#!/bin/sh
# `pam self-update` (PHP) against a fake local release server: python3's
# http.server over TLS on 127.0.0.1 with a throwaway self-signed certificate
# (curl trusts it through CURL_CA_BUNDLE). The release is signed with a test
# key that the harness pins; installs go to a temporary PAM_INSTALL_DIR and
# PAM_BIN_DIR, never to the real installation.
#
# Usage: c/cli/tests/self-update-test.sh   (PAM_BIN selects the binary, default c/build/bin/pam)
set -eu

here=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
runtime=${PAM_BIN:-$(dirname -- "$(dirname -- "${here}")")/build/bin/pam}
work=$(mktemp -d "${TMPDIR:-/tmp}/pam-self-update-test.XXXXXX")
server_pid=
cleanup() {
    if test -n "${server_pid}"; then
        kill "${server_pid}" 2>/dev/null || :
        wait "${server_pid}" 2>/dev/null || :
    fi
    rm -rf -- "${work}"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

failures=0
pass() { printf 'PASS  %s\n' "$1"; }
fail() { printf 'FAIL  %s\n' "$1"; failures=$((failures + 1)); }

case "$(uname -m)" in
    x86_64|amd64) target=linux-x86_64; architecture=1 ;;
    aarch64|arm64) target=linux-aarch64; architecture=2 ;;
    *) echo "unsupported test machine" >&2; exit 2 ;;
esac
version=v9.9.9
root="pam-${version}-${target}"
archive="${root}.tar.gz"
real_link=$(readlink "${HOME}/.local/bin/pam" 2>/dev/null || :)

# --- release fixture ---------------------------------------------------------
mkdir -p "${work}/stage/${root}/bin" "${work}/mirror/${version}" "${work}/evidence/files" "${work}/home"
printf '#!/bin/sh\nprintf '"'"'pam 9.9.9\\n'"'"'\n' > "${work}/stage/${root}/bin/pam-run"
chmod 755 "${work}/stage/${root}/bin/pam-run"
tar -C "${work}/stage" -czf "${work}/mirror/${version}/${archive}" "${root}"
(cd "${work}/mirror/${version}" && sha256sum "${archive}" > "${archive}.sha256")
printf '{"tag_name": "%s"}\n' "${version}" > "${work}/mirror/latest.json"

evidence=${work}/evidence
cp "${work}/mirror/${version}/${archive}" "${evidence}/files/candidate.tar.gz"
printf 'previous release\n' > "${evidence}/files/baseline.tar.gz"
printf 'php 8.5.0\n' > "${evidence}/files/dependencies.txt"
printf 'sbom\n' > "${evidence}/files/sbom.txt"
(cd "${evidence}" && sha256sum files/sbom.txt > files/provenance.sha256)
umask 077
"${runtime}" -r 'echo base64_encode(random_bytes(32)), "\n";' > "${evidence}/signing.key"
"${runtime}" -r 'echo base64_encode(random_bytes(32)), "\n";' > "${evidence}/other.key"
umask 022
identity=$("${runtime}" -r '$seed = base64_decode(trim(file_get_contents($argv[1])));
    echo hash("sha256", sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));' "${evidence}/signing.key")
other_identity=$("${runtime}" -r '$seed = base64_decode(trim(file_get_contents($argv[1])));
    echo hash("sha256", sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));' "${evidence}/other.key")
"${runtime}" -r '
    function evidence(string $path): array {
        return ["path" => $path, "sha256" => hash_file("sha256", $path), "bytes" => filesize($path)];
    }
    chdir($argv[1]);
    $checks = [];
    foreach (range(1, 7) as $code) { $checks[] = ["checkCode" => $code, "resultCode" => 1, "durationMillis" => 1]; }
    echo json_encode([
        "schemaVersion" => 1, "releaseVersion" => $argv[2],
        "issuedAtUnix" => time() - 60, "expiresAtUnix" => time() + 86400,
        "surfaceCode" => 1, "platformCode" => 1, "architectureCode" => (int) $argv[3], "packageCode" => 1,
        "revision" => str_repeat("a", 40), "baselineRevision" => str_repeat("b", 40), "hostImage" => "test",
        "generatedAtUnixMs" => 1,
        "artifact" => evidence("files/candidate.tar.gz"), "baselineArtifact" => evidence("files/baseline.tar.gz"),
        "dependencyInventory" => evidence("files/dependencies.txt"), "provenanceInventory" => evidence("files/provenance.sha256"),
        "installedBytes" => 1, "launchMillis" => 1, "firstSuccessMillis" => 1, "checks" => $checks,
    ], JSON_UNESCAPED_SLASHES);' "${evidence}" "${version}" "${architecture}" > "${evidence}/draft.json"
(cd "${evidence}" && "${runtime}" distribution:sign draft.json --key signing.key --output update.json >/dev/null)
cp "${evidence}/update.json" "${work}/mirror/${version}/${root}.update.json"

# --- TLS release server ------------------------------------------------------
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj /CN=127.0.0.1 \
    -addext subjectAltName=IP:127.0.0.1 \
    -keyout "${work}/server.key" -out "${work}/server.pem" >/dev/null 2>&1
cat > "${work}/server.py" <<'PY'
import functools, http.server, ssl, sys
mirror, certificate, key, port_file = sys.argv[1:5]
class Quiet(http.server.SimpleHTTPRequestHandler):
    # The GitHub behaviours the release lookup must survive, and the
    # Authorization header of every API request (for the token scenarios).
    def do_GET(self):
        if self.path.endswith(".json") and not self.path.startswith("/v"):
            with open(port_file + ".authorization", "a") as handle:
                handle.write(self.path + " " + self.headers.get("Authorization", "-") + "\n")
        port = self.server.server_address[1]
        if self.path == "/ratelimited.json":
            return self.answer(403, {"x-ratelimit-remaining": "0", "x-ratelimit-limit": "60"})
        if self.path == "/forbidden.json":
            return self.answer(403, {})
        if self.path == "/broken.json":
            return self.answer(500, {})
        if self.path == "/releases/latest":
            return self.answer(302, {"Location": f"https://127.0.0.1:{port}/releases/tag/v9.9.9"})
        if self.path == "/elsewhere/releases/latest":
            return self.answer(302, {"Location": f"https://127.0.0.1:{port}/login?return_to=releases"})
        return super().do_GET()
    def answer(self, status, headers):
        self.send_response(status)
        for name, value in headers.items():
            self.send_header(name, value)
        self.send_header("Content-Length", "2")
        self.end_headers()
        self.wfile.write(b"{}")
    def log_message(self, *arguments):
        pass
handler = functools.partial(Quiet, directory=mirror)
server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), handler)
context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
context.load_cert_chain(certificate, key)
server.socket = context.wrap_socket(server.socket, server_side=True)
with open(port_file + ".tmp", "w") as handle:
    handle.write(str(server.server_address[1]))
import os
os.replace(port_file + ".tmp", port_file)
server.serve_forever()
PY
python3 -I "${work}/server.py" "${work}/mirror" "${work}/server.pem" "${work}/server.key" "${work}/port" &
server_pid=$!
for _ in $(seq 1 50); do
    test -s "${work}/port" && break
    sleep 0.1
done
test -s "${work}/port" || { echo "release server did not start" >&2; exit 1; }
port=$(cat "${work}/port")

# --- scenarios ---------------------------------------------------------------
# run IDENTITY ARGS... -> sets out, code (stdout and stderr together)
run() {
    pinned=$1
    shift
    code=0
    out=$(env -u XDG_DATA_HOME -u XDG_BIN_HOME -u GITHUB_TOKEN -u GH_TOKEN -u PAM_RELEASE_API_TOKEN ${token_env:-} \
        HOME="${work}/home" \
        PAM_INSTALL_DIR="${work}/install" \
        PAM_BIN_DIR="${work}/bin" \
        PAM_MANAGER_STATE_DIR="${work}/manager" \
        PAM_MANAGER_RUNTIME_DIR="${work}/manager-run" \
        CURL_CA_BUNDLE="${work}/server.pem" \
        PAM_RELEASE_API_URL="${api_url:-https://127.0.0.1:${port}/latest.json}" \
        PAM_RELEASE_LATEST_URL="${latest_url:-https://127.0.0.1:${port}/releases/latest}" \
        PAM_RELEASE_BASE_URL="https://127.0.0.1:${port}" \
        NO_COLOR=1 PAM_COLOR=never \
        "${runtime}" "${here}/self-update-harness.php" "${pinned}" "$@" 2>&1) || code=$?
}
expect() { # NAME EXPECTED_CODE TEXT
    if test "${code}" = "$2" && printf '%s\n' "${out}" | grep -Fq -- "$3"; then
        pass "$1"
    else
        fail "$1 (exit ${code}, expected $2 with: $3)"
        printf '%s\n' "${out}" | sed 's/^/    /'
    fi
}

# The version the CLI sources report (a released binary can run newer sources).
current=$("${runtime}" -r 'require $argv[1]; echo Pam\Cli\Ship\Runtime::version();' "${here}/../src/autoload.php")

run "${identity}" --check
expect "check discovers and authorizes the latest release" 10 \
    "PAM ${version} is available and cryptographically authorized; installed version is v${current}."
run "${identity}" --check "${version}"
expect "check authorizes an explicit release" 10 "Run \`pam self-update ${version}\` to install it."
run "${other_identity}" --check
expect "a manifest signed by an unpinned key is refused" 70 \
    "update manifest was not signed by the pinned PAM authority"
run none --check
expect "a build without a pinned identity refuses" 70 \
    "this PAM build has no pinned update-signing identity; install from a verified release"
run "${identity}" "v${current}"
expect "the running release is already installed" 0 "PAM v${current} is already installed."

# --- discovery without the API (push-in/pam-team#470) -------------------------
# An exhausted GitHub API rate limit (403 with x-ratelimit-remaining: 0) or a
# failing API falls back to the releases/latest redirect.
available="PAM ${version} is available and cryptographically authorized; installed version is v${current}."
api_url="https://127.0.0.1:${port}/ratelimited.json" run "${identity}" --check
expect "a rate-limited API falls back to the releases/latest redirect" 10 "${available}"
api_url="https://127.0.0.1:${port}/broken.json" run "${identity}" --check
expect "a failing API falls back to the releases/latest redirect" 10 "${available}"
api_url="https://127.0.0.1:1/latest.json" run "${identity}" --check
expect "an unreachable API falls back to the releases/latest redirect" 10 "${available}"

# Both lookups failing is a network error (PAM-E009), not a usage error, and
# says how to go on.
api_url="https://127.0.0.1:${port}/ratelimited.json" latest_url="https://127.0.0.1:${port}/missing/releases/latest" \
    run "${identity}" --check
expect "rate limit with no redirect is PAM-E009" 70 "[PAM-E009] cannot find the latest PAM release: the GitHub API rate limit is exhausted (HTTP 403), and https://127.0.0.1:${port}/missing/releases/latest did not redirect to a release (HTTP 404)"
expect "the rate-limit fix names a token and an explicit release" 70 "Fix: wait for the GitHub API rate limit to reset, set PAM_RELEASE_API_TOKEN, or name the release: \`pam self-update vX.Y.Z\`"
api_url="https://127.0.0.1:${port}/forbidden.json" latest_url="https://127.0.0.1:${port}/elsewhere/releases/latest" \
    run "${identity}" --check
expect "a redirect away from a release tag is not trusted" 70 "the release API answered HTTP 403, and https://127.0.0.1:${port}/elsewhere/releases/latest did not redirect to a release (HTTP 302)"
expect "a refusal that is not a rate limit points at the network" 70 "Fix: check the network connection and proxy settings, or name the release"
api_url="https://127.0.0.1:1/latest.json" latest_url="https://127.0.0.1:1/releases/latest" run "${identity}"
expect "an offline update is PAM-E009 and installs nothing" 70 "[PAM-E009] cannot find the latest PAM release: the release API could not be reached (curl exit status 7)"
if test -e "${work}/bin/pam" || test -e "${work}/install"; then
    fail "nothing is installed when the release cannot be found"
else
    pass "nothing is installed when the release cannot be found"
fi
latest_url="http://127.0.0.1:${port}/releases/latest" run "${identity}" --check
expect "a plain HTTP latest page is rejected" 70 "latest release page must use HTTPS"

# PAM_RELEASE_API_TOKEN goes to the configured API as a bearer token, never to
# the output. GITHUB_TOKEN and GH_TOKEN go only to https://api.github.com
# (c/cli/tests/self-update-token-test.php), so this server, a stand-in for a
# mirror, never sees them; without a token no Authorization header is sent.
: > "${work}/port.authorization"
run "${identity}" --check
token_env="GITHUB_TOKEN=pam-test-token-470 GH_TOKEN=pam-gh-token-470" run "${identity}" --check
github_output=${out}
token_env="PAM_RELEASE_API_TOKEN=pam-mirror-token-470 GITHUB_TOKEN=pam-test-token-470" run "${identity}" --check
if test "$(cat "${work}/port.authorization")" = "/latest.json -
/latest.json -
/latest.json Bearer pam-mirror-token-470"; then
    pass "only PAM_RELEASE_API_TOKEN reaches an API that is not api.github.com"
else
    fail "only PAM_RELEASE_API_TOKEN reaches an API that is not api.github.com"
    sed 's/^/    /' "${work}/port.authorization"
fi
case "${github_output}${out}" in
    *pam-test-token-470*|*pam-gh-token-470*|*pam-mirror-token-470*) fail "the token stays out of the output" ;;
    *) pass "the token stays out of the output" ;;
esac
token_env="PAM_RELEASE_API_TOKEN=bad$(printf '\001')token" run "${identity}" --check
expect "a token with control characters is refused" 70 "PAM_RELEASE_API_TOKEN is not a valid token"
if ls "${TMPDIR:-/tmp}"/pam-release-lookup-* >/dev/null 2>&1; then
    fail "the private header files are removed"
else
    pass "the private header files are removed"
fi

# A boot unit written by PAM 2.2.30 or earlier names the release that wrote
# it; the update says how to move it to the installer's link.
mkdir -p "${work}/home/.config/systemd/user"
printf '[Service]\nExecStart=%s __pamd\n' "${work}/install/v0.0.1-${target}/bin/pam-run" \
    > "${work}/home/.config/systemd/user/pamd.service"
run "${identity}"
expect "install the discovered release" 0 "PAM update complete: ${work}/bin/pam runs ${version}."
expect "a build tree that no pam link runs says it stays behind" 0 "so that copy stays on v${current}."
expect "the update names a boot unit pinned to an earlier release" 0 "pam startup --install"
rm -f "${work}/home/.config/systemd/user/pamd.service"
if test "$(readlink "${work}/bin/pam")" = "${work}/install/${version}-${target}/bin/pam-run" &&
    test "$("${work}/bin/pam" --version)" = "pam 9.9.9"; then
    pass "the release is activated in the temporary install root"
else
    fail "the release is activated in the temporary install root"
fi
run "${identity}" "${version}"
expect "reinstalling the same release reuses it" 0 "PAM installed at ${work}/install/${version}-${target}"

# A replaced archive with a self-consistent checksum no longer matches the
# signed authorization.
printf 'tampered\n' > "${work}/stage/${root}/tampered"
tar -C "${work}/stage" -czf "${work}/mirror/${version}/${archive}" "${root}"
(cd "${work}/mirror/${version}" && sha256sum "${archive}" > "${archive}.sha256")
run "${identity}" "${version}"
expect "an archive that differs from the signed manifest is refused" 70 \
    "release checksum does not match the signed update authorization"

# --- installations under a prefix (#790) ------------------------------------
# A release installed by install.sh with PAM_INSTALL_DIR and PAM_BIN_DIR,
# updated later from a shell that no longer exports them: the update goes to
# the running release's directories and moves the link on PATH.
# installed INSTALL_DIR BIN_DIR: a fake running release
# INSTALL_DIR/v<current>-<target> linked from BIN_DIR/pam; sets installed_root.
installed() {
    installed_root="$1/v${current}-${target}"
    mkdir -p "${installed_root}/bin" "$2"
    printf '#!/bin/sh\nprintf '"'"'pam %s\\n'"'"'\n' "${current}" > "${installed_root}/bin/pam-run"
    chmod 755 "${installed_root}/bin/pam-run"
    ln -sfn "${installed_root}/bin/pam-run" "$2/pam"
}
# run_installed HOME BIN_DIR IDENTITY [NAME=value...] -- [ARGS...]: self-update
# run by installed()'s release, with BIN_DIR on PATH and only NAME exported.
run_installed() {
    installed_home=$1
    installed_bin=$2
    pinned=$3
    shift 3
    variables=
    while test "$1" != --; do
        variables="${variables} $1"
        shift
    done
    shift
    code=0
    # shellcheck disable=SC2086 # NAME=value words, without spaces
    out=$(env -u XDG_DATA_HOME -u XDG_BIN_HOME -u PAM_INSTALL_DIR -u PAM_BIN_DIR \
        HOME="${installed_home}" \
        PATH="${installed_bin}:${PATH}" \
        PAM_TEST_INSTALL_ROOT="${installed_root}" \
        PAM_MANAGER_STATE_DIR="${work}/manager" \
        PAM_MANAGER_RUNTIME_DIR="${work}/manager-run" \
        CURL_CA_BUNDLE="${work}/server.pem" \
        PAM_RELEASE_API_URL="https://127.0.0.1:${port}/latest.json" \
        PAM_RELEASE_BASE_URL="https://127.0.0.1:${port}" \
        NO_COLOR=1 PAM_COLOR=never ${variables} \
        "${runtime}" "${here}/self-update-harness.php" "${pinned}" "$@" 2>&1) || code=$?
}
# activated LINK INSTALL_DIR: LINK runs the update installed in INSTALL_DIR.
activated() {
    test "$(readlink "$1")" = "$2/${version}-${target}/bin/pam-run" && test "$("$1" --version)" = "pam 9.9.9"
}
check() { # NAME COMMAND...
    name=$1
    shift
    if "$@"; then pass "${name}"; else fail "${name}"; fi
}

# The archive was replaced above; serve the signed one again.
cp "${evidence}/files/candidate.tar.gz" "${work}/mirror/${version}/${archive}"
(cd "${work}/mirror/${version}" && sha256sum "${archive}" > "${archive}.sha256")

opt=${work}/opt
installed "${opt}/install" "${opt}/bin"
run_installed "${work}/home-opt" "${opt}/bin" "${identity}" --
expect "a prefix installation updates in place" 0 "PAM update complete. The next command uses the new release."
check "the prefix link runs the update from the prefix" activated "${opt}/bin/pam" "${opt}/install"
check "nothing is installed under ~/.local" test ! -e "${work}/home-opt/.local"
check "the previous release stays for rollback" test -x "${installed_root}/bin/pam-run"

# install.sh's defaults: the same, without PATH help.
local_home=${work}/home-local
installed "${local_home}/.local/share/pam" "${local_home}/.local/bin"
run_installed "${local_home}" "${work}/no-such-bin" "${identity}" --
expect "a default installation updates in place" 0 "PAM update complete. The next command uses the new release."
check "the HOME/.local/bin link runs the update from HOME/.local/share/pam" \
    activated "${local_home}/.local/bin/pam" "${local_home}/.local/share/pam"

# An exported variable wins over the running installation's.
installed "${work}/wins/install" "${work}/wins/bin"
run_installed "${work}/home-wins" "${work}/wins/bin" "${identity}" PAM_INSTALL_DIR="${work}/wins/elsewhere" --
expect "an exported PAM_INSTALL_DIR wins, the link still moves" 0 \
    "PAM update complete. The next command uses the new release."
check "the update is in the exported PAM_INSTALL_DIR" activated "${work}/wins/bin/pam" "${work}/wins/elsewhere"
installed "${work}/both/install" "${work}/both/bin"
run_installed "${work}/home-both" "${work}/both/bin" "${identity}" \
    PAM_INSTALL_DIR="${work}/both/exported" PAM_BIN_DIR="${work}/both/exported-bin" --
expect "an exported PAM_BIN_DIR elsewhere is not reported as complete" 70 \
    "${work}/both/bin/pam, the pam that ran this update, still runs v${current}"
expect "it says how to update that link in place" 70 "Fix: unset PAM_BIN_DIR and PAM_INSTALL_DIR to update ${work}/both/bin/pam in place"
check "the exported variables received the update" \
    activated "${work}/both/exported-bin/pam" "${work}/both/exported"
check "the running installation's link is left alone" \
    test "$(readlink "${work}/both/bin/pam")" = "${installed_root}/bin/pam-run"

# An installation the user cannot write stops before downloading anything.
if test "$(id -u)" -ne 0; then
    installed "${work}/locked/install" "${work}/locked/bin"
    chmod 555 "${work}/locked/install"
    run_installed "${work}/home-locked" "${work}/locked/bin" "${identity}" --
    chmod 755 "${work}/locked/install"
    expect "an unwritable installation fails clearly" 70 \
        "cannot update PAM in place: ${work}/locked/install (PAM_INSTALL_DIR of the running installation) is not writable"
    expect "it names the user that can update" 70 "Fix: run \`pam self-update\` as the user that installed PAM"
    check "nothing is installed instead" test ! -e "${work}/home-locked/.local"
    if printf '%s\n' "${out}" | grep -Fq 'update complete'; then
        fail "the unwritable installation does not claim completion"
    else
        pass "the unwritable installation does not claim completion"
    fi
fi

code=0
out=$(PAM_RELEASE_BASE_URL="http://127.0.0.1:${port}" NO_COLOR=1 \
    "${runtime}" "${here}/self-update-harness.php" "${identity}" --check "${version}" 2>&1) || code=$?
expect "plain HTTP release bases are rejected" 70 "release base must use HTTPS"

if test "$(readlink "${HOME}/.local/bin/pam" 2>/dev/null || :)" = "${real_link}"; then
    pass "the real installation is untouched"
else
    fail "the real installation is untouched"
fi
if ls "${TMPDIR:-/tmp}"/pam-self-update-*.sh >/dev/null 2>&1; then
    fail "temporary installers are removed"
else
    pass "temporary installers are removed"
fi

echo
if test "${failures}" -ne 0; then
    echo "${failures} self-update scenario(s) failed"
    exit 1
fi
echo "all self-update scenarios passed"
