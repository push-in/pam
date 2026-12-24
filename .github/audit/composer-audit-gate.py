#!/usr/bin/env python3
"""Runs `composer audit` for one directory and decides whether a finding
blocks the job (docs/security-checklist.md, "Auditoria de dependências").

A finding (an advisory, or an abandoned package the audit fails on) blocks,
except in a pull request for one of the CI-only fixtures in WARN_FIXTURES that
the pull request leaves alone: there it is a warning in the job summary. No
published package installs those locks, and a new advisory in one of them
used to stop every pull request of the repository until someone bumped it.
Push to main, the schedule and a manual run still fail on it, so the bump has
an owner. A broken audit (network after the retries, an invalid lock, output
that is not Composer's JSON) always fails.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import subprocess
import sys
import time
from dataclasses import dataclass, field
from pathlib import Path

# Fixed list, never a glob: a lock that is not here (a new fixture, a package)
# blocks. Only fixtures that run in CI against the repository's own tests.
WARN_FIXTURES = (
    "compat/composer-smoke",
    "compat/laravel-smoke",
    "compat/symfony-smoke",
)

# A pull request that changes the audit itself (this script, the workflows
# that run it) does not get the warning mode.
GATE_PATHS = (".github/",)

ATTEMPTS = 3
RETRY_DELAY_SECONDS = 5

_ADVISORY_ID = re.compile(r"^[A-Za-z0-9][A-Za-z0-9_.:-]{0,79}$")
_PACKAGE = re.compile(r"^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$")


class AuditError(Exception):
    """The audit did not produce a result (as opposed to reporting findings)."""


@dataclass
class AuditResult:
    findings: bool
    advisories: list[dict] = field(default_factory=list)
    abandoned: dict[str, str | None] = field(default_factory=dict)


def normalize_dir(path: str) -> str:
    normalized = path.strip()
    while normalized.startswith("./"):
        normalized = normalized[2:]
    return normalized.rstrip("/")


def touches_gate(working_dir: str, changed_files: list[str]) -> bool:
    prefix = working_dir + "/"
    for changed in changed_files:
        name = normalize_dir(changed)
        if name.startswith(prefix) or name == working_dir:
            return True
        if any(name == gate.rstrip("/") or name.startswith(gate) for gate in GATE_PATHS):
            return True
    return False


def warn_only(working_dir: str, event: str, changed_files: list[str] | None) -> bool:
    """Whether a finding in working_dir is a warning rather than a failure.

    changed_files is None when the pull request's changes are unknown: then it
    blocks.
    """
    if event != "pull_request" or changed_files is None:
        return False
    if working_dir not in WARN_FIXTURES:
        return False
    return not touches_gate(working_dir, changed_files)


# Exit codes of `composer audit`. Composer 2.11 exits 1 for any failing
# finding; up to 2.10 the exit code is a bitmask, 1 for advisories and 2 for
# abandoned packages the audit fails on (3 is both). Both are accepted, each
# bit only with the finding it stands for in the report.
EXIT_FINDINGS = 1
EXIT_ABANDONED = 2


def parse_audit(returncode: int, stdout: str, abandoned_fails: bool) -> AuditResult:
    """Reads `composer audit --format=json`. Raises AuditError unless it is a
    complete result whose exit code matches what it reports."""
    if returncode not in (0, EXIT_FINDINGS, EXIT_ABANDONED, EXIT_FINDINGS | EXIT_ABANDONED):
        raise AuditError(f"composer audit exited with {returncode}")
    try:
        report = json.loads(stdout)
    except ValueError as error:
        raise AuditError(f"composer audit did not print JSON ({error})") from None
    if not isinstance(report, dict) or "advisories" not in report:
        raise AuditError("composer audit printed JSON without an advisories list")
    if report.get("unreachable-repositories"):
        raise AuditError("unreachable repositories: " + ", ".join(map(str, report["unreachable-repositories"])))

    raw_advisories = report["advisories"]
    if isinstance(raw_advisories, dict):
        groups = list(raw_advisories.values())
    elif isinstance(raw_advisories, list) and not raw_advisories:
        groups = []
    else:
        raise AuditError("composer audit printed an unexpected advisories value")
    advisories: list[dict] = []
    for group in groups:
        # PHP encodes a list with gaps in its keys (ignored advisories
        # removed) as an object.
        if isinstance(group, dict):
            group = list(group.values())
        if not isinstance(group, list):
            raise AuditError("composer audit printed an unexpected advisory group")
        for entry in group:
            if not isinstance(entry, dict):
                raise AuditError("composer audit printed an unexpected advisory")
            advisories.append(entry)

    abandoned = report.get("abandoned") or {}
    if not isinstance(abandoned, dict):
        raise AuditError("composer audit printed an unexpected abandoned value")
    failing_abandoned = abandoned_fails and bool(abandoned)
    explained = bool(advisories) or failing_abandoned or bool(report.get("filter")) or bool(report.get("cooldown"))
    if returncode & EXIT_FINDINGS and not explained:
        raise AuditError("composer audit failed without reporting a finding")
    if returncode & EXIT_ABANDONED and not failing_abandoned:
        raise AuditError(f"composer audit exited with {returncode} without reporting a failing abandoned package")
    return AuditResult(findings=returncode != 0, advisories=advisories, abandoned=abandoned)


def _clean(value: object, limit: int = 200) -> str:
    text = " ".join(str(value).split())
    return text[:limit]


def _command_value(value: str) -> str:
    # Workflow command data: %, CR and LF are escaped so a value cannot end
    # the command and start another one.
    return value.replace("%", "%25").replace("\r", "%0D").replace("\n", "%0A")


def _command_property(value: str) -> str:
    return _command_value(value).replace(":", "%3A").replace(",", "%2C")


def _markdown(value: str) -> str:
    return re.sub(r"([\\`*_{}\[\]<>()#+!|])", r"\\\1", value)


def advisory_lines(advisories: list[dict]) -> list[tuple[str, str, str, str]]:
    """(id, package, cve, title) of each advisory; ids and names outside the
    expected shapes are replaced rather than printed."""
    lines = []
    for advisory in advisories:
        advisory_id = _clean(advisory.get("advisoryId", ""))
        package = _clean(advisory.get("packageName", ""))
        cve = _clean(advisory.get("cve") or "")
        lines.append((
            advisory_id if _ADVISORY_ID.match(advisory_id) else "(invalid id)",
            package if _PACKAGE.match(package) else "(invalid package name)",
            cve if _ADVISORY_ID.match(cve) else "",
            _clean(advisory.get("title", "")),
        ))
    return lines


def report(working_dir: str, result: AuditResult, warn: bool, out=None, summary_path: str | None = None) -> None:
    out = out or sys.stdout
    level = "warning" if warn else "error"
    title = _command_property(f"composer audit ({working_dir})")
    entries = advisory_lines(result.advisories)
    for advisory_id, package, cve, text in entries:
        detail = " ".join(part for part in (advisory_id, package, cve, text) if part)
        print(f"::{level} title={title}::{_command_value(detail)}", file=out)
    abandoned = [name for name in result.abandoned if _PACKAGE.match(str(name))]
    if result.findings and not entries:
        print(f"::{level} title={title}::{_command_value('abandoned or filtered packages: ' + ', '.join(abandoned))}", file=out)
    if not result.findings and not entries:
        print(f"{working_dir}: no security vulnerability advisories found.", file=out)
    if abandoned and not result.findings:
        print(f"{working_dir}: abandoned (reported only): {', '.join(abandoned)}", file=out)
    if not summary_path or not result.findings:
        return
    lines = [f"### composer audit: `{working_dir}`", ""]
    if warn:
        lines.append(
            "CI-only fixture, not changed by this pull request: **warning**. "
            "Push to main and the nightly run fail on it until the lock is bumped."
        )
    elif working_dir in WARN_FIXTURES:
        lines.append(
            "CI-only fixture: **fails** outside a pull request. Open (or update) a pam-team card "
            "with `tipo:security`, `area:core` and the advisory ID; the bump goes in the next release train."
        )
    else:
        lines.append("**Fails**: this lock is not a CI-only fixture.")
    lines.append("")
    if entries:
        lines += ["| Advisory | Package | CVE | Title |", "| --- | --- | --- | --- |"]
        lines += [f"| {_markdown(a)} | {_markdown(p)} | {_markdown(c)} | {_markdown(t)} |" for a, p, c, t in entries]
    if abandoned:
        lines.append("")
        lines.append("Abandoned: " + ", ".join(f"`{name}`" for name in abandoned))
    with open(summary_path, "a", encoding="utf-8") as summary:
        summary.write("\n".join(lines) + "\n\n")


def run_audit(composer: list[str], working_dir: str, locked: bool, abandoned: str | None) -> AuditResult:
    command = [*composer, "audit", f"--working-dir={working_dir}", "--format=json", "--no-interaction"]
    if locked:
        command.append("--locked")
    if abandoned:
        command.append(f"--abandoned={abandoned}")
    last_error: AuditError | None = None
    for attempt in range(1, ATTEMPTS + 1):
        completed = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, check=False)
        try:
            return parse_audit(completed.returncode, completed.stdout, abandoned_fails=abandoned in (None, "fail"))
        except AuditError as error:
            last_error = error
            sys.stderr.write(completed.stderr[-4000:])
            if attempt < ATTEMPTS:
                print(f"Composer advisory audit attempt {attempt} failed ({error}); retrying.", file=sys.stderr)
                time.sleep(RETRY_DELAY_SECONDS)
    assert last_error is not None
    raise last_error


def pull_request_changes(cwd: Path) -> list[str] | None:
    """Files a pull request's merge commit changes against its base (the
    first parent; checkout with fetch-depth: 2). None if HEAD is not such a
    merge commit."""
    parents = subprocess.run(
        ["git", "rev-list", "--parents", "-n", "1", "HEAD"],
        cwd=cwd, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True, check=False,
    )
    if parents.returncode != 0 or len(parents.stdout.split()) != 3:
        return None
    diff = subprocess.run(
        # --no-renames: a file moved out of a fixture shows both paths.
        ["git", "diff", "--name-only", "--no-renames", "-z", "HEAD^1", "HEAD"],
        cwd=cwd, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, text=True, check=False,
    )
    if diff.returncode != 0:
        return None
    return [name for name in diff.stdout.split("\0") if name]


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("--working-dir", required=True)
    parser.add_argument("--abandoned", choices=("ignore", "report", "fail"))
    parser.add_argument("--no-locked", action="store_true", help="audit the installed packages instead of the lock")
    parser.add_argument("--event", default=os.environ.get("GITHUB_EVENT_NAME", ""))
    parser.add_argument("--changed-files", help="file with one changed path per line (default: the merge commit's diff)")
    parser.add_argument("--composer", default="composer")
    args = parser.parse_args(argv)

    working_dir = normalize_dir(args.working_dir)
    changed: list[str] | None = None
    if args.event == "pull_request":
        if args.changed_files:
            changed = [line for line in Path(args.changed_files).read_text(encoding="utf-8").splitlines() if line.strip()]
        else:
            changed = pull_request_changes(Path.cwd())
            if changed is None:
                print("::notice::pull request changes unknown (no merge commit): findings fail", flush=True)
    warn = warn_only(working_dir, args.event, changed)

    try:
        result = run_audit(args.composer.split(), working_dir, locked=not args.no_locked, abandoned=args.abandoned)
    except AuditError as error:
        print(f"::error title={_command_property(f'composer audit ({working_dir})')}::{_command_value(str(error))}")
        return 1
    report(working_dir, result, warn, summary_path=os.environ.get("GITHUB_STEP_SUMMARY"))
    return 1 if result.findings and not warn else 0


if __name__ == "__main__":
    sys.exit(main())
