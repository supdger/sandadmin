#!/usr/bin/env bash
set -euo pipefail
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
WORK_DIR="$TASK_DIR/neon_work"
rm -rf "$WORK_DIR"
mkdir -p "$WORK_DIR"

git clone --depth 50 --branch release/1x-sandai-ready-1219 https://github.com/supdger/sandadmin.git "$WORK_DIR/repo"
cd "$WORK_DIR/repo"
git checkout -B feat/crud-mcp-core origin/release/1x-sandai-ready-1219

AGY="$HOME/.local/bin/agy"
START=$(date +%s)
set +e
"$AGY" \
  --model gemini-4-neon-medium \
  --mode auto \
  --dangerously-skip-permissions \
  --print "$(cat "$TASK_DIR/prompt.md")" \
  --print-timeout 0s > "$WORK_DIR/raw_neon.md" 2>&1
RC=$?
set -e
END=$(date +%s)

{
  echo "# Antigravity Neon 执行报告（1.x CRUD MCP 共享契约与安全事务内核）"
  echo ""
  echo "- 模型：gemini-4-neon-medium | RC=$RC | 耗时=$((END - START))s"
  echo ""
  if [ -s "$WORK_DIR/raw_neon.md" ]; then
    tail -n 300 "$WORK_DIR/raw_neon.md"
  else
    echo "ERROR: raw_neon.md empty (RC=$RC)"
  fi
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"

rm -rf "$WORK_DIR"
echo "=== RUN COMPLETE ==="
