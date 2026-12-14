#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
mkdir -p "$TASK_DIR/prs"

# Wait briefly if any check is still pending
for i in $(seq 1 12); do
  PEND=$(gh pr view 189 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select(.status != "COMPLETED")] | length' 2>/dev/null || echo "1")
  if [ "$PEND" = "0" ]; then
    break
  fi
  sleep 10
done

FAILS=$(gh pr view 189 -R "$REPO" --json statusCheckRollup -q '[.statusCheckRollup[] | select(.conclusion != "SUCCESS")] | length' 2>/dev/null || echo "1")
MERGEABLE=$(gh pr view 189 -R "$REPO" --json mergeable -q '.mergeable' 2>/dev/null || echo "UNKNOWN")
gh pr view 189 -R "$REPO" --json number,title,headRefName,headRefOid,state,mergeable,statusCheckRollup > "$TASK_DIR/prs/pr-189.meta.txt"

if [ "$FAILS" != "0" ] || [ "$MERGEABLE" = "CONFLICTING" ]; then
  {
    echo "# 第二步统一整合 PR #189 Astra 6.3 终审结果"
    echo ""
    echo "- 实际合入主干：无（CI 未全绿或存在冲突，未启动 Astra，失败数：$FAILS，mergeable：$MERGEABLE）"
    echo "- MERGE_ORDER: NONE"
    echo ""
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi
git -C "$TASK_DIR/repo" fetch origin main pull/189/head:pr-189 >> "$TASK_DIR/clone.log" 2>&1

set +e
(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -o "$TASK_DIR/astra-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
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
  echo "# 第二步统一整合 PR #189 Astra 6.3 终审与审放结果"
  echo ""
  echo "- 实际合入主干：$MERGED"
  echo "- Astra 推荐：$ORDER_LINE"
  echo "- Astra 退出码：$EC"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "(无报告输出，见 codex.log)"
  if [ "$EC" != "0" ]; then
    echo ""
    echo "## codex.log 尾部"
    tail -n 30 "$TASK_DIR/codex.log" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
