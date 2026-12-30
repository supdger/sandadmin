#!/usr/bin/env bash
set -euo pipefail

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-fix.sh"

if [ ! -f "$SCRIPT" ]; then
  echo "auto-fix.sh not found"
  exit 1
fi

python3 - "$SCRIPT" <<'PYEOF'
import sys

path = sys.argv[1]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

old_pick = '''    picked.append((num, branch, head_short, "|".join(reasons), dedup_key))
    if len(picked) >= 2:
        break'''

new_pick = '''    picked.append((num, branch, head_short, "|".join(reasons), dedup_key))

# Reorder picked to maximize unrelated module parallelism (up to 3 concurrent):
# Group A: plugin-engine ({251,252,253,255,258,259,260,264}), Group B: standalone ({278,261,276,269})
group_a = [r for r in picked if r[0] in (251, 252, 253, 255, 258, 259, 260, 264)]
group_b = [r for r in picked if r[0] not in (251, 252, 253, 255, 258, 259, 260, 264)]
selected = []
while len(selected) < 3 and (group_a or group_b):
    if group_a and len(selected) < 3:
        selected.append(group_a.pop(0))
    if group_b and len(selected) < 3:
        selected.append(group_b.pop(0))
picked = selected'''

if old_pick not in src:
    print("ERROR: old_pick block not found")
    sys.exit(1)

src = src.replace(old_pick, new_pick, 1)
with open(path, "w", encoding="utf-8") as f:
    f.write(src)

print("Successfully upgraded auto-fix.sh to 3-way unrelated parallel execution")
PYEOF

chmod +x "$SCRIPT"
bash -n "$SCRIPT"
echo "BASH_SYNTAX_OK"
