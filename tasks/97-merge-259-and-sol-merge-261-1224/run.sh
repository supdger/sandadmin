#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

MERGED=()
FAILED_MERGE=()

# 1. #259 已在第 94 批通过 Sol (MERGE_ORDER: 259, b1a1a85) 且现已 9/9 全绿，直接合入
if gh pr checks 259 -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1; then
  if gh pr merge 259 -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/merge.log" 2>&1; then
    MERGED+=("#259")
  else
    FAILED_MERGE+=("#259(merge_failed)")
  fi
else
  FAILED_MERGE+=("#259(checks_not_green)")
fi

# 2. 对刚 10/10 全绿的 #261 做 Sol 终审并自动合入
rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=80 > "$TASK_DIR/clone.log" 2>&1
git -C "$TASK_DIR/repo" fetch origin main >> "$TASK_DIR/clone.log" 2>&1
git -C "$TASK_DIR/repo" fetch origin "pull/261/head:pr-261" >> "$TASK_DIR/clone.log" 2>&1 || true

(cd "$TASK_DIR" && "$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.2-sol \
  -c model_reasoning_effort=high \
  --sandbox read-only \
  -o "$TASK_DIR/sol-audit-report.md" \
  - < "$TASK_DIR/task.md") > "$TASK_DIR/sol-stdout.log" 2>&1
EC=$?

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/sol-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
ORDER_VAL=$(echo "$ORDER_LINE" | sed 's/^MERGE_ORDER:[[:space:]]*//')
if [ "$EC" -eq 0 ] && [ "$ORDER_VAL" != "NONE" ] && [ -n "$ORDER_VAL" ]; then
  for num in $ORDER_VAL; do
    if ! [[ "$num" =~ ^[0-9]+$ ]]; then continue; fi
    if gh pr checks "$num" -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1; then
      if gh pr merge "$num" -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/merge.log" 2>&1; then
        MERGED+=("#${num}")
      else
        FAILED_MERGE+=("#${num}(merge_failed)")
      fi
    else
      FAILED_MERGE+=("#${num}(checks_not_green)")
    fi
  done
fi

{
  echo "# 合入 #259 + Sol 终审合入 #261 结果（第 97 批）"
  echo ""
  echo "- Sol(#261) 退出码：${EC}"
  echo "- Sol 审定顺序：${ORDER_LINE}"
  echo "- 实际合入主干：${MERGED[*]:-无}"
  echo "- 合入失败：${FAILED_MERGE[*]:-无}"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/sol-audit-report.md" 2>/dev/null || tail -n 50 "$TASK_DIR/sol-stdout.log"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
