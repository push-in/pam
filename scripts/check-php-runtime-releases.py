#!/usr/bin/env python3
"""Compares the PHP releases of runtime/catalog.json with php.net.

For every channel of the catalog (8.4, 8.5, ...) the latest release on php.net
(https://www.php.net/releases/index.php?json&version=<channel>) is compared
with the catalog's phpVersion. A newer patch release is reported with its date
and the SHA-256 of its .tar.xz, which a new catalog entry needs.

Exit status: 0 when every channel is current, 1 when a channel is behind
php.net, 2 when the check itself could not run. With --markdown the report is
an issue body; --releases-dir reads <channel>.json files instead of php.net,
for tests and for dispatching the check against a test catalog offline.
"""

import argparse
import json
import re
import sys
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
RELEASES_URL = "https://www.php.net/releases/index.php?json&version={channel}"
MAX_RESPONSE_BYTES = 1 << 20
VERSION = re.compile(r"^(\d+)\.(\d+)\.(\d+)$")


class CheckError(Exception):
    pass


def parse_version(value: object) -> tuple[int, int, int]:
    match = VERSION.match(value) if isinstance(value, str) else None
    if match is None:
        raise CheckError(f"not a PHP release version: {value!r}")
    major, minor, patch = (int(part) for part in match.groups())
    return major, minor, patch


def latest_release(channel: str, releases_dir: Path | None) -> dict:
    if releases_dir is not None:
        path = releases_dir / f"{channel}.json"
        try:
            text = path.read_text(encoding="utf-8")
        except OSError as error:
            raise CheckError(f"cannot read {path}: {error}") from error
    else:
        url = RELEASES_URL.format(channel=channel)
        request = urllib.request.Request(url, headers={"User-Agent": "pam-runtime-release-check"})
        try:
            with urllib.request.urlopen(request, timeout=30) as response:  # noqa: S310 (fixed https URL)
                body = response.read(MAX_RESPONSE_BYTES + 1)
        except OSError as error:
            raise CheckError(f"cannot fetch {url}: {error}") from error
        if len(body) > MAX_RESPONSE_BYTES:
            raise CheckError(f"{url} answered more than {MAX_RESPONSE_BYTES} bytes")
        text = body.decode("utf-8", errors="replace")
    try:
        release = json.loads(text)
    except json.JSONDecodeError as error:
        raise CheckError(f"php.net release data for {channel} is not JSON: {error}") from error
    if not isinstance(release, dict):
        raise CheckError(f"php.net release data for {channel} is not an object")
    return release


def tarball_sha256(release: dict) -> str:
    for source in release.get("source", []):
        if isinstance(source, dict) and str(source.get("filename", "")).endswith(".tar.xz"):
            digest = str(source.get("sha256", ""))
            if re.fullmatch(r"[0-9a-f]{64}", digest):
                return digest
    return "(not listed)"


def check(catalog_path: Path, releases_dir: Path | None) -> list[dict]:
    try:
        catalog = json.loads(catalog_path.read_text(encoding="utf-8"))
        channels = catalog["channels"]
        releases = catalog["releases"]
    except (OSError, json.JSONDecodeError, KeyError, TypeError) as error:
        raise CheckError(f"{catalog_path} is not a runtime catalog: {error}") from error
    if not isinstance(channels, dict) or not channels:
        raise CheckError(f"{catalog_path} has no channels")
    results = []
    for channel, runtime_id in sorted(channels.items()):
        release = releases.get(runtime_id) if isinstance(releases, dict) else None
        if not isinstance(release, dict):
            raise CheckError(f"channel {channel} points to {runtime_id!r}, which is not a catalog release")
        current = release.get("phpVersion")
        upstream = latest_release(channel, releases_dir)
        latest = upstream.get("version")
        if parse_version(latest)[:2] != parse_version(current)[:2]:
            raise CheckError(f"php.net answered {latest} for the {channel} channel")
        results.append({
            "channel": channel,
            "runtime_id": runtime_id,
            "current": current,
            "latest": latest,
            "date": str(upstream.get("date", "")),
            "sha256": tarball_sha256(upstream),
            "behind": parse_version(latest) > parse_version(current),
        })
    return results


def report(results: list[dict], markdown: bool) -> str:
    behind = [result for result in results if result["behind"]]
    if not markdown:
        lines = []
        for result in results:
            state = f"behind: php.net has {result['latest']} ({result['date']})" if result["behind"] else "current"
            lines.append(f"{result['channel']}: {result['runtime_id']} ({result['current']}) {state}")
        return "\n".join(lines) + "\n"
    if not behind:
        return "Every channel of `runtime/catalog.json` has the latest PHP release.\n"
    lines = [
        "php.net has PHP releases newer than the mobile runtime catalog (`runtime/catalog.json`).",
        "",
        "| Channel | Catalog | php.net | Released | `.tar.xz` SHA-256 |",
        "| --- | --- | --- | --- | --- |",
    ]
    for result in behind:
        lines.append(
            f"| {result['channel']} | `{result['runtime_id']}` ({result['current']}) | {result['latest']} "
            f"| {result['date']} | `{result['sha256']}` |"
        )
    lines += [
        "",
        "Add the new releases to the catalog as new `-r1` runtimes, rebuild the Android and iOS",
        "runtimes, and list the fixed CVEs that affect the embedded modules (php.net ChangeLog).",
    ]
    return "\n".join(lines) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--catalog", type=Path, default=ROOT / "runtime/catalog.json")
    parser.add_argument("--releases-dir", type=Path, help="read <channel>.json from this directory instead of php.net")
    parser.add_argument("--markdown", action="store_true", help="print the report as an issue body")
    arguments = parser.parse_args()
    try:
        results = check(arguments.catalog, arguments.releases_dir)
    except CheckError as error:
        print(f"PHP runtime release check failed: {error}", file=sys.stderr)
        return 2
    sys.stdout.write(report(results, arguments.markdown))
    return 1 if any(result["behind"] for result in results) else 0


if __name__ == "__main__":
    sys.exit(main())
