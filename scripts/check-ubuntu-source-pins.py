#!/usr/bin/env python3
"""Checks the Ubuntu source package pins of the static build against apt.

The x86_64 engine builds some libraries from an Ubuntu source package at a
pinned revision (orig tarball plus Ubuntu's debian/ directory, its security
patches included): curl and libssh2 in c/tools/build-curl-ldap.sh, libxslt
in c/tools/build-static-php.sh, and macOS's nghttp2 in
c/tools/build-darwin-deps.sh (the Linux builds link jammy's libnghttp2, the
same source package). Ubuntu ships a security fix as a new revision
in <series>-security and <series>-updates, and the build only picks it up
when someone raises the pin. This check compares every pin with the newest
version of its source package in the Ubuntu archive, so a release cannot go
out with a revision Ubuntu has already replaced.

By default it reads the indexes `apt-get update` fetched, through apt's own
tools (`apt-get indextargets`, `apt-helper cat-file`), which also read the
compressed indexes the Ubuntu container image keeps. Only the Ubuntu archive
counts (Origin: Ubuntu; suites <series>, <series>-updates, <series>-security),
so a third-party repository never satisfies nor fails a pin. A pin from
another series than the container's (libssh2 comes from resolute, Ubuntu
26.04) has no apt index there: its Sources indexes come from the archive
itself, like apt fetches them: each suite's InRelease, verified with gpgv
against the Ubuntu archive keyring, then the Sources.xz it lists, checked
against the SHA-256 it signs. --index SUITE=FILE reads an uncompressed
Packages or Sources file instead, for tests, and never the network.

Exit status: 0 when every pin is the newest published version, 1 when a pin
is behind (or names a version the archive does not publish), 2 when the
check itself could not run (no index for <series>-security or
<series>-updates, a source package missing from the indexes, a pin missing
from its script), so a failure never reads as an outdated pin. --warn-only
reports a pin that is behind and exits 0 (pull requests); in GitHub Actions
the findings are also annotations on the pin's line.
"""

from __future__ import annotations

import argparse
import functools
import hashlib
import lzma
import os
import re
import subprocess
import sys
import tempfile
import urllib.request
from dataclasses import dataclass
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
APT_HELPER = "/usr/lib/apt/apt-helper"
ARCHIVE = "http://archive.ubuntu.com/ubuntu"
ARCHIVE_KEYRING = "/usr/share/keyrings/ubuntu-archive-keyring.gpg"
VERSION_TEXT = re.compile(r"[0-9][0-9A-Za-z.+~:-]*")
SOURCE_FIELD = re.compile(r"(?P<name>[a-z0-9][a-z0-9.+-]*)(?:\s+\((?P<version>[^)\s]+)\))?")


@dataclass(frozen=True)
class Pin:
    source: str
    series: str
    script: str
    upstream_var: str
    revision_var: str
    orig_hash_var: str
    debian_hash_var: str
    component: str = "main"


PINS = (
    Pin("curl", "jammy", "c/tools/build-curl-ldap.sh",
        "CURL_VERSION", "CURL_UBUNTU", "CURL_SHA256", "CURL_DEBIAN_SHA256"),
    Pin("libssh2", "resolute", "c/tools/build-curl-ldap.sh",
        "LIBSSH2_VERSION", "LIBSSH2_UBUNTU", "LIBSSH2_SHA256", "LIBSSH2_DEBIAN_SHA256"),
    Pin("libxslt", "jammy", "c/tools/build-static-php.sh",
        "XSLT_VERSION", "XSLT_UBUNTU", "XSLT_SHA256", "XSLT_DEBIAN_SHA256"),
    Pin("nghttp2", "jammy", "c/tools/build-darwin-deps.sh",
        "NGHTTP2_VERSION", "NGHTTP2_UBUNTU", "NGHTTP2_SHA256", "NGHTTP2_DEBIAN_SHA256"),
)


class CheckError(Exception):
    pass


# Debian version ordering (deb-version(7)), as `dpkg --compare-versions`.
def _order(text: str, index: int) -> int:
    if index >= len(text):
        return 0
    char = text[index]
    if char.isdigit():
        return 0
    if char.isalpha():
        return ord(char)
    if char == "~":
        return -1
    return ord(char) + 256


