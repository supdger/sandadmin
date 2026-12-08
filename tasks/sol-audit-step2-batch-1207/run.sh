#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
PRS=(167 168 169 170 171 172 173 174)

mkdir -p prs
echo "[$(date)] Fetching PR metadata, checks, and diffs for ${PRS[*]}"
for n in "${PRS[@]}"; do
  {
    echo "=== PR #$n ==="
    gh pr view "$n" -R "$REPO" --json number,title,state,mergeable,mergeStateStatus,headRefName,baseRefName,additions,deletions,changedFiles,statusCheckRollup 2>&1
    echo "--- CHECKS ---"
    gh pr checks "$n" -R "$REPO" 2>&1 || true
  } > "prs/pr-$n.meta.txt"
  gh pr diff "$n" -R "$REPO" > "prs/pr-$n.diff" 2>&1 || true
  # Cap individual diff at 400KB if huge, keeping head+stat
  sz=$(wc -c < "prs/pr-$n.diff" 2>/dev/null || echo 0)
  if [ "$sz" -gt 400000 ]; then
    head -c 350000 "prs/pr-$n.diff" > "prs/pr-$n.diff.tmp"
    echo -e "\n\n... [DIFF TRUNCATED AT 350KB, TOTAL ${sz} BYTES] ..." >> "prs/pr-$n.diff.tmp"
    mv "prs/pr-$n.diff.tmp" "prs/pr-$n.diff"
  fi
done

echo "[$(date)] Invoking 1x ChatGPT CLI Sol (gpt-6.2-sol, high, read-only)"
"$CODEX" exec --skip-git-repo-check --model gpt-6.2-sol -c model_reasoning_effort=high --sandbox read-only -o sol-audit-report.md - < task.md > sol-run.log 2>&1
RC=$?
echo "[$(date)] SOL_RUN_EXIT rc=$RC"

if [ $RC -ne 0 ] || [ ! -s sol-audit-report.md ]; then
  {
    echo "# Sol 集中审放执行异常"
    echo ""
    echo "Sol CLI 退出码：$RC，未产出有效审放报告。请检查 sol-run.log。"
    echo ""
    echo "=== RUN COMPLETE ==="
  } > RESULT.md
  tail -n 40 sol-run.log
  echo "=== RUN COMPLETE ==="
  exit 0
fi

# Parse MERGE_ORDER line
MERGE_LINE=$(grep -E '^MERGE_ORDER:' sol-audit-report.md | head -1 | sed 's/^MERGE_ORDER:[[:space:]]*//')
echo "[$(date)] Parsed MERGE_ORDER: $MERGE_LINE"

MERGED=""
SKIPPED=""
if [ -n "$MERGE_LINE" ] && [ "$MERGE_LINE" != "NONE" ]; then
  for raw in $MERGE_LINE; do
    n=$(echo "$raw" | tr -cd '0-9')
    [ -z "$n" ] && continue
    echo "[$(date)] Checking PR #$n before merge..."
    state=$(gh pr view "$n" -R "$REPO" --json state -q '.state' 2>/dev/null || echo "UNKNOWN")
    if [ "$state" != "OPEN" ]; then
      SKIPPED="$SKIPPED #$n(state=$state)"
      continue
    fi
    # Check if any check has conclusion FAILURE/ERROR/TIMED_OUT/CANCELLED or status IN_PROGRESS/QUEUED
    bad_checks=$(gh pr view "$n" -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select((.conclusion != null and .conclusion != "SUCCESS" and .conclusion != "SKIPPED" and .conclusion != "NEUTRAL") or (.status != null and .status != "COMPLETED")) | "\(.name):\(.status)/\(.conclusion)"] | join(", ")' 2>/dev/null || echo "CHECK_ERR")
    if [ -n "$bad_checks" ]; then
      echo "[$(date)] Skipping PR #$n due to checks: $bad_checks"
      SKIPPED="$SKIPPED #$n(checks:$bad_checks)"
      continue
    fi
    if gh pr merge "$n" -R "$REPO" --squash --delete-branch=false 2>&1; then
      echo "[$(date)] MERGED PR #$n"
      MERGED="$MERGED #$n"
      sleep 3
    else
      echo "[$(date)] MERGE FAILED PR #$n (likely conflict after earlier merge)"
      SKIPPED="$SKIPPED #$n(merge-conflict-or-gate)"
    fi
  done
fi

{
  echo "# 第二步 8 张大块改动单 Sol 集中审放结果"
  echo ""
  echo "- 已通过 Sol 审计并实际合入主干：${MERGED:-无}"
  echo "- 通过但暂未合入（待 rebase 或 CI 补绿）：${SKIPPED:-无}"
  echo "- Sol 原始推荐合并顺序：${MERGE_LINE:-NONE}"
  echo "- 本次仅调用 1 次 ChatGPT CLI Sol（gpt-6.2-sol，read-only），未动 Opus/Fable，未占 Devin Local 额度。"
  echo ""
  echo "---"
  echo ""
  cat sol-audit-report.md
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md

echo "[$(date)] Finished. Merged: ${MERGED:-none} | Skipped: ${SKIPPED:-none}"
echo "=== RUN COMPLETE ==="
