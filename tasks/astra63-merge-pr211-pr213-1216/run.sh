#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
mkdir -p "$TASK_DIR/prs"

ELIGIBLE=()
SKIP_NOTES=()

for PR in 211 213; do
  gh pr view "$PR" -R "$REPO" --json number,title,headRefName,headRefOid,state,mergeable > "$TASK_DIR/prs/pr-${PR}.meta.txt"
  STATE=$(jq -r '.state // "UNKNOWN"' "$TASK_DIR/prs/pr-${PR}.meta.txt" 2>/dev/null || echo "UNKNOWN")
  MERGEABLE=$(jq -r '.mergeable // "UNKNOWN"' "$TASK_DIR/prs/pr-${PR}.meta.txt" 2>/dev/null || echo "UNKNOWN")
  CHECKS_OUT=$(gh pr checks "$PR" -R "$REPO" 2>&1 || true)
  printf '%s\n' "$CHECKS_OUT" > "$TASK_DIR/prs/pr-${PR}.checks.txt"
  FAIL_NAMES=$(printf '%s\n' "$CHECKS_OUT" | awk -F'\t' 'NF>=2 && $1 != "DCO" { if ($2 == "pass" || $2 == "skipping" || $2 == "neutral") ok[$1]=1; else bad[$1]=1 } END { for (k in bad) if (!ok[k]) print k }')
  if [ "$STATE" != "OPEN" ] || [ -n "$FAIL_NAMES" ] || [ "$MERGEABLE" = "CONFLICTING" ]; then
    SKIP_NOTES+=("#${PR}: state=${STATE}, mergeable=${MERGEABLE}, fail=${FAIL_NAMES:-无}")
  else
    ELIGIBLE+=("$PR")
  fi
done

# 顺手快照下一批核心大单的合并与 CI 状态，供助理排下一轮
{
  echo "## 下一批核心 PR 状态快照（195 196 197 198）"
  for NPR in 195 196 197 198; do
    META=$(gh pr view "$NPR" -R "$REPO" --json state,mergeable,title --jq '[.state, .mergeable, .title] | join(" | ")' 2>/dev/null || echo "ERR")
    CHK=$(gh pr checks "$NPR" -R "$REPO" 2>&1 | awk -F'\t' 'NF>=2 && $1 != "DCO" { if ($2 != "pass" && $2 != "skipping" && $2 != "neutral") print $1":"$2 }' | paste -sd ',' -)
    echo "- #${NPR}: ${META} | 非绿项: ${CHK:-全部绿灯}"
  done
} > "$TASK_DIR/next-batch.md"

if [ "${#ELIGIBLE[@]}" -eq 0 ]; then
  {
    echo "# PR #211 / #213 Astra 6.3 终审放行结果"
    echo ""
    echo "- 实际合入主干：无（均不满足开审条件）"
    printf '%s\n' "${SKIP_NOTES[@]/#/- 跳过：}"
    echo ""
    cat "$TASK_DIR/next-batch.md"
    echo ""
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi
git -C "$TASK_DIR/repo" fetch origin main >> "$TASK_DIR/clone.log" 2>&1
for PR in "${ELIGIBLE[@]}"; do
  git -C "$TASK_DIR/repo" fetch origin "pull/${PR}/head:pr-${PR}" >> "$TASK_DIR/clone.log" 2>&1
done

set +e
(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=medium --sandbox read-only -o "$TASK_DIR/astra-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
EC=$?
set -e

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED_LIST=()
for PR in $(echo "$ORDER_LINE" | sed 's/^MERGE_ORDER://'); do
  if [[ "$PR" =~ ^(211|213)$ ]]; then
    OK=0
    for i in 1 2 3; do
      if gh pr merge "$PR" -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/run.log" 2>&1; then
        MERGED_LIST+=("#${PR}")
        OK=1
        break
      fi
      sleep 5
    done
    if [ "$OK" -eq 0 ]; then
      MERGED_LIST+=("#${PR}(通过但合并失败)")
    fi
  fi
done

{
  echo "# PR #211 / #213 Astra 6.3 终审放行结果"
  echo ""
  echo "- 实际合入主干：${MERGED_LIST[*]:-无}"
  echo "- Astra 推荐：${ORDER_LINE}"
  echo "- Astra 退出码：${EC}"
  if [ "${#SKIP_NOTES[@]}" -gt 0 ]; then
    printf '%s\n' "${SKIP_NOTES[@]/#/- 跳过：}"
  fi
  echo ""
  cat "$TASK_DIR/next-batch.md"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "(无报告输出)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
