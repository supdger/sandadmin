#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
PRS=(275 277 280)

# First ensure already Sol-approved PR #273 is merged into main if still open
PR273_STATE=$(gh pr view 273 -R "$REPO" --json state -q .state 2>/dev/null || echo "")
if [ "$PR273_STATE" = "OPEN" ]; then
  gh pr merge 273 -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/merge.log" 2>&1 || true
fi

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=50 > "$TASK_DIR/clone.log" 2>&1
git -C "$TASK_DIR/repo" fetch origin main >> "$TASK_DIR/clone.log" 2>&1
for num in "${PRS[@]}"; do
  git -C "$TASK_DIR/repo" fetch origin "pull/${num}/head:pr-${num}" >> "$TASK_DIR/clone.log" 2>&1 || true
done

(cd "$TASK_DIR" && "$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.2-sol \
  -c model_reasoning_effort=high \
  --sandbox read-only \
  -o "$TASK_DIR/sol-audit-report.md" \
  - < "$TASK_DIR/task.md") > "$TASK_DIR/sol-stdout.log" 2>&1
EC=$?

ORDER_LINE=$(grep -m1 '^MERGE_ORDER:' "$TASK_DIR/sol-audit-report.md" 2>/dev/null || echo "MERGE_ORDER: NONE")
MERGED=()
FAILED_MERGE=()
SKIPPED=()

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
      SKIPPED+=("#${num}(checks_not_green)")
    fi
  done
fi

{
  echo "# PR #275/#277/#280 Sol 终审与合入主干结果（含 #273 兜底合入）"
  echo ""
  echo "- Sol 退出码：${EC}"
  echo "- Sol 审定顺序：${ORDER_LINE}"
  echo "- 实际合入主干：${MERGED[*]:-无}"
  echo "- 合入失败：${FAILED_MERGE[*]:-无}"
  echo "- 跳过项：${SKIPPED[*]:-无}"
  echo ""
  echo "---"
  echo ""
  cat "$TASK_DIR/sol-audit-report.md" 2>/dev/null || tail -n 60 "$TASK_DIR/sol-stdout.log"
  if [ -s "$TASK_DIR/merge.log" ]; then
    echo ""
    echo "## Merge Log"
    echo '```'
    tail -n 60 "$TASK_DIR/merge.log"
    echo '```'
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
