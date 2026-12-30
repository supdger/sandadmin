#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"

python3 - "$SCRIPT" <<'PYEOF'
import sys
p = sys.argv[1]
with open(p, "r", encoding="utf-8") as f:
    s = f.read()

old = 'AUDIT_SEEN="$BASE/auto-merge-seen.txt"'
new = 'AUDIT_SEEN="$BASE/auto-audit-seen.txt"'
if old in s:
    s = s.replace(old, new)
    with open(p, "w", encoding="utf-8") as f:
        f.write(s)
    print("Patched AUDIT_SEEN to auto-audit-seen.txt")
elif new in s:
    print("Already using auto-audit-seen.txt")
else:
    print("ERROR: AUDIT_SEEN line not found")
    sys.exit(1)
PYEOF

bash -n "$SCRIPT"
echo "auto-fix.sh syntax OK"

rm -rf "$BASE/auto-fix.lock"
nohup bash "$SCRIPT" </dev/null >/dev/null 2>&1 &
sleep 3
bash "$BASE/live-monitor.sh" </dev/null >/dev/null 2>&1 || true
echo "Kicked auto-fix.sh and refreshed live-monitor.sh"
