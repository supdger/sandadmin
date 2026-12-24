#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
PRS=(251 268 270)

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=80 > "$TASK_DIR/clone.log" 2>&1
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
    # 若仍有 CI 在收尾，最多等 4 分钟
    for _w in $(seq 1 16); do
      if gh pr checks "$num" -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1; then
        break
      fi
      # 有明确失败就不白等
      if gh pr checks "$num" -R "$REPO" 2>/dev/null | grep -qiE '\bfail\b'; then
        break
      fi
      sleep 15
    done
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
  echo "# 根部与套件 PR #251/#268/#270 Sol 终审与合入主干结果（第 85 批）"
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
