#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"

# 1. Kill only the deadlocked prompt-258.md / auto-fix.sh processes (NEVER touch oa-free-work / swe-2-1)
python3 - <<'PYEOF'
import os, signal, subprocess

out = subprocess.check_output(["ps", "-axo", "pid=,command="], text=True)
killed = []
my_pid = os.getpid()
my_ppid = os.getppid()
for ln in out.splitlines():
    parts = ln.strip().split(None, 1)
    if len(parts) < 2:
        continue
    pid, cmd = int(parts[0]), parts[1]
    if pid in (my_pid, my_ppid):
        continue
    if "oa-free" in cmd or "swe-2-1" in cmd or "135-kill" in cmd:
        continue
    if "auto-fix-work/prompt-258.md" in cmd or ("auto-fix.sh" in cmd and "backoff-wrap" not in cmd):
        try:
            os.kill(pid, signal.SIGTERM)
            killed.append((pid, cmd[:90]))
        except ProcessLookupError:
            pass
print(f"Terminated {len(killed)} hung auto-fix/258 process(es)")
for item in killed:
    print("  killed:", item)
PYEOF

sleep 2
rm -rf "$BASE/auto-fix.lock" "$BASE/auto-fix-work/repo-258"

# 2. Add 35-minute (2100s) hard watchdog timeout to run_local_sonnet in auto-fix.sh
python3 - "$SCRIPT" <<'PYEOF'
import sys

p = sys.argv[1]
with open(p, "r", encoding="utf-8") as f:
    s = f.read()

old_block = '''  (cd "$WORK" && "$DEVIN" \\
    --model "$SONNET_MODEL" \\
    --permission-mode dangerous \\
    --respect-workspace-trust false \\
    -p --prompt-file "$PROMPT") > "$WORK_ROOT/sonnet56-${NUM}.log" 2>&1
  return $?'''

new_block = '''  (cd "$WORK" && "$DEVIN" \\
    --model "$SONNET_MODEL" \\
    --permission-mode dangerous \\
    --respect-workspace-trust false \\
    -p --prompt-file "$PROMPT") > "$WORK_ROOT/sonnet56-${NUM}.log" 2>&1 &
  local DPID=$!
  local ELAPSED=0
  while kill -0 "$DPID" 2>/dev/null; do
    if [ "$ELAPSED" -ge 2100 ]; then
      log "TIMEOUT (35m) killing hung Sonnet 5.6 on #${NUM} (pid=${DPID})"
      kill -TERM "$DPID" 2>/dev/null || true
      sleep 3
      kill -KILL "$DPID" 2>/dev/null || true
      return 124
    fi
    sleep 15
    ELAPSED=$((ELAPSED + 15))
  done
  wait "$DPID"
  return $?'''

if "TIMEOUT (35m)" in s:
    print("35m watchdog already present")
elif old_block in s:
    s = s.replace(old_block, new_block, 1)
    with open(p, "w", encoding="utf-8") as f:
        f.write(s)
    print("Added 35m watchdog timeout to run_local_sonnet")
else:
    print("ERROR: run_local_sonnet block not found")
    sys.exit(1)
PYEOF

bash -n "$SCRIPT"
echo "auto-fix.sh syntax OK"

# 3. Reset backoff state for autofix and immediately launch 2 fresh parallel Sonnet 5.6 slots
rm -f "$BASE/backoff-autofix.json"
nohup /bin/bash "$SCRIPT" </dev/null >/dev/null 2>&1 &
sleep 3
/bin/bash "$BASE/live-monitor.sh" </dev/null >/dev/null 2>&1 || true
echo "Kicked fresh 2-way Sonnet 5.6 run and refreshed dashboard"
