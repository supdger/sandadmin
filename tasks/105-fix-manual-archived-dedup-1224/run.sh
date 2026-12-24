#!/bin/bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
ARCH_DIR="$CLOUD_DIR/已贴出"
TASK_DIR="$(pwd)"

if [ -f "$SCRIPT" ]; then
  python3 - "$SCRIPT" <<'PYEOF'
import sys
p = sys.argv[1]
s = open(p, encoding="utf-8").read()

old = '''    arch_fp = os.path.join(arch_dir, f"pr-{num}-{short}.md")
    if os.path.exists(fp) or (short and os.path.exists(arch_fp)):
        continue'''

new = '''    arch_fp = os.path.join(arch_dir, f"pr-{num}-{short}.md")
    manual_arch_fp = os.path.join(arch_dir, f"pr-{num}.md")
    manual_same_sha = False
    if os.path.exists(manual_arch_fp):
        mtxt = open(manual_arch_fp, encoding="utf-8", errors="ignore").read(300)
        mm = re.search(r"<!--\\s*base_sha:\\s*([0-9a-f]+)\\s*-->", mtxt)
        if (not mm) or (not sha) or (mm.group(1) == sha):
            manual_same_sha = True
    if os.path.exists(fp) or (short and os.path.exists(arch_fp)) or manual_same_sha:
        continue'''

if 'manual_arch_fp' not in s and old in s:
    s = s.replace(old, new, 1)
    open(p, "w", encoding="utf-8").write(s)
PYEOF
  chmod +x "$SCRIPT"
  bash -n "$SCRIPT"
fi

# 顺手删掉外层与 已贴出/ 里同编号同 SHA 的重复稿
python3 - "$CLOUD_DIR" "$ARCH_DIR" <<'PYEOF'
import os, re, sys
cloud_dir, arch_dir = sys.argv[1], sys.argv[2]
if os.path.isdir(arch_dir):
    for fn in os.listdir(arch_dir):
        if fn.startswith("pr-") and fn.endswith(".md"):
            outer = os.path.join(cloud_dir, fn)
            if os.path.exists(outer):
                t1 = open(os.path.join(arch_dir, fn), encoding="utf-8", errors="ignore").read(300)
                t2 = open(outer, encoding="utf-8", errors="ignore").read(300)
                m1 = re.search(r"<!--\s*base_sha:\s*([0-9a-f]+)\s*-->", t1)
                m2 = re.search(r"<!--\s*base_sha:\s*([0-9a-f]+)\s*-->", t2)
                if m1 and m2 and m1.group(1) == m2.group(1):
                    os.remove(outer)
PYEOF

{
  echo "# 修复手动拖进 已贴出/ 后重复生成任务稿（第 105 批）"
  echo ""
  echo "- 已兼容 已贴出/pr-编号.md 按 SHA 去重，并清理外层重复副本。"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
