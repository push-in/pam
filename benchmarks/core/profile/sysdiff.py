"""sysdiff.py <n1> <short strace -c> <n2> <long strace -c>: syscalls per request (marginal)"""
import sys
def calls(path):
    out = {}
    for line in open(path):
        f = line.split()
        if len(f) >= 5 and f[-1] != 'total' and f[3].isdigit():
            out[f[-1]] = int(f[3])
    return out
n1, a, n2, b = int(sys.argv[1]), calls(sys.argv[2]), int(sys.argv[3]), calls(sys.argv[4])
if n2 <= n1:
    sys.exit(f'sysdiff.py: the long run served {n2} requests, the short one {n1}: no marginal cost')
per = {k: (b.get(k, 0) - a.get(k, 0)) / (n2 - n1) for k in set(a) | set(b)}
total = sum(per.values())
print(f'  total {total:.3f}/req: ' + ', '.join(f'{k} {v:.3f}' for k, v in sorted(per.items(), key=lambda kv: -kv[1]) if v >= 0.01))
