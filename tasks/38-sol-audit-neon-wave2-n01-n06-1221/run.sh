#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
PRS=(251 252 253 254 255)
mkdir -p "$TASK_DIR/prs"

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi
git -C "$TASK_DIR/repo" fetch origin main >> "$TASK_DIR/clone.log" 2>&1

READY_PRS=()
SKIPPED=""
for num in "${PRS[@]}"; do
  gh pr view "$num" -R "$REPO" --json number,title,headRefName,state,mergeable > "$TASK_DIR/prs/pr-${num}.meta.txt" 2>/dev/null || true
  STATE=$(jq -r '.state // "UNKNOWN"' "$TASK_DIR/prs/pr-${num}.meta.txt" 2>/dev/null || echo "UNKNOWN")
  MERGEABLE=$(jq -r '.mergeable // "UNKNOWN"' "$TASK_DIR/prs/pr-${num}.meta.txt" 2>/dev/null || echo "UNKNOWN")
  if [ "$STATE" != "OPEN" ]; then
    SKIPPED="${SKIPPED} #${num}(state=${STATE})"
    continue
  fi
  git -C "$TASK_DIR/repo" fetch origin "pull/${num}/head:pr-${num}" >> "$TASK_DIR/clone.log" 2>&1 || true
  READY_PRS+=("$num")
done

set +e
(cd "$TASK_DIR" && "$CODEX" exec --skip-git-repo-check --model gpt-6.2-sol -c model_reasoning_effort=high --sandbox read-only -o "$TASK_DIR/sol-audit-report.md" - < "$TASK_DIR/task.md") > "$TASK_DIR/codex.log" 2>&1
EC=$?
set -e

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/sol-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED=""
FAILED_MERGE=""
if [ "$EC" -eq 0 ] && [ "$ORDER_LINE" != "MERGE_ORDER: NONE" ]; then
  for num in $(echo "$ORDER_LINE" | sed 's/^MERGE_ORDER://'); do
    if ! echo "$num" | grep -Eq '^[0-9]+$'; then continue; fi
    CHECKS_OUT=$(gh pr checks "$num" -R "$REPO" 2>&1 || true)
    FAIL_NAMES=$(printf '%s\n' "$CHECKS_OUT" | awk -F'\t' 'NF>=2 && $1 != "DCO" { if ($2 == "pass" || $2 == "skipping" || $2 == "neutral") ok[$1]=1; else bad[$1]=1 } END { for (k in bad) if (!ok[k]) print k }')
    if [ -n "$FAIL_NAMES" ]; then
      FAILED_MERGE="${FAILED_MERGE} #${num}(CI失败:${FAIL_NAMES})"
      continue
    fi
    if gh pr merge "$num" -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/merge.log" 2>&1; then
      MERGED="${MERGED} #${num}"
      sleep 5
    else
      FAILED_MERGE="${FAILED_MERGE} #${num}(合并失败或冲突)"
    fi
  done
fi

{
  echo "# 第二波 Neon 核心地基 PR (#251-#255) Sol 独立终审与放行结果"
  echo ""
  echo "- Sol 退出码：${EC}"
  echo "- Sol 审定顺序：${ORDER_LINE}"
  echo "- 实际合入主干：${MERGED:-无}"
  echo "- 未合入/异常：${FAILED_MERGE:-无}"
  echo "- 跳过项：${SKIPPED:-无}"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/sol-audit-report.md" 2>/dev/null || echo "(无报告输出，见 codex.log)"
  if [ ! -s "$TASK_DIR/sol-audit-report.md" ]; then
    echo ""
    echo "## codex.log 尾部"
    tail -n 30 "$TASK_DIR/codex.log" 2>/dev/null || true
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
