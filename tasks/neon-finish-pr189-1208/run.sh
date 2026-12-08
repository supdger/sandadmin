#!/usr/bin/env bash
set -euo pipefail
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"
AGY="$HOME/.local/bin/agy"

if [ ! -d "$TASK_DIR/repo/.git" ]; then
  git clone https://github.com/$REPO.git "$TASK_DIR/repo" > "$TASK_DIR/clone.log" 2>&1
fi
cd "$TASK_DIR/repo"
git fetch origin feat/step2-unified-1208 main >> "$TASK_DIR/clone.log" 2>&1
git checkout -B feat/step2-unified-1208 origin/feat/step2-unified-1208 >> "$TASK_DIR/clone.log" 2>&1

cp -f "$HOME/agent-work/assistant/astra-merge-pr189-r2-1208/RESULT.md" "$TASK_DIR/prior-astra-r2.md" 2>/dev/null || true

set +e
"$AGY" --model gemini-4-neon-medium --prompt-file "$TASK_DIR/task.md" --output "$TASK_DIR/RESULT.md" > "$TASK_DIR/run.log" 2>&1
EC=$?
set -e

if [ ! -f "$TASK_DIR/RESULT.md" ] || ! grep -q "=== RUN COMPLETE ===" "$TASK_DIR/RESULT.md"; then
  {
    echo ""
    echo "---"
    echo "Neon 退出码：$EC"
    echo "最新本地 HEAD：$(git rev-parse --short HEAD 2>/dev/null || echo unknown)"
    echo "=== RUN COMPLETE ==="
  } >> "$TASK_DIR/RESULT.md"
fi
