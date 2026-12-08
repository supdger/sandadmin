#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

for i in 1 2 3 4 5 6; do
  FAILS=$(gh pr view 165 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select(.conclusion != "SUCCESS" and .conclusion != null)] | length' 2>/dev/null || echo "1")
  PEND=$(gh pr view 165 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select(.status != "COMPLETED" and .conclusion == null and .__typename == "CheckRun")] | length' 2>/dev/null || echo "1")
  if [ "$FAILS" = "0" ] && [ "$PEND" = "0" ]; then break; fi
  sleep 20
done

if [ "$FAILS" != "0" ] || [ "$PEND" != "0" ]; then
  {
    echo "# PR #165 终审跳过（CI 未全绿：fails=$FAILS pend=$PEND）"
    echo "MERGE_ORDER: NONE"
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
cd "$TASK_DIR/repo" || exit 1
git fetch origin feat/backend-error-i18n-1206 main >> "$TASK_DIR/clone.log" 2>&1
git checkout -B feat/backend-error-i18n-1206 origin/feat/backend-error-i18n-1206 >> "$TASK_DIR/clone.log" 2>&1

mkdir -p "$TASK_DIR/prs"
gh pr view 165 -R "$REPO" --json number,title,headRefName,headRefOid,baseRefName,state,statusCheckRollup > "$TASK_DIR/prs/pr-165.meta.txt" 2>&1
git diff 63b7ede9..HEAD > "$TASK_DIR/prs/pr-165.incr.diff" 2>&1 || true

"$CODEX" exec -m gpt-6.2-astra -c model_reasoning_effort='"high"' --sandbox read-only -C "$TASK_DIR/repo" -o "$TASK_DIR/astra-audit-report.md" "$(cat "$TASK_DIR/task.md")" > "$TASK_DIR/codex.log" 2>&1
RC=$?

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED="无"
if echo "$ORDER_LINE" | grep -qw '165'; then
  if gh pr merge 165 -R "$REPO" --squash --delete-branch=false > "$TASK_DIR/merge.log" 2>&1; then
    MERGED="已合入 PR #165（squash）"
  else
    MERGED="合并命令失败，见 merge.log：$(cat "$TASK_DIR/merge.log" | tr '\n' ' ')"
  fi
fi

{
  echo "# 第一步尾巴 PR #165 Astra 6.2 最终审放结果（r4）"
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
