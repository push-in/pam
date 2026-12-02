python3 - "$PORT" <<'PY'
import json, sys, threading, urllib.request
port = int(sys.argv[1])
N, THREADS = 400, 8
errors = []
def worker(count):
    for _ in range(count):
        try:
            urllib.request.urlopen(urllib.request.Request("http://127.0.0.1:%d/hit" % port, headers={"Connection": "close"})).read()
        except Exception as error:
            errors.append(repr(error))
threads = [threading.Thread(target=worker, args=(N // THREADS,)) for _ in range(THREADS)]
for t in threads: t.start()
for t in threads: t.join()
stats = json.loads(urllib.request.urlopen("http://127.0.0.1:%d/stats" % port).read())
print(json.dumps(stats), errors[:3])
ok = not errors and stats["total"] == N and stats["boot"] == N and stats["float"] == N / 2 and sum(stats["pids"].values()) == N
if stats["forked"]:
    ok = ok and len(stats["pids"]) >= 2  # really served by more than one process
sys.exit(0 if ok else 1)
PY
