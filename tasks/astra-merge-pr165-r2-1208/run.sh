#!/usr/bin/env bash
set -euo pipefail
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
mkdir -p "$TASK_DIR/prs"

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone --depth 1 https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi

gh pr view 165 -R "$REPO" --json number,title,headRefName,headRefOid,state,mergeable,statusCheckRollup > "$TASK_DIR/prs/pr-165.meta.txt"
gh pr diff 165 -R "$REPO" > "$TASK_DIR/prs/pr-165.diff"
cp -f "$HOME/agent-work/assistant/fix-pr165-astra-r2-1208/RESULT.md" "$TASK_DIR/prs/fix-notes.md" 2>/dev/null || true

set +e
(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.2-astra -c model_reasoning_effort=high --sandbox read-only -o "$TASK_DIR/astra-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
EC=$?
set -e

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED="无"
if echo "$ORDER_LINE" | grep -qw '165'; then
  if gh pr merge 165 -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/run.log" 2>&1; then
    MERGED="#165"
  else
    MERGED="通过但合并失败(见 run.log)"
  fi
fi

{
  echo "# 第一步尾巴 PR #165 Astra 6.2 最终审放结果"
  echo ""
  echo "- 实际合入主干：$MERGED"
  echo "- Astra 推荐：$ORDER_LINE"
  echo "- Astra 退出码：$EC"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "(无报告输出)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
