#!/usr/bin/env python3
"""Keeps the mobile PHP runtimes' lexbor to the Unicode encodings (ADR 0041).

php-src bundles lexbor in ext/lexbor (PHP 8.5 and later). Its encoding table,
lxb_encoding_res_map, points at every WHATWG encoding, so a static link keeps
~1 MB of legacy tables (Big5, GB18030, Shift_JIS, windows-125x...) alive even
with --gc-sections or -dead_strip. The mobile runtimes have no ext/dom, and
ext/uri only ever asks lexbor for UTF-8, so those tables are dead weight.

encoding-utf8-only.patch puts the legacy entries behind LXB_ENCODING_UTF8_ONLY
(the flag the runtime builders compile with); without the flag, lexbor is
unchanged. Commands:

  apply SOURCE    patch the PHP source tree; a patch that no longer applies
                  fails the build. A PHP without ext/lexbor (8.4, where lexbor
                  lives in ext/dom, which the runtime leaves out) is skipped.
                  Prints "patched" or "absent".
  guard CONFIG_H  fail when main/php_config.h enables ext/dom: Dom\\HTMLDocument
                  reads pages in legacy encodings.
  verify --nm NM FILE
                  read FILE's symbols with NM and fail if a legacy encoding can
                  still be linked in. In a linked binary no legacy symbol may be
                  defined. In a static archive no member may reference one,
                  except the members that define them (encode/decode/multi/
                  single), so the linker drops them as dead code.
"""

from __future__ import annotations

import argparse
import re
import subprocess
import sys
from pathlib import Path

PATCH = Path(__file__).resolve().parent / "encoding-utf8-only.patch"
FLAG = "LXB_ENCODING_UTF8_ONLY"

# Every non-Unicode encoding of lexbor's res.c, by the name its functions use.
LEGACY = (
    "big5", "euc_jp", "euc_kr", "gbk", "ibm866", "iso_2022_jp",
    "iso_8859_10", "iso_8859_13", "iso_8859_14", "iso_8859_15", "iso_8859_16",
    "iso_8859_2", "iso_8859_3", "iso_8859_4", "iso_8859_5", "iso_8859_6",
    "iso_8859_7", "iso_8859_8", "iso_8859_8_i", "koi8_r", "koi8_u",
    "shift_jis", "gb18030", "macintosh", "windows_1250", "windows_1251",
    "windows_1252", "windows_1253", "windows_1254", "windows_1255",
    "windows_1256", "windows_1257", "windows_1258", "windows_874",
    "x_mac_cyrillic", "x_user_defined",
)
LEGACY_SYMBOL = re.compile(
    r"\Alxb_encoding_(?:"
    r"(?:encode|decode)_(?:" + "|".join(LEGACY) + r")(?:_single)?"
    r"|(?:multi|single)_\w+"
    r")\Z"
)
RES_MAP = "lxb_encoding_res_map"


class Failure(Exception):
    pass


def apply(source: Path) -> str:
    if not (source / "ext/lexbor/config.m4").is_file():
        return "absent"
    command = ["patch", "--directory", str(source), "--strip", "1", "--forward", "--input", str(PATCH)]
    dry_run = subprocess.run([*command, "--dry-run"], capture_output=True, text=True, check=False)
    if dry_run.returncode != 0:
        raise Failure(
            f"{PATCH.name} does not apply to {source.name}: update it for this PHP "
            "(runtime-builder/lexbor/README.md) or drop it if lexbor upstream has the flag.\n"
            + dry_run.stdout + dry_run.stderr
        )
    applied = subprocess.run([*command, "--silent"], capture_output=True, text=True, check=False)
    if applied.returncode != 0:
        raise Failure(f"{PATCH.name} passed --dry-run but failed:\n{applied.stdout}{applied.stderr}")
    return "patched"


def guard(config: Path) -> None:
    text = config.read_text(encoding="utf-8", errors="replace")
    if re.search(r"^#define HAVE_DOM 1\b", text, re.MULTILINE):
        raise Failure(
            f"{FLAG} and ext/dom cannot go together: Dom\\HTMLDocument reads pages in "
            "the legacy encodings the flag removes. Build this runtime without the flag."
        )


def parse_nm(output: str) -> dict[str, tuple[set[str], set[str]]]:
    """Members of `nm` output -> (defined, undefined) symbols, without the
    Mach-O leading underscore. A linked file is one member named ""."""
    members: dict[str, tuple[set[str], set[str]]] = {}
    current = ""
    for line in output.splitlines():
        if not line.strip():
            continue
        header = re.fullmatch(r"(?:.*\((?P<paren>[^()]+)\)|(?P<plain>\S+)):", line.strip())
        if header and " " not in line.strip():
            current = header.group("paren") or Path(header.group("plain")).name
            continue
        fields = line.split()
        if len(fields) < 2:
            continue
        kind, name = fields[-2], fields[-1]
        if len(kind) != 1:
            continue
        if name.startswith("_lxb_"):
            name = name[1:]
        defined, undefined = members.setdefault(current, (set(), set()))
        if kind in "Uwv":
            undefined.add(name)
        else:
            defined.add(name)
    return members


def verify(members: dict[str, tuple[set[str], set[str]]], label: str) -> str:
    defined_anywhere = set().union(*(defined for defined, _ in members.values())) if members else set()
    if RES_MAP not in defined_anywhere:
        raise Failure(f"{label}: no {RES_MAP}; is this the runtime's libphp?")
    legacy_defined = {name for name in defined_anywhere if LEGACY_SYMBOL.match(name)}
    archive = len(members) > 1 or "" not in members
    if not archive:
        if legacy_defined:
            raise Failure(f"{label} still links {len(legacy_defined)} legacy encoding symbols, "
                          f"e.g. {sorted(legacy_defined)[:3]}")
        return f"{label}: 0 legacy encoding symbols linked"
    if not legacy_defined:
        raise Failure(f"{label}: no legacy encoding symbol at all; LEGACY is out of date with lexbor")
    for member, (defined, undefined) in sorted(members.items()):
        if defined & legacy_defined:
            continue
        reached = sorted(undefined & legacy_defined)
        if reached:
            raise Failure(f"{label}: {member} references {len(reached)} legacy encoding symbols "
                          f"(e.g. {reached[:3]}), so the linker keeps them; was it built with -D{FLAG}?")
    holders = sorted(member for member, (defined, _) in members.items() if defined & legacy_defined)
    return (f"{label}: {len(legacy_defined)} legacy encoding symbols, referenced only "
            f"inside {', '.join(holders)}; dead code at link time")


def main(arguments: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    commands = parser.add_subparsers(dest="command", required=True)
    commands.add_parser("apply").add_argument("source", type=Path)
    commands.add_parser("guard").add_argument("config", type=Path)
    verify_parser = commands.add_parser("verify")
    verify_parser.add_argument("--nm", default="nm")
    verify_parser.add_argument("file", type=Path)
    options = parser.parse_args(arguments)
    try:
        if options.command == "apply":
            print(apply(options.source))
        elif options.command == "guard":
            guard(options.config)
        else:
            nm = subprocess.run([options.nm, str(options.file)], capture_output=True, text=True, check=False)
            if nm.returncode != 0:
                raise Failure(f"{options.nm} {options.file} failed:\n{nm.stderr}")
            print(verify(parse_nm(nm.stdout), options.file.name))
    except Failure as failure:
        print(f"lexbor UTF-8 only: {failure}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
