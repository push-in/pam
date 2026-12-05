"""Markdown medians of the C vs Rust `pam` benchmark (run.sh raw lines).

  python3 report.py OUT/raw.txt [--max-load 15] > report.md

Raw line: PHASE rN IMPL wW SCENARIO VALUE P50MS P99MS ERRORS load L1 L5 L15
Lines with a 1-minute load above --max-load are dropped. Each table cell is the
median over the kept rounds. "C adv." is C/Rust where higher is better
(throughput) and Rust/C where lower is better (time, memory, size): above 1.00x
C is better. Rows where C is not better (advantage below 1.02x, or a worse p50
or p99) are marked ** and listed at the end.
"""

import argparse
import statistics
import sys
from collections import OrderedDict

PHASES = OrderedDict([
    ("http", ("HTTP/1.1 keep-alive (`apps/http`, wrk -t2 -c64; `close` sends Connection: close)", "req/s", True, True)),
    ("h2c", ("h2c (h2bench -t2 -c16 -m16)", "req/s", True, False)),
    ("h3", ("HTTP/3 (h2load --h3 -t2 -c16 -m16)", "req/s", True, True)),
    ("tls", ("TLS (`apps/tls`, EC P-256; h1-handshake sends Connection: close; h2-tls via h2bench)", "req/s", True, True)),
    ("ws", ("WebSocket echo (wsbench, one message in flight per connection)", "msg/s", True, True)),
    ("wsidle", ("WebSocket idle connections (1 worker)", "KB or MB", False, False)),
    ("admin", ("Admin plane (`--admin-address`, wrk -t4 -c64, one connection per request)", "req/s", True, True)),
    ("ingress", ("Ingress (`--ingress-address --pool web=N@*`; h2c: C proxies to the pool, Rust answers 503 without reaching it)", "req/s", True, True)),
    ("laravel", ("Laravel 13 benchmark app (`pam start pam.php`, local SQLite, wrk -t2 -c64)", "req/s", True, True)),
    ("ops", ("`pam start` operations (ms)", "ms", False, False)),
    ("mem", ("Memory (MB, server process tree; KB per idle keep-alive HTTP connection)", "MB", False, False)),
    ("script", ("Scripts (hyperfine median, ms)", "ms", False, False)),
    ("tool", ("Read-only tooling commands (hyperfine median, ms)", "ms", False, False)),
    ("size", ("Binary and bundle size (MB, stripped)", "MB", False, False)),
])
TIE = 1.02


def num(text):
    try:
        return float(text)
    except ValueError:
        return None


def median(values):
    values = [v for v in values if v is not None]
    return statistics.median(values) if values else None


def fmt(value, unit):
    if value is None:
        return "-"
    if unit in ("req/s", "msg/s"):
        return "{:,.0f}".format(value)
    if unit == "ms":
        return "%.3f" % value if value < 100 else "%.1f" % value
    return "%.2f" % value if value < 10 else "%.1f" % value


def main():
    p = argparse.ArgumentParser()
    p.add_argument("raw")
    p.add_argument("--max-load", type=float, default=15.0)
    args = p.parse_args()

    data = OrderedDict()
    header, notes, dropped = [], [], 0
    with open(args.raw) as f:
        for line in f:
            line = line.rstrip("\n")
            if line.startswith("#"):
                text = line[1:].strip()
                if " not measured" in text or "failed" in text or "did not start" in text:
                    notes.append(text)
                elif not text.startswith(("gate", "start ", "end ")):
                    header.append(text)
                continue
            t = line.split()
            if len(t) < 13 or t[9] != "load" or t[0] not in PHASES:
                continue
            if num(t[10]) is not None and num(t[10]) > args.max_load:
                dropped += 1
                continue
            phase, impl, workers, scenario = t[0], t[2], t[3][1:], t[4]
            row = data.setdefault(phase, OrderedDict()).setdefault((scenario, workers), {})
            cell = row.setdefault(impl, {"v": [], "p50": [], "p99": [], "err": []})
            cell["v"].append(num(t[5]))
            cell["p50"].append(num(t[6]))
            cell["p99"].append(num(t[7]))
            cell["err"].append(num(t[8]) or 0)

    out = ["# C vs Rust `pam`: medians", ""]
    out += ["- " + h for h in header]
    out.append("- Lines dropped for a 1-minute load above %.0f: %d" % (args.max_load, dropped))
    out.append("")
    losses = []
    for phase, (title, unit, higher, latency) in PHASES.items():
        rows = data.get(phase)
        if not rows:
            continue
        launcher = any("launcher" in cells for cells in rows.values())
        cols = ["Scenario", "Workers", "C", "Rust"]
        if launcher:
            cols += ["Rust launcher"]
        cols += ["C adv."]
        if launcher:
            cols += ["C adv. vs launcher"]
        if latency:
            cols += ["C p50 ms", "Rust p50 ms", "C p99 ms", "Rust p99 ms"]
        cols += ["errors C/R", "n C/R"]
        out += ["## " + title, "", "| " + " | ".join(cols) + " |",
                "|---|" + "---:|" * (len(cols) - 1)]
        for (scenario, workers), cells in rows.items():
            c, r, lch = cells.get("c"), cells.get("rust"), cells.get("launcher")
            cv = median(c["v"]) if c else None
            rv = median(r["v"]) if r else None
            lv = median(lch["v"]) if lch else None

            def adv(a, b):
                if a is None or b is None or a == 0 or b == 0:
                    return None
                return a / b if higher else b / a

            ratio = adv(cv, rv)
            reasons = []
            if ratio is not None and ratio < TIE:
                reasons.append("%s %s vs %s (%.2fx)" % ("loses" if ratio < 1 else "ties", fmt(cv, unit), fmt(rv, unit), ratio))
            cells_out = [scenario.replace("|", "\\|"), workers if workers != "0" else "-", fmt(cv, unit), fmt(rv, unit)]
            if launcher:
                cells_out.append(fmt(lv, unit))
            cells_out.append("-" if ratio is None else "%.2fx" % ratio)
            if launcher:
                lr = adv(cv, lv)
                cells_out.append("-" if lr is None else "%.2fx" % lr)
            if latency:
                lat = {}
                for key in ("p50", "p99"):
                    lat[key] = (median(c[key]) if c else None, median(r[key]) if r else None)
                    a, b = lat[key]
                    if a is not None and b is not None and a > b * TIE:
                        reasons.append("%s %.3f vs %.3f ms" % (key, a, b))
                cells_out += [fmt(lat["p50"][0], "ms"), fmt(lat["p50"][1], "ms"),
                              fmt(lat["p99"][0], "ms"), fmt(lat["p99"][1], "ms")]
            ce = int(sum(c["err"])) if c else 0
            re_ = int(sum(r["err"])) if r else 0
            if ce > re_ and "503" not in scenario:
                reasons.append("errors %d vs %d" % (ce, re_))
            cells_out.append("%d/%d" % (ce, re_))
            cells_out.append("%d/%d" % (len(c["v"]) if c else 0, len(r["v"]) if r else 0))
            if reasons:
                cells_out[0] += " **"
                losses.append("%s `%s` w%s: %s" % (phase, scenario, workers, "; ".join(reasons)))
            out.append("| " + " | ".join(cells_out) + " |")
        out.append("")
    out += ["## Where C is not better", ""]
    out += ["- " + x for x in losses] or ["- Nothing: every row is better for C by at least 2%."]
    if notes:
        out += ["", "## Not measured or failed", ""] + ["- " + n for n in OrderedDict.fromkeys(notes)]
    print("\n".join(out))
    return 0


if __name__ == "__main__":
    sys.exit(main())
