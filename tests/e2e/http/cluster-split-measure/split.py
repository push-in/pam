"""TEMPORARY (#401, removed before merge): how PAM_WORKERS=2 splits 200
sequential Connection: close requests. Fails on purpose so the CI log shows
the numbers."""
import http.client
import json
import sys

host, port = sys.argv[1], int(sys.argv[2])
counts = {}
for _ in range(200):
    connection = http.client.HTTPConnection(host, port, timeout=10)
    connection.request("GET", "/state", headers={"Connection": "close"})
    pid = json.loads(connection.getresponse().read())["pid"]
    connection.close()
    counts[pid] = counts.get(pid, 0) + 1
print("MEASUREMENT 401 (not a defect): 200 sequential requests per worker pid: %s; max share %.1f%%"
      % (sorted(counts.values(), reverse=True), 100.0 * max(counts.values()) / 200))
sys.exit(1)
