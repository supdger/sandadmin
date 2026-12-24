#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
BRANCH="feat/1x-perf-and-chaos-suite-1221"
TASK_DIR="$(pwd)"

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=50 > "$TASK_DIR/clone.log" 2>&1
git -C "$TASK_DIR/repo" fetch origin main "$BRANCH" >> "$TASK_DIR/clone.log" 2>&1
git -C "$TASK_DIR/repo" checkout -B "$BRANCH" "origin/$BRANCH" >> "$TASK_DIR/clone.log" 2>&1

(cd "$TASK_DIR/repo" && "$AGY" \
  --print="$(cat "$TASK_DIR/task.md")" \
  --model gemini-4-neon-medium \
  --print-timeout 600s) > "$TASK_DIR/neon-stdout.log" 2>&1
EC=$?

PUSH_STATUS="skipped"
if [ "$EC" -eq 0 ]; then
  if [ -n "$(git -C "$TASK_DIR/repo" status --porcelain)" ]; then
    git -C "$TASK_DIR/repo" add -A
    git -C "$TASK_DIR/repo" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix(perf): bind HTTP listener socket and verified Master PID on reload" >> "$TASK_DIR/push.log" 2>&1 || true
  fi
  SHA=$(git -C "$TASK_DIR/repo" rev-parse HEAD)
  if git -C "$TASK_DIR/repo" push origin "HEAD:${BRANCH}" >> "$TASK_DIR/push.log" 2>&1; then
    PUSH_STATUS="pushed (${SHA})"
  else
    PUSH_STATUS="push_failed"
  fi
fi

{
  echo "# Gemini 4 Neon 定点收口 PR #270 结果（第 89 批）"
  echo ""
  echo "- Neon 退出码：${EC}"
  echo "- 推送状态：${PUSH_STATUS}"
  echo ""
  tail -n 80 "$TASK_DIR/neon-stdout.log"
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
