#!/usr/bin/env bash
# Valgrind memcheck of the release build over the drive.py scenarios
# (VALGRIND_REQUESTS per keep-alive scenario). Pass: no definitely or
# indirectly lost block whose stack has a frame of c/src or native/pam_php.c,
# and no invalid read/write in our frames.
set -u
STRESS_BIN=${STRESS_BIN:-$(cd "$(dirname "$0")/../.." && pwd)/build/bin/pam}
. "$(dirname "$0")/lib.sh"
requests=${VALGRIND_REQUESTS:-2000}
log=$STRESS_OUT/valgrind.log
export STRESS_WRAPPER="valgrind --tool=memcheck --suppressions=$STRESS_DIR/valgrind.supp --leak-check=full --show-leak-kinds=definite,indirect --num-callers=40 --track-fds=no --log-file=$log"
export STRESS_START_S=180 STRESS_STOP_S=300 STRESS_REQUEST_TIMEOUT_MS=60000 STRESS_HEADER_TIMEOUT_MS=30000
start_server || exit 1
python3 -I "$STRESS_DIR/drive.py" "$SERVER_PORT" "$requests"
rc=$?
stop_server
python3 -I - "$log" "$rc" "$SERVER_EXIT" <<'PY'
import re, sys
log, rc, exit_code = sys.argv[1], int(sys.argv[2]), sys.argv[3]
text = open(log, errors="replace").read()
records = re.split(r"\n==\d+== \n", text)
ours = lambda block: re.search(r"\((?:src/|\.\./native/pam_php\.c|[^)]*/c/src/)[^)]*\)|\bsrc/[a-z0-9_]+\.c:|pam_php\.c:", block)
leaks = [b for b in records if re.search(r"(definitely|indirectly) lost in loss record", b)]
our_leaks = [b for b in leaks if ours(b)]
errors = [b for b in records if re.search(r"Invalid (read|write|free)|uninitialised|Mismatched free|overlap", b)]
our_errors = [b for b in errors if ours(b)]
def total(kind):
    m = re.search(kind + r" lost: ([\d,]+) bytes in ([\d,]+) blocks", text)
    return m.group(1) + "B/" + m.group(2) if m else "0B/0"
summary = re.search(r"ERROR SUMMARY: (\d+) errors", text)
for b in (our_leaks + our_errors)[:5]:
    print(b[:3000])
ok = rc == 0 and not our_leaks and not our_errors and summary is not None
print(f"{'PASS' if ok else 'FAIL'} valgrind definitely={total('definitely')} indirectly={total('indirectly')} "
      f"possibly={total('possibly')} leak_records={len(leaks)} ours={len(our_leaks)} memory_errors={len(errors)} "
      f"ours={len(our_errors)} error_summary={summary.group(1) if summary else 'missing'} exit={exit_code} log={log}")
sys.exit(0 if ok else 1)
PY
