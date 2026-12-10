#!/usr/bin/env python3
"""`composer audit` for a dependency graph CI resolves at run time.

Usage: composer-audit-resolved.py [--working-dir DIR] [--locked]
                                  [--abandoned report|fail|ignore]

Every advisory fails the audit, as with `composer audit`, except the ones on a
package of NEWEST_OF_MAJOR: there the audit asks instead that the resolved
version be the newest stable release of its major line, and lists the
advisories it waived.

Why: since 2026-12-02 laravel/framework publishes one advisory per fix with
the fixed release of each branch joined by `|` (`<12.76.0|<13.46.0`).
Composer reads that as one open range (`<13.46.0`), so the fixed 12.76.0 still
"matches" 31 advisories and no Laravel 12 graph passes a plain audit. Two older
advisories are worse and match every release: GHSA-5wcm-3v2w-8362
(PKSA-4hy6-m98j-dz9f, `>=12.45.0|<13.27.0`) and GHSA-78fx-h6xr-vch4
(PKSA-8qx3-n5y5-vvnd, `<11.44.1|>=12|<12.1.1`). The committed locks
(compat/*) keep the full audit and ignore only those two IDs.

Remove a package from NEWEST_OF_MAJOR, and this script with the last one,
when the Packagist advisories of that package list one range per branch
(`>=12.0.0,<12.76.0|>=13.0.0,<13.46.0`): docs/compatibility.md tracks it.

Exit status: 0 clean, 1 advisories or abandoned packages that fail, 2 when
Composer gives no usable answer.
"""

from __future__ import annotations

import argparse
import json
import re
import subprocess
import sys
import time
from typing import Any

NEWEST_OF_MAJOR = frozenset({"laravel/framework"})
STABLE = re.compile(r"^v?(\d+)\.(\d+)\.(\d+)$")
ATTEMPTS = 3


class ComposerError(Exception):
    pass


def composer_json(args: list[str]) -> Any:
    """Runs Composer with JSON output, retrying when the answer is not JSON.

    `composer audit` exits non-zero when it finds something, so the exit
    status alone cannot tell a finding from a network failure.
    """
    command = ["composer", *args, "--format=json", "--no-interaction"]
    error = ""
    for attempt in range(1, ATTEMPTS + 1):
        result = subprocess.run(command, capture_output=True, text=True, check=False)
        try:
            return json.loads(result.stdout)
        except json.JSONDecodeError:
            error = result.stderr.strip() or result.stdout.strip()
        if attempt < ATTEMPTS:
            print(f"`{' '.join(command)}` gave no JSON (attempt {attempt}); retrying.", file=sys.stderr)
            time.sleep(5)
    raise ComposerError(f"`{' '.join(command)}` gave no JSON after {ATTEMPTS} attempts: {error}")


def entries(value: Any) -> list[Any]:
    """Composer prints an empty map as `[]` and a sparse list as a map."""
    if isinstance(value, dict):
        return list(value.values())
    return list(value or [])


def stable_version(version: str) -> tuple[int, int, int] | None:
    match = STABLE.match(version)
    return tuple(int(part) for part in match.groups()) if match else None  # type: ignore[return-value]


def newest_of_major(package: str, resolved: str, scope: list[str]) -> str | None:
    """The newest stable release in the major line of `resolved`."""
    current = stable_version(resolved)
    if current is None:
        return None
    published = composer_json(["show", "--all", package, *scope]).get("versions", [])
    line = [
        (parsed, version)
        for version in published
        if (parsed := stable_version(version)) is not None and parsed[0] == current[0]
    ]
    return max(line)[1] if line else None


def describe(advisory: dict[str, Any]) -> str:
    ghsa = [source.get("remoteId", "") for source in advisory.get("sources", [])]
    ids = ", ".join(dict.fromkeys([advisory.get("advisoryId", "?"), *filter(None, ghsa)]))
    return f"{ids} ({advisory.get('severity') or 'unknown'}, affected {advisory.get('affectedVersions', '?')}): {advisory.get('title', '')}"


def audit(working_dir: str | None, locked: bool, abandoned: str) -> int:
    scope = [f"--working-dir={working_dir}"] if working_dir else []
    report = composer_json(["audit", *scope, *(["--locked"] if locked else []), f"--abandoned={abandoned}"])
    if not isinstance(report, dict):
        raise ComposerError("`composer audit` printed JSON without the advisories map")

    failed = False
    for package, found in sorted(dict(report.get("advisories") or {}).items()):
        advisories = entries(found)
        if not advisories:
            continue
        if package in NEWEST_OF_MAJOR:
            installed = composer_json(["show", package, *scope, *(["--locked"] if locked else [])])
            resolved = (installed.get("versions") or ["?"])[0]
            newest = newest_of_major(package, resolved, scope)
            if newest is not None and stable_version(newest) == stable_version(resolved):
                print(
                    f"{package} {resolved} is the newest release of its major line: "
                    f"{len(advisories)} advisories waived (malformed per-branch ranges, see compat/composer-audit-resolved.py)."
                )
                for advisory in advisories:
                    print(f"  waived {describe(advisory)}")
                continue
            print(
                f"{package} {resolved} has advisories and is not the newest release of its major line"
                f" (newest: {newest or 'unknown'}):"
            )
        else:
            print(f"{package} has advisories:")
        failed = True
        for advisory in advisories:
            print(f"  {describe(advisory)}")

    abandoned_packages = dict(report.get("abandoned") or {})
    for package, replacement in sorted(abandoned_packages.items()):
        print(f"{package} is abandoned" + (f"; use {replacement} instead." if replacement else "."))
    if abandoned == "fail" and abandoned_packages:
        failed = True

    if not failed:
        print("No advisories fail the audit.")
    return 1 if failed else 0


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--working-dir")
    parser.add_argument("--locked", action="store_true")
    parser.add_argument("--abandoned", choices=("report", "fail", "ignore"), default="fail")
    options = parser.parse_args(argv)
    try:
        return audit(options.working_dir, options.locked, options.abandoned)
    except ComposerError as error:
        print(error, file=sys.stderr)
        return 2


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
