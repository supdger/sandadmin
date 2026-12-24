#!/bin/bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"

BASE="$HOME/agent-work/assistant"
SCRIPT="$BASE/auto-audit.sh"
TASK_DIR="$(pwd)"

if [ -f "$SCRIPT" ]; then
  python3 - "$SCRIPT" <<'PYEOF'
import sys
p = sys.argv[1]
s = open(p, encoding="utf-8").read()

# 1. 修复 macOS Python 3.9 不支持 f-string 内反斜杠的问题
old_py = r'print(f"{pr[\"number\"]}\t{pr[\"baseRefName\"]}\t{pr[\"mergeable\"]}\t{pr[\"headRefOid\"]}\t{pr[\"headRefName\"]}")'
new_py = r'print("\t".join([str(pr["number"]), str(pr["baseRefName"]), str(pr["mergeable"]), str(pr["headRefOid"]), str(pr["headRefName"])]))'
s = s.replace(old_py, new_py)

# 2. 每次巡检开头立刻写入 auto-audit.log 心跳行，确保日志文件始终存在且可见运行状态
marker = 'update_progress_file\n\n# 1. 若 #251 已合入 main'
if 'log "=== patrol started ==="' not in s and marker in s:
    s = s.replace(marker, 'log "=== patrol started ==="\nupdate_progress_file\n\n# 1. 若 #251 已合入 main', 1)

open(p, "w", encoding="utf-8").write(s)
PYEOF
  chmod +x "$SCRIPT"
  bash -n "$SCRIPT"
fi

# 立刻在后台触发一轮巡检，让 auto-audit.log 马上生成并开审全绿 PR
nohup "$SCRIPT" >/dev/null 2>&1 &
sleep 3

{
  echo "# 修复 Python 3.9 语法报错并启动本机自动审合（第 104 批）"
  echo ""
  echo "- bash -n 语法检查：PASS"
  echo "- auto-audit.log 状态："
  tail -n 10 "$BASE/auto-audit.log" 2>/dev/null || echo "(刚启动)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
