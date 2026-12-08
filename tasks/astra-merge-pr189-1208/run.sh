#!/usr/bin/env bash
set -euo pipefail
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
mkdir -p "$TASK_DIR/prs"

# Wait up to 8 minutes for PR #189 pending checks to complete
for i in $(seq 1 32); do
  PEND=$(gh pr view 189 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select(.status != "COMPLETED")] | length' 2>/dev/null || echo "1")
  if [ "$PEND" = "0" ]; then
    break
  fi
  sleep 15
done

# Verify all checks passed before spending Astra call
FAILS=$(gh pr view 189 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select(.conclusion != "SUCCESS")] | length' 2>/dev/null || echo "1")
gh pr view 189 -R "$REPO" --json number,title,headRefName,headRefOid,state,mergeable,statusCheckRollup > "$TASK_DIR/prs/pr-189.meta.txt"

if [ "$FAILS" != "0" ]; then
  {
    echo "# 第二步统一整合 PR #189 Astra 6.2 终审结果"
    echo ""
    echo "- 实际合入主干：无（CI 未全绿，未启动 Astra，失败或未完成项数：$FAILS）"
    echo "- MERGE_ORDER: NONE"
    echo ""
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

# Clone full repo with PR #189 branch for git diff/show inspection
if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi
git -C "$TASK_DIR/repo" fetch origin main pull/189/head:pr-189 >> "$TASK_DIR/clone.log" 2>&1

cp -f "$HOME/agent-work/assistant/astra-final-merge-s1s2-1208/RESULT.md" "$TASK_DIR/prs/prior-astra-189-188.md" 2>/dev/null || true

set +e
(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.2-astra -c model_reasoning_effort=high --sandbox read-only -o "$TASK_DIR/astra-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
EC=$?
set -e

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED="无"
if echo "$ORDER_LINE" | grep -qw '189'; then
  if gh pr merge 189 -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/run.log" 2>&1; then
    MERGED="#189"
  else
    MERGED="通过但合并失败(见 run.log)"
  fi
fi

{
  echo "# 第二步统一整合 PR #189 Astra 6.2 终审与审放结果"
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