def _compare_part(left: str, right: str) -> int:
    i = j = 0
    while i < len(left) or j < len(right):
        while (i < len(left) and not left[i].isdigit()) or (j < len(right) and not right[j].isdigit()):
            difference = _order(left, i) - _order(right, j)
            if difference:
                return difference
            i += 1
            j += 1
        start = i
        while i < len(left) and left[i].isdigit():
            i += 1
        left_number = int(left[start:i] or "0")
        start = j
        while j < len(right) and right[j].isdigit():
            j += 1
        right_number = int(right[start:j] or "0")
        if left_number != right_number:
            return left_number - right_number
    return 0


def _split_version(version: str) -> tuple[int, str, str]:
    epoch = 0
    if ":" in version:
        epoch_text, version = version.split(":", 1)
        epoch = int(epoch_text)
    upstream, _, revision = version.rpartition("-")
    if not upstream:
        return epoch, revision, ""
    return epoch, upstream, revision


def compare_versions(left: str, right: str) -> int:
    """Negative, zero or positive as left is older, equal or newer than right."""
    left_epoch, left_upstream, left_revision = _split_version(left)
    right_epoch, right_upstream, right_revision = _split_version(right)
    if left_epoch != right_epoch:
        return left_epoch - right_epoch
    return _compare_part(left_upstream, right_upstream) or _compare_part(left_revision, right_revision)


def stanzas(text: str):
    """The fields of each paragraph of a Packages or Sources index."""
    fields: dict[str, str] = {}
    key = None
    for line in text.splitlines():
        if not line.strip():
            if fields:
                yield fields
            fields, key = {}, None
        elif line[0] in " \t":
            if key is not None:
                fields[key] += "\n" + line.strip()
        elif ":" in line:
            key, value = line.split(":", 1)
            fields[key] = value.strip()
    if fields:
        yield fields


def source_versions(text: str) -> dict[str, set[str]]:
    """Source package name -> versions an index publishes.

    A Sources paragraph names the source package in Package; a Packages
    paragraph names it in Source, with its version in parentheses when the
    binary's own version differs, or not at all when both names match.
    """
    versions: dict[str, set[str]] = {}
    for fields in stanzas(text):
        name, version = fields.get("Package"), fields.get("Version")
        if "Binary" not in fields and "Source" in fields:
            match = SOURCE_FIELD.fullmatch(fields["Source"])
            if match is None:
                continue
            name = match.group("name")
            version = match.group("version") or version
        if name and version and VERSION_TEXT.fullmatch(version):
            versions.setdefault(name, set()).add(version)
    return versions


def apt_indexes() -> list[tuple[str, str]]:
    """(suite, text) of every Ubuntu Packages and Sources index apt has."""
    try:
        listing = subprocess.run(
            ["apt-get", "indextargets", "--format", "$(IDENTIFIER)\t$(ORIGIN)\t$(SUITE)\t$(FILENAME)"],
            capture_output=True, text=True, check=True, timeout=120,
        ).stdout
    except (OSError, subprocess.SubprocessError) as error:
        raise CheckError(f"cannot list apt's indexes: {error}") from error
    indexes = []
    for line in listing.splitlines():
        parts = line.split("\t")
        if len(parts) != 4:
            continue
        identifier, origin, suite, filename = parts
        if identifier not in ("Packages", "Sources") or origin != "Ubuntu":
            continue
        try:
            text = subprocess.run(
                [APT_HELPER, "cat-file", filename],
                capture_output=True, text=True, check=True, timeout=120,
            ).stdout
        except (OSError, subprocess.SubprocessError) as error:
            raise CheckError(f"cannot read {filename}: {error}") from error
        indexes.append((suite, text))
    return indexes


def file_indexes(specs: list[str]) -> list[tuple[str, str]]:
    indexes = []
    for spec in specs:
        suite, separator, filename = spec.partition("=")
        if not separator or not suite or not filename:
            raise CheckError(f"--index takes SUITE=FILE, not {spec!r}")
        try:
            indexes.append((suite, Path(filename).read_text(encoding="utf-8")))
        except (OSError, UnicodeDecodeError) as error:
            raise CheckError(f"cannot read {filename}: {error}") from error
    return indexes


