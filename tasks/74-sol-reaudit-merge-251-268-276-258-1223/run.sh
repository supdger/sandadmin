#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
PRS=(251 268 276 258)

# Wait for task 63 (Sonnet 5.6 root PR fixes) to finish so we never audit stale SHAs
T63_DIR="$HOME/agent-work/assistant/63-sonnet56-fix-251-268-276-258-1223"
if [ -f "$T63_DIR/.pid" ]; then
  T63_PID="$(cat "$T63_DIR/.pid" 2>/dev/null || true)"
  if [ -n "$T63_PID" ] && kill -0 "$T63_PID" 2>/dev/null; then
    echo "[$(date)] Waiting for task 63 (PID $T63_PID) to finish..." > "$TASK_DIR/wait.log"
    for i in $(seq 1 140); do
      if ! kill -0 "$T63_PID" 2>/dev/null; then
        echo "[$(date)] Task 63 finished after $((i * 15))s." >> "$TASK_DIR/wait.log"
        sleep 10
        break
      fi
      sleep 15
    done
  fi
fi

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
    CHECK_OK=0
    for try in $(seq 1 30); do
      gh pr checks "$num" -R "$REPO" >> "$TASK_DIR/merge.log" 2>&1
      CEC=$?
      if [ "$CEC" -eq 0 ]; then
        CHECK_OK=1
        break
      elif [ "$CEC" -eq 8 ]; then
        echo "[$(date)] PR #${num} checks pending, retry ${try}/30..." >> "$TASK_DIR/merge.log"
        sleep 30
      else
        break
      fi
    done
    if [ "$CHECK_OK" -eq 1 ]; then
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
  echo "# 根部核心 PR #251/#268/#276/#258 Sol 终审与合入主干结果"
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
