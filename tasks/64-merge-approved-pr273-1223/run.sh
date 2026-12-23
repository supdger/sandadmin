#!/bin/bash
set -u
export PATH="/opt/homebrew/bin:/usr/local/bin:$HOME/.local/bin:/usr/bin:/bin:$PATH"
REPO="supdger/sandadmin"
TASK_DIR="$(pwd)"
{
  echo "# 合入已过 Sol 终审的 PR #273"
  if gh pr checks 273 -R "$REPO" 2>&1; then
    if gh pr merge 273 -R "$REPO" --squash --delete-branch=false 2>&1; then
      echo "- 状态：PR #273 已成功 squash 合入 main"
    else
      echo "- 状态：PR #273 合入失败"
    fi
  else
    echo "- 状态：PR #273 checks 未全绿，跳过合入"
  fi
  echo "=== RUN COMPLETE ==="
} > "$TASK_DIR/RESULT.md"
