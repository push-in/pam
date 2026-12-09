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
    out=$(env -u XDG_DATA_HOME -u XDG_BIN_HOME \
        HOME="${work}/home" \
        PAM_INSTALL_DIR="${work}/install" \
        PAM_BIN_DIR="${work}/bin" \
        PAM_MANAGER_STATE_DIR="${work}/manager" \
        PAM_MANAGER_RUNTIME_DIR="${work}/manager-run" \
        CURL_CA_BUNDLE="${work}/server.pem" \
        PAM_RELEASE_API_URL="https://127.0.0.1:${port}/latest.json" \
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

current=$("${runtime}" --version | sed -n 's/^pam //p')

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

# A boot unit written by PAM 2.2.30 or earlier names the release that wrote
# it; the update says how to move it to the installer's link.
mkdir -p "${work}/home/.config/systemd/user"
printf '[Service]\nExecStart=%s __pamd\n' "${work}/install/v0.0.1-${target}/bin/pam-run" \
    > "${work}/home/.config/systemd/user/pamd.service"
run "${identity}"
expect "install the discovered release" 0 "PAM update complete. The next command uses the new release."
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
