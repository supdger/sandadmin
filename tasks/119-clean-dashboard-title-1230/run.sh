#!/usr/bin/env bash
set -euo pipefail

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/live-monitor.sh"

python3 - "$SCRIPT" <<'PYEOF'
import sys

path = sys.argv[1]
with open(path, "r", encoding="utf-8") as f:
    src = f.read()

src = src.replace("<title>SandAdmin & OA 实时总控看板（零额度）</title>", "<title>实时进度看板</title>")
src = src.replace("<h1>SandAdmin 1.x &amp; OA 实时总控看板（0 Devin 额度 / 0 模型额度）</h1>", "<h1>实时进度看板</h1>")

with open(path, "w", encoding="utf-8") as f:
    f.write(src)
print("cleaned title")
PYEOF

chmod +x "$SCRIPT"
"$SCRIPT" || true
