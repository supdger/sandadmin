#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"
SEEN="$BASE/auto-fix-seen.txt"

python3 - "$SCRIPT" <<'PYEOF'
import sys

p = sys.argv[1]
with open(p, "r", encoding="utf-8") as f:
    s = f.read()

old_prio = "261: 7, 264: 8, 252: 9, 253: 10, 276: 11"
new_prio = "261: 7, 264: 0, 252: 9, 253: 10, 276: 11"
if old_prio in s:
    s = s.replace(old_prio, new_prio, 1)
    print("Raised #264 priority to 0 (top)")

old_cond = '  if echo "$REASONS" | grep -qi "rejected"; then'
new_cond = '  if [ "$NUM" = "264" ] || echo "$REASONS" | grep -qi "rejected"; then'
if new_cond in s:
    print("#264 already routed directly to Sonnet 5.6")
elif old_cond in s:
    s = s.replace(old_cond, new_cond, 1)
    print("Routed #264 directly to Devin Local Sonnet 5.6")
else:
    print("ERROR: routing condition not found")
    sys.exit(1)

with open(p, "w", encoding="utf-8") as f:
    f.write(s)
PYEOF

bash -n "$SCRIPT"
echo "auto-fix.sh syntax OK"

if [ -f "$SEEN" ]; then
  grep -v '^264:' "$SEEN" > "${SEEN}.tmp" || true
  mv "${SEEN}.tmp" "$SEEN"
fi

nohup bash "$SCRIPT" </dev/null >/dev/null 2>&1 &
echo "Triggered auto-fix.sh (respects lock and max-2 cap)"
