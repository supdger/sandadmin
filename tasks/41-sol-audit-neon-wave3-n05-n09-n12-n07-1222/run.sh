#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
PRS=(258 259 260 261 264)

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi
git -C "$TASK_DIR/repo" fetch origin main >> "$TASK_DIR/clone.log" 2>&1
for num in "${PRS[@]}"; do
  git -C "$TASK_DIR/repo" fetch origin "pull/${num}/head:pr-${num}" >> "$TASK_DIR/clone.log" 2>&1 || true
done

set +e
(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.2-sol -c model_reasoning_effort=high --sandbox read-only -o "$TASK_DIR/sol-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
EC=$?
set -e

{
  echo "# 第三波核心 PR (#258/#259/#260/#261/#264) Sol 只读预审结果"
  echo ""
  echo "- Sol 退出码：${EC}"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/sol-audit-report.md" 2>/dev/null || echo "(无报告输出，见 codex.log)"
  if [ ! -s "$TASK_DIR/sol-audit-report.md" ]; then
    echo ""
    echo "## codex.log 尾部"
    tail -n 30 "$TASK_DIR/codex.log" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
