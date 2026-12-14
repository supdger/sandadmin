#!/usr/bin/env bash
set -euo pipefail
export PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"
TASK_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="supdger/sandadmin"

MERGED="失败"
for i in 1 2 3; do
  if gh pr merge 189 -R "$REPO" --squash --delete-branch=false >> "$TASK_DIR/run.log" 2>&1; then
    MERGED="#189"
    break
  fi
  sleep 5
done

{
  echo "# PR #189（Astra 6.3 已 APPROVE）补合并结果"
  echo ""
  echo "- 实际合入主干：${MERGED}"
  echo ""
  cat "$TASK_DIR/run.log" 2>/dev/null || true
  echo ""
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
