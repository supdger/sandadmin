#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
CODEX="/Applications/ChatGPT.app/Contents/Resources/codex-cli/CodexCLI.app/Contents/MacOS/codex"
REPO="supdger/sandadmin"
BRANCH="feat/1x-n01-lifecycle-db-schema-1221"
TASK_DIR="$(pwd)"

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" -- --depth=80 > "$TASK_DIR/clone.log" 2>&1
git -C "$TASK_DIR/repo" fetch origin main "$BRANCH" >> "$TASK_DIR/clone.log" 2>&1
git -C "$TASK_DIR/repo" checkout -B "$BRANCH" "origin/$BRANCH" >> "$TASK_DIR/clone.log" 2>&1

(cd "$TASK_DIR/repo" && "$CODEX" exec \
  --skip-git-repo-check \
  --model gpt-6.3-astra \
  -c model_reasoning_effort=high \
  --full-auto \
  -o "$TASK_DIR/astra-report.md" \
  - < "$TASK_DIR/task.md") > "$TASK_DIR/astra-stdout.log" 2>&1
EC=$?

PUSH_STATUS="skipped"
SHA="none"
if [ "$EC" -eq 0 ]; then
  if [ -n "$(git -C "$TASK_DIR/repo" status --porcelain)" ]; then
    git -C "$TASK_DIR/repo" add -A
    git -C "$TASK_DIR/repo" -c user.name="supdger" -c user.email="supdger@163.com" commit -s -m "fix(db): close final N01 lifecycle P1s and sync main contracts" >> "$TASK_DIR/push.log" 2>&1 || true
  fi
  SHA=$(git -C "$TASK_DIR/repo" rev-parse HEAD)
  if git -C "$TASK_DIR/repo" push origin "HEAD:${BRANCH}" >> "$TASK_DIR/push.log" 2>&1; then
    PUSH_STATUS="pushed (${SHA})"
  else
    PUSH_STATUS="push_failed"
  fi
fi

{
  echo "# Astra 定点收口 PR #251 结果（第 87 批）"
  echo ""
  echo "- Astra 退出码：${EC}"
  echo "- 推送状态：${PUSH_STATUS}"
  echo ""
  cat "$TASK_DIR/astra-report.md" 2>/dev/null || tail -n 60 "$TASK_DIR/astra-stdout.log"
  if [ -s "$TASK_DIR/push.log" ]; then
    echo ""
    echo "## Push Log"
    echo '```'
    tail -n 30 "$TASK_DIR/push.log"
    echo '```'
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$TASK_DIR/repo"
