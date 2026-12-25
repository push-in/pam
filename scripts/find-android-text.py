#!/usr/bin/env python3
"""Print the center of the first node of one app that shows a text, if any.

Reads a `uiautomator dump` on stdin. Usage: find-android-text.py PACKAGE TEXT.
A node matches when its text or content description contains TEXT and it
belongs to PACKAGE, so another app (the debug build, the launcher) showing
the same words never counts.
"""

import re
import sys
import xml.etree.ElementTree as ET


def text_point(dump: str, package: str, text: str) -> tuple[int, int] | None:
    start = dump.find("<hierarchy")
    if start < 0:
        return None
    try:
        root = ET.fromstring(dump[start:])
    except ET.ParseError:
        return None

    for node in root.iter("node"):
        if node.get("package") != package:
            continue
        if not any(text in (node.get(key) or "") for key in ("text", "content-desc")):
            continue
        match = re.fullmatch(r"\[(\d+),(\d+)\]\[(\d+),(\d+)\]", node.get("bounds", ""))
        if match is None:
            continue
        left, top, right, bottom = map(int, match.groups())
        if right > left and bottom > top:
            return ((left + right) // 2, (top + bottom) // 2)
    return None


if __name__ == "__main__":
    if len(sys.argv) != 3:
        print("usage: find-android-text.py PACKAGE TEXT", file=sys.stderr)
        sys.exit(64)
    point = text_point(sys.stdin.read(), sys.argv[1], sys.argv[2])
    if point is not None:
        print(*point)
