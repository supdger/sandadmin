#!/usr/bin/env bash
set -euo pipefail

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"
SEEN="$BASE/auto-fix-seen.txt"

if [ ! -f "$SCRIPT" ]; then
  echo "auto-fix.sh not found at $SCRIPT"
  exit 1
fi

python3 - "$SCRIPT" <<'PYEOF'
import sys

path = sys.argv[1]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

old_top = '  echo "$DEDUP_KEY" >> "$SEEN"\n  log "fixing #${NUM} (${HEAD_SHORT}) reasons=${REASONS}"'
new_top = '  log "fixing #${NUM} (${HEAD_SHORT}) reasons=${REASONS}"'

old_ec = '  local EC=$?\n  if [ "$EC" -eq 0 ]; then'
new_ec = '''  local EC=$?
  if grep -Eiq "429|rate.?limit|quota|exhausted|too many requests|limit reached|overloaded|try again in|5.?hour" "$WORK_ROOT/neon-${NUM}.log" 2>/dev/null; then
    log "RATE_LIMITED #${NUM} (${HEAD_SHORT}), skip dedup so it auto-resumes after quota reset"
    rm -rf "$WORK"
    return 0
  fi
  echo "$DEDUP_KEY" >> "$SEEN"
  if [ "$EC" -eq 0 ]; then'''

changed = False
if old_top in src:
    src = src.replace(old_top, new_top, 1)
    changed = True
if old_ec in src:
    src = src.replace(old_ec, new_ec, 1)
    changed = True

with open(path, "w", encoding="utf-8") as f:
    f.write(src)

print("patched:", changed)
PYEOF

chmod +x "$SCRIPT"
# Clear today's seen entries so any PR skipped during earlier quota hit auto-retries after reset
: > "$SEEN"
echo "cleared $SEEN"
