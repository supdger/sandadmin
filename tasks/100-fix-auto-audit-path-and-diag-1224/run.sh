#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
TASK_DIR="$(pwd)"

# 1. 先抓取旧日志与运行状态做诊断
DIAG=""
DIAG+=$'\n'"## 现有进程"$'\n'"$(ps aux | grep -E 'auto-audit|codex|agy' | grep -v grep || echo '无运行中进程')"
DIAG+=$'\n'"## auto-audit.log 尾"$'\n'"$(tail -n 25 "$BASE/auto-audit.log" 2>/dev/null || echo '无日志')"
DIAG+=$'\n'"## launchd err.log 尾"$'\n'"$(tail -n 25 "$BASE/auto-audit-launchd.err.log" 2>/dev/null || echo '无错误日志')"
DIAG+=$'\n'"## 锁状态"$'\n'"$(ls -ld "$BASE/.auto-audit.lock" 2>/dev/null || echo '无锁')"

# 2. 修正路径（避开 macOS 桌面 TCC 权限拦截）+ 把刷新进度表提前到脚本开头第一步
if [ -f "$SCRIPT" ]; then
  python3 - "$SCRIPT" <<'PYEOF'
import sys
p = sys.argv[1]
s = open(p, encoding="utf-8").read()
s = s.replace('PROGRESS="$HOME/Desktop/sandadmin-progress.md"', 'PROGRESS="$HOME/agent-work/assistant/sandadmin-progress.md"')
s = s.replace('CLOUD_DIR="$HOME/Desktop/cloud-tasks"', 'CLOUD_DIR="$HOME/agent-work/assistant/cloud-tasks"')
# 在扫描 PR 前立刻刷一次进度表，不等 Sol 跑完
marker = '# 1. 若 #251 已合入 main'
if 'update_progress_file\n\n' + marker not in s and marker in s:
    s = s.replace(marker, 'update_progress_file\n\n' + marker, 1)
open(p, "w", encoding="utf-8").write(s)
PYEOF
  chmod +x "$SCRIPT"
fi

# 3. 立即生成一份当前进度表（不占锁，只读刷新）
mkdir -p "$BASE/cloud-tasks"
OPEN_JSON=$(gh pr list -R supdger/sandadmin --state open --limit 50 --json number,title,baseRefName,headRefName,mergeable,statusCheckRollup 2>/dev/null || echo "[]")
MERGED_CNT=$(gh pr list -R supdger/sandadmin --state merged --limit 60 --json number 2>/dev/null | python3 -c 'import json,sys; d=json.load(sys.stdin); print(sum(1 for x in d if x["number"]>=250 and x["number"]!=262))' 2>/dev/null || echo "?")

python3 - "$BASE/sandadmin-progress.md" "$BASE/cloud-tasks" "$MERGED_CNT" <<'PYEOF' <<< "$OPEN_JSON"
import json, os, sys, datetime
progress_path, cloud_dir, merged_cnt = sys.argv[1], sys.argv[2], sys.argv[3]
data = [p for p in json.load(sys.stdin) if p["number"] >= 250 and p["number"] != 262]
data.sort(key=lambda x: x["number"])
lines = [
    "# SandAdmin 1.x 收尾实时进度表（本机零额度自动更新）",
    "",
    f"- 更新时间：{datetime.datetime.now().strftime('%Y-%m-%d %H:%M:%S')}",
    f"- 1.x 收尾系列（#250 起，不含 #262）：已合入 main {merged_cnt} 张，剩余 open {len(data)} 张",
    f"- 现成云端任务稿目录：{cloud_dir}",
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

# 尽力软链到桌面（受 macOS 权限拦就静默跳过，不报错）
ln -sf "$BASE/sandadmin-progress.md" "$HOME/Desktop/sandadmin-progress.md" 2>/dev/null || true
ln -sfn "$BASE/cloud-tasks" "$HOME/Desktop/cloud-tasks" 2>/dev/null || true

{
  echo "# 本机自动审合守护诊断与路径修复结果（第 100 批）"
  echo ""
  echo "- 新进度表路径：${BASE}/sandadmin-progress.md"
  echo "- 新云端任务稿目录：${BASE}/cloud-tasks/"
  echo "$DIAG"
  echo ""
  echo "## 刚生成的实时进度表"
  cat "$BASE/sandadmin-progress.md" 2>/dev/null || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
