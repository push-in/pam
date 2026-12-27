"""cpuset-table.py <cpuset.tsv>: median req/s, server cores and CPU µs per request by
server cpuset, runtime and route, plus PAM/FrankenPHP ratios (#1296)."""
import csv, statistics, sys
rows = list(csv.DictReader(open(sys.argv[1]), delimiter="\t"))
groups = {}
for r in rows:
    groups.setdefault((r["server_cpuset"], r["route"], r["runtime"]), []).append(r)
print("| cpuset | route | runtime | req/s (median, min–max) | server cores | CPU µs/request |")
print("|---|---|---|---|---:|---:|")
med = {}
for key in sorted(groups):
    g = groups[key]; rps = [float(r["rps"]) for r in g]
    cores = statistics.median(float(r["server_cores"]) for r in g)
    us = statistics.median(float(r["cpu_us_per_request"]) for r in g)
    med[key] = (statistics.median(rps), us)
    print(f"| {key[0]} | {key[1]} | {key[2]} | {statistics.median(rps):.0f} ({min(rps):.0f}–{max(rps):.0f}) | {cores:.2f} | {us:.0f} |")
print()
for cpus in sorted({k[0] for k in med}):
    for route in sorted({k[1] for k in med}):
        p, f = med.get((cpus, route, "pam")), med.get((cpus, route, "frankenphp-match"))
        if p and f:
            print(f"cpuset {cpus} {route}: PAM/match req/s {p[0] / f[0]:.3f}, CPU per request match/PAM {f[1] / p[1]:.3f}")
