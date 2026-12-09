#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

FAILS=$(gh pr view 195 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select((.__typename == "CheckRun" and (.conclusion == "FAILURE" or .conclusion == "TIMED_OUT" or .conclusion == "ACTION_REQUIRED" or .conclusion == "CANCELLED")) or (.__typename == "StatusContext" and (.state == "FAILURE" or .state == "ERROR")))] | length' 2>/dev/null || echo "1")
PEND=$(gh pr view 195 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select((.__typename == "CheckRun" and .conclusion == null) or (.__typename == "StatusContext" and .state == "PENDING"))] | length' 2>/dev/null || echo "1")
if [ "$FAILS" != "0" ] || [ "$PEND" != "0" ]; then
  {
    echo "# PR #195 r4 终审跳过（CI 未全绿：fails=${FAILS} pend=${PEND}）"
    echo "MERGE_ORDER: NONE"
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

BRANCH=$(gh pr view 195 -R "$REPO" --json headRefName -q '.headRefName')
rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
cd "$TASK_DIR/repo" || exit 1
git fetch origin "$BRANCH" main >> "$TASK_DIR/clone.log" 2>&1
git checkout -B "$BRANCH" "origin/$BRANCH" >> "$TASK_DIR/clone.log" 2>&1

mkdir -p "$TASK_DIR/prs"
gh pr view 195 -R "$REPO" --json number,title,headRefName,headRefOid,baseRefName,state,statusCheckRollup > "$TASK_DIR/prs/pr-195.meta.txt" 2>&1

"$CODEX" exec -m gpt-6.2-astra -c model_reasoning_effort='"high"' --sandbox read-only -C "$TASK_DIR/repo" -o "$TASK_DIR/astra-audit-report.md" "$(cat "$TASK_DIR/task.md")" > "$TASK_DIR/codex.log" 2>&1
RC=$?

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED="无"
if echo "$ORDER_LINE" | grep -qw '195'; then
  if gh pr merge 195 -R "$REPO" --squash --delete-branch=false > "$TASK_DIR/merge.log" 2>&1; then
    MERGED="已合入 PR #195（squash）"
  else
    MERGED="合并命令失败，见 merge.log：$(cat "$TASK_DIR/merge.log" | tr '\n' ' ')"
  fi
fi

{
  echo "# 第三步业务与生态整合 PR #195 Astra 6.2 第二轮终审放行结果"
  echo ""
  echo "- 实际合入主干：$MERGED"
  echo "- Astra 推荐：$ORDER_LINE"
  echo "- Astra 退出码：$RC"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/astra-audit-report.md" 2>/dev/null || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
