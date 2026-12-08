#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"

# Strictly serial: wait for bench-sol-opus-neon-1207-r2 to finish
waited=0
while [ ! -e "$HOME/agent-work/assistant/bench-sol-opus-neon-1207-r2/.published" ] && [ $waited -lt 900 ]; do
  sleep 15
  waited=$((waited+15))
done

mkdir -p prs
{
  gh pr view 166 -R "$REPO" --json number,title,state,mergeable,statusCheckRollup 2>&1
  echo "--- CHECKS ---"
  gh pr checks 166 -R "$REPO" 2>&1 || true
} > prs/pr-166.meta.txt
gh pr diff 166 -R "$REPO" > prs/pr-166.diff 2>&1 || true

cat > prompt.txt <<'EOF'
你是独立审计员，请审查 PR #166（DCO 开源贡献者协议与基于现有真实字段的个人信息合规初版文档）。
核对标准：
1. 仅含 DCO 与个人信息合规初版文档，无虚构功能或越界代码改动。
2. 未触碰 pet_retail/进销存/旧 sand-package/受保护路径。
3. CI 除既有 PHPMailer dependency-audit 告警外无新增阻断失败。

在输出最顶部固定输出一行：
VERDICT: APPROVE 或 VERDICT: REJECT
随后用 3 句大白话说明结论和理由。
EOF
{
  cat prompt.txt
  echo -e "\n--- META ---\n"
  cat prs/pr-166.meta.txt
  echo -e "\n--- DIFF ---\n"
  head -c 90000 prs/pr-166.diff
} > full_prompt.txt

"$AGY" --print="$(cat full_prompt.txt)" --model gemini-4-neon-medium --print-timeout 180s > neon-audit-report.md 2> neon-run.log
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