def download(url: str) -> bytes:
    try:
        with urllib.request.urlopen(url, timeout=120) as response:
            return response.read()
    except (OSError, ValueError) as error:
        raise CheckError(f"cannot download {url}: {error}") from error


def verify_inrelease(signed: bytes, keyring: str = ARCHIVE_KEYRING) -> str:
    """The text an InRelease file signs, once gpgv accepts its signature.

    Only gpgv's output is parsed: text outside the signed part never counts.
    """
    with tempfile.TemporaryDirectory(prefix="pam-ubuntu-pins-") as directory:
        inrelease = Path(directory) / "InRelease"
        inrelease.write_bytes(signed)
        try:
            result = subprocess.run(
                ["gpgv", "--keyring", keyring, "--output", "-", str(inrelease)],
                capture_output=True, check=False, timeout=120,
            )
        except (OSError, subprocess.SubprocessError) as error:
            raise CheckError(f"cannot run gpgv: {error}") from error
    if result.returncode != 0:
        detail = result.stderr.decode("utf-8", "replace").strip().splitlines()
        raise CheckError(f"bad signature: {detail[-1] if detail else f'gpgv exit {result.returncode}'}")
    return result.stdout.decode("utf-8")


def archive_indexes(series: str, components: list[str], fetch=download, verify=verify_inrelease) -> list[tuple[str, str]]:
    """(suite, text) of the Sources indexes of a series, from the archive."""
    indexes = []
    for suite in (series, f"{series}-updates", f"{series}-security"):
        url = f"{ARCHIVE}/dists/{suite}/InRelease"
        try:
            release = next(stanzas(verify(fetch(url))), {})
        except CheckError as error:
            raise CheckError(f"{url}: {error}") from error
        if release.get("Suite") != suite:
            raise CheckError(f"{url} signs suite {release.get('Suite')!r}, not {suite}")
        hashes = {
            fields[2]: (fields[0], fields[1])
            for fields in (line.split() for line in release.get("SHA256", "").splitlines())
            if len(fields) == 3
        }
        for component in components:
            name = f"{component}/source/Sources.xz"
            if name not in hashes:
                raise CheckError(f"{url} lists no {name}")
            sha256, size = hashes[name]
            data = fetch(f"{ARCHIVE}/dists/{suite}/{name}")
            if str(len(data)) != size or hashlib.sha256(data).hexdigest() != sha256:
                raise CheckError(f"{ARCHIVE}/dists/{suite}/{name} does not match the SHA-256 its InRelease signs")
            try:
                indexes.append((suite, lzma.decompress(data).decode("utf-8")))
            except (lzma.LZMAError, UnicodeDecodeError) as error:
                raise CheckError(f"cannot read {ARCHIVE}/dists/{suite}/{name}: {error}") from error
    return indexes


def with_archive_indexes(indexes: list[tuple[str, str]], fetch=download, verify=verify_inrelease) -> list[tuple[str, str]]:
    """apt's indexes, plus the archive's for each pinned series apt lacks."""
    suites = {suite for suite, _ in indexes}
    missing: dict[str, list[str]] = {}
    for pin in PINS:
        if f"{pin.series}-security" not in suites and pin.component not in missing.setdefault(pin.series, []):
            missing[pin.series].append(pin.component)
    for series, components in missing.items():
        print(f"{series}: Sources indexes from {ARCHIVE} (InRelease checked with gpgv), not in apt's lists")
        indexes = indexes + archive_indexes(series, components, fetch, verify)
    return indexes


def read_pin(root: Path, script: str, variable: str) -> tuple[str, int]:
    """The value of `VARIABLE=value` in a build script, with its line number."""
    path = root / script
    try:
        lines = path.read_text(encoding="utf-8").splitlines()
    except OSError as error:
        raise CheckError(f"cannot read {script}: {error}") from error
    found = [
        (match.group(1), number)
        for number, line in enumerate(lines, start=1)
        if (match := re.fullmatch(rf"{re.escape(variable)}=([0-9A-Za-z.+~]+)", line))
    ]
    if len(found) != 1:
        raise CheckError(f"{script} must set {variable}= once, found {len(found)}")
    return found[0]


