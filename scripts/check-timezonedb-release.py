#!/usr/bin/env python3
"""Compares the pinned timezonedb extension with its latest release tag.

The Linux builds compile the timezonedb extension (the IANA time zone database
for PHP) from https://github.com/php/pecl-datetime-timezonedb at the commit of a
release tag, pinned in .github/scripts/install-c-build-deps.sh by three lines:

    timezonedb_version=2026.6
    timezonedb_commit=<40 hex digits>
    timezonedb_sha256=<64 hex digits>

The repository tags each release as YEAR.N (2026.6). The check lists the tags
with `git ls-remote --tags` (no API token, no rate limit) and reports:
- a newer tag than the pinned version (the pin is behind: new time zone data);
- a pinned commit that is not the commit of the pinned version's tag.

Exit status: 0 when the pin is the latest tag, 1 when it is behind or its
commit does not match, 2 when the check itself could not run (the repository
unreachable, no release tag, or a script without the pin lines), so a failure
never reads as an outdated pin. With --markdown the report is an issue body;
--tags-file reads `git ls-remote --tags` output from a file, for tests.
"""

import argparse
import re
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
REPOSITORY = "https://github.com/php/pecl-datetime-timezonedb"
DEPS_SCRIPT = ROOT / ".github/scripts/install-c-build-deps.sh"
RELEASE_TAG = re.compile(r"([0-9]{4})\.([0-9]{1,3})")
COMMIT = re.compile(r"[0-9a-f]{40}")
PIN_LINE = re.compile(r"^timezonedb_(version|commit|sha256)=(\S+)$", re.MULTILINE)
TAG_LINE = re.compile(r"([0-9a-f]{40})\trefs/tags/(\S+?)(\^\{\})?")


class CheckError(Exception):
    pass


def read_pin(script: Path) -> dict[str, str]:
    try:
        text = script.read_text(encoding="utf-8")
    except OSError as error:
        raise CheckError(f"cannot read {script}: {error}") from error
    pin: dict[str, str] = {}
    for key, value in PIN_LINE.findall(text):
        if key in pin:
            raise CheckError(f"{script} sets timezonedb_{key} twice")
        pin[key] = value
    missing = sorted({"version", "commit", "sha256"} - pin.keys())
    if missing:
        raise CheckError(f"{script} has no timezonedb_{', timezonedb_'.join(missing)} line")
    if RELEASE_TAG.fullmatch(pin["version"]) is None:
        raise CheckError(f"timezonedb_version={pin['version']} is not a YEAR.N release")
    if COMMIT.fullmatch(pin["commit"]) is None:
        raise CheckError(f"timezonedb_commit={pin['commit']} is not a full commit hash")
    return pin


def list_tags(tags_file: Path | None) -> str:
    if tags_file is not None:
        try:
            return tags_file.read_text(encoding="utf-8")
        except OSError as error:
            raise CheckError(f"cannot read {tags_file}: {error}") from error
    try:
        result = subprocess.run(
            ["git", "ls-remote", "--tags", REPOSITORY],
            capture_output=True,
            text=True,
            timeout=60,
            check=False,
        )
    except (OSError, subprocess.TimeoutExpired) as error:
        raise CheckError(f"cannot list the tags of {REPOSITORY}: {error}") from error
    if result.returncode != 0:
        raise CheckError(f"git ls-remote {REPOSITORY} exited with {result.returncode}: {result.stderr.strip()}")
    return result.stdout


def release_commits(listing: str) -> dict[str, str]:
    """Maps each YEAR.N tag to its commit (the peeled ^{} line of an annotated tag)."""
    commits: dict[str, str] = {}
    peeled: dict[str, str] = {}
    for line in listing.splitlines():
        match = TAG_LINE.fullmatch(line.strip())
        if match is None or RELEASE_TAG.fullmatch(match.group(2)) is None:
            continue
        (peeled if match.group(3) else commits)[match.group(2)] = match.group(1)
    commits.update(peeled)
    if not commits:
        raise CheckError(f"{REPOSITORY} lists no YEAR.N release tag")
    return commits


def release_key(tag: str) -> tuple[int, int]:
    year, number = RELEASE_TAG.fullmatch(tag).groups()
    return int(year), int(number)


def check(script: Path, tags_file: Path | None) -> dict:
    pin = read_pin(script)
    commits = release_commits(list_tags(tags_file))
    latest = max(commits, key=release_key)
    return {
        "pinned": pin["version"],
        "commit": pin["commit"],
        "latest": latest,
        "latest_commit": commits[latest],
        "tag_commit": commits.get(pin["version"]),
        "behind": release_key(latest) > release_key(pin["version"]),
    }


def problems(result: dict) -> list[str]:
    found = []
    if result["tag_commit"] is None:
        found.append(f"timezonedb {result['pinned']} has no release tag in {REPOSITORY}")
    elif result["tag_commit"] != result["commit"]:
        found.append(
            f"timezonedb_commit={result['commit']} is not the commit of tag {result['pinned']} "
            f"({result['tag_commit']})"
        )
    if result["behind"]:
        found.append(
            f"timezonedb {result['pinned']} is behind: {REPOSITORY} has {result['latest']} "
            f"(commit {result['latest_commit']})"
        )
    return found


def report(result: dict, markdown: bool) -> str:
    found = problems(result)
    if not markdown:
        if not found:
            return f"timezonedb {result['pinned']} ({result['commit']}) is the latest release\n"
        return "".join(f"{line}\n" for line in found)
    if not found:
        return f"The pinned timezonedb {result['pinned']} is the latest release.\n"
    lines = ["The timezonedb extension pinned in `.github/scripts/install-c-build-deps.sh` needs an update.", ""]
    lines += [f"- {line}" for line in found]
    lines += [
        "",
        "Set `timezonedb_version`, `timezonedb_commit` and `timezonedb_sha256` to the latest tag: the commit",
        "is the tag's (`git ls-remote --tags` shows it on the `^{}` line), and the SHA-256 is that of",
        f"`https://codeload.github.com/php/pecl-datetime-timezonedb/tar.gz/{result['latest_commit']}`,",
        "checked by a second download.",
    ]
    return "\n".join(lines) + "\n"


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--deps-script", type=Path, default=DEPS_SCRIPT)
    parser.add_argument("--tags-file", type=Path, help="read `git ls-remote --tags` output from this file")
    parser.add_argument("--markdown", action="store_true", help="print the report as an issue body")
    arguments = parser.parse_args()
    try:
        result = check(arguments.deps_script, arguments.tags_file)
    except CheckError as error:
        print(f"timezonedb release check failed: {error}", file=sys.stderr)
        return 2
    except Exception as error:  # noqa: BLE001 (exit 1 is reserved for "needs an update")
        print(f"timezonedb release check failed: {type(error).__name__}: {error}", file=sys.stderr)
        return 2
    sys.stdout.write(report(result, arguments.markdown))
    return 1 if problems(result) else 0


if __name__ == "__main__":
    sys.exit(main())
