#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
PRS=(176 177 178 179 180 181 182 183)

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
    echo "# 第三步云端 8 张单 Sol 集中审计执行异常"
    echo ""
    echo "Sol CLI 退出码：$RC，未产出有效审计报告。请检查 sol-run.log。"
    echo ""
    echo "=== RUN COMPLETE ==="
  } > RESULT.md
  tail -n 40 sol-run.log
  echo "=== RUN COMPLETE ==="
  exit 0
fi

APPROVE_LINE=$(grep -E '^APPROVE_ORDER:' sol-audit-report.md | head -1 | sed 's/^APPROVE_ORDER:[[:space:]]*//')
echo "[$(date)] Parsed APPROVE_ORDER: $APPROVE_LINE"

{
  echo "# 第三步云端 8 张绿灯单 Sol 集中深度审计结果"
  echo ""
  echo "- Sol 推荐通过并可按序合入：${APPROVE_LINE:-NONE}"
  echo "- 本次仅调用 1 次 ChatGPT CLI Sol（gpt-6.2-sol，read-only），未自动合并，未动 Opus/Fable，未占 Devin Local 额度。"
  echo ""
  echo "---"
  echo ""
  cat sol-audit-report.md
  echo ""
  echo "=== RUN COMPLETE ==="
} > RESULT.md

echo "[$(date)] Finished Sol Step 3 batch audit. APPROVE_ORDER: ${APPROVE_LINE:-NONE}"
echo "=== RUN COMPLETE ==="