@dataclass
class Finding:
    pin: Pin
    line: int
    pinned: str
    newest: str
    suites: list[str]

    @property
    def current(self) -> bool:
        return compare_versions(self.pinned, self.newest) == 0

    def message(self) -> str:
        pin = self.pin
        where = ", ".join(self.suites)
        if self.current:
            return f"{pin.source} {self.pinned} ({pin.revision_var}, {pin.script}): current ({where})"
        if compare_versions(self.pinned, self.newest) > 0:
            return (
                f"{pin.source} {self.pinned} ({pin.revision_var}, {pin.script}): not published in "
                f"{pin.series}, {pin.series}-updates or {pin.series}-security; the newest is "
                f"{self.newest} ({where})"
            )
        upstream, _, revision = self.newest.rpartition("-")
        pinned_upstream = self.pinned.rpartition("-")[0]
        tarball = f"{pin.source}_{upstream}-{revision}.debian.tar.xz"
        change = f"set {pin.revision_var}={revision}"
        hashes = f"{pin.debian_hash_var} to the SHA-256 of {tarball}"
        if upstream != pinned_upstream:
            change = f"set {pin.upstream_var}={upstream} and {pin.revision_var}={revision}"
            hashes = f"{pin.orig_hash_var} and {hashes} and of {pin.source}_{upstream}.orig.tar.*"
        return (
            f"{pin.source} {self.pinned} ({pin.revision_var}, {pin.script}) is behind {self.newest} "
            f"({where}): {change} in {pin.script} and {hashes} (listed in that pocket's Sources index)"
        )


def check(root: Path, indexes: list[tuple[str, str]]) -> list[Finding]:
    findings = []
    for pin in PINS:
        suites = (pin.series, f"{pin.series}-updates", f"{pin.series}-security")
        for required in suites[1:]:
            if not any(suite == required for suite, _ in indexes):
                raise CheckError(f"no index for {required}; run apt-get update with the Ubuntu archive")
        published: dict[str, set[str]] = {}
        for suite, text in indexes:
            if suite in suites:
                for version in source_versions(text).get(pin.source, ()):
                    published.setdefault(version, set()).add(suite)
        if not published:
            raise CheckError(f"no {pin.source} source package in the {pin.series} indexes")
        upstream, line = read_pin(root, pin.script, pin.upstream_var)
        revision, line = read_pin(root, pin.script, pin.revision_var)
        newest = max(published, key=functools.cmp_to_key(compare_versions))
        where = sorted(published[newest], key=suites.index)
        findings.append(Finding(pin, line, f"{upstream}-{revision}", newest, where))
    return findings


def annotate(level: str, finding: Finding) -> None:
    message = finding.message().replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")
    print(f"::{level} file={finding.pin.script},line={finding.line},title=Ubuntu source pin::{message}")


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--root", type=Path, default=ROOT, help="repository whose build scripts carry the pins")
    parser.add_argument(
        "--index", action="append", default=[], metavar="SUITE=FILE",
        help="read this uncompressed Packages or Sources index instead of apt's (repeatable)",
    )
    parser.add_argument("--warn-only", action="store_true", help="report a pin that is behind, exit 0")
    arguments = parser.parse_args()
    try:
        indexes = file_indexes(arguments.index) if arguments.index else with_archive_indexes(apt_indexes())
        findings = check(arguments.root, indexes)
    except CheckError as error:
        print(f"Ubuntu source pin check failed: {error}", file=sys.stderr)
        return 2
    except Exception as error:  # noqa: BLE001 (exit 1 is reserved for "behind")
        print(f"Ubuntu source pin check failed: {type(error).__name__}: {error}", file=sys.stderr)
        return 2
    github = os.environ.get("GITHUB_ACTIONS") == "true"
    stale = [finding for finding in findings if not finding.current]
    for finding in findings:
        print(finding.message())
    if github:
        for finding in stale:
            annotate("warning" if arguments.warn_only else "error", finding)
    if stale and not arguments.warn_only:
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
