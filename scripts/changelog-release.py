#!/usr/bin/env python3
"""Turn the changelog fragments of a release into its CHANGELOG section.

Every pull request adds its entry as a file in `changelog.d/` (next to the
CHANGELOG.md it belongs to) instead of editing `## Unreleased`, so two pull
requests never conflict on the same lines. The version pull request runs:

    scripts/changelog-release.py 2.2.31                  # the root CHANGELOG
    scripts/changelog-release.py 0.8.7 --dir packages/nimbus

which renames `## Unreleased` (entries written there before fragments existed
stay) to `## <version> - <date>`, adds the fragments' entries and deletes the
fragments. `--check` only validates the fragments (CI).

A fragment is Markdown: `- ` list entries, optionally under Keep a Changelog
headings (`### Security`, `### Fixed`, ...) when the CHANGELOG uses them.
"""

from __future__ import annotations

import argparse
import datetime
import re
import sys
from pathlib import Path

ORDER = ("Security", "Added", "Changed", "Deprecated", "Removed", "Fixed")
HEADING = re.compile(r"^### (\w[\w ]*)\s*$")


class ChangelogError(Exception):
    pass


def fragments(directory: Path) -> list[Path]:
    folder = directory / "changelog.d"
    if not folder.is_dir():
        return []
    return sorted(p for p in folder.glob("*.md") if p.name != "README.md")


def entries(text: str, source: str) -> list[tuple[str | None, str]]:
    """The `- ` entries of a fragment or section, each with the `###` heading above it (or None)."""
    found: list[tuple[str | None, str]] = []
    heading: str | None = None
    current: list[str] = []

    def close() -> None:
        if current:
            found.append((heading, "\n".join(current).rstrip()))
            current.clear()

    for line in text.splitlines():
        match = HEADING.match(line)
        if match:
            close()
            heading = match.group(1).strip()
        elif line.startswith("- "):
            close()
            current.append(line)
        elif current and (line.startswith("  ") or line == ""):
            current.append(line)
        elif line.strip():
            close()
            raise ChangelogError(f"{source}: text outside a '- ' entry: {line.strip()!r}")
    close()
    return found


def split_intro(body: str) -> tuple[str, str]:
    """The prose a release author wrote above the entries (kept as it is), and the rest."""
    lines = body.splitlines()
    for index, line in enumerate(lines):
        if line.startswith("- ") or HEADING.match(line):
            return "\n".join(lines[:index]), "\n".join(lines[index:])
    return body, ""


def section_bounds(changelog: str) -> tuple[int, int] | None:
    match = re.search(r"^## Unreleased[ \t]*\n", changelog, re.MULTILINE)
    if match is None:
        return None
    following = re.search(r"^## ", changelog[match.end():], re.MULTILINE)
    end = match.end() + following.start() if following else len(changelog)
    return match.start(), end


def render(items: list[tuple[str | None, str]], typed: bool, added: int = 0) -> str:
    """`items` are the entries already in ## Unreleased, in their order, then `added` from fragments."""
    if not typed:
        kept = [text for _, text in items[:len(items) - added]]
        new = [text for _, text in items[len(items) - added:]]
        security = [text for text in new if text.startswith("- **Security:**")]
        return "\n".join(kept + security + [text for text in new if text not in security]) + "\n"
    groups: dict[str, list[str]] = {}
    for kind, text in items:
        groups.setdefault(kind or "Changed", []).append(text)
    names = [name for name in ORDER if name in groups] + sorted(name for name in groups if name not in ORDER)
    return "\n".join(f"### {name}\n\n" + "\n".join(groups[name]) + "\n" for name in names)


def release(directory: Path, version: str, date: str) -> list[Path]:
    path = directory / "CHANGELOG.md"
    changelog = path.read_text(encoding="utf-8")
    files = fragments(directory)
    items: list[tuple[str | None, str]] = []
    bounds = section_bounds(changelog)
    intro = ""
    if bounds is not None:
        start, end = bounds
        body = changelog[start:end].split("\n", 1)[1]
        intro, body = split_intro(body)
        items.extend(entries(body, f"{path} ## Unreleased"))
    existing = len(items)
    for fragment in files:
        found = entries(fragment.read_text(encoding="utf-8"), str(fragment))
        if not found:
            raise ChangelogError(f"{fragment}: no '- ' entry")
        items.extend(found)
    if not items:
        raise ChangelogError(f"{path}: nothing to release (no ## Unreleased entry and no fragment)")
    # Keep a Changelog headings only when the release's own entries use them: the root
    # CHANGELOG is a flat list, the packages group by `### Security`, `### Fixed`...
    typed = any(kind is not None for kind, _ in items)
    section = f"## {version} - {date}\n\n" + (intro.strip() + "\n\n" if intro.strip() else "") + render(items, typed, len(items) - existing) + "\n"
    if bounds is not None:
        changelog = changelog[:bounds[0]] + section + changelog[bounds[1]:]
    else:
        first = re.search(r"^## ", changelog, re.MULTILINE)
        at = first.start() if first else len(changelog)
        changelog = changelog[:at] + section + changelog[at:]
    path.write_text(changelog, encoding="utf-8")
    for fragment in files:
        fragment.unlink()
    return files


def check(directory: Path) -> int:
    count = 0
    for fragment in fragments(directory):
        found = entries(fragment.read_text(encoding="utf-8"), str(fragment))
        if not found:
            raise ChangelogError(f"{fragment}: no '- ' entry")
        unknown = sorted({kind for kind, _ in found if kind is not None and kind not in ORDER})
        if unknown:
            raise ChangelogError(f"{fragment}: unknown heading(s) {', '.join(unknown)}; use {', '.join(ORDER)}")
        count += len(found)
    return count


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    parser.add_argument("version", nargs="?", help="the version being released (omit with --check)")
    parser.add_argument("--dir", default=".", help="directory of the CHANGELOG.md and its changelog.d/")
    parser.add_argument("--date", default=datetime.date.today().isoformat())
    parser.add_argument("--check", action="store_true", help="only validate the fragments")
    options = parser.parse_args(argv)
    directory = Path(options.dir)
    try:
        if options.check:
            print(f"changelog: {check(directory)} entries in {directory / 'changelog.d'} are valid")
            return 0
        if not options.version or not re.fullmatch(r"\d+\.\d+\.\d+", options.version):
            parser.error("give the version as X.Y.Z")
        released = release(directory, options.version, options.date)
        print(f"changelog: {directory / 'CHANGELOG.md'} has {options.version}, from ## Unreleased and {len(released)} fragment(s)")
        return 0
    except ChangelogError as error:
        print(f"changelog: {error}", file=sys.stderr)
        return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
