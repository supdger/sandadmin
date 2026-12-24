#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
TASK_DIR="$(pwd)"

# 1. 修复 auto-audit.sh 中 heredoc 与 herestring 冲突导致的写表失败，并直接输出真实文件到桌面（删掉悬空替身）
rm -f "$HOME/Desktop/sandadmin-progress.md" "$HOME/Desktop/cloud-tasks"
mkdir -p "$HOME/Desktop/cloud-tasks"

if [ -f "$SCRIPT" ]; then
  python3 - "$SCRIPT" <<'PYEOF'
import sys
p = sys.argv[1]
s = open(p, encoding="utf-8").read()
s = s.replace('PROGRESS="$HOME/agent-work/assistant/sandadmin-progress.md"', 'PROGRESS="$HOME/Desktop/sandadmin-progress.md"')
s = s.replace('CLOUD_DIR="$HOME/agent-work/assistant/cloud-tasks"', 'CLOUD_DIR="$HOME/Desktop/cloud-tasks"')
s = s.replace(
    'python3 - "$PROGRESS" "$CLOUD_DIR" "$MERGED_CNT" <<\'PYEOF\' <<< "$OPEN_JSON"',
    'OPEN_JSON="$OPEN_JSON" python3 - "$PROGRESS" "$CLOUD_DIR" "$MERGED_CNT" <<\'PYEOF\''
)
s = s.replace('json.load(sys.stdin)', 'json.loads(os.environ.get("OPEN_JSON", "[]"))')
open(p, "w", encoding="utf-8").write(s)
PYEOF
  chmod +x "$SCRIPT"
fi

# 2. 立刻把真实进度表写到 ~/Desktop/sandadmin-progress.md
OPEN_JSON=$(gh pr list -R supdger/sandadmin --state open --limit 50 --json number,title,baseRefName,headRefName,mergeable,statusCheckRollup 2>/dev/null || echo "[]")
MERGED_CNT=$(gh pr list -R supdger/sandadmin --state merged --limit 60 --json number 2>/dev/null | python3 -c 'import json,sys; d=json.load(sys.stdin); print(sum(1 for x in d if x["number"]>=250 and x["number"]!=262))' 2>/dev/null || echo "?")

OPEN_JSON="$OPEN_JSON" python3 - "$HOME/Desktop/sandadmin-progress.md" "$HOME/Desktop/cloud-tasks" "$MERGED_CNT" <<'PYEOF'
import json, os, sys, datetime
progress_path, cloud_dir, merged_cnt = sys.argv[1], sys.argv[2], sys.argv[3]
data = [p for p in json.loads(os.environ.get("OPEN_JSON", "[]")) if p["number"] >= 250 and p["number"] != 262]
data.sort(key=lambda x: x["number"])
lines = [
    "# SandAdmin 1.x 收尾实时进度表（本机零额度自动更新）",
    "",
    f"- 更新时间：{datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')}",
    f"- 1.x 收尾系列（#250 起，不含已替代的 #262）：已合入 main {merged_cnt} 张，剩余 open {len(data)} 张",
    f"- 现成云端返修任务稿目录：{cloud_dir}",
    "",
    "| PR | 基线 | 冲突状态 | CI 状态 | 云端任务稿 | 标题 |",
    "| --- | --- | --- | --- | --- | --- |",
]
for p in data:
    num = p["number"]
    base = p["baseRefName"]
    m = "无冲突" if p["mergeable"] == "MERGEABLE" else ("有冲突" if p["mergeable"] == "CONFLICTING" else p["mergeable"])
    checks = p.get("statusCheckRollup") or []
    fails = sum(1 for c in checks if (c.get("conclusion") or "").upper() in ("FAILURE","ERROR","TIMED_OUT","CANCELLED"))
    pends = sum(1 for c in checks if (c.get("status") or "").upper() in ("IN_PROGRESS","QUEUED","PENDING"))
    ci = f"失败({fails})" if fails else (f"运行中({pends})" if pends else (f"全绿({len(checks)})" if checks else "未知"))
    tf = f"pr-{num}.md" if os.path.exists(os.path.join(cloud_dir, f"pr-{num}.md")) else "无"
    lines.append(f"| #{num} | `{base}` | {m} | {ci} | {tf} | {p['title'].replace('|','/')[:40]} |")
with open(progress_path, "w", encoding="utf-8") as f:
    f.write("\n".join(lines) + "\n")
PYEOF

{
  echo "# 修复桌面进度表悬空替身与写表语法结果（第 101 批）"
  echo ""
  ls -la "$HOME/Desktop/sandadmin-progress.md" 2>&1 || true
  echo ""
  cat "$HOME/Desktop/sandadmin-progress.md" 2>&1 || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
