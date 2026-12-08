#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
mkdir -p prs
{
  gh pr view 166 -R "$REPO" --json number,title,state,mergeable,statusCheckRollup 2>&1
  echo "--- CHECKS ---"
  gh pr checks 166 -R "$REPO" 2>&1 || true
} > prs/pr-166.meta.txt
gh pr diff 166 -R "$REPO" > prs/pr-166.diff 2>&1 || true

# Run 1x Antigravity Neon via agy
PROMPT=$(cat task.md; echo -e "\n\n--- META ---\n"; cat prs/pr-166.meta.txt; echo -e "\n\n--- DIFF ---\n"; head -c 120000 prs/pr-166.diff)
"$AGY" --model neon -p "$PROMPT" > neon-audit-report.md 2> neon-run.log
RC=$?
echo "[$(date)] NEON_RUN_EXIT rc=$RC"

MERGED="无"
if grep -qE '^VERDICT:[[:space:]]*APPROVE' neon-audit-report.md 2>/dev/null; then
  if gh pr merge 166 -R "$REPO" --squash --delete-branch=false 2>&1; then
    MERGED="#166"
  else
    MERGED="APPROVE但合并失败"
  fi
fi

{
  echo "# PR #166 Antigravity Neon 审放结果"
  echo ""
  echo "- 合入结果：$MERGED"
  echo "- 退出码：$RC"
  echo ""
  cat neon-audit-report.md 2>/dev/null
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md
echo "=== RUN COMPLETE ==="
