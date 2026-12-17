#!/usr/bin/env bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
mkdir -p "$TASK_DIR/prs"

# 1. 清理已独立建仓的旧插件 PR 尾巴（#210 sand-oa / #212 sand-spatial）
CLOSED_PLUGINS=()
for PPR in 210 212; do
  PSTATE=$(gh pr view "$PPR" -R "$REPO" --json state --jq '.state' 2>/dev/null || echo "ERR")
  if [ "$PSTATE" = "OPEN" ]; then
    if [ "$PPR" = "210" ]; then
      TARGET_URL="https://github.com/supdger/sand-oa"
    else
      TARGET_URL="https://github.com/supdger/sand-spatial"
    fi
    if gh pr close "$PPR" -R "$REPO" --comment "已按独立建仓决定迁至 ${TARGET_URL}，主仓不再保留插件尾巴。" >> "$TASK_DIR/run.log" 2>&1; then
      CLOSED_PLUGINS+=("#${PPR}")
    fi
  fi
done

# 2. 检查 #211 与 #213 可合并与 CI 状态
ELIGIBLE=()
SKIP_NOTES=()
for PR in 211 213; do
  gh pr view "$PR" -R "$REPO" --json number,title,headRefName,headRefOid,state,mergeable > "$TASK_DIR/prs/pr-${PR}.meta.txt" 2>"$TASK_DIR/prs/pr-${PR}.err.txt" || true
  STATE=$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d.get("state","UNKNOWN"))' "$TASK_DIR/prs/pr-${PR}.meta.txt" 2>/dev/null || echo "UNKNOWN")
  MERGEABLE=$(python3 -c 'import json,sys; d=json.load(open(sys.argv[1])); print(d.get("mergeable","UNKNOWN"))' "$TASK_DIR/prs/pr-${PR}.meta.txt" 2>/dev/null || echo "UNKNOWN")
  CHECKS_OUT=$(gh pr checks "$PR" -R "$REPO" 2>&1 || true)
  printf '%s\n' "$CHECKS_OUT" > "$TASK_DIR/prs/pr-${PR}.checks.txt"
  FAIL_NAMES=$(printf '%s\n' "$CHECKS_OUT" | awk -F'\t' 'NF>=2 && $1 != "DCO" { if ($2 == "pass" || $2 == "skipping" || $2 == "neutral") ok[$1]=1; else bad[$1]=1 } END { for (k in bad) if (!ok[k]) print k }')
  if [ "$STATE" != "OPEN" ] || [ -n "$FAIL_NAMES" ] || [ "$MERGEABLE" = "CONFLICTING" ]; then
    SKIP_NOTES+=("#${PR}: state=${STATE}, mergeable=${MERGEABLE}, fail=${FAIL_NAMES:-无}")
  else
    ELIGIBLE+=("$PR")
  fi
done

# 3. 快照下一批核心大单（195 196 197 198 206 207）状态
{
  echo "## 下一批核心 PR 状态快照"
  for NPR in 195 196 197 198 206 207; do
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
    echo "- 已关闭独立建仓旧插件 PR：${CLOSED_PLUGINS[*]:-无}"
    for s in "${SKIP_NOTES[@]}"; do echo "- 跳过：$s"; done
    echo ""
    cat "$TASK_DIR/next-batch.md"
    echo ""
    echo "=== RUN COMPLETE ==="
  } > "$TASK_DIR/RESULT.md"
  exit 0
fi

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone "https://github.com/$REPO.git" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1 || true
fi
git -C "$TASK_DIR/repo" fetch origin main >> "$TASK_DIR/clone.log" 2>&1 || true
for PR in "${ELIGIBLE[@]}"; do
  git -C "$TASK_DIR/repo" fetch origin "pull/${PR}/head:pr-${PR}" >> "$TASK_DIR/clone.log" 2>&1 || true
done

(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.3-astra -c model_reasoning_effort=medium --sandbox read-only -o "$TASK_DIR/astra-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
EC=$?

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
  echo "- 已关闭独立建仓旧插件 PR：${CLOSED_PLUGINS[*]:-无}"
  echo "- Astra 推荐：${ORDER_LINE}"
  echo "- Astra 退出码：${EC}"
  for s in "${SKIP_NOTES[@]}"; do echo "- 跳过：$s"; done
  echo ""
  cat "$TASK_DIR/next-batch.md"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/astra-audit-report.md" 2>/dev/null || echo "(无报告输出)"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
