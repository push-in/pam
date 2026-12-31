"""The numbers of cost.sh, out of callgrind dumps and an strace -f -ttt log.

  cost.py rate <t0> <t1> <dump>...
      instructions per second of the dumps (the idle server between t0 and t1)
  cost.py ir <requests> <idle per s> <t0> <t1> <dump>...
      instructions per request of the window, the idle rate taken out, on
      stdout as "<metric> <value>" lines; the functions with the most
      instructions per request go to fd 3
  cost.py steady <fraction> <value>...
      exits 0 when every value is within <fraction> of their mean
  cost.py buckets <out>
      reads an strace -f -ttt log on stdin and writes to <out> the number of
      system calls that started in each millisecond (the whole log of a
      busy server would take gigabytes)
  cost.py syscalls <requests> <t0> <t1> <buckets>
      system calls per request between t0 and t1 (by entry time)
"""
import os
import re
import sys
from collections import Counter

sys.path.insert(0, os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', 'core', 'profile'))
import cgself  # noqa: E402

TOP = 30


def group(name):
    """php (the Zend engine and extensions), jit (code with no object: what the
    JIT compiled), libc, server (the rest: the HTTP server and its runtime)."""
    if name in ('php', 'libc'):
        return name
    if name == 'other:???':
        return 'jit'
    return 'server'


def dumps(paths):
    groups, functions = Counter(), Counter()
    for path in paths:
        g, f = cgself.profile(path)
        for k, v in g.items():
            groups[group(k)] += v
        functions.update(f)
    return groups, functions


def rate(t0, t1, paths):
    groups, _ = dumps(paths)
    print(f'{sum(groups.values()) / max(float(t1) - float(t0), 1e-9):.0f}')


def ir(n, idle, t0, t1, paths):
    n = int(n)
    if n <= 0:
        sys.exit('cost.py: no request in the window')
    if not paths:
        sys.exit('cost.py: no profile was dumped')
    groups, functions = dumps(paths)
    idle_share = float(idle) * (float(t1) - float(t0))
    total = sum(groups.values())
    print(f'ir_per_req {(total - idle_share) / n:.0f}')
    for k in ('php', 'jit', 'libc', 'server'):
        print(f'ir_{k}_per_req {groups[k] / n:.0f}')
    with os.fdopen(3, 'w') as out:
        out.write(f'Ir per request {(total - idle_share) / n:.0f} ({len(paths)} processes, idle '
                  f'{idle_share / n:.0f} a request taken out)\n')
        for k in ('php', 'jit', 'libc', 'server'):
            out.write(f'  {k:8s} {groups[k] / n:10.0f} {100 * groups[k] / max(total, 1):5.1f}%\n')
        for name, v in functions.most_common(TOP):
            out.write(f'    {v / n:9.0f} {name}\n')


# strace -f writes "<pid> " before a line in a file, "[pid <pid>] " in a pipe (none for the first process)
LINE = re.compile(r'^(?:\[pid\s+\d+\]\s+|\d+\s+)?(\d+)\.(\d{3})\d*\s+(.*)$')


def buckets(out):
    counts = Counter()
    for line in sys.stdin:
        m = LINE.match(line)
        # one call is one entry: a resumed line, a signal or an exit is not a call
        if m and not m.group(3).startswith(('<...', '---', '+++')):
            counts[int(m.group(1)) * 1000 + int(m.group(2))] += 1
    with open(out, 'w') as f:
        for ms, count in sorted(counts.items()):
            f.write(f'{ms} {count}\n')


def syscalls(n, t0, t1, path):
    n, first, last = int(n), int(float(t0) * 1000), int(float(t1) * 1000)
    if n <= 0:
        sys.exit('cost.py: no request in the window')
    count = 0
    with open(path) as f:
        for line in f:
            ms, c = line.split()
            if first <= int(ms) <= last:
                count += int(c)
    print(f'{count / n:.2f}')


def steady(fraction, values):
    values = [float(v) for v in values]
    mean = sum(values) / len(values) if values else 0
    return bool(values) and mean > 0 and all(abs(v - mean) <= float(fraction) * mean for v in values)


def main():
    mode, args = sys.argv[1], sys.argv[2:]
    if mode == 'rate':
        rate(args[0], args[1], args[2:])
    elif mode == 'ir':
        ir(args[0], args[1], args[2], args[3], args[4:])
    elif mode == 'steady':
        sys.exit(0 if steady(args[0], args[1:]) else 1)
    elif mode == 'buckets':
        buckets(args[0])
    elif mode == 'syscalls':
        syscalls(*args)
    else:
        sys.exit(__doc__)


if __name__ == '__main__':
    main()
