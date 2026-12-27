#!/usr/bin/env python3
"""Turns one results directory of run.sh into Markdown tables.

    python3 benchmarks/per-request-cost/summarize.py benchmarks/per-request-cost/results/<stamp>
"""

import json
import os
import statistics
import sys
from collections import defaultdict


def cpu_table(out: str, clk_tck: int) -> list[str]:
    """CPU per request: the total from schedstat (ns), split into user and
    system in the proportion of the utime/stime ticks of the same window."""
    rows = defaultdict(list)
    with open(os.path.join(out, "cpu.tsv")) as f:
        next(f)
        for line in f:
            runtime, route, conc, _round, requests, utime, stime, oncpu = line.split()
            n, u, s = int(requests), int(utime), int(stime)
            total = int(oncpu) / 1000 / n
            user = total * u / (u + s) if u + s else 0.0
            rows[(route, int(conc), runtime)].append((total, user, total - user))
    lines = [
        "| route | conns | runtime | CPU µs/req (median) | min–max | user | sys |",
        "|---|---:|---|---:|---:|---:|---:|",
    ]
    for (route, conc, runtime), samples in sorted(rows.items()):
        totals = [t for t, _, _ in samples]
        lines.append(
            f"| {route} | {conc} | {runtime} | **{statistics.median(totals):.1f}** | "
            f"{min(totals):.1f}–{max(totals):.1f} | {statistics.median(u for _, u, _ in samples):.1f} | "
            f"{statistics.median(x for _, _, x in samples):.1f} |"
        )
    return lines


def strace_counts(path: str) -> tuple[int, dict[str, tuple[int, int]]]:
    requests = 0
    counts: dict[str, tuple[int, int]] = {}
    with open(path) as f:
        for line in f:
            if line.startswith("# served="):
                requests = int(line.split("=", 1)[1])
                continue
            parts = line.split()
            if len(parts) < 2 or not parts[1].isdigit() or parts[0] in ("syscall", "total"):
                continue
            errors = int(parts[2]) if len(parts) > 2 and parts[2].isdigit() else 0
            counts[parts[0]] = (int(parts[1]), errors)
    return requests, counts


def strace_table(out: str) -> list[str]:
    """Syscalls per request: (pass b - pass a) / (served b - served a)."""
    groups = defaultdict(dict)
    for name in sorted(os.listdir(out)):
        if not name.startswith("strace-") or not name.endswith("-a.txt"):
            continue
        _, runtime, route, conc, _ = name[: -len(".txt")].split("-")
        served_a, a = strace_counts(os.path.join(out, name))
        served_b, b = strace_counts(os.path.join(out, name[: -len("-a.txt")] + "-b.txt"))
        n = served_b - served_a
        per = {
            s: ((b.get(s, (0, 0))[0] - a.get(s, (0, 0))[0]) / n, (b.get(s, (0, 0))[1] - a.get(s, (0, 0))[1]) / n)
            for s in set(a) | set(b)
        }
        groups[(route, conc)][runtime] = (n, per)
    lines = []
    for (route, conc), by_runtime in sorted(groups.items()):
        runtimes = sorted(by_runtime)
        names = sorted(
            {s for _, per in by_runtime.values() for s, (calls, _) in per.items() if abs(calls) >= 0.005},
            key=lambda s: (-round(max(by_runtime[r][1].get(s, (0, 0))[0] for r in runtimes), 2), s),
        )
        lines += [
            "",
            f"Syscalls per request, route `{route}`, {conc[1:]} connection(s); requests in the difference: "
            + ", ".join(f"{r} {by_runtime[r][0]}" for r in runtimes),
            "",
            "| syscall | " + " | ".join(runtimes) + " |",
            "|---|" + "---:|" * len(runtimes),
        ]
        for syscall in names:
            cells = []
            for r in runtimes:
                calls, errors = by_runtime[r][1].get(syscall, (0.0, 0.0))
                cells.append(f"{calls:.2f}" + (f" ({errors:.2f} err)" if errors >= 0.005 else ""))
            lines.append(f"| {syscall} | " + " | ".join(cells) + " |")
        totals = [sum(c for c, _ in by_runtime[r][1].values()) for r in runtimes]
        lines.append("| **total** | " + " | ".join(f"**{t:.2f}**" for t in totals) + " |")
    return lines


def main() -> None:
    out = sys.argv[1]
    env = dict(
        line.rstrip("\n").split("=", 1)
        for line in open(os.path.join(out, "env"))
        if "=" in line and not line.startswith("server_cpus")
    )
    clk_tck = int(open(os.path.join(out, "env")).read().split("clk_tck=")[1].split()[0])
    print(f"# Per-request cost, {env.get('date', '')}\n")
    for line in open(os.path.join(out, "env")):
        print(f"    {line.rstrip()}")
    print()
    for name in sorted(f for f in os.listdir(out) if f.startswith("settings-")):
        settings = json.load(open(os.path.join(out, name)))
        settings.pop("pid", None)
        print(f"- {name[len('settings-'):-len('.json')]}: `{json.dumps(settings)}`")
    print()
    print("\n".join(cpu_table(out, clk_tck)))
    print("\n".join(strace_table(out)))


if __name__ == "__main__":
    main()
