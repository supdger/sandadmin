#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
WRAP="$BASE/backoff-wrap.sh"

# 1. Reclaim stale/orphan assistant bash processes (>90 min old, excluding qwatch/runjob/current run.sh)
python3 - <<'PYEOF'
import os, signal, subprocess

out = subprocess.check_output(["ps", "-axo", "pid=,etimes=,command="], text=True)
killed = []
my_pid = os.getpid()
my_ppid = os.getppid()
for ln in out.splitlines():
    parts = ln.strip().split(None, 2)
    if len(parts) < 3:
        continue
    pid, etimes, cmd = int(parts[0]), int(parts[1]), parts[2]
    if pid in (my_pid, my_ppid):
        continue
    if "agent-work/assistant" not in cmd:
        continue
    if any(keep in cmd for keep in ("qwatch", "runjob", "live-monitor", "132-reclaim")):
        continue
    if etimes >= 5400:  # > 90 minutes
        try:
            os.kill(pid, signal.SIGTERM)
            killed.append((pid, etimes, cmd[:80]))
        except ProcessLookupError:
            pass
print(f"Reclaimed {len(killed)} stale bash/assistant process(es)")
for item in killed:
    print("  killed:", item)
PYEOF

# 2. Clean stale temp repo workdirs older than 2 hours
if [ -d "$BASE/auto-fix-work" ]; then
  find "$BASE/auto-fix-work" -maxdepth 1 -type d \( -name 'repo-*' -o -name 'agy-repo-*' \) -mmin +120 -exec rm -rf {} + 2>/dev/null || true
fi

# 3. Upgrade backoff-wrap.sh so auto-pause also unloads its LaunchAgent (true zero background ticks)
if [ -f "$WRAP" ]; then
  python3 - "$WRAP" <<'PYEOF'
import sys
p = sys.argv[1]
with open(p, "r", encoding="utf-8") as f:
    s = f.read()

marker = 'st["paused"] = True'
bootout_hook = '''st["paused"] = True
            import subprocess
            plist_path = os.path.expanduser(f"~/Library/LaunchAgents/com.assistant.{name}.plist")
            if os.path.isfile(plist_path):
                subprocess.run(["launchctl", "bootout", f"gui/{os.getuid()}", plist_path], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)'''

if "launchctl" not in s and marker in s:
    s = s.replace(marker, bootout_hook, 1)
    with open(p, "w", encoding="utf-8") as f:
        f.write(s)
    print("Added automatic launchctl bootout on auto-pause in backoff-wrap.sh")
else:
    print("backoff-wrap.sh already has auto-unload or marker not found")
PYEOF
  bash -n "$WRAP"
  echo "backoff-wrap.sh syntax OK"
fi
