import sys, statistics as st, re
d = {}
for line in open(sys.argv[1]):
    f = line.split()
    if len(f) < 8 or not f[0].startswith('r'):
        continue
    kv = dict(x.split('=', 1) for x in f[3:])
    try:
        d.setdefault((f[2], f[1]), []).append(tuple(float(kv[k]) for k in ('rps', 'p50ms', 'p99ms', 'rss_kb', 'idle_kb')))
    except ValueError:
        pass
names = sorted({k[0] for k in d}, key=lambda n: [k[0] for k in d].index(n))
print('| scenario | C req/s | Rust req/s | C p50/p99 ms | Rust p50/p99 ms | C RSS MB | Rust RSS MB | n |')
print('|---|---|---|---|---|---|---|---|')
for n in names:
    c, r = d.get((n, 'c'), []), d.get((n, 'rust'), [])
    if not c or not r:
        continue
    m = lambda v, i: st.median(x[i] for x in v)
    flag = []
    if m(c, 0) <= m(r, 0) and 'at' not in n: flag.append('rps')
    if m(c, 1) >= m(r, 1): flag.append('p50')
    if m(c, 2) >= m(r, 2): flag.append('p99')
    if m(c, 3) >= m(r, 3): flag.append('rss')
    print('| %s | %.0f | %.0f | %.3f / %.3f | %.3f / %.3f | %.1f | %.1f | %d/%d %s |' % (
        n, m(c, 0), m(r, 0), m(c, 1), m(c, 2), m(r, 1), m(r, 2), m(c, 3) / 1024, m(r, 3) / 1024, len(c), len(r),
        ('C LOSES: ' + ','.join(flag)) if flag else ''))
idle_c = st.median(x[4] for k, v in d.items() if k[1] == 'c' for x in v)
idle_r = st.median(x[4] for k, v in d.items() if k[1] == 'rust' for x in v)
print('| idle RSS (MB) | | | | | %.1f | %.1f | |' % (idle_c / 1024, idle_r / 1024))
