#!/bin/bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
CLOUD_DIR="$HOME/Desktop/cloud-tasks"
ARCH_DIR="$CLOUD_DIR/已贴出"
TASK_DIR="$(pwd)"

mkdir -p "$CLOUD_DIR" "$ARCH_DIR"

if [ -f "$SCRIPT" ]; then
  python3 - "$SCRIPT" <<'PYEOF'
import sys
p = sys.argv[1]
s = open(p, encoding="utf-8").read()

# 1. write_cloud_task 写入 base_sha 标记（5th arg SHA）
old_fn = '''write_cloud_task() {
  local NUM="$1"
  local BRANCH="$2"
  local AUDITOR="$3"
  local BODY="$4"
  cat > "$CLOUD_DIR/pr-${NUM}.md" <<TASK_EOF'''

new_fn = '''write_cloud_task() {
  local NUM="$1"
  local BRANCH="$2"
  local AUDITOR="$3"
  local BODY="$4"
  local BASE_SHA="${5:-}"
  mkdir -p "$CLOUD_DIR/已贴出"
  cat > "$CLOUD_DIR/pr-${NUM}.md" <<TASK_EOF
<!-- base_sha: ${BASE_SHA} -->'''

if '<!-- base_sha:' not in s and old_fn in s:
    s = s.replace(old_fn, new_fn, 1)

s = s.replace(
    'write_cloud_task "$NUM" "$HEAD_REF" "Gemini 4 Neon" "$(echo "$OUT" | tail -n 50)"',
    'write_cloud_task "$NUM" "$HEAD_REF" "Gemini 4 Neon" "$(echo "$OUT" | tail -n 50)" "$SHA"'
)
s = s.replace(
    'write_cloud_task "$NUM" "$HEAD_REF" "Codex Sol" "$SOL_REPORT_TEXT"',
    'write_cloud_task "$NUM" "$HEAD_REF" "Codex Sol" "$SOL_REPORT_TEXT" "$SHA"'
)

# 2. update_progress_file 增加 headRefOid 拉取与自动核销分拣到 已贴出/
s = s.replace(
    '--json number,title,baseRefName,headRefName,mergeable,statusCheckRollup',
    '--json number,title,baseRefName,headRefName,headRefOid,mergeable,statusCheckRollup'
)

old_clean = '''# 清理已不在 open 列表里的过期任务稿
open_nums = {p["number"] for p in data}
for fn in os.listdir(cloud_dir):
    if fn.startswith("pr-") and fn.endswith(".md"):
        try:
            n = int(fn[3:-3])
            if n not in open_nums:
                os.remove(os.path.join(cloud_dir, fn))
        except Exception:
            pass'''

new_clean = '''# 自动核销：已合入删掉；若该 PR 已推新提交（SHA 变化），自动挪进 已贴出/
import re, shutil
arch_dir = os.path.join(cloud_dir, "已贴出")
os.makedirs(arch_dir, exist_ok=True)
open_sha = {p["number"]: p.get("headRefOid", "") for p in data}
for fn in os.listdir(cloud_dir):
    if fn.startswith("pr-") and fn.endswith(".md"):
        fp = os.path.join(cloud_dir, fn)
        try:
            n = int(fn[3:-3])
            if n not in open_sha:
                os.remove(fp)
            else:
                txt = open(fp, encoding="utf-8", errors="ignore").read(300)
                m = re.search(r"<!--\\s*base_sha:\\s*([0-9a-f]+)\\s*-->", txt)
                if m and open_sha[n] and m.group(1) != open_sha[n]:
                    dst = os.path.join(arch_dir, f"pr-{n}-{m.group(1)[:7]}.md")
                    shutil.move(fp, dst)
        except Exception:
            pass'''

if 'arch_dir = os.path.join(cloud_dir, "已贴出")' not in s and old_clean in s:
    s = s.replace(old_clean, new_clean, 1)

s = s.replace(
    'tf = f"pr-{num}.md" if os.path.exists(os.path.join(cloud_dir, f"pr-{num}.md")) else "无"',
    'tf = f"待贴(pr-{num}.md)" if os.path.exists(os.path.join(cloud_dir, f"pr-{num}.md")) else "无"'
)

open(p, "w", encoding="utf-8").write(s)
PYEOF
  chmod +x "$SCRIPT"
fi

{
  echo "# 桌面 cloud-tasks 自动核销与 已贴出/ 分拣升级结果（第 102 批）"
  echo ""
  echo "- 待贴目录：${CLOUD_DIR}（外层只留尚未贴出/尚未推新提交的稿）"
  echo "- 已贴归档：${ARCH_DIR}（您手动拖入或 PR 推了新提交后自动挪入，PR 合入后自动删除）"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
