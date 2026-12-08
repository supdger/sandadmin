#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:$PATH"
AGY="$HOME/.local/bin/agy"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"

cp -f "$HOME/agent-work/assistant/astra-merge-pr189-r2-1208/RESULT.md" "$TASK_DIR/prior-astra-r2.md" 2>/dev/null || true

rm -rf "$TASK_DIR/repo"
gh repo clone "$REPO" "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1 || {
  echo "# Neon 啃透 #189 剩余 8 项失败（clone 失败）" > "$TASK_DIR/RESULT.md"
  tail -n 40 "$TASK_DIR/clone.log" >> "$TASK_DIR/RESULT.md"
  echo "=== RUN COMPLETE ===" >> "$TASK_DIR/RESULT.md"
  exit 1
}

cd "$TASK_DIR/repo" || exit 1
git fetch origin feat/step2-unified-1208 main >> "$TASK_DIR/clone.log" 2>&1
git checkout -B feat/step2-unified-1208 origin/feat/step2-unified-1208 >> "$TASK_DIR/clone.log" 2>&1

echo "[$(date)] Starting Neon (gemini-4-neon-medium) in $TASK_DIR/repo"
"$AGY" \
  --model gemini-4-neon-medium \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/task.md")" \
  --print-timeout 0s \
  > "$TASK_DIR/neon-output.md" 2> "$TASK_DIR/neon-stderr.log"
RC=$?
echo "[$(date)] NEON_EXIT rc=$RC"

HEAD_SHA="$(git rev-parse --short HEAD 2>/dev/null || true)"

{
  echo "# Neon 啃透 PR #189 剩余 8 项结果"
  echo ""
  echo "- 分支：feat/step2-unified-1208（HEAD: ${HEAD_SHA:-unknown}）"
  echo "- Neon 退出码：$RC"
  echo ""
  echo "## Neon 报告"
  echo ""
  cat "$TASK_DIR/neon-output.md" 2>/dev/null | tail -c 120000
  if [ "$RC" -ne 0 ]; then
    echo ""
    echo "## stderr 尾部"
    tail -n 60 "$TASK_DIR/neon-stderr.log" 2>/dev/null
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
echo "=== RUN COMPLETE ==="
