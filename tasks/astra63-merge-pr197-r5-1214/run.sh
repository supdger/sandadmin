#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
mkdir -p "$TASK_DIR/prs"

gh pr view 197 -R "$REPO" --json number,title,headRefName,headRefOid,state,mergeable,statusCheckRollup > "$TASK_DIR/prs/pr-197.meta.txt"
FAIL_NAMES=$(jq -r '[.statusCheckRollup[] | select((.name // .context // "") != "DCO") | select((.__typename == "CheckRun" and .conclusion != "SUCCESS" and .conclusion != "NEUTRAL" and .conclusion != "SKIPPED") or (.__typename == "StatusContext" and .state != "SUCCESS")) | (.name // .context // "unknown")] | unique | join(", ")' "$TASK_DIR/prs/pr-197.meta.txt" 2>/dev/null || echo "jq_error")
MERGEABLE=$(jq -r '.mergeable // "UNKNOWN"' "$TASK_DIR/prs/pr-197.meta.txt" 2>/dev/null || echo "UNKNOWN")

if [ -n "${FAIL_NAMES}" ] || [ "${MERGEABLE}" = "CONFLICTING" ]; then
  {
    echo "# 前端统一整合 PR #197 Astra 6.3 r5 复审结果"
    echo ""
    echo "- 实际合入主干：无（CI 未全绿或存在冲突，失败项：${FAIL_NAMES:-无}，mergeable：${MERGEABLE}）"
    echo "- MERGE_ORDER: NONE"
    echo ""
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi
git -C "$TASK_DIR/repo" fetch origin main pull/197/head:pr-197 >> "$TASK_DIR/clone.log" 2>&1

set +e
(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=high --sandbox read-only -o "$TASK_DIR/astra-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
EC=$?
set -e

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED="无"
if echo "$ORDER_LINE" | grep -qw '197'; then
  for i in 1 2 3; do
    if gh pr merge 197 -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/run.log" 2>&1; then
      MERGED="#197"
      break
    fi
    sleep 5
  done
  if [ "$MERGED" = "无" ]; then
    MERGED="通过但合并失败(见 run.log)"
  fi
fi

{
  echo "# 前端统一整合 PR #197 Astra 6.3 r5 复审与审放结果"
  echo ""
  echo "- 实际合入主干：${MERGED}"
  echo "- Astra 推荐：${ORDER_LINE}"
  echo "- Astra 退出码：${EC}"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "(无报告输出)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
