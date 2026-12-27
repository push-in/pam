# Blade: PAM vs FrankenPHP (match *) with 1 and 2 server CPUs (push-in/pam-team#1296)

Measurement only, not for merge.

- `../run.sh` on this branch: PAM and FrankenPHP `match *` on `/api/blade` and `/api/ping`
  with the server on cpuset `0` and `0-1` in the same job; writes `results/cpuset.tsv`.
  Run with `gh workflow run evidence.yml --ref <this branch> -f suite_id=1`.
  Result of run 52026839974 (Intel Xeon 6975P-C): `ci-52026839974-cpuset.tsv`,
  summarized by `python3 cpuset-table.py ci-52026839974-cpuset.tsv`.
- Local tools (edit the paths in `env.sh`): `syscalls.sh` (strace -c, N vs 2N requests),
  `cg.sh` (callgrind of PAM's worker per request), `rps.sh` (req/s and server cores),
  `headers.sh` (response sizes).
